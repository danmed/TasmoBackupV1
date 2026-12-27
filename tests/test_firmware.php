<?php
/*
 * What newer firmware changed, and what a restore has to bring back. The
 * fake device does each of these only when a test switches it on.
 */

require_once(__DIR__.'/regressions.php');

/* Backs the only device of the list up, and returns the file. */
function tb_backup_file($id)
{
    $d = dbDeviceId($id);
    assertFalse(backupSingle($id, $d['name'], $d['ip'], 'admin', '',
        $d['type']), 'the backup failed');
    return dbBackupList($id)[0]['filename'];
}

function tb_zip($name, $files)
{
    $path = TB_TMP.'/data/backups/'.$name;
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $entry => $content)
        $zip->addFromString($entry, $content);
    $zip->close();
    return $path;
}

/* The requests without their arguments, 'GET /cm' and so on. */
function tb_paths()
{
    return array_map(function ($line) {
        return preg_replace('/^(\S+ [^\s?]+).*$/', '$1', $line);
    }, tb_stub_requests());
}

/* An OpenBeken that keeps what it is sent, in the file this returns. */
function tb_obk($conf = array(), $has = array())
{
    $file = TB_TMP.'/obk.json';
    file_put_contents($file, json_encode($has));
    tb_device($conf + array('kind' => 'openbeken', 'obk_state' => $file), 2);
    return $file;
}

function tb_obk_backup($info, $pins)
{
    $file = TB_TMP.'/data/backups/obk-made.json';
    file_put_contents($file, json_encode(array('info' => $info,
        'pins' => $pins)));
    return $file;
}

/* The entries of a zip as name => contents. */
function tb_unzip($file)
{
    $zip = new ZipArchive();
    assertTrue($zip->open($file), $file.' is not a zip');
    $files = array();
    for ($i = 0; $i < $zip->numFiles; $i++)
        $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
    $zip->close();
    return $files;
}

/* A WLED in the list, locked when there is a pin. */
function tb_wled($conf = array(), $info = array(), $password = '')
{
    @unlink(TB_TMP.'/wled.open');
    $id = tb_device($conf + array('kind' => 'wled',
        'wled_open' => TB_TMP.'/wled.open', 'body' => json_encode(array(
        'info' => $info + array('ver' => '16.0.1', 'name' => 'Strip',
            'mac' => '020000000005')))), 1);
    dbDeviceUpdate($id, null, null, null, $password);
    tb_stub_clear_uploaded_files();
    return $id;
}

/* What $fn writes into the log. */
function tb_said($fn)
{
    $log = TB_TMP.'/said.log';
    @unlink($log);
    $old = ini_set('error_log', $log);
    $fn();
    ini_set('error_log', $old);
    return is_file($log) ? file_get_contents($log) : '';
}

$few = array('roles' => array(0, 1, 2), 'channels' => array(0, 1, 0));

// ---- the referer ------------------------------------------------------

test('Tasmota 16.1.0 listed by a name of the network does everything',
function () {
    global $addr;
    $id = tb_device(array('names' => array('kitchen', '127.0.0.1'),
        'ufs' => true));
    $host = str_replace('127.0.0.1', 'localhost', $addr);
    dbDeviceUpdate($id, null, $host);
    assertSame(0, getTasmotaScan($host, 'admin', ''));
    $file = tb_backup_file($id);
    assertSame('.zip', substr($file, -4), 'no scripts in the backup');
    assertTrue(restoreTasmotaBackup($host, 'admin', '', $file), 'restore');
    assertTrue(sendDeviceCommand($host, 'admin', '', 'Power'), 'command');
});

test('a port is not part of the referer', function () {
    global $addr;
    $id = tb_device(array('names' => array('kitchen', '127.0.0.1')));
    assertTrue(strpos($addr, '127.0.0.1:') === 0, $addr);
    tb_backup_file($id);
});

test('a name nobody can resolve is the referer as it was typed', function () {
    assertSame('http://nowhere.invalid', tbOrigin('nowhere.invalid'));
});

test('a device listed by its own hostname is asked without DNS', function () {
    // What DNS has for the name is not the address the device knows.
    global $addr;
    $id = tb_device(array('names' => array('localhost', '192.0.2.5'),
        'hostname' => 'localhost'));
    $host = str_replace('127.0.0.1', 'localhost', $addr);
    dbDeviceUpdate($id, null, $host, null, null, null, null, 'localhost');
    assertSame('http://localhost', tbOrigin($host));
    tb_backup_file($id);
    dbDeviceUpdate($id, null, null, null, null, null, null, 'kitchen-1234');
    assertSame('http://127.0.0.1', tbOrigin($host), 'another hostname');
    dbDeviceUpdate($id, null, 'Kitchen-1234');
    assertSame('http://Kitchen-1234', tbOrigin('Kitchen-1234'));
});

test('an IPv6 address is sent as the hostname of its device', function () {
    tb_reset_devices();
    dbDeviceAdd('Lamp', '2001:db8::10', '1', '', '02:00:00:00:00:10', 0,
        'kitchen-1234');
    dbDeviceAdd('Other', 'fe80::10%eth0', '1', '', '02:00:00:00:00:11', 0,
        'hall-1234');
    assertSame('http://kitchen-1234', tbOrigin(tbUrlHost('2001:db8::10')));
    assertSame('http://hall-1234', tbOrigin(tbUrlHost('fe80::10%eth0')));
});

test('an IPv6 address stays when no usable hostname is known', function () {
    tb_reset_devices();
    assertSame('http://[2001:db8::10]', tbOrigin('[2001:db8::10]'));
    dbDeviceAdd('Lamp', '2001:db8::10', '1', '', '02:00:00:00:00:10', 0,
        "x\r\nX-Other: 1");
    assertSame('http://[2001:db8::10]', tbOrigin('[2001:db8::10]'));
});

// ---- the links to the pages of a device -------------------------------

test('a backup notes whether links to a Tasmota may open its console',
function () {
    $id = tb_device();
    foreach (array(array(0, '0'), array(1, '1'), array(0, '0'),
            array(null, '')) as $i => list($says, $stored)) {
        tb_stub_set(array('mac' => '02:00:00:00:00:01', 'http_api' => $says));
        tb_backup_file($id);
        assertSame($stored, (string)dbDeviceId($id)['http_api'], 'step '.$i);
    }
    assertSame(null, dbDeviceId($id)['http_api']);
    // The column of mysql has no room for this number.
    tb_stub_set(array('mac' => '02:00:00:00:00:01',
        'http_api' => 99999999999));
    tb_backup_file($id);
    assertSame('1', (string)dbDeviceId($id)['http_api']);
});

