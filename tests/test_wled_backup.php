<?php
/*
 * Backing up a WLED device, and one bad device in a full run. The WLED
 * numbers refer to the findings in tests/COMPAT-RESEARCH.md.
 */

require_once(__DIR__.'/bootstrap.php');

$addr = tb_stub_start(array());

function tb_wled_conf($conf = array(), $info = array())
{
    tb_stub_clear_requests();
    tb_stub_set($conf + array('status' => 200, 'dl' => 200,
        'kind' => 'wled', 'wled_presets' => '{"0":{}}',
        'body' => json_encode(array('info' => $info + array(
            'ver' => '0.14.0', 'name' => 'Strip',
            'mac' => 'a1b2c3d4e5f6')))));
}

function tb_wled_backup($addr)
{
    tb_reset_devices();
    dbDeviceAdd('Strip', $addr, '0.14.0', '', 'A1:B2:C3:D4:E5:F6', 1);
    $id = dbDeviceFind(null, 'A1:B2:C3:D4:E5:F6');
    $failed = backupSingle($id, 'Strip', $addr, 'admin', '', 1);
    $list = dbBackupList($id);
    assertCount($failed ? 0 : 1, $list);
    if ($failed)
        return false;
    $zip = new ZipArchive();
    assertTrue($zip->open($list[0]['filename']));
    $files = array();
    for ($i = 0; $i < $zip->numFiles; $i++)
        $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
    return $files;
}

test('every version is asked for its files the same way (1, 2, 12)',
function () use ($addr) {
    foreach (array('0.13.0', '0.13.1', '0.15.5', '16.0.1', '') as $ver) {
        tb_wled_conf(array(), array('ver' => $ver));
        $files = tb_wled_backup($addr);
        assertSame(array('cfg.json', 'presets.json'),
            array_keys((array)$files), 'version "'.$ver.'"');
        assertSame('{"stub":"cfg.json"}', $files['cfg.json']);
    }
});

test('a 200 that is not json is not a backup (3)', function () use ($addr) {
    foreach (array('', '<!DOCTYPE html><html></html>', '"text"') as $body) {
        tb_wled_conf(array('wled_cfg' => $body));
        assertFalse(tb_wled_backup($addr), 'stored "'.$body.'"');
        tb_wled_conf(array('wled_presets' => $body));
        assertFalse(tb_wled_backup($addr), 'stored presets "'.$body.'"');
    }
});

test('a device with no saved preset is still backed up', function () use (
    $addr) {
    tb_wled_conf(array('wled_presets_status' => 404));
    assertSame(array('cfg.json'), array_keys((array)tb_wled_backup($addr)));
    tb_wled_conf(array('wled_cfg_status' => 404));
    assertFalse(tb_wled_backup($addr), 'a backup without cfg.json');
});

test('a busy device is asked once more (9)', function () use ($addr) {
    tb_wled_conf(array('busy' => 1));
    assertTrue(is_array(tb_wled_backup($addr)));
    tb_wled_conf(array('busy' => 9));
    assertFalse(tb_wled_backup($addr));
    assertCount(2, tb_stub_requests(), 'a busy device was asked too often');
});

test('a wled device is never sent a tasmota request (14)', function () use (
    $addr) {
    tb_wled_conf(array('body' => '{"state":{}}'));
    assertFalse(tb_wled_backup($addr));
    foreach (tb_stub_requests() as $r)
        assertTrue(strpos($r, '/cm') === false, $r);
});

test('a wled that does not say its mac is backed up (4, 10)', function () use (
    $addr) {
    tb_wled_conf(array(), array('mac' => null));
    assertSame(array('cfg.json', 'presets.json'),
        array_keys((array)tb_wled_backup($addr)));
});

test('one device with nonsense in its status does not end the run',
function () use ($addr) {
    foreach (array('ver', 'name', 'mac') as $key) {
        tb_wled_conf(array(), array($key => array('x')));
        tb_reset_devices();
        dbDeviceAdd('A', $addr, '1', '', '', 1);
        dbDeviceAdd('B', $addr, '1', '', '', 1);
        $r = backupAll();
        assertSame(2, $r[1], 'the run stopped early for '.$key);
    }
});

test('a backup that throws is counted and the run goes on', function () use (
    $addr) {
    global $settings;
    tb_wled_conf();
    tb_reset_devices();
    dbDeviceAdd('A', $addr, '1', '', '', 1);
    dbDeviceAdd('B', $addr, '1', '', '', 1);
    $keep = $settings['backup_folder'];
    $settings['backup_folder'] = TB_TMP.'/stub.json/'; // mkdir raises
    try {
        assertSame(array(2, 2, array('A', 'B')), backupAll());
    } finally {
        $settings['backup_folder'] = $keep;
    }
});

tb_test_exit();
