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
    foreach (array('index.php', 'settings.php', 'scan.php',
            'listbackups.php', 'listbackups.php?id='.$id, 'upgrade.php',
            'backupall.php', 'export.php') as $page) {
        tb_web($page, null, array(), $code);
        assertSame(200, $code, $page);
    }
    tb_web('edit.php', array('id' => $id), array(), $code);
    assertSame(302, $code, 'an old link to the edit page');
    assertTrue(strpos(tb_web('listbackups.php?edit=1&id='.$id),
        'value="Lamp"') !== false, 'the edit form is empty');
});

test('no page loads anything from another host', function () {
    foreach (array('index.php', 'settings.php', 'scan.php',
            'listbackups.php?id='.dbDevices()[0]['id']) as $page) {
        $html = tb_web($page);
        assertSame(0, preg_match('#<(script|link|img|iframe)[^>]*'.
            '(src|href)=["\']?(https?:)?//#i', $html), $page);
        // The policy refuses both, so neither may creep back in.
        assertSame(0, preg_match('#<script(?![^>]*\ssrc=)|<style|'.
            '\son[a-z]+\s*=\s*["\']|\sstyle\s*=\s*["\']#i', $html),
            $page.' has a script or a style in the page');
    }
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
    assertTrue(preg_match('/name="mqtt_host"[^>]*value=""/', $html) === 1,
        'the refused post was stored');
});

test('every post form carries the token that lets it through',
function () {
    $id = dbDevices()[0]['id'];
    foreach (array('index.php', 'settings.php', 'listbackups.php')
            as $page) {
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
    $html = tb_web('listbackups.php?edit=1&id='.$new);
    assertTrue(strpos($html, 'value="New"') !== false &&
        strpos($html, 'value="Old"') === false, 'the wrong row is shown');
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
    $known = tb_add('Known', '192.0.2.5', 1, '14.0.0(tasmota)');
    $older = tb_add('Older', '192.0.2.6', 2, '9.4.0(tasmota)');
    assertTrue(strpos(tb_web('listbackups.php?id='.$known),
        '<a href="https://example.test/v14.0.0"') !== false);
    $html = tb_web('listbackups.php?id='.$older);
    assertTrue(strpos($html, 'Tasmota 9.4.0') !== false);
    assertTrue(strpos($html, 'example.test') === false,
        '9.4.0 was linked to another release');
});

test('each firmware gets its own console and upgrade page', function () {
    // WLED has no console, wled00/wled_server.cpp has /update. OpenBeken
    // has cmd_tool and ota, src/httpserver/new_http.c. On Tasmota /up is
    // the page and /u1 starts the upgrade at once (#108).
    foreach (array(0 => array('/cs', '/up'), 1 => array('/update'),
            2 => array('/cmd_tool', '/ota')) as $type => $pages) {
        tb_reset_devices();
        $id = tb_add('D', '192.0.2.5', 1, '1.0', $type);
        $html = tb_web('listbackups.php?id='.$id);
        preg_match_all('#href="http://192\.0\.2\.5(/\w+)"#', $html, $m);
        assertSame($pages, $m[1], 'type '.$type);
    }
});

test('an ipv6 device gets links a browser can open', function () {
    tb_reset_devices();
    tb_add('Six', 'fd00::5', 1);
    $html = tb_web('index.php');
    assertTrue(strpos($html, 'href="http://[fd00::5]/"') !== false);
    assertTrue(strpos($html, 'href="http://[fd00::5]/cs"') !== false);
    assertTrue(strpos($html, 'href="http://[fd00::5]/up"') !== false);
});

test('a release list that did not download is not an error', function () {
    $f = TB_TMP.'/data/backups/github-tasmota-release-data.json';
    $good = file_get_contents($f);
    file_put_contents($f, '');
    tb_web('listbackups.php?id='.dbDevices()[0]['id']);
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
    assertSame('id,name,ip,mac,hostname,type,version,lastbackup,'.
        'noofbackups,password', $lines[0]);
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
        assertTrue(strpos($html, 'Enter an address or a range') !== false,
            'no message for "'.$range.'"');
    }
});

