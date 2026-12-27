<?php
/*
 * The ways to a Tasmota, for backups and restores. The first one that is on and
 * works is used, the others are for when it fails. A scan of addresses always
 * uses HTTP, it has no other way to ask.
 *
 * HTTP gets the settings and the files, of WLED and OpenBeken too. MQTT gets the
 * settings of a Tasmota, the same bytes. It is off until somebody turns it on,
 * the broker sees the Wi-Fi password and every other one that is in there.
 *   src: CmndFileDownload(), CmndFileUpload(), xdrv_02_1_mqtt_file.ino
 *        @v9.5.0 to @v16.1.0, SettingsConfigBackup() for /dl as well
 */

/* Which are on, in their order. A - in the setting is one that is off. */
function tbMethods()
{
    global $settings;

    $out = array();
    foreach (explode(',', isset($settings['backup_methods'])
            ? $settings['backup_methods'] : '') as $one) {
        $name = ltrim($one, '-');
        if ($name === 'http' || $name === 'mqtt')
            $out[$name] = $name === $one;
    }
    return $out + array('http' => true, 'mqtt' => false);
}

/* Why this device cannot use a method: 'firmware', 'topic', or '' when it can. */
function tbMethodLacks($method, $row)
{
    if ($method === 'http')
        return '';
    // Before v9.5.0 it has no such command, and the minimal one has none.
    $version = (string)$row['version'];
    $number = preg_replace('/[^0-9.].*$/', '', $version);
    if (intval($row['type']) !== 0 || stripos($version, 'minimal') !== false ||
            intval($number) > 0 && version_compare($number, '9.5.0', '<'))
        return 'firmware';
    return isset($row['topic']) && (string)$row['topic'] !== '' ? '' : 'topic';
}

/*
 * The methods for this device, the first one first. One without a topic counts,
 * tbTopicOf() looks for that when it is needed.
 */
function tbMethodsFor($row)
{
    $out = array();
    foreach (tbMethods() as $method => $on)
        if ($on && ($method !== 'mqtt' || tbUseMqtt()) &&
                tbMethodLacks($method, $row) !== 'firmware')
            $out[] = $method;
    return $out;
}

/*
 * The topic of a device of the list, or ''. When it has none yet, all devices
 * are asked at once who they are, at most every five minutes. Null when the
 * broker did not let us.
 */
function tbTopicOf($row)
{
    global $settings;
    static $asked = array(); // until when, and what to say until then

    if ($row === false || (string)$row['topic'] !== '' || !tbUseMqtt())
        return $row === false ? '' : (string)$row['topic'];
    require_once(__DIR__.'/mqtt.inc.php');
    $broker = $settings['mqtt_host'].' '.$settings['mqtt_port'];
    if (isset($asked[$broker]) && time() < $asked[$broker][0])
        return $asked[$broker][1];
    $mqtt = mqttFromSettings();
    $asked[$broker] = array(time() + 300, $mqtt === false ? null : '');
    if ($mqtt === false)
        return null;
    $topics = array();
    foreach (getTasmotaMQTTScan($mqtt, mqttGroupTopic(), '', '', true, false)
            as $d)
        // What the broker has kept comes last, and without a topic.
        if (isset($d['mac']) && $d['topic'] !== '')
            $topics += array(dbNormalizeMac($d['mac']) => $d['topic']);
    unset($topics['']); // that could be any device
    // One that has a topic keeps it, tbKeepTopic() is for those.
    foreach (dbDevices() as $d)
        if ((string)$d['topic'] === '' &&
                isset($topics[dbNormalizeMac($d['mac'])]))
            dbDeviceTopic($d['id'], $topics[dbNormalizeMac($d['mac'])]);
    return (string)dbDeviceId($row['id'])['topic'];
}

/*
 * A Tasmota on the broker, or null. A broker that is down is left alone for five
 * minutes, a run over all devices would wait for it once for each.
 */
function tbMqttDevice($topic)
{
    global $settings;
    static $down = array();

    require_once(__DIR__.'/mqtt.inc.php');
    if ((string)$topic === '' || !tbUseMqtt())
        return null;
    $broker = $settings['mqtt_host'].' '.$settings['mqtt_port'];
    if (isset($down[$broker]) && time() < $down[$broker])
        return null;
    // Longer than its files take, it cannot say that it is still here then.
    $mqtt = mqttFromSettings(600);
    if ($mqtt === false) {
        $down[$broker] = time() + 300;
        tbLog('mqtt', 'no login at the broker, going on without it');
        return null;
    }
    return new tbMqttTasmota($mqtt, $topic);
}

/*
 * Whether the device with this mac also has the address. After an answer over
 * MQTT nobody knows yet who is there, and the files go over http. $there is the
 * id of another device of the list that is there instead.
 */
function tbSameOverHttp($ip, $user, $password, $mac, &$there=null)
{
    $there = null;
    $status = tbMethods()['http'] && dbNormalizeMac($mac) !== ''
        ? getTasmotaStatus($ip, $user, $password, 0) : false;
    if (is_array($status) && !isset($status['StatusNET'])) {
        // Old firmware can cut the long answer.
        sleep(1);
        $status = getTasmotaStatus5($ip, $user, $password);
    }
    if (!isset($status['StatusNET']))
        return false;
    $said = tbStatusValue($status['StatusNET'], array('Mac'));
    if (dbNormalizeMac($said) === dbNormalizeMac($mac))
        return true;
    $id = dbDeviceFind(NULL, $said, tbStatusValue($status['StatusNET'],
        array('Hostname','Host')));
    $there = $id === false ? null : intval($id);
    return false;
}

/*
 * Saves the topic a device was found on. When it had another one that still
 * answers with its mac, whoever says to be it is not, or both have one mac.
 */
function tbKeepTopic($id, $topic)
{
    $row = dbDeviceId($id);
    if ($row === false || (string)$topic === '' ||
            (string)$row['topic'] === (string)$topic)
        return;
    if ((string)$row['topic'] !== '' && tbMethods()['mqtt'] &&
            ($mqtt = tbMqttDevice($row['topic'])) !== null) {
        // Usually it is a silent one, and there can be many of them.
        $status = $mqtt->status(4);
        $mqtt->close();
        if (isset($status['StatusNET']) && dbNormalizeMac(tbStatusValue(
                $status['StatusNET'], array('Mac'))) ===
                dbNormalizeMac($row['mac'])) {
            tbLog('mqtt', $topic.': says to be '.$row['name'].', which still '.
                'answers on '.$row['topic']);
            return;
        }
    }
    dbDeviceTopic($id, $topic);
}
