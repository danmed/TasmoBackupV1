<?php
require_once(__DIR__.'/bootstrap.php');
require_once(TB_TMP.'/lib/mqtt.inc.php');

/*
 * What a device reports about itself is untrusted. These tests render
 * the real pages with hostile values and check that they come out as
 * text, and that a hostile version cannot move a backup file.
 */

define('TB_EVIL', 'Lamp<img src=x onerror="alert(1)">\'"&');
define('TB_EVIL_HTML', 'Lamp&lt;img src=x onerror=&quot;alert(1)&quot;&gt;');

// The throwaway copy only holds lib, the pages are needed here too.
foreach (array('index', 'listbackups', 'edit', 'scan', 'settings') as $p)
    copy(TB_ROOT.'/'.$p.'.php', TB_TMP.'/'.$p.'.php');
// A fresh release list keeps index.php from asking github for it.
file_put_contents(TB_TMP.'/data/backups/github-tasmota-release-data.json',
    '[]');

function tb_render($page, $post = array(), $get = array())
{
    global $settings, $db_handle;
    $_POST = $post;
    $_GET = $get;
    ob_start();
    try {
        include(TB_TMP.'/'.$page.'.php');
    } finally {
        $html = ob_get_clean();
        $_POST = $_GET = array();
    }
    return $html;
}

function tb_assert_escaped($html, $where)
{
    assertTrue(strpos($html, '<img src=x') === false,
        $where.' printed the value as markup');
    assertTrue(strpos($html, TB_EVIL_HTML) !== false,
        $where.' does not show the value at all');
}

test('the device list escapes name, version and address', function () {
    tb_reset_devices();
    dbDeviceAdd(TB_EVIL, "10.0.0.1'><b>", '1<img src=x>(t<img src=x>)',
        '', 'AA:BB:CC:DD:EE:01');
    $html = tb_render('index');
    tb_assert_escaped($html, 'index.php');
    assertTrue(strpos($html, "10.0.0.1'><b>") === false,
        'the address broke out of its attribute');
});

test('the delete question keeps the name and stays one attribute',
    function () {
    $html = tb_render('index');
    assertTrue(preg_match('/data-task="delete"[^>]*data-confirm="([^"]*)"/',
        $html, $m) === 1, 'no question found');
    assertSame(sprintf('Delete %s?', TB_EVIL),
        html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'),
        'the question lost or changed the name');
});

test('the messages after an action escape the name', function () {
    $id = dbDeviceFind(null, 'AA:BB:CC:DD:EE:01');
    // The device list below shows the name too, so look at the message.
    $message = function ($html) {
        $start = strpos($html, '<div class="note');
        assertTrue($start !== false, 'no message on the page');
        return substr($html, $start, strpos($html, '</div></div>', $start) -
            $start);
    };
    $html = $message(tb_render('index', array('task' => 'lockselected',
        'ids' => array($id))));
    tb_assert_escaped($html, 'lockselected');
    dbDeviceAdd(TB_EVIL, '192.0.2.1', '1', '', 'AA:BB:CC:DD:EE:02');
    $html = $message(tb_render('index', array('task' => 'delete',
        'ip' => '192.0.2.1', 'name' => TB_EVIL)));
    tb_assert_escaped($html, 'delete');
});

test('the edit form escapes the stored values', function () {
    $html = tb_render('listbackups', array('id' =>
        dbDeviceFind(null, 'AA:BB:CC:DD:EE:01')));
    $form = substr($html, strpos($html, 'id="tb_edit"'));
    tb_assert_escaped($form, 'the edit form');
    assertTrue(strpos($form, "10.0.0.1'><b>") === false,
        'the address broke out of its attribute');
});

test('the backup list escapes names from the url and the database',
    function () {
    assertTrue(strpos(tb_render('listbackups', array(),
        array('name' => TB_EVIL)), '<img src=x') === false,
        'listbackups.php printed the name from the url');
    $id = dbDeviceFind(null, 'AA:BB:CC:DD:EE:01');
    // Under a name of its own, so the device name cannot stand in for it.
    dbNewBackup($id, 'Old '.TB_EVIL, '1<img src=x>', '2026-01-01 00:00:00', 1,
        TB_TMP.'/data/backups/x.dmp', 'AA:BB:CC:DD:EE:01', 0, '');
    dbDeviceUpdate($id, 'Plain');
    $html = tb_render('listbackups', array(), array('id' => $id));
    tb_assert_escaped($html, 'listbackups.php');
    assertTrue(strpos($html, 'Old '.TB_EVIL_HTML) !== false,
        'the name of the backup is not on the page');
    dbDeviceUpdate($id, TB_EVIL);
});

test('the scan page never prints the posted login as markup', function () {
    assertTrue(strpos(tb_render('scan', array('user' => TB_EVIL,
        'password' => TB_EVIL)), '<img src=x') === false);
});

test('the settings page keeps a password with quotes intact', function () {
    dbSettingsUpdate('mqtt_password', "a'b\"c<d");
    $html = tb_render('settings');
    assertTrue(strpos($html, 'value="a&#039;b&quot;c&lt;d"') !== false,
        'the password would be cut off at the quote when saved again');
});

test('a hostile version cannot leave the backup folder', function () {
    $addr = tb_stub_start(array('status' => 200, 'dl' => 200,
        'body' => json_encode(array(
            'Status' => array('Topic' => 'plug', 'DeviceName' => 'Plug'),
            'StatusFWR' => array('Version' => '1/../../../../escaped'),
            'StatusNET' => array('Mac' => 'AA:BB:CC:DD:EE:07',
                'Hostname' => 'plug')))));
    tb_reset_devices();
    dbDeviceAdd('Plug', $addr, '1', '', 'AA:BB:CC:DD:EE:07');
    $id = dbDeviceFind(null, 'AA:BB:CC:DD:EE:07');
    assertFalse(backupSingle($id, 'Plug', $addr, 'admin', '', 0),
        'the backup itself should still work');
    $list = dbBackupList($id);
    assertSame(realpath(TB_TMP.'/data/backups/Plug'),
        dirname(realpath($list[0]['filename'])),
        'the file was written outside of its folder');
});

test('a normal version keeps its place in the file name', function () {
    $addr = tb_stub_start(array());
    tb_stub_set(array('status' => 200, 'dl' => 200));
    tb_reset_devices();
    dbDeviceAdd('Kitchen', $addr, '1', '', 'AA:BB:CC:DD:EE:FF');
    $id = dbDeviceFind(null, 'AA:BB:CC:DD:EE:FF');
    assertFalse(backupSingle($id, 'Kitchen', $addr, 'admin', '', 0));
    $list = dbBackupList($id);
    assertTrue(strpos($list[0]['filename'], '-v13.4.0(tasmota).') !== false,
        'got '.basename($list[0]['filename']));
});

test('mqtt discovery only accepts an ip address', function () {
    foreach (array('evil.example/x', 'user@10.0.0.1', '10.0.0.1/a') as $bad) {
        $status = array();
        $tmp = mqttDeviceIdentity(array('status5' => json_encode(array(
            'StatusNET' => array('IPAddress' => $bad)))), 'plug', $status);
        assertFalse(isset($tmp['ip']), $bad.' was accepted');
    }
    $status = array();
    $tmp = mqttDeviceIdentity(array('status5' => json_encode(array(
        'StatusNET' => array('IPAddress' => '10.0.0.1')))), 'plug', $status);
    assertSame('10.0.0.1', $tmp['ip']);
});

tb_test_exit();
