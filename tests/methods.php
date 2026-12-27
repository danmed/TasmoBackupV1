<?php
/*
 * For the tests of HTTP and MQTT side by side. The HTTP side is the fake device
 * of the other tests, the MQTT side the one in stub_mqtt.php.
 */

require_once(__DIR__.'/web.php');
require_once(__DIR__.'/regressions.php');

$MQ = TB_TMP.'/mq';
mkdir($MQ);
file_put_contents($MQ.'/conf.json', '{}');
$tb_mq = proc_open('exec '.escapeshellarg(PHP_BINARY).' '.escapeshellarg(
    __DIR__.'/stub_mqtt.php').' '.escapeshellarg($MQ),
    array(2 => array('file', TB_TMP.'/mq.err', 'a')), $pipes);
register_shutdown_function(function () use ($tb_mq) {
    proc_terminate($tb_mq);
    proc_close($tb_mq);
});
for ($i = 0; $i < 200 && !file_exists($MQ.'/port'); $i++)
    usleep(50000);
$addr = tb_stub_start(array());
tb_web_start();
$DUMP = "\0\1config\xff".str_repeat("\x5a\0\xa5 ", 1500);

/* The two sides of the device, and it in the list. Returns its id. */
function tb_both($methods, $http = array(), $mqtt = array(), $row = array())
{
    global $MQ, $DUMP, $addr;
    dbSettingsUpdate('backup_methods', $methods);
    dbSettingsUpdate('mqtt_host', '127.0.0.1');
    dbSettingsUpdate('mqtt_port', trim(file_get_contents($MQ.'/port')));
    dbSettingsUpdate('mqtt_enabled', 'Y');
    dbSettingsUpdate('mqtt_user', 'tb');
    dbSettingsUpdate('mqtt_password', 'secret');
    dbSettingsUpdate('mqtt_device_password', '');
    dbSettingsUpdate('restore_asked', '');
    tb_mq($mqtt);
    foreach (array('asked.txt', 'restored.dmp', 'twin.dmp') as $f)
        @unlink($MQ.'/'.$f);
    tb_stub_set($http + array('status' => 200, 'dl' => 200,
        'mac' => '02:00:00:00:00:01', 'hostname' => 'lamp-1'));
    tb_stub_clear_requests();
    tb_reset_devices();
    $row += array('ip' => $addr, 'version' => '15.1.0(tasmota)', 'type' => 0,
        'topic' => 'lamp');
    dbDeviceAdd('Lamp', $row['ip'], $row['version'], '', '02:00:00:00:00:01',
        $row['type'], 'lamp-1');
    $id = (int)dbDevices()[0]['id'];
    dbDeviceTopic($id, $row['topic']);
    return $id;
}

/* json has no bytes, so the dump goes in as text of one byte per letter. */
function tb_mq($conf)
{
    global $MQ, $DUMP;
    $conf += array('password' => 'secret', 'dump64' => base64_encode($DUMP));
    file_put_contents($MQ.'/conf.tmp', json_encode($conf));
    rename($MQ.'/conf.tmp', $MQ.'/conf.json');
}

function tb_asked()
{
    global $MQ;
    return is_file($MQ.'/asked.txt') ? file($MQ.'/asked.txt',
        FILE_IGNORE_NEW_LINES) : array();
}

function tb_back_up($id)
{
    $d = dbDeviceId($id);
    return !backupSingle($id, $d['name'], $d['ip'], 'admin', $d['password'],
        $d['type']);
}

/* What the newest backup has in it. */
function tb_stored($id)
{
    $list = dbBackupList($id);
    return $list ? file_get_contents($list[0]['filename']) : null;
}

/* Restores what tb_both() has made a backup of. */
function tb_restore($id, $file = null)
{
    global $DUMP;
    if ($file === null) {
        $file = TB_TMP.'/data/backups/restore.dmp';
        file_put_contents($file, $DUMP);
    }
    dbNewBackup($id, 'Lamp', '15.1.0(tasmota)', '2026-01-01 00:00:00', 1, $file);
    return tb_note_kind(tb_web('listbackups.php', array('id' => $id,
        'task' => 'restorebackup', 'backupid' => dbBackupList($id)[0]['id'])));
}

/* A backup with two scripts in it. */
function tb_zip()
{
    global $DUMP;
    $file = TB_TMP.'/data/backups/files.zip';
    @unlink($file);
    $z = new ZipArchive();
    $z->open($file, ZipArchive::CREATE);
    $z->addFromString('config.dmp', $DUMP);
    $z->addFromString('files/autoexec.be', 'print(1)');
    $z->addFromString('files/b.be', 'print(2)');
    $z->close();
    return $file;
}