test('every link to a Tasmota 15.5.0 opens', function () {
    global $addr;
    $id = tb_device(array('fw' => '15', 'http_api' => 0,
        'names' => array('kitchen', '127.0.0.1')));
    tb_backup_file($id);
    foreach (array('index.php', 'listbackups.php?id='.$id) as $page) {
        preg_match_all('#href="(http://'.$addr.'/[^"]*)"#', tb_web($page), $m);
        assertTrue(count($m[1]) > 0, 'no link on '.$page);
        foreach (array_unique($m[1]) as $url) {
            // Like a browser that comes from our pages, without a referer.
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_exec($ch);
            assertSame(200, curl_getinfo($ch, CURLINFO_HTTP_CODE), $url);
            unset($ch);
        }
    }
});

test('console and upgrade stay in the menu until the device says no',
function () {
    $links = function ($api, $type = 0) {
        return count(tbDeviceLinks(array('ip' => '192.0.2.5',
            'type' => $type, 'http_api' => $api)));
    };
    assertSame(3, $links(null), 'not known');
    assertSame(3, $links(1), 'allowed');
    assertSame(1, $links(0), 'refused');
    assertSame(1, $links('0'), 'refused, php 8.0 reads a text');
    assertSame(3, $links(0, 2), 'an OpenBeken');
});

test('an old list gets the new column, with nothing known in it', function () {
    global $db_handle;
    $id = tb_device();
    $db_handle->exec('alter table devices drop column http_api');
    dbSettingsUpdate('schema_version', 5);
    dbMigrate();
    $d = dbDeviceId($id);
    assertTrue(array_key_exists('http_api', $d), 'no column');
    assertSame(null, $d['http_api']);
    dbMigrate(true); // safe to run again
});

// ---- OpenBeken --------------------------------------------------------

test('the startup command of an OpenBeken comes back letter by letter',
function () {
    global $addr, $few;
    foreach (array(
            'SendGet http://192.0.2.5/x?a=1&b=2+3',
            'backlog echo "a\\\\b" 100%25 #1; echo '."K\u{fc}che\nstartDriver NTP",
            str_repeat('AddChannel 1 0; ', 20)) as $command) {
        $state = tb_obk();
        assertTrue(restoreTasmotaBackup($addr, 'admin', '',
            tb_obk_backup(array('startcmd' => $command), $few), 2));
        assertSame($command,
            json_decode(file_get_contents($state), true)['startcmd']);
    }
});

test('a restore sends the command, then the pins, then a reboot',
function () {
    // All that a backup of 1.08 and 1.09 has.
    global $addr, $few;
    $state = tb_obk();
    assertTrue(restoreTasmotaBackup($addr, 'admin', '',
        tb_obk_backup(array('startcmd' => 'echo 1'), $few), 2));
    assertSame(array('GET /startup_command', 'POST /api/pins',
        'POST /api/reboot'), tb_paths());
    $has = json_decode(file_get_contents($state), true);
    assertSame($few, array_intersect_key($has, $few));
});

test('no startup command in the backup clears the one of the device',
function () {
    global $addr, $few;
    $state = tb_obk(array(), array('startcmd' => 'echo old'));
    assertTrue(restoreTasmotaBackup($addr, 'admin', '',
        tb_obk_backup(array('startcmd' => ''), $few), 2));
    assertSame('', json_decode(file_get_contents($state), true)['startcmd']);
});

test('a backup that does not know the startup command leaves it alone',
function () {
    global $addr;
    $state = tb_obk(array('obk_old' => true, 'obk_mac' => '02:00:00:00:00:02'),
        array('startcmd' => 'echo kept'));
    $file = tb_backup_file((int)dbDevices()[0]['id']);
    tb_stub_clear_requests();
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', $file, 2));
    assertSame('echo kept',
        json_decode(file_get_contents($state), true)['startcmd']);
    assertSame(array('POST /api/pins', 'POST /api/reboot'), tb_paths());
});

test('an OpenBeken with 64 pins takes a restore', function () {
    global $addr;
    $pins = array('roles' => range(0, 63), 'channels' => range(63, 0));
    $state = tb_obk();
    assertTrue(restoreTasmotaBackup($addr, 'admin', '',
        tb_obk_backup(array('startcmd' => ''), $pins), 2));
    $has = json_decode(file_get_contents($state), true);
    assertSame($pins['roles'], $has['roles']);
    assertSame($pins['channels'], $has['channels']);
});

test('a startup command that may not arrive whole is read back once',
function () {
    global $addr, $few;
    foreach (array(511 => false, 512 => true, 1440 => true) as $size => $asks) {
        tb_obk();
        assertTrue(restoreTasmotaBackup($addr, 'admin', '', tb_obk_backup(
            array('startcmd' => str_repeat('a', $size)), $few), 2));
        assertSame(array_merge(array('GET /startup_command'), $asks
            ? array('GET /api/info') : array(), array('POST /api/pins',
            'POST /api/reboot')), tb_paths(), $size.' characters');
    }
    // 500 characters, but more than one packet.
    tb_obk();
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', tb_obk_backup(
        array('startcmd' => str_repeat(';', 500)), $few), 2));
    assertTrue(in_array('GET /api/info', tb_paths()));
});

test('a startup command that the device cuts leaves its pins alone',
function () {
    global $addr, $few;
    foreach (array(800, 1440) as $size) {
        $state = tb_obk(array('obk_command_size' => 512));
        assertFalse(restoreTasmotaBackup($addr, 'admin', '', tb_obk_backup(
            array('startcmd' => str_repeat('a', $size)), $few), 2),
            $size.' characters');
        assertSame(array('GET /startup_command', 'GET /api/info'), tb_paths());
        assertFalse(isset(json_decode(file_get_contents($state),
            true)['roles']));
    }
});

test('the page says that an OpenBeken reboots after a restore', function () {
    global $addr;
    tb_obk(array('obk_mac' => '02:00:00:00:00:02'));
    $id = (int)dbDevices()[0]['id'];
    tb_backup_file($id);
    assertSame('good: Restore sent to '.$addr.', the device reboots to '.
        'apply it', tb_note_kind(tb_web('listbackups.php', array(
        'task' => 'restorebackup', 'id' => $id,
        'backupid' => dbBackupList($id)[0]['id']))));
});

