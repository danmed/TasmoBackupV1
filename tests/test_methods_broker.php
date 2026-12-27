<?php
/*
 * What a broker can do to a backup: two devices on a topic, old answers, false
 * ones, and none.
 */

require_once(__DIR__.'/bootstrap.php');
require_once(__DIR__.'/methods.php');
require_once(TB_TMP.'/lib/mqtt.inc.php');

$OTHER = array('mac' => '02:00:00:00:00:09', 'hostname' => 'x', 'name' => 'X');

test('two devices on one topic get no backup and no restore', function () {
    global $MQ, $OTHER;
    $id = tb_both('-http,mqtt', array(), array('twin' => $OTHER));
    assertFalse(tb_back_up($id));
    assertSame('bad: Restore to', substr(tb_restore($id), 0, 15));
    assertFalse(is_file($MQ.'/restored.dmp') || is_file($MQ.'/twin.dmp'));
    // One that does not say who it is shows up when both take the transfer.
    $id = tb_both('-http,mqtt', array(), array('twin' => array('mute' =>
        array('STATUS'), 'noabort' => true)));
    assertFalse(tb_back_up($id));
    assertSame('bad: Restore to', substr(tb_restore($id), 0, 15));
    assertFalse(is_file($MQ.'/restored.dmp') || is_file($MQ.'/twin.dmp'));
});

test('a second device is seen by a machine that is busy as well', function () {
    // The answers of both are here, and then nothing runs for a while.
    $busy = new class {
        public $idle = true;
        public $waiting = array();
        private $take;
        public function subscribe($t) { $this->take = current($t)['function']; }
        public function publish($t, $m) {
            if (strpos($t, 'cmnd/lamp/') !== 0 || $this->waiting)
                return;
            foreach (array('01', '09') as $mac)
                foreach (array('STATUS' => '{"Status":{"Topic":"lamp"}}',
                        'STATUS2' => '{"StatusFWR":{"Version":"15.1.0"}}',
                        'STATUS5' => '{"StatusNET":{"Mac":"02:00:00:00:00:'.
                        $mac.'"}}') as $part => $msg)
                    $this->waiting[] = array('stat/lamp/'.$part, $msg);
        }
        public function proc($loop) {
            $this->idle = !$this->waiting;
            if ($this->idle)
                return true;
            if (count($this->waiting) === 3)
                usleep(2200000);
            call_user_func_array($this->take, array_shift($this->waiting));
            return true;
        }
    };
    $lamp = new tbMqttTasmota($busy, 'lamp');
    assertFalse($lamp->status());
    assertSame('two devices answer on this topic', $lamp->why);
});

test('a scan over mqtt leaves the password alone', function () {
    global $addr;
    // It has one of its own, and the default one does not open its page.
    $id = tb_both('http,mqtt', array('password' => 'own'));
    dbDeviceUpdate($id, null, null, null, 'own');
    addTasmotaDevice($addr, 'admin', 'default', false, false, null, $ok, null,
        'lamp');
    assertTrue($ok);
    assertCount(1, dbDevices());
    assertSame('own', dbDeviceId($id)['password']);
    // Nor does an old answer of a device that is gone. Whoever has its address
    // now opens the page to everybody.
    $old = array('Topic' => 'stat/lamp', 'StatusNET' => array('IPAddress' =>
        $addr, 'Mac' => '02:00:00:00:00:01', 'Hostname' => 'lamp-1'));
    foreach (array('wled', '') as $kind) {
        $id = tb_both('http,mqtt', array('kind' => $kind, 'hostname' => 'x',
            'mac' => '02:00:00:00:00:09'));
        dbDeviceUpdate($id, null, null, null, 'own');
        addTasmotaDevice($addr, 'admin', 'default', false, $old, null, $ok,
            null, 'lamp');
        $row = dbDeviceId($id);
        assertSame(array(true, 'own', '0'), array($ok, $row['password'],
            (string)$row['type']));
    }
    // It is still there, and takes the new default one.
    $id = tb_both('http,mqtt', array('password' => 'default'));
    dbDeviceUpdate($id, null, null, null, 'before');
    addTasmotaDevice($addr, 'admin', 'default', false, $old, null, $ok, null,
        'lamp');
    assertSame('default', dbDeviceId($id)['password']);
});