test('a scan offers what it found, whatever the device calls itself',
function () {
    $evil = '<img src=x onerror=alert(1)>"\'';
    $addr = tb_stub_start(array());
    tb_stub_set(array('status' => 200, 'dl' => 200, 'body' => json_encode(
        array('Status' => array('Topic' => 'x', 'DeviceName' => $evil),
            'StatusFWR' => array('Version' => '9'.$evil.'('.$evil.')'),
            'StatusNET' => array('Mac' => 'AA:BB:CC:DD:EE:0F',
                'Hostname' => $evil)))));
    tb_reset_devices();
    // The scan form only takes ipv4 ranges, the stub sits on a port.
    global $rows, $new;
    $rows = '';
    $new = 0;
    $name = $version = $mac = $hostname = '';
    statusIdentity(getTasmotaStatus($addr, 'admin', '', 0), 0, $name,
        $version, $mac, $hostname);
    assertSame($evil, $name, 'the stub did not send the name');
    tbFound($addr, $name, 0, $version, $mac, $hostname);
    assertSame(1, $new);
    assertTrue(strpos($rows, '<img') === false, $rows);
    assertSame(0, preg_match('/="[^"]*onerror=[^&"]*"[^ >\/]/', $rows), $rows);
    assertTrue(strpos($rows, ' checked') !== false, 'a new one is not ticked');

    dbDeviceAdd('Lamp', $addr, '9', '', 'AA:BB:CC:DD:EE:0F');
    $rows = '';
    tbFound($addr, $name, 0, $version, $mac, $hostname);
    assertSame(1, $new, 'a known device counted as new');
    assertTrue(strpos($rows, ' checked') === false &&
        strpos($rows, 'Already in the list') !== false, $rows);

    $rows = '';
    tbFound('192.0.2.99', $name, 0, $version, $mac, $hostname);
    assertSame(2, $new, 'a moved device has to be offered');
    assertTrue(strpos($rows, 'In the list as Lamp at '.$addr) !== false, $rows);
});

test('adding a known device again stores its new password', function () {
    $addr = tb_stub_start(array());
    tb_stub_set(array('status' => 200, 'dl' => 200));
    tb_reset_devices();
    dbDeviceAdd('Lamp', $addr, '1', 'old', 'AA:BB:CC:DD:EE:FF');
    tb_web('index.php', array('task' => 'discoverall', 'ip' => array($addr),
        'password' => 'new'));
    assertCount(1, dbDevices());
    assertSame('new', dbDevices()[0]['password']);
});

test('a message is only green when it worked', function () {
    $note = function ($post) {
        preg_match('#class="note( bad)?"#', tb_web('index.php', $post), $m);
        return isset($m[1]) ? 'bad' : ($m ? 'good' : 'none');
    };
    $addr = tb_stub_start(array());
    tb_stub_set(array('status' => 200, 'dl' => 200));
    tb_reset_devices();
    assertSame('bad', $note(array('task' => 'discoverall',
        'ip' => array('127.0.0.1:1'))));
    assertSame('good', $note(array('task' => 'discoverall',
        'ip' => array($addr))));
    $id = dbDevices()[0]['id'];
    assertSame('bad', $note(array('task' => 'lockselected',
        'ids' => array($id))), 'there was no backup to lock');
    assertSame('good', $note(array('task' => 'singlebackup', 'id' => $id)));
    assertSame('good', $note(array('task' => 'lockselected',
        'ids' => array($id))));
    $wled = tb_add('Strip', '192.0.2.9', 1, '0.14.0', 1);
    assertSame('bad', $note(array('task' => 'sendcommand',
        'command' => 'x', 'ids' => array($wled))));
    assertSame('bad', $note(array('task' => 'delete', 'id' => '9999')));
    assertSame('none', $note(array()));
});

