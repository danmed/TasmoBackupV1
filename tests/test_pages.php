<?php
/*
 * The pages, over http. Any warning or deprecation in a page fails the
 * test that asked for it, see tb_web().
 */

require_once(__DIR__.'/bootstrap.php');
require_once(__DIR__.'/web.php');

tb_web_start();

function tb_add($name, $ip, $n, $version = '15.1.0(tasmota)', $type = 0)
{
    $mac = 'AA:BB:CC:DD:EE:0'.$n;
    dbDeviceAdd($name, $ip, $version, '', $mac, $type);
    return dbDeviceFind(null, $mac);
}

function tb_names()
{
    $names = array_column(dbDevices(), 'name');
    sort($names);
    return implode(',', $names);
}

test('every page renders without a warning', function () {
    $id = tb_add('Lamp', '192.0.2.5', 1);
    dbNewBackup($id, 'Lamp', '15.1.0(tasmota)', '2026-01-01 00:00:00', 1,
        TB_TMP.'/data/backups/lamp.dmp');
    foreach (array('index.php', 'settings.php', 'scan.php', 'edit.php',
            'listbackups.php', 'listbackups.php?id='.$id, 'upgrade.php',
            'export.php') as $page) {
        tb_web($page, null, array(), $code);
        assertSame(200, $code, $page);
    }
    assertTrue(strpos(tb_web('edit.php', array('id' => $id)),
        "value='Lamp'") !== false, 'the edit form is empty');
});

test('no page loads anything from another host', function () {
    foreach (array('index.php', 'settings.php', 'scan.php', 'edit.php',
            'listbackups.php') as $page)
        assertSame(0, preg_match('#<(script|link|img|iframe)[^>]*'.
            '(src|href)=["\']?(https?:)?//#i', tb_web($page)), $page);
});

// ---- forms ----------------------------------------------------------

test('a post from another site is refused', function () {
    foreach (array(array('Origin: https://example.org'),
            array('Origin: null'),
            array('Sec-Fetch-Site: cross-site')) as $headers) {
        tb_web('settings.php', array('mqtt_host' => 'example.org'),
            $headers, $code);
        assertSame(403, $code, $headers[0]);
        tb_web('settings.php', array('mqtt_host' => 'example.org',
            'csrf' => 'guess'), $headers, $code);
        assertSame(403, $code, $headers[0].' with a wrong token');
    }
    $html = tb_web('settings.php');
    assertTrue(strpos($html, "name='mqtt_host' value=''") !== false,
        'the refused post was stored');
});

test('every post form carries the token that lets it through',
function () {
    $id = dbDevices()[0]['id'];
    foreach (array('index.php', 'settings.php', 'scan.php', 'edit.php',
            'listbackups.php') as $page) {
        $html = tb_web($page, array('id' => $id));
        preg_match_all('#<form\b[^>]*method=.POST.[^>]*>(.*?)</form>#is',
            $html, $forms);
        assertTrue(count($forms[1]) > 0, 'no form found on '.$page);
        foreach ($forms[1] as $form)
            assertSame(1, substr_count($form, "name='csrf'"), $form);
    }
    preg_match("/name='csrf' value='([0-9a-f]{64})'/", $html, $m);
    tb_web('settings.php', array('amountoption' => '50',
        'csrf' => $m[1]), array('Origin: https://example.org'), $code);
    assertSame(200, $code);
});

test('a script that sends no origin needs no token', function () {
    tb_web('settings.php', array('amountoption' => '100'), array(), $code);
    assertSame(200, $code);
});

// ---- two devices on one address -------------------------------------

test('delete removes the row that was clicked', function () {
    tb_reset_devices();
    tb_add('Old', '192.0.2.5', 1);
    $new = tb_add('New', '192.0.2.5', 2);
    tb_web('index.php', array('task' => 'delete', 'ip' => '192.0.2.5',
        'name' => 'New', 'id' => $new));
    assertSame('Old', tb_names());
});

test('delete by address still works for a script', function () {
    tb_web('index.php', array('task' => 'delete', 'ip' => '192.0.2.5',
        'name' => 'Old'));
    assertSame('', tb_names());
});

test('edit changes the row that was clicked', function () {
    tb_reset_devices();
    tb_add('Old', '192.0.2.5', 1);
    $new = tb_add('New', '192.0.2.5', 2);
    $html = tb_web('edit.php', array('id' => $new, 'ip' => '192.0.2.5'));
    assertTrue(strpos($html, "value='New'") !== false &&
        strpos($html, "value='Old'") === false, 'the wrong row is shown');
    tb_web('index.php', array('task' => 'edit', 'id' => $new,
        'oldip' => '192.0.2.5', 'ip' => '192.0.2.6', 'name' => 'Newer',
        'password' => ''));
    assertSame('Newer,Old', tb_names());
    assertSame('192.0.2.6', dbDeviceId($new)['ip']);
});

