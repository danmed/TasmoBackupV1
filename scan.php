<?php
require_once(__DIR__.'/lib/functions.inc.php');
require_once(__DIR__.'/lib/mqtt.inc.php');

global $settings;

$password='';
$user='admin';
if(isset($settings['tasmota_username'])) $user=$settings['tasmota_username'];
if (isset($_POST['user'])) {
    $user=$_POST['user'];
}
if (isset($_POST['password'])) {
    $password=$_POST['password'];
}
$usedefault = ($password === '' && isset($_POST['usedefault']) &&
    isset($settings['tasmota_password']));
if ($usedefault)
    $password=$settings['tasmota_password'];
if (isset($_POST['mqtt_topic'])) {
    $mqtt_topic=$_POST['mqtt_topic'];
}

$task = isset($_POST['task']) ? $_POST['task'] : '';
$error = '';
if ($task === 'scan') {
    $range = tbParseRange(isset($_POST['range']) ? $_POST['range'] : '');
    $host = $range === false && isset($_POST['range'])
        ? tbParseHost($_POST['range']) : false;
    if ($range === false && $host === false)
        $error = sprintf(t('Enter an address or a range like %s'),
            '192.168.1.1-255');
    else if ($range !== false && array_product(array_map(function ($o) {
            return $o[1] - $o[0] + 1; }, $range)) > 4096)
        // Takes an hour when nobody answers.
        $error = sprintf(t('A scan takes at most %d addresses.'), 4096);
}
if ($task === 'mqtt' && tbUseMqtt()) {
    $mqtt=mqttFromSettings();
    if ($mqtt === false)
        $error = sprintf(t('Could not connect to the MQTT broker %s'),
            $settings['mqtt_host'].':'.$settings['mqtt_port']);
}


$auto = isset($settings['autoadd_scan']) && $settings['autoadd_scan']=='Y';
$before = count(dbDevices());
$rows = '';
$new = 0;
$said = array(); // those that are added by themselves, if it worked and a text
$types = array(); // address => what the scan saw there, if it asked for the
    // password, and its topic

// Show the page before the search, which can take minutes.
if (!headers_sent())
    header('X-Accel-Buffering: no');
TBHeader(t('Scan results'), 'devices');
echo '<a class="back" href="index.php">'.tbIcon('chevron-left').
    t('Devices').'</a>';
if ($error !== '') {
    echo tbNote($error, false);
} else if ($task !== '') {
    echo '<div class="wait head"><h1>'.t('Searching...').'</h1></div>';
    if (ob_get_level() > 0)
        ob_flush();
    flush();
    set_time_limit(0);
}

if ($task === 'scan' && $error === '' && $host !== false) {
    $type = getTasmotaScan($host, $user, $password, 12, $login);
    if ($type !== false && $auto) {
        $text = addTasmotaDevice($host, $user, $password, true, false, $type,
            $ok, $login);
        $said[] = array($ok, $text);
    }
    $devices = $type === false || $auto ? array()
        : array(array($host, $type, $login));
} else if ($task === 'scan' && $error === '') {
    $iprange = array();
    for ($octet1=$range[0][0]; $octet1<=$range[0][1]; $octet1++) {
        for ($octet2=$range[1][0]; $octet2<=$range[1][1]; $octet2++) {
            for ($octet3=$range[2][0]; $octet3<=$range[2][1]; $octet3++) {
                for ($octet4=$range[3][0]; $octet4<=$range[3][1]; $octet4++) {
                    $iprange[] = $octet1.".".$octet2.".".$octet3.".".$octet4;
                }
            }
        }
    }
    $devices = getTasmotaScanRange($iprange, $user, $password, $said);
}
if ($task === 'scan' && $error === '') {
    foreach ($devices as $found) {
        list($ip, $type, $login) = $found;
        if ($status=getTasmotaStatus($ip, $user, $login, $type)) {
            $types[$ip] = array($type, $login !== '');
            $name=$version=$mac=$hostname='';
            statusIdentity($status, $type, $name, $version, $mac, $hostname);
            tbFound($ip, $name, $type, $version, $mac, $hostname);
        }
    }
}

if ($task === 'mqtt' && $error === '' && isset($mqtt)) {
    if(!isset($mqtt_topic)) $mqtt_topic=mqttGroupTopic();
    foreach (getTasmotaMQTTScan($mqtt,$mqtt_topic,$user,$password,false,null,
            $said) as $d) {
        $types[$d['ip']] = array(null, true, $d['topic']);
        // One of the list needs nothing else from this.
        $id = dbDeviceFind(NULL, isset($d['mac']) ? $d['mac'] : '');
        if ($id !== false)
            tbKeepTopic($id, $d['topic']);
        tbFound($d['ip'], isset($d['name']) ? $d['name'] : '', 0,
            isset($d['version']) ? $d['version'] : '',
            isset($d['mac']) ? $d['mac'] : '', '');
    }
}

if ($error === '' && $task !== '') {
    $added = count(dbDevices()) - $before;
    if ($auto)
        $title = sprintf(tn('%d device added', '%d devices added', $added),
            $added);
    else
        $title = $new === 0 ? t('No new devices found')
            : sprintf(tn('%d new device found', '%d new devices found',
                $new), $new);
?>
<div class="head done"><h1><?php echo tbHtml($title); ?></h1><span class="sp"></span>
<?php if ($rows !== '') { ?>
<form method="POST" action="index.php" id="tb_found"><?php echo tbCsrfField(); ?><input type="hidden" name="task" value="discoverall"><input type="hidden" name="types" value="<?php echo tbHtml(json_encode($types)); ?>"><input type="hidden" name="user" value="<?php echo tbHtml($user); ?>"><?php
    if ($usedefault)
        echo '<input type="hidden" name="usedefault" value="1">';
    else
        echo '<input type="hidden" name="password" value="'.tbHtml($password).'">';
?><button class="b main" data-needs-pick data-busy><?php echo tbIcon('plus-lg'); ?><span class="swap"><span data-count="<?php echo tbHtml(t('Add %d selected')); ?>"><?php echo t('Add devices'); ?></span><span><?php echo t('Adding...'); ?></span></span></button></form>
<?php } ?>
</div>
<?php
    if ($said)
        echo tbNote(array_column($said, 1),
            !in_array(false, array_column($said, 0), true));
    if ($rows !== '') { ?>
<div class="box"><table class="t" data-list="found">
<thead><tr><th class="c"><input type="checkbox" aria-label="<?php echo tbHtml(t('Select all')); ?>"></th><?php echo tbSortable(t('Name'), 'ascending').tbSortable(t('IP address')).tbSortable(t('Firmware')); ?></tr></thead>
<tbody>
<?php echo $rows; ?>
</tbody></table></div>
<?php }
}
TBFooter();