test('a scripted edit keeps what it does not send', function () {
    tb_reset_devices();
    $id = tb_add('Lamp', '192.0.2.5', 1);
    tb_web('index.php', array('task' => 'edit', 'id' => $id,
        'ip' => '192.0.2.6'));
    assertSame('Lamp', dbDeviceId($id)['name']);
    assertSame('192.0.2.6', dbDeviceId($id)['ip']);
    tb_web('index.php', array('task' => 'edit', 'id' => $id,
        'name' => 'Lamp 2'));
    assertSame('192.0.2.6', dbDeviceId($id)['ip'], 'the address was cleared');
    $edit = array('task' => 'edit', 'id' => $id, 'ip' => '192.0.2.6');
    tb_web('index.php', $edit + array('password' => 'secret'));
    tb_web('index.php', $edit);
    assertSame('secret', dbDeviceId($id)['password'],
        'the password was cleared');
    tb_web('index.php', array('task' => 'edit', 'oldip' => '192.0.2.6',
        'ip' => '192.0.2.7'));
    $d = dbDeviceId($id);
    assertSame('192.0.2.7 Lamp secret', $d['ip'].' '.$d['name'].' '.
        $d['password'], 'by the old address');
    tb_web('index.php', $edit + array('password' => ''));
    assertSame('', dbDeviceId($id)['password'], 'empty means none');
});

test('every menu button opens a menu of its own', function () {
    tb_add('Second', '192.0.2.7', 2);
    $html = tb_web('index.php');
    preg_match_all('/popovertarget="(\w+)"/', $html, $m);
    assertSame(count(dbDevices()), count(array_unique($m[1])));
    foreach ($m[1] as $id)
        assertSame(1, substr_count($html, '<div popover class="menu" id="'.
            $id.'"'), $id);
});

test('the list starts sorted by the column from the settings', function () {
    foreach (array('0' => 'Name', '1' => 'IP address', '3' => 'Firmware',
            '4' => 'Last backup', '2' => 'Name') as $sort => $label) {
        dbSettingsUpdate('sort', $sort);
        preg_match_all('#aria-sort="ascending"><button[^>]*>([^<]*)<#',
            tb_web('index.php'), $m);
        assertSame(array($label), $m[1], 'setting '.$sort);
    }
    dbSettingsUpdate('sort', '0');
});

test('every dialog has a name', function () {
    foreach (array('index.php', 'listbackups.php?id='.dbDevices()[0]['id'])
            as $page) {
        $html = tb_web($page);
        preg_match_all('/<dialog id="(\w+)"[^>]*aria-labelledby="(\w+)"/',
            $html, $m);
        assertSame(substr_count($html, '<dialog'), count($m[0]), $page);
        foreach ($m[2] as $label)
            assertSame(1, substr_count($html, 'id="'.$label.'"'), $label);
    }
});

test('a good range parses', function () {
    assertSame(array(array(192, 192), array(0, 0), array(2, 3),
        array(1, 254)), tbParseRange(' 192.0.2-3.1 - 254 '));
});

test('a name or an ipv6 address stands for one device', function () {
    foreach (array('lamp', ' lamp.example.org ', '4ch-pro', 'my_lamp',
            '2001:db8::5', '[2001:db8::5]', 'fe80::1%eth0') as $good)
        assertSame(trim($good, ' []'), tbParseHost($good));
    foreach (array('', '192.0.2.x', '192.0.2.1.1', '192.0.2', 'a b', 'a/b',
            'user@lamp', 'lamp:80', '-lamp', "lamp\nx",
            str_repeat('a', 65)) as $bad)
        assertFalse(tbParseHost($bad), $bad);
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
    $db_handle->exec("delete from settings where name = 'page_run'");
    assertTrue(strpos(tb_web('backupall.php'),
        'All backups are up to date') !== false);
});

test('a failed run names the devices that failed', function () {
    tb_reset_devices();
    tb_add('Unplugged', '127.0.0.1:1', 1);
    dbSettingsUpdate('backup_minhours', '23');
    $html = tb_web('index.php', array('task' => 'backupall'));
    assertTrue(preg_match('#class="note bad"[^>]*><div>[^<]*<br>Unplugged<#',
        $html) === 1);
});

test('the log of a scheduled run names them too', function () {
    $log = (string)shell_exec(escapeshellarg(PHP_BINARY).' '.
        escapeshellarg(TB_TMP.'/backupall.php').' --scheduled 2>&1');
    assertTrue(strpos($log, 'backed up 0 of 1 devices, failed: Unplugged')
        !== false, $log);
});