test('an edit that matches nothing says so inside the page', function () {
    $html = tb_web('index.php', array('task' => 'edit',
        'oldip' => '192.0.2.77', 'ip' => '192.0.2.78', 'name' => 'X',
        'password' => ''));
    assertSame(0, strpos($html, '<!DOCTYPE html>'),
        'text was printed before the page');
    assertTrue(strpos($html, 'Error updating record') !== false);
});

// ---- smaller things -------------------------------------------------

test('a version links to its own release or to nothing', function () {
    tb_reset_devices();
    tb_add('Known', '192.0.2.5', 1, '14.0.0(tasmota)');
    tb_add('Older', '192.0.2.6', 2, '9.4.0(tasmota)');
    $html = tb_web('index.php');
    assertTrue(strpos($html,
        '<a href="https://example.test/v14.0.0">14.0.0') !== false);
    assertSame(0, preg_match('#<a href="[^"]*">9\.4\.0#', $html),
        '9.4.0 was linked to another release');
});

test('an ipv6 device gets links a browser can open', function () {
    tb_reset_devices();
    tb_add('Six', 'fd00::5', 1);
    $html = tb_web('index.php');
    assertTrue(strpos($html, "href='http://[fd00::5]'") !== false);
    assertTrue(strpos($html, "href='http://[fd00::5]/cs'") !== false);
    assertTrue(strpos($html, 'href="http://[fd00::5]/u1"') !== false);
});

test('a release list that did not download is not an error', function () {
    $f = TB_TMP.'/data/backups/github-tasmota-release-data.json';
    $good = file_get_contents($f);
    file_put_contents($f, '');
    tb_web('index.php');
    file_put_contents($f, $good);
});

test('the export of an empty list is an empty file', function () {
    tb_reset_devices();
    assertSame('', tb_web('export.php', array('export' => 'export')));
});

test('the export keeps a formula in a device name from running',
function () {
    $id = tb_add('=1+1;=2+2;x', '192.0.2.5', 1);
    dbDeviceUpdate($id, null, null, null, '-secret');
    $lines = explode("\n", trim(tb_web('export.php',
        array('export' => 'export'))));
    assertCount(2, $lines);
    assertSame(0, strpos($lines[0], 'id,name,ip,'));
    assertTrue(strpos($lines[1], ",\"'=1+1,=2+2;x\",") !== false, $lines[1]);
    assertTrue(strpos($lines[1], ',-secret') !== false,
        'the password has to stay as it is: '.$lines[1]);
});

test('a bad range is refused with a message', function () {
    foreach (array('', '192.0.2', '192.0.2.x', '192.0.2.1-300',
            '192.0.2.9-1', '192.0.2.1.1') as $range) {
        $html = tb_web('scan.php', array('task' => 'scan',
            'range' => $range));
        assertTrue(strpos($html, 'Enter an address range') !== false,
            'no message for "'.$range.'"');
    }
});

test('a good range parses', function () {
    assertSame(array(array(192, 192), array(0, 0), array(2, 3),
        array(1, 254)), tbParseRange(' 192.0.2-3.1 - 254 '));
});

test('a broker that is down gets a message, not a crash', function () {
    tb_web('settings.php', array('mqtt_host' => '127.0.0.1',
        'mqtt_port' => '1', 'mqtt_user' => '', 'mqtt_password' => '',
        'mqtt_topic' => 'tasmotas'));
    $html = tb_web('scan.php', array('task' => 'mqtt',
        'mqtt_topic' => 'tasmotas'), array(), $code, 'stream_socket_client()');
    assertTrue(strpos($html, 'Could not connect to the MQTT broker '.
        '127.0.0.1:1') !== false, 'no message');
    assertTrue(strpos($html, '</html>') !== false, 'the page was cut off');
});

test('a backup that is gone gets a message', function () {
    tb_reset_devices();
    $id = tb_add('Lamp', '192.0.2.5', 1);
    foreach (array('index.php' => 'download',
            'listbackups.php' => 'restorebackup') as $page => $task)
        assertTrue(strpos(tb_web($page, array('task' => $task,
            'id' => $id, 'backupid' => '999')),
            'None of the selected backups could be found.') !== false, $page);
});

test('backupall cannot be made to repeat backups', function () {
    global $db_handle;
    dbSettingsUpdate('backup_minhours', '0');
    $db_handle->exec("update devices set lastbackup = '".
        date('Y-m-d H:i:s')."'");
    assertTrue(strpos(tb_web('backupall.php'),
        'All backups are up to date') !== false);
});

test('backupall prints what it did', function () {
    tb_reset_devices();
    assertTrue(strpos(tb_web('backupall.php'),
        'All backups are up to date') !== false);
});

tb_test_exit();