test('a backup of an OpenBeken asks for /api/info once', function () {
    tb_obk(array('obk_mac' => '02:00:00:00:00:02'));
    tb_backup_file((int)dbDevices()[0]['id']);
    assertSame(array('GET /api/info', 'GET /api/lfs/', 'GET /api/pins',
        'GET /api/channelTypes'), tb_paths());
});

test('the debug log does not repeat the startup command', function () {
    global $addr, $few, $settings;
    $log = TB_TMP.'/command.log';
    $old = ini_set('error_log', $log);
    $settings['debug'] = 'Y';
    tb_obk();
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', tb_obk_backup(
        array('startcmd' => 'WebPassword hunter2'), $few), 2));
    unset($settings['debug']);
    ini_set('error_log', $old);
    $said = file_get_contents($log);
    assertTrue(strpos($said, '/startup_command') !== false, $said);
    assertFalse(strpos($said, 'hunter2'), $said);
});

test('a quote in the startup command does not fail the backup', function () {
    // It is sent without an escape up to 1.18.10.
    $command = 'addEventHandler OnClick 8 publish "hall lamp" 1';
    tb_obk(array('obk_unescaped' => true, 'obk_startcmd' => $command,
        'obk_mac' => '02:00:00:00:00:02'));
    $file = tb_backup_file((int)dbDevices()[0]['id']);
    assertSame($command, json_decode(file_get_contents($file),
        true)['info']['startcmd']);
});

test('backslashes and tabs in the startup command come back', function () {
    // The device escapes neither, and up to 1.18.10 no line break too.
    global $addr;
    foreach (array(
            array('obk_escaped', 'publish x "{\\"a\\":1,\\"b\\":[2]}" 1'),
            array('obk_escaped', 'echo C:\\temp\\\\ \\\\"x" \\u12'),
            array('obk_escaped', "echo 1\techo 2\r\necho \"3\" 1"),
            array('obk_unescaped', 'echo "a" C:\\temp \\d 1'),
            array('obk_unescaped', "echo 1\necho 2\techo 3")) as $i =>
            list($how, $command)) {
        $state = tb_obk(array($how => true, 'obk_startcmd' => $command,
            'obk_mac' => '02:00:00:00:00:02'));
        $file = tb_backup_file((int)dbDevices()[0]['id']);
        assertSame($command, json_decode(file_get_contents($file),
            true)['info']['startcmd'], 'command '.$i);
        assertTrue(restoreTasmotaBackup($addr, 'admin', '', $file, 2));
        assertSame($command,
            json_decode(file_get_contents($state), true)['startcmd']);
    }
});

test('an OpenBeken without files gives a json with its channel types',
function () {
    $types = array_fill(0, 64, 0);
    $types[3] = 12;
    // No file system, one that is empty, and a build without the code.
    foreach (array(null, array(), false) as $files) {
        tb_obk(array('obk_mac' => '02:00:00:00:00:02', 'obk_types' => $types,
            'obk_files' => $files));
        $file = tb_backup_file((int)dbDevices()[0]['id']);
        assertSame('.json', substr($file, -5));
        $has = json_decode(file_get_contents($file), true);
        assertSame(array('info', 'pins', 'channelTypes'), array_keys($has));
        assertSame($types, $has['channelTypes']);
    }
});

test('the files of an OpenBeken come back, in folders and compressed too',
function () {
    global $addr;
    // The device marks a .gz as compressed, it must not be unpacked.
    $files = array('autoexec.bat' => "echo 1\nstartDriver NTP\n",
        'app.js.gz' => 'as it is', 'my%20page.html' => '<b>1</b>',
        'sub/deep.txt' => "a\0b", 'empty.txt' => '');
    $state = tb_obk(array('obk_mac' => '02:00:00:00:00:02',
        'obk_files' => $files));
    $file = tb_backup_file((int)dbDevices()[0]['id']);
    assertSame('.zip', substr($file, -4));
    $has = tb_unzip($file);
    assertSame(array('info', 'pins', 'channelTypes'),
        array_keys(json_decode($has['backup.json'], true)));
    foreach ($files as $name => $content)
        assertSame($content, $has['files/'.$name], $name);
    assertCount(count($files) + 1, $has);

    assertTrue(restoreTasmotaBackup($addr, 'admin', '', $file, 2));
    assertEquals($files, json_decode(file_get_contents($state),
        true)['files']);
});

test('a restore of an OpenBeken sends everything in an order that works',
function () {
    global $addr;
    tb_obk(array('obk_mac' => '02:00:00:00:00:02',
        'obk_files' => array('a.bat' => '1', 'sub/b.txt' => '22')));
    $file = tb_backup_file((int)dbDevices()[0]['id']);
    tb_stub_clear_requests();
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', $file, 2));
    assertSame(array('POST /api/lfs/a.bat', 'POST /api/lfs/sub/b.txt',
        'GET /startup_command', 'POST /api/pins', 'POST /api/channelTypes',
        'GET /cm', 'POST /api/reboot'), tb_paths());
});

test('files in folders of folders come back to a new OpenBeken', function () {
    global $addr;
    $files = array('a/b/c.txt' => '1', 'a/b/d.txt' => '2',
        'a/b/f/g.txt' => '4');
    // Without the last two nothing makes a file system before lfs_mkdir.
    foreach (array($files, $files + array('a/e.txt' => '3',
            'a"b.txt' => '5')) as $files) {
        $conf = array('obk_mac' => '02:00:00:00:00:02',
            'obk_files' => $files);
        tb_obk($conf);
        $file = tb_backup_file((int)dbDevices()[0]['id']);
        $state = tb_obk($conf + array('obk_folders' => true));
        assertTrue(restoreTasmotaBackup($addr, 'admin', '', $file, 2),
            count($files).' files');
        assertEquals($files, json_decode(file_get_contents($state),
            true)['files']);
        $made = preg_grep('/lfs_mkdir/', tb_stub_requests());
        assertCount(2, $made, 'requests for folders');
        assertSame(3, substr_count(implode($made), 'lfs_mkdir'),
            'a, a/b and a/b/f, each once');
    }
});

test('the name of a folder cannot add a command', function () {
    global $addr, $few;
    tb_obk(array('obk_folders' => true));
    assertFalse(restoreTasmotaBackup($addr, 'admin', '', tb_zip('odd.zip',
        array('backup.json' => json_encode(array('pins' => $few)),
        'files/a;reboot/b/c.txt' => '1')), 2));
    assertSame(array('POST /api/lfs/a;reboot/b/c.txt'), tb_paths());
});

