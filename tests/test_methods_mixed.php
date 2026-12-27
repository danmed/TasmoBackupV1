<?php
/*
 * HTTP and MQTT can lead to two devices. Nothing of one may get to the other.
 */

require_once(__DIR__.'/bootstrap.php');
require_once(__DIR__.'/methods.php');
require_once(TB_TMP.'/lib/mqtt.inc.php');

$OTHER = array('mac' => '02:00:00:00:00:09', 'hostname' => 'x', 'name' => 'X');

/* What was sent to the device over http, without its status. */
function tb_sent()
{
    return array_values(preg_grep('#/(rs|u2|ufs\w)#', tb_stub_requests()));
}

test('files are not restored to another device at the address', function () {
    global $MQ, $DUMP, $OTHER;
    foreach (array('http,mqtt', 'mqtt,http') as $order) {
        $id = tb_both($order, $OTHER);
        $said = tb_restore($id, tb_zip());
        // Not the address, that is the one of another device.
        assertTrue(strpos($said, 'good: Restore sent to Lamp, ') === 0,
            $order.$said);
        assertTrue(strpos($said, '2 files of the backup were left out')
            !== false);
        assertSame($DUMP, file_get_contents($MQ.'/restored.dmp'));
        assertCount(0, tb_sent(), $order);
    }
    // The same device gets them, with the settings over mqtt.
    $id = tb_both('mqtt,http', array('ufs' => true));
    $said = tb_restore($id, tb_zip());
    assertTrue(strpos($said, 'left out') === false, $said);
    assertTrue(count(tb_sent()) > 0);
    assertTrue(is_file($MQ.'/restored.dmp'));
});

test('files of another device do not get into a backup', function () {
    global $DUMP, $OTHER;
    foreach (array(array($OTHER, 'dmp'), array(array(), 'zip'))
            as list($who, $ext)) {
        $id = tb_both('mqtt,http', $who + array('ufs' => true,
            'ufs_files' => array('autoexec.be' => 'print(9)')),
            array('version' => '15.1.0(tasmota32)'));
        assertTrue(tb_back_up($id));
        $file = dbBackupList($id)[0]['filename'];
        assertSame($ext, pathinfo($file, PATHINFO_EXTENSION));
    }
});

test('a backup without its files deletes none that has them', function () {
    $keep = array('backup_maxcount' => '1', 'backup_maxdays' => '0',
        'backup_minhours' => '1');
    foreach ($keep as $name => $v)
        dbSettingsUpdate($name, $v);
    foreach (array('http,mqtt', '-http,mqtt') as $order) {
        $id = tb_both($order, array('status' => 500));
        $old = TB_TMP.'/data/backups/old.zip';
        copy(tb_zip(), $old);
        $full = tb_zip();
        dbNewBackup($id, 'Lamp', '15.1.0(tasmota)', '2026-01-01 00:00:00', 1,
            $old);
        dbNewBackup($id, 'Lamp', '15.1.0(tasmota)', '2026-01-02 00:00:00', 1,
            $full);
        // The newest one with files stays next to the one that may be there,
        // for as many runs as it takes. The others go as always.
        foreach (array(1, 2, 3) as $run) {
            $GLOBALS['db_handle']->exec(
                "update devices set lastbackup = '2026-01-03 00:00:00'");
            assertSame(array(0, 1, array()), backupAll());
            assertCount(2, dbBackupList($id), $order.' '.$run);
            assertTrue(is_file($full), $order.' '.$run);
            assertFalse(is_file($old));
        }
    }
    // One that never had files is cleaned up like every other.
    $id = tb_both('http,mqtt', array('status' => 500), array('version' =>
        '15.1.0(tasmota32)'), array('version' => '15.1.0(tasmota32)'));
    foreach (array(1, 2, 3) as $run) {
        $GLOBALS['db_handle']->exec(
            "update devices set lastbackup = '2026-01-03 00:00:00'");
        assertSame(array(0, 1, array()), backupAll());
        assertCount(1, dbBackupList($id));
    }
    $id = tb_both('http,mqtt', array('status' => 500));
    dbNewBackup($id, 'Lamp', '15.1.0(tasmota)', '2026-01-01 00:00:00', 1,
        tb_zip());
    assertTrue(strpos(tb_web('index.php', array('task' => 'singlebackup',
        'id' => $id)), 'Lamp: backed up without its files, they need HTTP')
        !== false);
    foreach (array_keys($keep) as $name)
        dbSettingsUpdate($name, '');
});

