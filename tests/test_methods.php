<?php
/*
 * Backups over HTTP and over MQTT, in the order of the settings.
 */

require_once(__DIR__.'/bootstrap.php');
require_once(__DIR__.'/methods.php');

test('a device can only use what it has', function () {
    foreach (array(
            array(0, '15.1.0(tasmota)', 'lamp', ''),
            array(0, '9.5.0(tasmota)', 'lamp', ''),
            array(0, '9.4.0(tasmota)', 'lamp', 'firmware'),
            array(0, '6.7.1(sonoff)', '', 'firmware'),
            array(0, '15.1.0(minimal)', 'lamp', 'firmware'),
            array(0, '15.1.0(tasmota32)', '', 'topic'),
            array(0, 'development', 'lamp', ''),
            array(1, '16.0.1', 'lamp', 'firmware'),
            array(2, '1.18.331(BK7231T)', 'lamp', 'firmware'))
            as list($type, $version, $topic, $why)) {
        $row = array('type' => $type, 'version' => $version,
            'topic' => $topic);
        assertSame($why, tbMethodLacks('mqtt', $row), $version);
        assertSame('', tbMethodLacks('http', $row), $version);
    }
});

test('mqtt is off until somebody turns it on', function () {
    tb_both('');
    assertSame(array('http' => true, 'mqtt' => false), tbMethods());
    foreach (array('mqtt,http' => array('mqtt' => true, 'http' => true),
            '-http,mqtt' => array('http' => false, 'mqtt' => true),
            'mqtt' => array('mqtt' => true, 'http' => true),
            'x,-mqtt,http,' => array('mqtt' => false, 'http' => true))
            as $set => $is) {
        dbSettingsUpdate('backup_methods', $set);
        assertSame($is, tbMethods(), $set);
    }
    // Without a broker it is no method either.
    $row = dbDevices()[0];
    dbSettingsUpdate('backup_methods', '-http,mqtt');
    assertSame(array('mqtt'), tbMethodsFor($row));
    dbSettingsUpdate('mqtt_enabled', 'N');
    assertSame(array(), tbMethodsFor($row));
});

test('a backup over mqtt has the same settings in it', function () {
    global $DUMP;
    $id = tb_both('-http,mqtt');
    assertTrue(tb_back_up($id));
    assertSame($DUMP, tb_stored($id));
    assertCount(0, tb_stub_requests(), 'it asked over http');
    $b = dbBackupList($id)[0];
    assertSame('Lamp 15.1.0(tasmota)', $b['name'].' '.$b['version']);
    assertSame('dmp', pathinfo($b['filename'], PATHINFO_EXTENSION));
    // The layout that Home Assistant uses, and one of the settings.
    foreach (array('%topic%/%prefix%', 'home/%prefix%/x/%topic%') as $format) {
        $id = tb_both('-http,mqtt', array(), array('format' => $format));
        dbSettingsUpdate('mqtt_topic_format', $format);
        assertTrue(tb_back_up($id), $format);
    }
    dbSettingsUpdate('mqtt_topic_format', '');
});

test('the first method that works is used', function () {
    global $DUMP;
    $id = tb_both('http,mqtt');
    assertTrue(tb_back_up($id));
    assertCount(0, tb_asked());
    // Http does not work, in every way it can.
    foreach (array(array('status' => 401), array('dl' => 500)) as $http) {
        $id = tb_both('http,mqtt', $http);
        assertTrue(tb_back_up($id), json_encode($http));
        assertSame($DUMP, tb_stored($id));
    }
    $id = tb_both('mqtt,http');
    assertTrue(tb_back_up($id));
    assertSame($DUMP, tb_stored($id));
    // And the other way around, for each thing that can go wrong there.
    foreach (array(array('mute' => array('STATUS')), array('minimal' => true),
            array('password' => 'other'), array('badsum' => true),
            array('mac' => '02:00:00:00:00:09', 'hostname' => 'x',
                'name' => 'X')) as $mqtt) {
        $id = tb_both('mqtt,http', array(), $mqtt);
        assertTrue(tb_back_up($id), json_encode($mqtt));
        assertTrue(tb_stored($id) !== $DUMP, 'that is the one from mqtt');
        $id = tb_both('mqtt,-http', array(), $mqtt);
        assertFalse(tb_back_up($id), json_encode($mqtt));
        assertCount(0, dbBackupList($id));
        assertCount(0, tb_stub_requests(), 'it asked over http');
    }
});

test('a transfer that was cut off does not get into the next one',
function () {
    global $DUMP;
    $id = tb_both('-http,mqtt', array(), array('cut' => true));
    assertFalse(tb_back_up($id));
    tb_mq(array());
    assertTrue(tb_back_up($id));
    assertSame($DUMP, tb_stored($id));
});