test('what the broker has kept is not an answer', function () {
    // Of another device that had this topic, and the right one answers now.
    $old = array('stat/lamp/STATUS' => '{"Status":{"DeviceName":"Old",'.
        '"Topic":"lamp"}}', 'stat/lamp/STATUS2' => '{"StatusFWR":{"Version":'.
        '"9.5.0(tasmota)"}}', 'stat/lamp/STATUS5' => '{"StatusNET":{"Mac":'.
        '"02:00:00:00:00:09","Hostname":"x"}}');
    $id = tb_both('-http,mqtt', array(), array('kept' => $old));
    assertTrue(tb_back_up($id));
    assertSame('Lamp 15.1.0(tasmota)', dbBackupList($id)[0]['name'].' '.
        dbBackupList($id)[0]['version']);
    // Discovery takes the topic that answers now, in any order.
    global $mqtt_found;
    $net = function ($ip) {
        return '{"StatusNET":{"IPAddress":"'.$ip.'","Mac":"02:00:00:00:00:01"}}';
    };
    $mqtt_found = array();
    collectMQTTStatus5('stat/old/STATUS5', $net('10.0.0.1'), true);
    collectMQTTStatus5('stat/new/STATUS5', $net('10.0.0.9'), true);
    collectMQTTStatus5('stat/new/STATUS5', $net('10.0.0.1'), false);
    collectMQTTStatus5('stat/new/STATUS5', $net('10.0.0.9'), true);
    $quiet = new class {
        public $idle = true;
        public function subscribe($t) { }
        public function publish($t, $m) { }
        public function close() { }
        public function proc($l) { return false; }
    };
    $found = getTasmotaMQTTScan($quiet, 'tasmotas', '', '', true);
    $mqtt_found = array();
    assertCount(1, $found);
    assertSame('10.0.0.1 new', $found[0]['ip'].' '.$found[0]['topic']);
});

test('a topic is only given up when nobody is on it', function () {
    foreach (array(array(array(), 'lamp'), array(array('mute' =>
            array('STATUS')), 'evil')) as list($mqtt, $topic)) {
        $id = tb_both('http,mqtt', array(), $mqtt);
        tbKeepTopic($id, 'evil');
        assertSame($topic, dbDeviceId($id)['topic']);
    }
    dbDeviceTopic($id, 'Evil');
    assertSame('Evil', dbDeviceId($id)['topic']);
    // A device that is turned away leaves nothing behind.
    $id = tb_both('http,-mqtt', array('topic' => 'evil'));
    addTasmotaDevice(str_replace('127.0.0.1', 'localhost',
        dbDeviceId($id)['ip']), 'admin', '', true, false, 0, $ok);
    assertSame('lamp', dbDeviceId($id)['topic']);
});

test('a backup over mqtt leaves the address alone', function () {
    global $OTHER, $addr;
    // Http can fail for a moment, and the list may have a name or the address
    // of a vpn. A scan and a search over mqtt save a new one.
    foreach (array('http,mqtt', 'mqtt,http') as $order) {
        foreach (array(array('status' => 500), $OTHER) as $http) {
            $id = tb_both($order, $http, array('ip' => '10.1.2.3'));
            assertTrue(tb_back_up($id));
            assertSame($addr, dbDeviceId($id)['ip'], $order);
        }
    }
    foreach (array(array('IPAddress' => '10.0.0.1'), array('IPAddress' =>
            '0.0.0.0', 'Ethernet' => array('IPAddress' => '10.0.0.1')))
            as $net)
        assertSame('10.0.0.1', mqttAddress($net));
    assertSame('', mqttAddress(array('IPAddress' => '127.0.0.1')));
});

test('it goes on when the broker has hung up in between', function () {
    global $DUMP;
    // While the files went over http, nobody was listening then.
    tb_both('-http,mqtt', array(), array('hangup' => 3));
    $d = tbMqttDevice('lamp');
    assertTrue($d->status() !== false);
    sleep(3);
    assertSame($DUMP, $d->download('secret'));
    $d->close();
});