test('an OpenBeken that is full ends the restore at once', function () {
    global $addr;
    $conf = array('obk_mac' => '02:00:00:00:00:02',
        'obk_files' => array('a.bat' => '1234567890', 'b.bat' => '1'));
    tb_obk($conf);
    $file = tb_backup_file((int)dbDevices()[0]['id']);
    tb_obk($conf + array('obk_room' => 4));
    assertFalse(restoreTasmotaBackup($addr, 'admin', '', $file, 2));
    assertSame(array('POST /api/lfs/a.bat'), tb_paths());
});

test('a file of an OpenBeken that arrives in part fails the backup',
function () {
    global $addr;
    tb_obk(array('obk_mac' => '02:00:00:00:00:02', 'obk_cut' => true,
        'obk_files' => array('a.bat' => '1234567890')));
    $d = dbDevices()[0];
    $before = glob(TB_TMP.'/data/backups/*/*');
    assertTrue(strpos(tb_said(function () use ($d, $addr) {
        assertTrue(backupSingle($d['id'], $d['name'], $addr, 'admin', '', 2));
    }), 'could not read a.bat') !== false, 'the log does not say why');
    assertCount(0, dbBackupList($d['id']));
    assertSame($before, glob(TB_TMP.'/data/backups/*/*'), 'half a backup');
});

test('an OpenBeken that fails at files and types is backed up without them',
function () {
    foreach (array('obk_odd' => 500, 'obk_old' => true) as $how => $value) {
        tb_obk(array('obk_mac' => '02:00:00:00:00:02', $how => $value));
        $said = tb_said(function () use (&$file) {
            $file = tb_backup_file((int)dbDevices()[0]['id']);
        });
        assertSame(array('info', 'pins'),
            array_keys(json_decode(file_get_contents($file), true)));
        // An old firmware has neither, that is not worth a line.
        assertSame($how === 'obk_odd',
            strpos($said, 'channel types cannot be read') !== false, $said);
        assertSame($how === 'obk_odd', strpos($said,
            'cannot be read to its end') !== false, $said);
    }
});

test('an answer that breaks off fails the backup', function () {
    global $addr;
    foreach (array('/api/channelTypes', '/api/lfs/', '/api/lfs/sub')
            as $path) {
        tb_obk(array('obk_mac' => '02:00:00:00:00:02', 'break_off' => $path,
            'obk_files' => array('sub/a.bat' => '1')));
        $d = dbDevices()[0];
        assertTrue(backupSingle($d['id'], $d['name'], $addr, 'admin', '', 2),
            $path);
        assertCount(0, dbBackupList($d['id']));
    }
    $id = tb_wled(array('break_off' => '/edit'));
    assertTrue(backupSingle($id, 'Strip', $addr, 'admin', '', 1), '/edit');
    assertCount(0, dbBackupList($id));
});

test('the log says when the file list of a Tasmota did not arrive', function () {
    // A long list on a card can take longer than we wait, each time.
    $id = tb_device(array('ufs' => true, 'break_off' => '/ufsd'));
    $said = tb_said(function () use ($id, &$file) {
        $file = tb_backup_file($id);
    });
    assertSame('.dmp', substr($file, -4));
    assertTrue(strpos($said, 'its list of files did not arrive') !== false,
        $said);
});

test('a folder that cannot be read to its end does not stop the backup',
function () {
    // An error at the end of a list, and a name that is not UTF-8.
    tb_obk(array('obk_mac' => '02:00:00:00:00:02',
        'obk_files' => array('a.bat' => '1'), 'obk_lists' => array(
        '' => base64_encode('{"dir":"","content":[{"name":"a.bat","type":1,'.
            '"size":1},{"name":"sub","type":2,"size":0},{"error":-5}]}'),
        'sub' => base64_encode('{"dir":"sub","content":[{"name":"K'."\xfc".
            'che","type":1,"size":1}]}'))));
    $said = tb_said(function () use (&$has) {
        $has = tb_unzip(tb_backup_file((int)dbDevices()[0]['id']));
    });
    assertSame(array('backup.json', 'files/a.bat'), array_keys($has));
    assertTrue(strpos($said, 'in 2 folder(s) cannot be read') !== false,
        $said);
});

test('an OpenBeken with a list that never ends is backed up without files',
function () {
    $list = array('content' => array(
        array('name' => 'd', 'type' => 2, 'size' => 0),
        array('name' => 'e', 'type' => 2, 'size' => 0)));
    tb_obk(array('obk_mac' => '02:00:00:00:00:02', 'obk_files' => array(),
        'obk_lists' => array('*' => base64_encode(json_encode($list)))));
    $said = tb_said(function () use (&$file) {
        $file = tb_backup_file((int)dbDevices()[0]['id']);
    });
    assertSame('.json', substr($file, -5));
    assertTrue(strpos($said, 'more than 1000 files') !== false, $said);
    // It does not push out the last one that has files.
    $d = dbDevices()[0];
    foreach (array('*' => 1, '' => 1, 'none' => 0) as $where => $keeps) {
        tb_obk(array('obk_mac' => '02:00:00:00:00:02', 'obk_files' => array(),
            'obk_lists' => $where === 'none' ? array() : array($where =>
            base64_encode($where === '' ? '{"dir":"","content":[{"error":-5}]}'
            : json_encode($list)))));
        $d = dbDevices()[0];
        $zip = TB_TMP.'/data/backups/obk.zip';
        file_put_contents($zip, 'x');
        dbNewBackup($d['id'], 'obk', '1', '2026-01-01 00:00:00', 1, $zip, '', 2);
        assertFalse(backupSingle($d['id'], $d['name'], $d['ip'], 'admin', '', 2,
            $other, $info));
        assertSame($keeps, (int)($info['full'] > 0), $where);
    }
    assertTrue(count(tb_paths()) < 510, count(tb_paths()).' requests');
});

test('a file that no request can name is left out and the backup is good',
function () {
    tb_obk(array('obk_mac' => '02:00:00:00:00:02', 'obk_files' => array(
        'a.bat' => '1', 'my notes.txt' => '2', 'what?.txt' => '3',
        '..\\..\\x.bat' => '4')));
    $said = tb_said(function () use (&$has) {
        $has = tb_unzip(tb_backup_file((int)dbDevices()[0]['id']));
    });
    assertSame(array('backup.json', 'files/a.bat'), array_keys($has));
    assertSame(1, substr_count($said, "\n"), $said);
    assertTrue(strpos($said, '3 file(s)') !== false &&
        strpos($said, 'my notes.txt') !== false, $said);
});