test('few backups stand out, unless that is all someone keeps',
function () {
    dbSettingsUpdate('backup_maxcount', '0');
    assertSame(array('bad', 'warn', 'warn', ''),
        array_map('tbCountState', array(0, 1, 2, 3)));
    dbSettingsUpdate('backup_maxcount', '2');
    assertSame(array('bad', 'warn', ''),
        array_map('tbCountState', array(0, 1, 2)));
    dbSettingsUpdate('backup_maxcount', '1');
    assertSame(array('bad', ''), array_map('tbCountState', array(0, 1)));
    dbSettingsUpdate('backup_maxcount', '0');
    tb_reset_devices();
    tb_add('Empty', '192.0.2.5', 1);
    assertSame(1, preg_match('#data-order="0"><span class="st bad">#',
        tb_web('index.php')));
});

test('a late backup counts as overdue, a missing one as never',
function () {
    global $settings;
    dbSettingsUpdate('backup_minhours', '10');
    $at = function ($hours) {
        return date('Y-m-d H:i:s', time() - $hours * 3600);
    };
    assertSame('', tbBackupState($at(21)));
    assertSame('warn', tbBackupState($at(23)));
    assertSame('bad', tbBackupState($at(81)));
    assertSame('none', tbBackupState(null));
    dbSettingsUpdate('backup_minhours', '0');
    assertSame('', tbBackupState($at(900)), 'no schedule, never overdue');
});

test('the add form can use the saved password without printing it',
function () {
    $addr = tb_stub_start(array('status' => 200, 'dl' => 200));
    tb_reset_devices();
    dbSettingsUpdate('tasmota_password', 'saved-secret');
    assertTrue(strpos(tb_web('index.php'), 'saved-secret') === false,
        'the list page prints the saved password');
    tb_web('index.php', array('task' => 'discoverall', 'ip' => array($addr),
        'password' => '', 'usedefault' => '1'));
    assertSame('saved-secret', dbDevices()[0]['password']);
    tb_reset_devices();
    tb_web('index.php', array('task' => 'discoverall', 'ip' => array($addr),
        'password' => ''));
    assertSame('', dbDevices()[0]['password'],
        'a script that sent an empty password got the saved one');
});

test('home assistant mode follows its proxy header', function () {
    assertTrue(strpos(tb_web('index.php'), ' data-ha>') === false);
    assertTrue(strpos(tb_web('index.php', null,
        array('X-Ingress-Path: /api/hassio_ingress/x')), ' data-ha>') !== false);
});

test('mqtt can be switched off without losing the broker', function () {
    $offered = function () {
        return strpos(tb_web('index.php'), 'value="mqtt"') !== false;
    };
    tb_web('settings.php', array('mqtt_host' => 'mqtt.example.org',
        'mqtt_port' => '1883', 'mqtt_enabled' => 'Y'));
    assertTrue($offered(), 'not offered with a broker');
    tb_web('settings.php', array('mqtt_enabled' => 'N'));
    assertFalse($offered(), 'offered while switched off');
    assertTrue(strpos(tb_web('settings.php'), 'mqtt.example.org') !== false,
        'the broker is gone');
    // An install from before the switch has a broker and no setting.
    global $db_handle;
    $db_handle->exec("delete from settings where name = 'mqtt_enabled'");
    assertTrue($offered(), 'an old install lost mqtt');
    tb_web('settings.php', array('mqtt_host' => ''));
    assertFalse($offered(), 'offered without a broker');
});