test('a device with little memory gets a backup too', function () {
    global $DUMP;
    // An esp8266 with TLS sent the first part without its data (12.0.2.4).
    $id = tb_both('-http,mqtt', array(), array('tight' => true));
    assertTrue(tb_back_up($id));
    assertSame($DUMP, tb_stored($id));
    // Every size there is, up to a part that is full to the last byte.
    foreach (array(1, 4095, 4096, 4097, 8192) as $size) {
        $dump = substr(str_repeat($DUMP, 3), 0, $size);
        $id = tb_both('-http,mqtt', array(), array('dump64' =>
            base64_encode($dump)));
        assertTrue(tb_back_up($id), $size);
        assertSame($dump, tb_stored($id), $size);
    }
});

test('a transfer that failed is ended on the device', function () {
    // The first 0 is the one before every transfer. A second one is only for
    // what is still open, it could end the transfer of somebody else.
    foreach (array('cut' => 2, 'badsum' => 1, 'stolen' => 1, '' => 1)
            as $how => $count) {
        $id = tb_both('-http,mqtt', array(), array($how => true));
        $start = microtime(true);
        assertSame($how === '', tb_back_up($id), $how);
        assertCount($count, preg_grep('/^FILEDOWNLOAD 0$/', tb_asked()), $how);
        if ($how === 'stolen')
            assertTrue(microtime(true) - $start < 12, 'it went on asking');
    }
});

test('the password of the devices on the broker', function () {
    global $settings;
    // Its own, the one of the settings, and none at all.
    foreach (array(array('other', 'other', true), array('', 'other', true),
            array('third', 'other', false)) as list($has, $set, $works)) {
        $id = tb_both('-http,mqtt', array(), array('password' => $has));
        dbSettingsUpdate('mqtt_device_password', $set);
        assertSame($works, tb_back_up($id), $has);
    }
});

test('a device without a method is named, and gets no backup', function () {
    $id = tb_both('-http,mqtt', array(), array(), array('type' => 1,
        'version' => '16.0.1'));
    $html = tb_web('index.php', array('task' => 'singlebackup', 'id' => $id));
    assertTrue(strpos($html, 'Lamp: no backup method that is on works with '.
        'this device.') !== false);
    $html = tb_web('settings.php');
    assertTrue(strpos($html, 'No method for Lamp, they get no backups.')
        !== false);
    assertTrue(strpos($html, '<span class="sub warn">1 of 1 devices cannot use '.
        'it: Lamp</span>') !== false);
    dbSettingsUpdate('backup_methods', 'http,mqtt');
    $html = tb_web('settings.php');
    assertFalse(strpos($html, 'No method for'));
    // A Tasmota nobody has asked yet, and one that can.
    foreach (array('' => true, 'lamp' => false) as $topic => $says) {
        tb_both('http,mqtt', array(), array(), array('topic' => $topic));
        assertSame($says, strpos(tb_web('settings.php'), '1 of 1 devices '.
            'have no topic yet') !== false, $topic);
    }
});

test('the settings page saves the order and what is on', function () {
    tb_both('');
    foreach (array(
            array(array('method_order' => 'mqtt,http', 'method_http' => 'Y',
                'method_mqtt' => 'Y'), 'mqtt,http'),
            array(array('method_order' => 'mqtt,http', 'method_http' => 'N',
                'method_mqtt' => 'Y'), 'mqtt,-http'),
            array(array('method_mqtt' => 'no'), '-mqtt,-http'),
            array(array('method_order' => 'http,x,http'), '-http,-mqtt'),
            array(array('method_http' => 'true'), 'http,-mqtt'))
            as list($post, $is)) {
        tb_web('settings.php', $post);
        assertSame($is, dbLoadSettings()['backup_methods']);
    }
    tb_web('settings.php', array('debug' => 'N'));
    assertSame('http,-mqtt', dbLoadSettings()['backup_methods']);
});

test('a backup over http learns the topic', function () {
    $id = tb_both('http,-mqtt', array(), array(), array('topic' => ''));
    assertSame('', dbDeviceId($id)['topic']);
    assertTrue(tb_back_up($id));
    assertSame('kitchen', dbDeviceId($id)['topic']);
    foreach (array('', 'a/+', '#') as $bad) {
        dbDeviceTopic($id, $bad);
        assertSame('kitchen', dbDeviceId($id)['topic'], $bad);
    }
});