test('the short name, the flags and the channel types come back',
function () {
    global $addr;
    // Bit 31 makes the number negative on the device.
    $state = tb_obk(array('obk_mac' => '02:00:00:00:00:02',
        'obk_shortname' => 'obk hall', 'obk_flags' => '-2147482616',
        'obk_types' => range(0, 63)));
    $file = tb_backup_file((int)dbDevices()[0]['id']);
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', $file, 2));
    $has = json_decode(file_get_contents($state), true);
    assertSame('obk hall', $has['shortName']);
    assertCount(32, $has['flags']);
    assertSame(array(3, 10, 31), array_keys($has['flags'], 1, true));
    assertSame(range(0, 63), $has['types']);
});

test('the settings of an OpenBeken fit one packet and one command',
function () {
    $info = array('shortName' => str_repeat('x', 31), 'flags' => '-1');
    assertTrue(strlen(rawurlencode(openBekenSettings($info))) < 800);
    foreach (array('a;reboot', 'a"b', '$IP', '') as $name)
        assertSame('', openBekenSettings(array('shortName' => $name)), $name);
    assertSame('backlog ShortName "a"',
        openBekenSettings(array('shortName' => 'a')), 'no flags known');
});

test('an OpenBeken too old for channel types takes a restore', function () {
    global $addr, $few;
    tb_obk(array('obk_old' => true));
    $file = TB_TMP.'/data/backups/newer.json';
    file_put_contents($file, json_encode(array('info' => array(
        'startcmd' => '', 'flags' => '1', 'shortName' => 'a'),
        'pins' => $few, 'channelTypes' => array(1, 2))));
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', $file, 2));
    assertTrue(in_array('POST /api/reboot', tb_paths()));
});

test('the version of an OpenBeken is its number and its chip', function () {
    global $addr;
    foreach (array('Built on Dec 24 2026 09:45:39 version 1.18.331'
                => '1.18.331(BK7231T)',
            'Build on Jan  2 2023 10:00:00 version 1.14.25'
                => '1.14.25(BK7231T)',
            'something else' => 'something else') as $build => $version) {
        tb_obk(array('obk_mac' => '02:00:00:00:00:02', 'obk_build' => $build));
        $id = (int)dbDevices()[0]['id'];
        $file = tb_backup_file($id);
        assertSame($version, dbDeviceId($id)['version']);
        assertTrue(strpos($file, '-v'.str_replace(' ', '_', $version).
            '.json') !== false, $file);
        tb_reset_devices();
        addTasmotaDevice($addr, 'admin', '');
        assertSame($version, dbDevices()[0]['version'], 'when it is added');
    }
    assertSame(array('1.18.331', 'BK7231T'),
        tbVersionParts('1.18.331(BK7231T)'));
});

// ---- scripts and uploads of a Tasmota ---------------------------------

test('a script with a space in its name is backed up and restored',
function () {
    global $addr;
    $files = array('/my script.be' => "print(1)\n",
        "/K\u{fc}che+1.be" => "print(2)\n");
    $id = tb_device(array('ufs' => true, 'ufs_escape' => true,
        'ufs_files' => $files));
    $file = tb_backup_file($id);
    tb_stub_clear_uploaded_files();
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', $file));
    $got = array();
    foreach (tb_stub_uploaded_files() as $name => $content)
        $got['/'.rawurldecode($name)] = $content;
    assertSame($files, $got);
});

test('the files that belong to the setup of a Tasmota32 are backed up',
function () {
    $yes = array('autoexec.be', 'lib.bec', 'clock.tapp', 'autoexec.bat',
        'config.sys', 'display.ini', 'display.bat', 'sml_meter.def',
        'modbus.json', 'pages.jsonl', '_persist.json', '_matter_device.json',
        '_matter_fabrics.json');
    $no = array('log01', 'tlskey', '.drvset001', 'photo.jpg', 'my.bat',
        'extensions.jsonl', '.extensions/Leds_Panel.tapp');
    $files = array();
    foreach (array_merge($no, $yes) as $name)
        $files['/'.$name] = 'x';
    $id = tb_device(array('ufs' => true, 'ufs_escape' => true,
        'ufs_files' => $files));
    $got = array_keys(tb_unzip(tb_backup_file($id)));
    assertSame('config.dmp', array_shift($got));
    assertSame(array_map(function ($n) { return 'files/'.$n; }, $yes), $got);
});

test('files in folders of a Tasmota are neither backed up nor restored',
function () {
    // An upload goes to /, there /old/autoexec.be would replace this one.
    global $addr;
    $id = tb_device(array('ufs' => true, 'ufs_files' => array(
        '/autoexec.be' => 'new', '/old/autoexec.be' => 'old',
        '/..\\..\\x.be' => 'up', '/old/notes.txt' => 'x')));
    $said = tb_said(function () use ($id, &$file) {
        $file = tb_backup_file($id);
    });
    $has = tb_unzip($file);
    assertSame(array('config.dmp', 'files/autoexec.be'), array_keys($has));
    assertSame('new', $has['files/autoexec.be']);
    assertTrue(strpos($said, '2 file(s) in folders') !== false, $said);

    tb_stub_clear_uploaded_files();
    $said = tb_said(function () use ($addr) {
        assertTrue(restoreTasmotaBackup($addr, 'admin', '', tb_zip('in.zip',
            array('config.dmp' => 'dump', 'files/' => '',
            'files/autoexec.be' => 'new', 'files/old/' => '',
            'files/old/autoexec.be' => 'old'))));
    });
    assertSame(array('autoexec.be' => 'new'), tb_stub_uploaded_files());
    assertTrue(strpos($said, '1 file(s) in folders') !== false, $said);
});

test('a Tasmota from 9.3.0 to 13.3.0 takes a restore with files', function () {
    global $addr;
    $file = tb_zip('old-fs.zip', array('config.dmp' => 'dump',
        'files/autoexec.bat' => '1', 'files/a.be' => '2'));
    tb_device(array('ufs' => true, 'ufsu_303' => true));
    tb_stub_clear_uploaded_files();
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', $file));
    assertSame(array('autoexec.bat' => '1', 'a.be' => '2'),
        tb_stub_uploaded_files());
    // It says that there was no room when the config comes.
    tb_device(array('ufs' => true, 'ufsu_303' => true, 'ufsu_reject' => true));
    assertFalse(restoreTasmotaBackup($addr, 'admin', '', $file));
});