test('nor does one over http whose list of files did not come', function () {
    // The list fails and everything else works.
    dbSettingsUpdate('backup_maxcount', '1');
    foreach (array(array('ufs_status' => 500), array()) as $http) {
        $id = tb_both('http,-mqtt', $http + array('ufs' => true));
        dbNewBackup($id, 'Lamp', '15.1.0(tasmota)', '2026-01-01 00:00:00', 1,
            tb_zip());
        $GLOBALS['db_handle']->exec(
            "update devices set lastbackup = '2026-01-03 00:00:00'");
        assertSame(array(0, 1, array()), backupAll());
        assertCount($http ? 2 : 1, dbBackupList($id));
        assertSame('good: '.dbDeviceId($id)['name'].': backed up'.
            ($http ? ' without its files' : ''), tb_note_kind(tb_web(
            'index.php', array('task' => 'singlebackup', 'id' => $id))));
    }
    // A locked one is not counted anyway.
    $id = tb_both('-http,mqtt');
    dbNewBackup($id, 'Lamp', '15.1.0(tasmota)', '2026-01-01 00:00:00', 1,
        tb_zip());
    dbBackupSetLocked(dbBackupList($id)[0]['id'], true);
    foreach (array(1, 2) as $run) {
        $GLOBALS['db_handle']->exec(
            "update devices set lastbackup = '2026-01-03 00:00:00'");
        assertSame(array(0, 1, array()), backupAll());
    }
    assertCount(2, dbBackupList($id));
    dbSettingsUpdate('backup_maxcount', '');
});

test('a stranger is asked about before anything is sent', function () {
    global $MQ, $OTHER;
    // The same one at the address and on the topic, a new board.
    $id = tb_both('http,mqtt', $OTHER, $OTHER);
    assertTrue(strpos(tb_restore($id), 'choose Restore again') !== false);
    assertCount(0, tb_sent());
    assertFalse(is_file($MQ.'/restored.dmp'));
    assertTrue(strpos(tb_restore($id), 'good: Restore sent') === 0);
    // One at the address, while this one is on its topic. Nobody was asked
    // about it, so it gets nothing the next time either.
    $id = tb_both('http,mqtt', $OTHER);
    foreach (array(1, 2) as $time) {
        assertTrue(strpos(tb_restore($id), 'good: Restore sent') === 0);
        assertCount(0, tb_sent(), 'click '.$time);
    }
    // Two of them. Only the one that was named can be the answer.
    $id = tb_both('http,mqtt', array('u2' => 500) + $OTHER, array(
        'mac' => '02:00:00:00:00:08', 'hostname' => 'y', 'name' => 'Y'));
    assertTrue(strpos(tb_restore($id), '02:00:00:00:00:09') !== false);
    $said = tb_restore($id);
    assertTrue(strpos($said, '02:00:00:00:00:08') !== false, $said);
    assertTrue(strpos($said, 'answers on the topic lamp.') !== false, $said);
    assertFalse(is_file($MQ.'/restored.dmp'));
    tb_restore($id);
    assertTrue(is_file($MQ.'/restored.dmp'));
});

test('who has the address of another device is still found', function () {
    global $OTHER, $addr;
    // The lamp is only on its topic. X is at its address, and in the list with
    // one where nobody answers.
    dbSettingsUpdate('backup_minhours', '1');
    foreach (array('http,mqtt', 'mqtt,http') as $order) {
        $id = tb_both($order, $OTHER);
        dbDeviceAdd('X', '127.0.0.1:1', '15.1.0(tasmota)', '', $OTHER['mac'], 0,
            'x');
        assertSame(array(0, 2, array()), backupAll(), $order);
        assertSame($addr, dbDeviceId(dbDeviceFind(null, $OTHER['mac']))['ip']);
        assertCount(1, dbBackupList($id));
        // Another one that is in no list is on the topic of the lamp.
        tb_both($order, $OTHER, array('mac' => '02:00:00:00:00:0F',
            'hostname' => 'fake', 'name' => 'Fake'));
        dbDeviceAdd('X', '127.0.0.1:1', '9.4.0(tasmota)', '', $OTHER['mac'], 0,
            'x');
        assertSame(array(1, 2, array('Lamp')), backupAll(), $order);
        assertSame($addr, dbDeviceId(dbDeviceFind(null, $OTHER['mac']))['ip']);
    }
    // The lamp has moved to the address of X, and its own backup goes over MQTT.
    foreach (array('http,mqtt', 'mqtt,http') as $order) {
        $id = tb_both($order, array(), array(), array('ip' => '127.0.0.1:1'));
        dbDeviceAdd('X', $addr, '15.1.0(tasmota)', '', $OTHER['mac'], 0, 'x');
        assertSame(array(1, 2, array('X')), backupAll(), $order);
        assertSame($addr, dbDeviceId($id)['ip'], $order);
        assertCount(1, dbBackupList($id));
    }
    // Old firmware leaves the end of a long answer out.
    tb_both('mqtt,http', array('truncate' => true) + $OTHER);
    assertFalse(tbSameOverHttp($addr, 'admin', '', '02:00:00:00:00:01', $there));
    assertSame(null, $there);
    dbDeviceAdd('X', '127.0.0.1:1', '9.4.0(tasmota)', '', $OTHER['mac'], 0, 'x');
    assertFalse(tbSameOverHttp($addr, 'admin', '', '02:00:00:00:00:01', $there));
    assertSame(intval(dbDeviceFind(null, $OTHER['mac'])), $there);
});

tb_test_exit();