test('the first backup over mqtt finds the topic', function () {
    global $DUMP;
    // After an update no device has one, and with http off nothing else asks.
    $id = tb_both('-http,mqtt', array(), array('ip' => '10.0.0.5'),
        array('topic' => ''));
    dbDeviceAdd('Known', '10.0.0.9', '15.1.0(tasmota)', '',
        '02:00:00:00:00:07');
    $other = dbDeviceFind(null, '02:00:00:00:00:07');
    dbDeviceTopic($other, 'known');
    assertFalse(strpos(tb_web('settings.php'), 'No method for'));
    assertSame('good: Lamp: backed up', tb_note_kind(tb_web('index.php',
        array('task' => 'singlebackup', 'id' => $id))));
    assertSame($DUMP, tb_stored($id));
    assertSame('lamp', dbDeviceId($id)['topic']);
    assertSame('known', dbDeviceId($other)['topic']);
    assertCount(2, dbDevices(), 'it only looks for topics');
    // The broker still has an answer from its last topic and address.
    $id = tb_both('-http,mqtt', array(), array('ip' => '10.0.0.5', 'kept' =>
        array('stat/old/STATUS5' => '{"StatusNET":{"IPAddress":"10.0.0.4",'.
        '"Mac":"02:00:00:00:00:01"}}')), array('topic' => ''));
    tb_web('index.php', array('task' => 'singlebackup', 'id' => $id));
    assertSame('lamp', dbDeviceId($id)['topic']);
    // Without a mac nobody knows whose topic it is.
    $id = tb_both('-http,mqtt', array(), array('ip' => '10.0.0.5', 'mac' => ' '),
        array('topic' => ''));
    dbDeviceAdd('Nameless', '10.0.0.6', '15.1.0(tasmota)', '', '');
    tb_web('index.php', array('task' => 'singlebackup', 'id' => $id));
    foreach (dbDevices() as $d)
        assertSame('', (string)$d['topic'], $d['name']);
    // Without a broker it says so, and not that the device was silent.
    $id = tb_both('-http,mqtt', array(), array(), array('topic' => ''));
    dbSettingsUpdate('mqtt_port', '1');
    foreach (array(1, 2) as $n) {
        assertTrue(backupSingle($id, 'Lamp', dbDeviceId($id)['ip'], 'admin', '',
            0, $other, $info));
        assertSame(array('MQTT: the broker is down, or refuses the login'),
            $info['why']);
    }
    // Http does not wait for that.
    tb_both('http,mqtt', array(), array('ip' => '10.0.0.5'),
        array('topic' => ''));
    assertTrue(tb_back_up((int)dbDevices()[0]['id']));
    assertCount(0, tb_asked());
});

test('a backup that failed says why, on the page and in the log',
function () {
    $log = TB_TMP.'/why.log';
    foreach (array(
            array('-http,mqtt', array(), array('mute' => array('STATUS')),
                'MQTT: no answer to STATUS', 'mqtt (no answer to STATUS)'),
            array('-http,mqtt', array(), array('password' => 'other'),
                'MQTT: the device has another MQTT password',
                'mqtt (Error 1)'),
            array('-http,mqtt', array(), array('group' => true),
                'MQTT: Error 5, a group topic is a part of its topic',
                'mqtt (Error 5, a group topic is a part of its topic)'),
            array('http,-mqtt', array('status' => 500), array(),
                'HTTP: status 500', 'http (status 500)'),
            array('http,-mqtt', array('body' => '{"WARNING":"x"}'), array(),
                'HTTP: not the answer it should be',
                'http (not the answer it should be)'),
            array('http,mqtt', array('status' => 401),
                array('minimal' => true),
                'HTTP: status 401; MQTT: it does not know the command',
                'http (status 401), trying mqtt'))
            as list($methods, $http, $mqtt, $page, $line)) {
        $id = tb_both($methods, $http, $mqtt);
        assertSame('bad: Lamp: backup failed ('.$page.')', tb_note_kind(
            tb_web('index.php', array('task' => 'singlebackup', 'id' => $id))));
        @unlink($log);
        $old = ini_set('error_log', $log);
        assertFalse(tb_back_up($id));
        ini_set('error_log', $old);
        assertTrue(strpos((string)@file_get_contents($log), ': no backup over '.
            $line) !== false, $line);
    }
    // The folder is a file, with every method.
    foreach (array('-http,mqtt' => 'MQTT', 'http,-mqtt' => 'HTTP') as $m => $n) {
        $id = tb_both($m);
        $folder = $GLOBALS['settings']['backup_folder'];
        file_put_contents(TB_TMP.'/full', '');
        dbSettingsUpdate('backup_folder', TB_TMP.'/full/');
        $failed = @backupSingle($id, 'Lamp', dbDeviceId($id)['ip'], 'admin', '',
            0, $other, $info);
        dbSettingsUpdate('backup_folder', $folder);
        assertSame(array(true, array($n.': it could not be stored')),
            array($failed, $info['why']));
    }
    // Its settings came over mqtt, and its files did not over http.
    $id = tb_both('mqtt,http', array('ufs' => true, 'ufs_get' => 500));
    $failed = backupSingle($id, 'Lamp', dbDeviceId($id)['ip'], 'admin', '', 0,
        $other, $info, 'mqtt');
    assertSame(array(true, array('MQTT: its files over HTTP, status 500')),
        array($failed, $info['why']));
    // Another device is there, that is said already.
    $id = tb_both('http,-mqtt', array('mac' => '02:00:00:00:00:09',
        'hostname' => 'x', 'name' => 'X'));
    assertTrue(backupSingle($id, 'Lamp', dbDeviceId($id)['ip'], 'admin', '', 0,
        $other, $info));
    assertSame(array(0, array()), array($other, $info['why']));
    // Nobody is there at all.
    $id = tb_both('http,-mqtt', array(), array(), array('ip' => '127.0.0.1:1'));
    assertSame('bad: Lamp: backup failed (HTTP: '.
        tbHtml(curl_strerror(7)).')', tb_note_kind(tb_web('index.php',
        array('task' => 'singlebackup', 'id' => $id))));
});

tb_test_exit();