test('the restart does not write old values over _persist.json', function () {
    global $addr;
    tb_device(array('ufs' => true, 'ufs_memory' => '{"n":5}'));
    tb_stub_clear_uploaded_files();
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', tb_zip('persist.zip',
        array('config.dmp' => 'dump', 'files/_persist.json' => '{"n":42}',
        'files/a.be' => '1'))));
    assertSame('{"n":42}', tb_stub_uploaded_files()['_persist.json']);
    assertSame(array('GET /ufsd', 'POST /ufsu', 'GET /cm', 'POST /ufsu',
        'GET /rs', 'POST /u2'), tb_paths());
});

test('backups of a Tasmota as 1.09 made them restore', function () {
    global $addr;
    file_put_contents(TB_TMP.'/a.dmp', 'dump');
    foreach (array(TB_TMP.'/a.dmp', tb_zip('old.zip', array(
            'config.dmp' => 'dump', 'files/autoexec.be' => '1'))) as $file) {
        tb_device(array('ufs' => true));
        tb_stub_clear_uploaded_files();
        assertTrue(restoreTasmotaBackup($addr, 'admin', '', $file), $file);
        assertSame('POST /u2', tb_paths()[count(tb_paths()) - 1]);
    }
    assertSame(array('autoexec.be' => '1'), tb_stub_uploaded_files());
});

test('scripts go to / when somebody had opened a folder on the device',
function () {
    global $addr;
    tb_device(array('ufs' => true, 'ufs_path' => '/old'));
    tb_stub_clear_uploaded_files();
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', tb_zip('folder.zip',
        array('config.dmp' => 'dump', 'files/a.be' => '1',
            'files/b.be' => '2'))));
    assertSame(array('a.be', 'b.be'), array_keys(tb_stub_uploaded_files()));
    assertSame(array('GET /ufsd', 'POST /ufsu', 'POST /ufsu', 'GET /rs',
        'POST /u2'), tb_paths());
});

test('a config that the device rejects is a failure in any language',
function () {
    global $addr;
    foreach (array('en', 'de') as $lang) {
        tb_device(array('upload_page' => $lang, 'u2_reject' => true));
        file_put_contents(TB_TMP.'/a.dmp', 'dump');
        assertFalse(restoreTasmotaBackup($addr, 'admin', '',
            TB_TMP.'/a.dmp'), $lang);
        tb_device(array('upload_page' => $lang, 'ufs' => true));
        assertTrue(restoreTasmotaBackup($addr, 'admin', '',
            tb_zip('taken.zip', array('config.dmp' => 'dump',
            'files/a.be' => '1'))), $lang.', taken');
    }
});

test('a script without room on the device ends the restore', function () {
    global $addr;
    foreach (array('en', 'de') as $lang) {
        tb_device(array('ufs' => true, 'upload_page' => $lang,
            'ufsu_reject' => true));
        assertFalse(restoreTasmotaBackup($addr, 'admin', '',
            tb_zip('full.zip', array('config.dmp' => 'dump',
            'files/a.be' => '1'))), $lang);
        assertFalse(in_array('POST /u2', tb_paths()), 'it got the config');
    }
});

test('the upload pages of Tasmota 5 are read right', function () {
    // src: sonoff/webserver.ino:1132 and :1154 @v5.0.0, :1179 and :1198
    //      @v5.10.0
    $restart = '<br/><div style=\'text-align:center;\'>Device will restart '.
        'in a few seconds</div><br/>';
    foreach (array('green\'>successful</font></b><br/><br/>Device will '.
            'restart in a few seconds' => false,
            'red\'>failed</font></b><br/><br/>Invalid configuration file'
                => true,
            'green\'>erfolgreich</font></b><br/>'.$restart => false,
            'red\'>fehlgeschlagen</font></b><br/><br/>Datei ung&uuml;ltig'
                => true) as $page => $rejected)
        assertSame($rejected, tbUploadRejected('<div><b>Upload <font color=\''.
            $page.'</div><br/>'), $page);
});

// ---- MQTT and WLED ----------------------------------------------------

test('a Tasmota with only a cable is found over MQTT', function () {
    global $settings;
    $settings['mqtt_public_ip'] = 'Y';
    $status = array();
    $found = mqttDeviceIdentity(array('status5' => json_encode(array(
        'StatusNET' => array('Hostname' => 'hall-1', 'IPAddress' => '0.0.0.0',
            'Mac' => '02:00:00:00:00:03', 'Ethernet' => array(
            'Hostname' => 'hall-eth', 'IPAddress' => '192.0.2.7',
            'Mac' => '02:00:00:00:00:04'))))), 'hall', $status);
    unset($settings['mqtt_public_ip']);
    assertSame(array('ip' => '192.0.2.7', 'mac' => '02:00:00:00:00:03'),
        $found);
});

test('a WLED 16.1.0 listed by a public name takes a restore', function () {
    global $addr;
    tb_device(array('kind' => 'wled', 'wled_csrf' => true), 1);
    tb_stub_clear_uploaded_files();
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', tb_zip(
        'aabb-v16.1.0.zip', array('cfg.json' => '{}',
        'presets.json' => '{}')), 1));
    assertSame(array('/presets.json', '/cfg.json'),
        array_keys(tb_stub_uploaded_files()));
});

test('the maps, palettes and remotes of a WLED are in its backup',
function () {
    $yes = array('ledmap.json', 'ledmap12.json', '2d-gaps.json',
        'palette0.json', 'palette10.json', 'ir.json', 'remote.json',
        'remote433.json');
    $no = array('logo.gif', 'bkp.cfg.json', 'rst.cfg.json', 'tmp.json',
        'index.htm', 'myledmap.json');
    $id = tb_wled(array('wled_files' => array_fill_keys(
        array_merge($no, $yes), '{"n":1}')));
    $has = tb_unzip(tb_backup_file($id));
    assertSame(array_merge(array('cfg.json', 'presets.json'), $yes),
        array_keys($has));
    assertSame('{"n":1}', $has['ledmap12.json']);
});

test('they go back before cfg.json', function () {
    global $addr;
    tb_wled();
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', tb_zip(
        'aabb-v16.0.1.zip', array('cfg.json' => '{}', 'presets.json' => '{}',
        'ledmap.json' => '{"map":[1]}', 'palette0.json' => '{}')), 1));
    assertSame(array('/presets.json' => '{}', '/ledmap.json' => '{"map":[1]}',
        '/palette0.json' => '{}', '/cfg.json' => '{}'),
        tb_stub_uploaded_files());
});