/* A broker that answers every login with $code, 0 lets it in. */
function tb_broker($code)
{
    static $n = 0;
    $out = TB_TMP.'/broker'.(++$n);
    file_put_contents($out.'.php', '<?php
        $s = stream_socket_server("tcp://127.0.0.1:0");
        file_put_contents($argv[1].".port", stream_socket_get_name($s, false));
        while ($c = @stream_socket_accept($s, 10)) {
            stream_set_timeout($c, 1);
            if (strlen((string)fread($c, 64)) > 0)
                fwrite($c, "\x20\x02\x00".chr((int)$argv[2]));
            fread($c, 64);
            fclose($c);
        }');
    $proc = proc_open('exec '.escapeshellarg(PHP_BINARY).' '.
        escapeshellarg($out.'.php').' '.escapeshellarg($out).' '.$code,
        array(), $pipes);
    register_shutdown_function(function () use ($proc) {
        proc_terminate($proc);
    });
    for ($i = 0; $i < 100 && !file_exists($out.'.port'); $i++)
        usleep(50000);
    usleep(50000);
    return explode(':', file_get_contents($out.'.port'));
}

test('the mqtt test tells a wrong address from a wrong login', function () {
    $ask = function ($host, $port) {
        return json_decode(tb_web('settings.php', array('testmqtt' => '1',
            'mqtt_host' => $host, 'mqtt_port' => $port, 'mqtt_user' => 'u',
            'mqtt_password' => 'p')), true);
    };
    list($host, $port) = tb_broker(0);
    assertSame(array('ok' => true, 'text' => 'Connected.'),
        $ask($host, $port));
    list($host, $port) = tb_broker(5);
    $r = $ask($host, $port);
    assertFalse($r['ok']);
    assertTrue(strpos($r['text'], 'username or password') !== false, $r['text']);
    $r = $ask('127.0.0.1', 1);
    assertFalse($r['ok']);
    assertTrue(strpos($r['text'], 'Cannot reach 127.0.0.1:1') === 0, $r['text']);
    assertFalse($ask('', 1883)['ok']);
    $r = $ask('127.0.0.1', '');
    assertTrue(strpos($r['text'], 'Cannot reach 127.0.0.1:1883') === 0,
        $r['text']);
    assertTrue(strpos(tb_web('settings.php'), 'value="u"') === false,
        'the test saved the settings');
    tb_web('settings.php', array('sortoption' => '1'));
    tb_web('settings.php', array('testmqtt' => '1', 'sortoption' => '4'));
    assertSame('1', dbLoadSettings()['sort'], 'the test saved the sorting');
});

test('an empty interval is the default, only 0 turns backups off',
function () {
    foreach (array('' => '23', '0' => '0', '5' => '5') as $typed => $stored) {
        tb_web('settings.php', array('backup_minhours' => $typed));
        assertSame($stored, (string)dbLoadSettings()['backup_minhours']);
    }
    tb_web('settings.php', array('mqtt_host' => ' mqtt.example.org '));
    assertSame('mqtt.example.org', dbLoadSettings()['mqtt_host']);
});

test('backupall prints what it did', function () {
    tb_reset_devices();
    $GLOBALS['db_handle']->exec("delete from settings where name = 'page_run'");
    assertTrue(strpos(tb_web('backupall.php'),
        'All backups are up to date') !== false);
});

test('only an address is saved as one, and no port is the usual one',
function () {
    foreach (array('192.0.2.5', '192.0.2.5:8080', 'lamp', 'lamp.lan:81',
            'fe80::1%eth0', '2001:db8::5', '[2001:db8::5]:80', '[2001:db8::5]',
            '192.0.2.5.example.com') as $good)
        assertTrue(tbIsAddress($good), $good);
    foreach (array('', 'http://192.0.2.5/', '192.0.2', '192.0.2.300', 'a/b',
            'a b', str_repeat('a', 65), '[lamp', '[lamp]', '[2001:db8::5',
            ' lamp', '192.0.2.5:99999', 'lamp:0') as $bad)
        assertFalse(tbIsAddress($bad), $bad);
    tb_reset_devices();
    dbDeviceAdd('Lamp', '127.0.0.1:1', '1', '', '');
    $id = dbDevices()[0]['id'];
    assertTrue(strpos(tb_web('listbackups.php', array('id' => $id,
        'task' => 'edit', 'name' => 'New', 'ip' => 'http://192.0.2.5/')),
        'A device needs an address.') !== false);
    assertSame('Lamp 127.0.0.1:1', dbDevices()[0]['name'].' '.
        dbDevices()[0]['ip']);
    // One that is there already can stay, and the rest is saved.
    $GLOBALS['db_handle']->exec("update devices set ip = 'proxy.example/lamp'");
    tb_web('listbackups.php', array('id' => $id, 'task' => 'edit',
        'name' => 'New', 'ip' => 'proxy.example/lamp'));
    assertSame('New', dbDevices()[0]['name']);
    foreach (array('' => '1883', '1884' => '1884') as $typed => $port) {
        tb_web('settings.php', array('mqtt_port' => $typed));
        assertSame($port, (string)dbLoadSettings()['mqtt_port']);
    }
});

tb_test_exit();