test('a transfer waits for the one before it', function () {
    global $DUMP;
    // A restore while the schedule runs, the device would drop both.
    tb_both('-http,mqtt');
    $other = fopen(TB_TMP.'/data/mqtt.lock', 'c');
    assertTrue(flock($other, LOCK_EX | LOCK_NB));
    $d = tbMqttDevice('lamp');
    $d->seconds['wait'] = 1;
    ini_set('error_log', TB_TMP.'/wait.log');
    assertFalse(mqttTransfer('backup', array($d, 'download'), $d));
    ini_restore('error_log');
    assertSame('another transfer is still running', $d->why);
    assertSame(array(), tb_asked());
    fclose($other);
    assertSame($DUMP, mqttTransfer('backup', array($d, 'download'), $d));
    $d->close();
    $other = fopen(TB_TMP.'/data/mqtt.lock', 'c');
    assertTrue(flock($other, LOCK_EX | LOCK_NB), 'the lock was kept');
    fclose($other);
});

test('what another transfer has left is not an answer', function () {
    global $DUMP;
    // Everybody on the topic gets the answers of the first one.
    foreach (array(array(), array('stray' => true)) as $conf) {
        tb_both('-http,mqtt', array(), $conf);
        $second = tbMqttDevice('lamp');
        $first = tbMqttDevice('lamp');
        assertSame($DUMP, mqttTransfer('backup', array($first, 'download'),
            $first));
        $first->close();
        assertSame($DUMP, mqttTransfer('backup', array($second, 'download'),
            $second));
        $second->close();
    }
});

test('a transfer ends, whatever the device does', function () {
    tb_both('-http,mqtt', array(), array('drip' => true));
    $d = tbMqttDevice('lamp');
    $d->seconds['down'] = 3;
    $at = microtime(true);
    assertFalse($d->download('secret'));
    $d->close();
    assertSame('it took too long', $d->why);
    assertTrue(microtime(true) - $at < 15);
});

test('a broker that is down is asked once', function () {
    $id = tb_both('mqtt,http');
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $port = substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
    dbSettingsUpdate('mqtt_port', $port);
    fclose($s);
    ini_set('error_log', TB_TMP.'/down.log');
    foreach (array(1, 2, 3) as $n)
        assertTrue(tb_back_up($id), 'it has http too');
    ini_restore('error_log');
    assertCount(1, preg_grep('/no login at the broker/',
        file(TB_TMP.'/down.log')));
});

test('a search says what it has done to the list', function () {
    // It said that nothing was found, and had just changed the address.
    dbSettingsUpdate('autoadd_scan', 'Y');
    foreach (array('10.0.0.7' => 'has moved here from 10.0.0.7.',
            '10.0.0.80' => 'already exists in the database!') as $old => $says) {
        $id = tb_both('-http,mqtt', array(), array('ip' => '10.0.0.80'),
            array('ip' => $old));
        assertSame('good: 10.0.0.80: Lamp '.$says, tb_note_kind(tb_web(
            'scan.php', array('task' => 'mqtt', 'usedefault' => '1'))));
        assertSame('10.0.0.80', dbDeviceId($id)['ip']);
    }
    // One that is gone, the broker has kept its last answer.
    tb_both('http,-mqtt', array(), array('mute' => array('STATUS'), 'kept' =>
        array('stat/old/STATUS5' => '{"StatusNET":{"IPAddress":"169.254.0.1",'.
        '"Mac":"02:00:00:00:00:09"}}')));
    assertSame('bad: 169.254.0.1: Device not found.', tb_note_kind(tb_web(
        'scan.php', array('task' => 'mqtt', 'usedefault' => '1'))));
    dbSettingsUpdate('autoadd_scan', 'N');
    // It has a name in the list, also when it says none.
    $id = tb_both('http,-mqtt');
    assertSame('10.0.0.80: Lamp has moved here from '.dbDeviceId($id)['ip'].'.',
        tbFoundText($id, '10.0.0.80', null));
});

tb_test_exit();