test('a WLED without room for cfg.json keeps the one it has', function () {
    global $addr;
    // Up to 0.15 it does not count what was uploaded since its start.
    foreach (array('16.0.1' => false, '0.15.5' => true) as $ver => $stale) {
        foreach (array(50000 => false, 60000 => true) as $room => $fits) {
            tb_wled(array('wled_room' => $room, 'wled_stale' => $stale),
                array('ver' => $ver));
            $said = tb_said(function () use ($addr, $fits, $ver) {
                assertSame($fits, restoreTasmotaBackup($addr, 'admin', '',
                    tb_zip('aabb-v'.$ver.'.zip', array(
                    'cfg.json' => str_repeat('c', 3000),
                    'ledmap.json' => str_repeat('m', 42000))), 1), $ver);
            });
            $what = $ver.' with '.$room;
            assertSame($fits, isset(tb_stub_uploaded_files()['/cfg.json']),
                $what);
            assertSame(!$fits, strpos($said, 'no room for cfg.json') !== false,
                $what);
            assertSame(array_merge(array('POST /upload', 'GET /json'), $fits
                ? array('POST /upload') : array()), tb_paths(), $what);
        }
    }
});

test('a WLED that only gets its presets is not asked for its room',
function () {
    global $addr;
    tb_wled(array('wled_room' => 100));
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', tb_zip(
        'aabb-v16.0.1.zip', array('cfg.json' => '{}',
        'presets.json' => '{}')), 1));
    assertSame(array('POST /upload', 'POST /upload'), tb_paths());
});

test('a WLED without such files gets one request more', function () {
    $id = tb_wled(array('wled_files' => array()));
    tb_backup_file($id);
    assertSame(array('GET /json', 'GET /edit', 'GET /cfg.json',
        'GET /presets.json'), tb_paths());
});

test('a file that a WLED lists and does not send fails the backup',
function () {
    global $addr;
    $id = tb_wled(array('wled_files' => array('ledmap.json' => false)));
    assertTrue(backupSingle($id, 'Strip', $addr, 'admin', '', 1));
    assertCount(0, dbBackupList($id));
});

test('a file people wrote themselves need not be strict json', function () {
    $id = tb_wled(array('wled_files' => array(
        'ledmap.json' => '{"map":[1,2,],}')));
    assertSame('{"map":[1,2,],}',
        tb_unzip(tb_backup_file($id))['ledmap.json']);
});

test('a locked WLED still names its maps and palettes', function () {
    // Map 0 is always there, and palette 0 is a gap.
    $id = tb_wled(array('wled_pin' => '1234', 'wled_files' => array(
        'ledmap3.json' => '{"map":[1]}', 'palette1.json' => '{}')),
        array('maps' => array(array('id' => 0), array('id' => 3)),
        'cpalcount' => 2));
    $said = tb_said(function () use ($id) {
        assertSame(array('cfg.json', 'presets.json', 'ledmap3.json',
            'palette1.json'), array_keys(tb_unzip(tb_backup_file($id))));
    });
    assertTrue(strpos($said, 'itself, 2D gaps and remotes are not') !== false,
        $said);
    // Up to 0.13 it does not name the maps, and has no PIN but another lock.
    $id = tb_wled(array('wled_pin' => '1', 'wled_locked' => 500,
        'wled_files' => array()), array('ver' => '0.13.3'));
    $said = tb_said(function () use ($id) {
        tb_backup_file($id);
    });
    assertTrue(strpos($said, 'itself, LED maps, 2D gaps') !== false, $said);
});

test('the saved PIN opens a WLED once, for a backup and for a restore',
function () {
    global $addr;
    foreach (array('16.0.1' => 401, '0.14.0' => 500) as $ver => $locked) {
        $id = tb_wled(array('wled_pin' => '1234', 'wled_csrf' => true,
            'wled_locked' => $locked, 'wled_files' => array(
            'ir.json' => '{}')), array('ver' => $ver), '1234');
        assertFalse(backupSingle($id, 'Strip', $addr, 'admin', '1234', 1));
        $file = dbBackupList($id)[0]['filename'];
        assertTrue(isset(tb_unzip($file)['ir.json']), 'no list from '.$ver);
        assertSame(array('GET /json', 'GET /edit', 'POST /json', 'GET /edit',
            'GET /cfg.json', 'GET /presets.json', 'GET /ir.json',
            'GET /settings/lock'), tb_paths());
        assertFileMissing(TB_TMP.'/wled.open', $ver.' was left open');

        tb_stub_clear_requests();
        assertTrue(restoreTasmotaBackup($addr, 'admin', '1234', $file, 1),
            $ver);
        assertSame(array('POST /upload', 'POST /json', 'POST /upload',
            'POST /upload', 'GET /json', 'POST /upload'), tb_paths());
    }
});

test('only a WLED that the backup opened is locked after it', function () {
    global $addr;
    // Somebody else opened it, and the PIN here is wrong.
    foreach (array(array('1234', true), array('9999', false)) as
            list($pin, $open)) {
        $id = tb_wled(array('wled_pin' => '1234', 'wled_files' => array()),
            array(), $pin);
        if ($open)
            touch(TB_TMP.'/wled.open');
        assertFalse(backupSingle($id, 'Strip', $addr, 'admin', $pin, 1));
        assertFalse(in_array('GET /settings/lock', tb_paths()), $pin);
    }
    // A backup that fails locks it too.
    foreach (array(array('wled_files' => array('ir.json' => false)),
            array('wled_files' => array(), 'break_off' => '/edit'))
            as $i => $conf) {
        $id = tb_wled($conf + array('wled_pin' => '1234'), array(), '1234');
        assertTrue(backupSingle($id, 'Strip', $addr, 'admin', '1234', 1));
        assertSame('GET /settings/lock', tb_paths()[count(tb_paths()) - 1],
            'failure '.$i);
    }
});

test('a WLED somebody has opened is not locked by another password',
function () {
    global $addr;
    tb_wled(array('wled_pin' => '1234'));
    touch(TB_TMP.'/wled.open');
    assertTrue(restoreTasmotaBackup($addr, 'admin', '9999',
        tb_zip('aabb-v16.0.1.zip', array('cfg.json' => '{}')), 1));
    assertSame(array('POST /upload'), tb_paths());
});

test('a wrong PIN is tried once', function () {
    global $addr;
    tb_wled(array('wled_pin' => '1234'));
    assertFalse(restoreTasmotaBackup($addr, 'admin', '9999', tb_zip(
        'aabb-v16.0.1.zip', array('cfg.json' => '{}', 'ir.json' => '{}')), 1));
    assertSame(array('POST /upload', 'POST /json', 'POST /upload'),
        tb_paths());
});

