<?php
/*
 * Restores, and adding devices, over HTTP and over MQTT, in the order of the settings.
 */

require_once(__DIR__.'/bootstrap.php');
require_once(__DIR__.'/methods.php');

test('a restore over mqtt sends the same settings back', function () {
    global $MQ, $DUMP;
    $id = tb_both('-http,mqtt');
    assertSame('good: Restore sent', substr(tb_restore($id), 0, 18));
    assertSame($DUMP, file_get_contents($MQ.'/restored.dmp'));
    assertCount(0, tb_stub_requests());
    foreach (array(array('badsum' => true), array('password' => 'other'),
            array('mute' => array('FILEUPLOAD'))) as $mqtt) {
        $id = tb_both('-http,mqtt', array(), $mqtt);
        assertSame('bad: Restore to', substr(tb_restore($id), 0, 15));
        assertFalse(is_file($MQ.'/restored.dmp'));
    }
    // Http is asked first and does not take it.
    $id = tb_both('http,mqtt', array('u2' => 500));
    assertSame('good: Restore sent', substr(tb_restore($id), 0, 18));
    assertSame($DUMP, file_get_contents($MQ.'/restored.dmp'));
});

test('it goes to the device of the backup and no other', function () {
    global $MQ;
    // Another one has the address, and this one is on its topic.
    $other = array('mac' => '02:00:00:00:00:09', 'hostname' => 'x');
    $id = tb_both('http,mqtt', $other);
    assertSame('good: Restore sent', substr(tb_restore($id), 0, 18));
    assertCount(0, preg_grep('#/(rs|u2)#', tb_stub_requests()));
    assertTrue(is_file($MQ.'/restored.dmp'));
    // Another one is on the topic, and nobody has the address.
    $id = tb_both('mqtt,http', array('status' => 500, 'u2' => 500), $other +
        array('name' => 'X'));
    assertTrue(strpos(tb_restore($id), 'choose Restore again') !== false);
    assertFalse(is_file($MQ.'/restored.dmp'));
});

test('files in a backup need http', function () {
    global $MQ, $DUMP;
    $id = tb_both('-http,mqtt');
    $said = tb_restore($id, tb_zip());
    assertTrue(strpos($said, '2 files of the backup were left out, files need '.
        'HTTP.') !== false, $said);
    assertSame($DUMP, file_get_contents($MQ.'/restored.dmp'));
    assertCount(0, tb_stub_requests());
});

test('devices are added over mqtt when http is off', function () {
    global $MQ;
    require_once(TB_TMP.'/lib/mqtt.inc.php');
    foreach (array('-http,mqtt', 'http,mqtt', 'http,-mqtt') as $methods) {
        tb_both($methods, array('status' => 500), array('ip' => '10.255.255.1'));
        tb_reset_devices();
        addTasmotaDevice('127.0.0.1:1', 'admin', '', false, false, null, $ok,
            null, 'lamp');
        assertSame($methods !== 'http,-mqtt', $ok, $methods);
        assertCount($ok ? 1 : 0, dbDevices());
        if ($ok)
            assertSame('Lamp lamp 02:00:00:00:00:01', dbDevices()[0]['name'].
                ' '.dbDevices()[0]['topic'].' '.dbDevices()[0]['mac']);
    }
    foreach (array('stat/lamp' => 'lamp', 'lamp/stat' => 'lamp',
            'x/stat/lamp' => '', 'stat/a/b' => '') as $at => $topic)
        assertSame($topic, mqttTopicPart($at), $at);
});

test('a device that does not say who it is gets no restore by itself',
function () {
    // It answers nothing for a moment, and takes an upload a second later.
    $sent = function () {
        return preg_grep('#(/rs|/u2)#', tb_stub_requests());
    };
    $id = tb_both('http,-mqtt', array('status' => 500, 'u2' => 200));
    $said = tb_restore($id);
    assertTrue(strpos($said, 'bad: Lamp: Device not responding to status '.
        'request.') === 0 && strpos($said, 'choose Restore again') !== false,
        $said);
    assertCount(0, $sent());
    // It can still be what a broken one needs.
    assertTrue(strpos(tb_restore($id), 'good: Restore sent') === 0);
    assertCount(2, $sent());
    // The other method needs no question when it knows who is there.
    $id = tb_both('http,mqtt', array('status' => 500, 'u2' => 200));
    assertTrue(strpos(tb_restore($id), 'good: Restore sent') === 0);
    assertCount(0, $sent());
});

tb_test_exit();