test('the debug log says why a WLED can refuse an upload', function () {
    global $addr, $settings;
    $log = TB_TMP.'/refused.log';
    $old = ini_set('error_log', $log);
    $settings['debug'] = 'Y';
    foreach (array(401, 403, 500) as $status) {
        @unlink($log);
        tb_wled(array('upload_status' => $status));
        assertFalse(putWledFile($addr, 'admin', '', '/cfg.json', '{}'));
        assertTrue(strpos(file_get_contents($log), 'settings PIN') !== false,
            (string)$status);
    }
    unset($settings['debug']);
    ini_set('error_log', $old);
});

test('a password that cannot be a PIN is not sent as one', function () {
    global $addr;
    tb_wled(array('wled_pin' => '1234'));
    foreach (array('', '123', '12345', 'abcd', "1234\n") as $password) {
        assertFalse(restoreTasmotaBackup($addr, 'admin', $password,
            tb_zip('aabb-v16.0.1.zip', array('cfg.json' => '{}')), 1));
        assertFalse(in_array('POST /json', tb_paths()), $password);
    }
});

test('the page of a WLED asks for its settings PIN', function () {
    foreach (array(1 => 'Settings PIN', 0 => 'Password', 2 => 'Password')
            as $type => $label) {
        $html = tb_web('listbackups.php?id='.tb_device(array(), $type));
        assertTrue(strpos($html, '<span>'.$label.'</span>') !== false, $label);
        assertTrue(strpos($html, '<label class="f">'.$label.'<input') !==
            false, $label.' in the form');
    }
});

test('a scan keeps the saved PIN of a WLED', function () {
    global $addr;
    // Its page opens without the PIN, whatever password was sent.
    foreach (array('default', '', '9999') as $password) {
        foreach (array($addr, '127.0.0.1:1') as $ip) { // and at a new address
            $id = tb_wled(array('wled_pin' => '1234'), array(), '1234');
            dbDeviceUpdate($id, null, $ip, null, null, '02:00:00:00:00:05');
            addTasmotaDevice($addr, 'admin', $password, true, false, 1);
            assertSame('1234', dbDeviceId($id)['password']);
            assertSame($addr, dbDeviceId($id)['ip']);
        }
    }
    // One without a PIN takes the new one.
    $id = tb_wled(array(), array(), 'default');
    addTasmotaDevice($addr, 'admin', '9999', true, false, 1);
    assertSame('9999', dbDeviceId($id)['password']);
});

test('only four digits count as the saved PIN of a WLED', function () {
    foreach (array(array(1, 'default', false), array(1, '1234', true),
            array(0, 'default', true)) as list($type, $password, $saved)) {
        $id = tb_device(array(), $type);
        dbDeviceUpdate($id, null, null, null, $password);
        $html = tb_web('listbackups.php?id='.$id);
        $what = $type.' '.$password;
        assertSame($saved, strpos($html, '</span>Saved</div>') !== false,
            $what);
        assertSame($saved, strpos($html, 'data-saved') !== false,
            $what.' in the form');
    }
});

test('with device files off no device is asked for any', function () {
    global $settings;
    $settings['backup_berry'] = 'N';
    tb_backup_file(tb_wled(array('wled_files' => array(
        'ledmap.json' => '{}'))));
    assertFalse(in_array('GET /edit', tb_paths()));
    tb_backup_file(tb_device(array('ufs' => true)));
    assertFalse(in_array('GET /ufsd', tb_paths()));
    tb_obk(array('obk_mac' => '02:00:00:00:00:02',
        'obk_files' => array('a.bat' => '1')));
    $file = tb_backup_file((int)dbDevices()[0]['id']);
    assertFalse(in_array('GET /api/lfs/', tb_paths()));
    assertSame('.json', substr($file, -5));
    tb_forget('backup_berry');
    $html = tb_web('settings.php');
    assertTrue(strpos($html, 'Include device files') !== false);
    assertTrue(strpos($html, 'name="backup_berry" value="Y" checked') !==
        false, 'not on by itself');
});

test('the question before a restore warns of pins from before 9.1',
function () {
    global $db_handle;
    $id = tb_device();
    $backup = tb_old_backup($id, 1);
    foreach (array(array('9.0.0.2(tasmota)', '16.1.0(tasmota)', true),
            array('5.12.0', '17.0.0(tasmota32)', true),
            array('9.1.0(tasmota)', '16.1.0(tasmota)', false),
            array('15.5.0(tasmota)', '16.1.0(tasmota)', false),
            array('9.0.0.2(tasmota)', '16.0.0(tasmota)', false),
            array('Unknown', '16.1.0(tasmota)', false))
            as list($from, $to, $warns)) {
        $db_handle->prepare('update backups set version = ? where id = ?')
            ->execute(array($from, $backup));
        dbDeviceUpdate($id, null, null, $to);
        $buttons = tb_tags(tb_web('listbackups.php?id='.$id),
            array('data-task' => 'restorebackup'));
        assertCount(2, $buttons);
        foreach ($buttons as $b)
            assertSame($warns, strpos($b['data-text'], 'relays') !== false,
                $from.' to '.$to);
    }
});

test('a Tasmota updated since its last backup gets that question first',
function () {
    global $db_handle;
    $id = tb_device(array('version' => '16.1.0(tasmota)'));
    dbDeviceUpdate($id, null, null, '15.5.0(tasmota)');
    $backup = tb_old_backup($id, 1);
    $db_handle->prepare('update backups set version = ? where id = ?')
        ->execute(array('8.5.1(tasmota)', $backup));
    $post = array('task' => 'restorebackup', 'id' => $id,
        'backupid' => $backup);
    $html = tb_web('listbackups.php', $post);
    assertTrue(strpos(tb_note_kind($html), 'bad: This backup is from before '.
        'Tasmota 9.1.') === 0, tb_note_kind($html));
    assertTrue(strpos($html, 'Nothing was restored yet') !== false);
    assertSame(array('GET /cm'), tb_paths(), 'it was sent something');
    assertSame('16.1.0(tasmota)', dbDeviceId($id)['version']);
    foreach (tb_tags($html, array('data-task' => 'restorebackup')) as $b)
        assertTrue(strpos($b['data-text'], 'relays') !== false);

    assertSame('good: Restore sent', substr(tb_note_kind(tb_web(
        'listbackups.php', $post)), 0, 18));
    assertTrue(in_array('POST /u2', tb_paths()));
});

tb_test_exit();
