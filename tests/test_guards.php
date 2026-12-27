<?php
/*
 * What the app does not do: read without end, run twice, mix up two
 * devices, ask for what it knows, or hand out a saved password.
 */

require_once(__DIR__.'/regressions.php');

function tb_folder_files()
{
    return glob(TB_TMP.'/data/backups/*/*');
}

test('a device cannot fill the memory or the disk', function () {
    global $addr;
    foreach (array('/cm', '/dl') as $path) {
        $id = tb_device(array('bomb' => $path));
        $had = tb_folder_files();
        $before = memory_get_usage();
        memory_reset_peak_usage_if_possible();
        assertTrue(backupSingle($id, 'Lamp', $addr, 'admin', ''), $path);
        assertTrue(memory_get_peak_usage() - $before < 30 << 20, $path.
            ' took '.((memory_get_peak_usage() - $before) >> 20).' MB');
        assertSame($had, tb_folder_files(), $path.' was kept');
    }
    tb_device(array('bomb' => '/'));
    assertSame(array(), getTasmotaScanRange(array($addr), 'admin', ''));
    assertFalse(getTasmotaScan($addr, 'admin', ''));
});

function memory_reset_peak_usage_if_possible()
{
    if (function_exists('memory_reset_peak_usage')) // php 8.2
        memory_reset_peak_usage();
}

test('two runs over all devices do not overlap', function () {
    tb_device();
    $other = fopen(TB_TMP.'/data/backupall.lock', 'c');
    assertTrue(flock($other, LOCK_EX | LOCK_NB));
    assertSame('busy', backupAll());
    foreach (array(array('backupall.php', null),
            array('index.php', array('task' => 'backupall'))) as $p)
        assertTrue(strpos(tb_web($p[0], $p[1]),
            'All devices are already being backed up.') !== false, $p[0]);
    assertCount(0, tb_stub_requests());
    fclose($other);
    assertSame(array(0, 1, array()), backupAll());
    assertTrue(is_array(backupAll()), 'the lock was kept');
});

test('a device that was just backed up by hand is not done again',
function () {
    global $addr, $db_handle;
    tb_device();
    dbDeviceAdd('Second', $addr, '1', '', '');
    // The first backup of the run stands in for the one done by hand.
    $db_handle->exec("create trigger meanwhile after insert on backups begin
        update devices set lastbackup = '".date('Y-m-d H:i:s', time() + 60).
        "' where name = 'Second'; end");
    $result = backupAll();
    $db_handle->exec('drop trigger meanwhile');
    assertSame(1, $result[1]);
});

test('backupall.php only runs once in ten minutes', function () {
    // A device that fails stays due, and any web page can open this one.
    foreach (array(500 => '1 of 1 backups failed.',
            200 => '1 backup completed successfully!') as $dl => $says) {
        tb_device(array('dl' => $dl));
        tb_forget('page_run');
        assertTrue(strpos(tb_web('backupall.php'), $says) !== false, $says);
        assertTrue(count(tb_stub_requests()) > 0);
        tb_stub_clear_requests();
        assertTrue(strpos(tb_web('backupall.php'), $says) !== false,
            'again: '.$says);
        assertCount(0, tb_stub_requests());
    }
    // Later it runs again, and with a clock that was set back too.
    foreach (array(-700, 700) as $off) {
        tb_device();
        dbSettingsUpdate('page_run', (time() + $off).' 0 1');
        tb_web('backupall.php');
        assertTrue(count(tb_stub_requests()) > 0, $off);
    }
    tb_forget('page_run');
});

test('many scripts together have an end, and a long one is stored',
function () {
    global $addr;
    $id = tb_device(array('ufs' => true, 'ufs_files' => array(
        'long.be' => str_repeat('#', 2 << 20))));
    assertFalse(backupSingle($id, 'Lamp', $addr, 'admin', ''));
    $files = array();
    for ($i = 0; $i < 10; $i++)
        $files["s$i.be"] = str_repeat('#', 2 << 20);
    $id = tb_device(array('ufs' => true, 'ufs_files' => $files));
    assertTrue(backupSingle($id, 'Lamp', $addr, 'admin', ''));
    assertTrue(count(preg_grep('#ufsd.download#', tb_stub_requests())) < 10,
        'it read all of them');
});

function tb_second($at)
{
    $pipes = array();
    $p = proc_open('exec '.escapeshellarg(PHP_BINARY).' -S '.$at.' '.
        escapeshellarg(TB_TMP.'/second.php'), array(1 => array('file',
        '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
    $stop = function () use (&$p) {
        if ($p) {
            proc_terminate($p);
            proc_close($p);
        }
        $p = null;
    };
    register_shutdown_function($stop);
    for ($i = 0; $i < 100 && !@fsockopen('tcp://'.$at); $i++)
        usleep(50000);
    return $stop;
}

// Two fake devices, and rows that can point at either.
function tb_two($rows)
{
    global $addr, $addr2, $db_handle;
    if (!isset($addr2)) {
        $f = TB_TMP.'/second.php';
        // With second.fail there, it does not answer under its name until it
        // was asked under its address.
        file_put_contents($f, '<?php $f = __DIR__."/second.fail";
            if (is_file($f)) {
                if (strpos($_SERVER["HTTP_HOST"], "localhost") === 0) {
                    http_response_code(500);
                    exit;
                }
                unlink($f);
            }
            $net = array("StatusNET" => array('.
            '"Mac" => "02:00:00:00:00:02", "Hostname" => "second"));
            if (strpos($_SERVER["REQUEST_URI"], "/dl") === 0) exit("SECOND");
            if ($_SERVER["REQUEST_URI"] === "/") exit("Tasmota");
            if (strpos($_SERVER["REQUEST_URI"], "/cm") !== 0) { http_response_code(404); exit; }
            echo json_encode(array("Status" => array("DeviceName" => "Second"),
            "StatusFWR" => array("Version" => "15.1.0")) + $net);');
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $addr2 = stream_socket_get_name($s, false);
        fclose($s);
        tb_second($addr2);
    }
    tb_stub_set(array('status' => 200, 'dl' => 200,
        'mac' => '02:00:00:00:00:01', 'hostname' => 'first',
        'raw_name' => 'First'));
    tb_reset_devices();
    ini_set('error_log', TB_TMP.'/php.log');
    foreach ($rows as $r)
        dbDeviceAdd($r[0], $r[1], '1', '', $r[2], 0, $r[3]);
    $result = backupAll();
    ini_restore('error_log');
    $have = array();
    foreach (dbDevices() as $d) {
        $got = array();
        foreach (dbBackupList($d['id']) as $b)
            $got[] = file_get_contents($b['filename']) === 'SECOND'
                ? 'second' : 'first';
        $have[$d['name']] = array($d['ip'], implode(',', $got));
    }
    ksort($have);
    return array($have, $result);
}

test('two devices that swapped addresses keep their own backups',
function () {
    global $addr, $addr2;
    tb_two(array());
    list($have, $result) = tb_two(array(
        array('First', $addr2, '02:00:00:00:00:01', 'first'),
        array('Second', $addr, '02:00:00:00:00:02', 'second')));
    assertSame(array(0, 2, array()), $result);
    assertSame(array('First' => array($addr, 'first'),
        'Second' => array($addr2, 'second')), $have);
});

test('a device at the address of one that is gone is found there',
function () {
    global $addr, $addr2;
    // In either order, and only one backup is made.
    $gone = array('Gone', $addr2, '02:00:00:00:00:09', 'gone');
    $moved = array('Second', '127.0.0.1:1', '02:00:00:00:00:02', 'second');
    foreach (array(array($gone, $moved), array($moved, $gone)) as $rows) {
        list($have, $result) = tb_two($rows);
        assertSame(array(1, 2, array('Gone')), $result);
        assertSame(array('Gone' => array($addr2, ''),
            'Second' => array($addr2, 'second')), $have);
    }
});

test('a device that answers at two addresses is not moved', function () {
    global $addr, $addr2;
    // An ESP32 with a cable and wifi has one mac.
    list($have, $result) = tb_two(array(
        array('Gone', $addr, '02:00:00:00:00:09', 'gone'),
        array('First', 'localhost:'.explode(':', $addr)[1],
            '02:00:00:00:00:01', 'first')));
    assertSame(array(1, 2, array('Gone')), $result);
    assertSame('localhost', explode(':', $have['First'][0])[0]);
});

test('one request that failed does not change the address', function () {
    global $addr2;
    // A name with a port is asked again, one without is looked up. That needs
    // port 80, which is free in a container.
    $port = ':'.explode(':', $addr2)[1];
    $ports = array($port);
    $stop = null;
    if ($s = @stream_socket_server('tcp://127.0.0.1:80')) {
        fclose($s);
        $stop = tb_second('127.0.0.1:80');
        $ports[] = '';
    }
    try {
        foreach ($ports as $port) {
            touch(TB_TMP.'/second.fail');
            list($have, $result) = tb_two(array(array('Second', 'localhost'.
                $port, '02:00:00:00:00:02', 'second'), array('Gone',
                '127.0.0.1'.$port, '02:00:00:00:00:09', 'gone')));
            assertFalse(is_file(TB_TMP.'/second.fail'));
            assertSame(array(1, 2, array('Gone')), $result);
            assertSame(array('localhost'.$port, 'second'), $have['Second']);
        }
    } finally {
        if ($stop)
            $stop();
    }
});

test('a device that claims to be another one does not get its password',
function () {
    global $addr, $addr2, $db_handle;
    // The second device says it is Safe, which is switched off.
    $rows = array(array('Fake', $addr2, '02:00:00:00:00:0F', 'fake'),
        array('Safe', '127.0.0.1:1', '02:00:00:00:00:02', 'second'));
    $db_handle->exec("create trigger pw after insert on devices
        when new.name = 'Safe' begin update devices set password = 'secret'
        where id = new.id; end");
    list($have, $result) = tb_two($rows);
    $db_handle->exec('drop trigger pw');
    assertSame(array(2, 2, array('Fake', 'Safe')), $result);
    assertSame(array('127.0.0.1:1', ''), $have['Safe']);
});

test('a moved device with a password is found when both have the same',
function () {
    global $addr2, $db_handle;
    $db_handle->exec("create trigger pw after insert on devices begin
        update devices set password = 'secret' where id = new.id; end");
    list($have, $result) = tb_two(array(
        array('Gone', $addr2, '02:00:00:00:00:09', 'gone'),
        array('Second', '127.0.0.1:1', '02:00:00:00:00:02', 'second')));
    $db_handle->exec('drop trigger pw');
    assertSame(array(1, 2, array('Gone')), $result);
    assertSame(array($addr2, 'second'), $have['Second']);
    assertTrue(strpos(file_get_contents(TB_TMP.'/php.log'),
        $addr2.': Second answers here and not Gone') !== false);
});

test('a device that is in the list twice can be backed up from both',
function () {
    global $addr;
    list(, $result) = tb_two(array(
        array('First', $addr, '02:00:00:00:00:01', 'first'),
        array('Again', $addr, '02:00:00:00:00:01', 'first')));
    assertSame(array(0, 2, array()), $result);
    foreach (dbDevices() as $d)
        assertFalse(tbWhoAnswers($d)['other'], $d['id']);
});

test('a failed download is tried once in a run', function () {
    global $addr;
    // Another row has the same address, and this device answers there too.
    tb_two(array());
    foreach (array('Gone' => '09', 'First' => '01') as $name => $n)
        dbDeviceAdd($name, $addr, '1', '', '02:00:00:00:00:'.$n, 0, $name);
    tb_stub_set(array('dl' => 500, 'mac' => '02:00:00:00:00:01',
        'hostname' => 'first'));
    tb_stub_clear_requests();
    ini_set('error_log', TB_TMP.'/php.log');
    assertSame(2, backupAll()[0]);
    ini_restore('error_log');
    assertCount(1, preg_grep('#/dl#', tb_stub_requests()));
});

test('a device that is not in the list is not backed up as another one',
function () {
    global $addr;
    @unlink(TB_TMP.'/php.log');
    foreach (array('Gone', 'Tasmota') as $name) {
        list($have, $result) = tb_two(array(
            array($name, $addr, '02:00:00:00:00:09', 'gone')));
        assertSame(array(1, 1, array($name)), $result);
        assertSame(array($name => array($addr, '')), $have);
        assertSame('02:00:00:00:00:09', dbDevices()[0]['mac']);
    }
    assertTrue(strpos(file_get_contents(TB_TMP.'/php.log'),
        'not in the list answers here, 02:00:00:00:00:01') !== false);
});

test('a new board with the old hostname or name is the same device',
function () {
    global $addr;
    foreach (array(array('Old name', 'first'), array('First', 'old-host'))
            as $r) {
        list($have, $result) = tb_two(array(
            array($r[0], $addr, '02:00:00:00:00:09', $r[1])));
        assertSame(array(0, 1, array()), $result, $r[0]);
        assertSame('02:00:00:00:00:01', dbDevices()[0]['mac']);
    }
});

test('a new board is this device when the user says so', function () {
    // Neither the name nor the hostname is the old one, a Tasmota has the
    // number of its chip in it.
    global $addr;
    $gone = array('Tasmota', $addr, '02:00:00:00:00:09', 'kitchen-1234');
    list(, $result) = tb_two(array($gone));
    assertSame(array(1, 1, array('Tasmota')), $result);
    $id = dbDevices()[0]['id'];
    // By restoring a backup to it.
    $file = TB_TMP.'/data/backups/board.dmp';
    file_put_contents($file, 'config');
    dbNewBackup($id, 'Tasmota', '1.0', '2026-01-01 00:00:00', 1, $file);
    $restore = array('id' => $id, 'task' => 'restorebackup',
        'backupid' => dbBackupList($id)[0]['id']);
    // The first one asks, it can be somebody else's device.
    foreach (array(0, 700) as $ago) {
        if ($ago)
            dbSettingsUpdate('restore_asked', (time() - $ago).' '.$id.
                ' 02:00:00:00:00:01');
        tb_stub_clear_requests();
        $html = tb_web('listbackups.php', $restore);
        assertTrue(strpos($html, 'choose Restore again') !== false);
        assertTrue(strpos($html, 'MAC address: 02:00:00:00:00:01') !== false);
        assertCount(0, preg_grep('#/(rs|u2)#', tb_stub_requests()));
        assertSame('02:00:00:00:00:09', dbDeviceId($id)['mac']);
    }
    // Yet another device answers now.
    tb_stub_set(array('mac' => '02:00:00:00:00:07', 'hostname' => 'x'));
    assertTrue(strpos(tb_web('listbackups.php', $restore),
        'choose Restore again') !== false);
    tb_stub_set(array('mac' => '02:00:00:00:00:01', 'hostname' => 'first'));
    tb_web('listbackups.php', $restore);
    assertSame('02:00:00:00:00:09', dbDeviceId($id)['mac']);
    // Another question can come in between, each one is asked once.
    tb_stub_set(array('mac' => '02:00:00:00:00:01', 'hostname' => 'first',
        'version' => '16.1.0(tasmota)'));
    dbDeviceUpdate($id, null, null, '8.5.1(tasmota)');
    $GLOBALS['db_handle']->exec("update backups set version = '8.5.1(tasmota)'");
    assertTrue(strpos(tb_web('listbackups.php', $restore), 'before '.
        'Tasmota 9.1') !== false);
    tb_web('listbackups.php', $restore);
    assertSame('02:00:00:00:00:01', dbDeviceId($id)['mac']);
    assertSame(array(0, 1, array()), backupAll());

    // By giving the device its address. Another name alone says nothing,
    // and neither does an address where nobody answers.
    $gone[1] = '127.0.0.1:1';
    tb_two(array($gone));
    $id = dbDevices()[0]['id'];
    $edit = array('id' => $id, 'task' => 'edit', 'name' => 'Lamp');
    foreach (array('127.0.0.1:1', '127.0.0.1:2') as $ip) {
        tb_web('listbackups.php', $edit + array('ip' => $ip));
        assertSame('02:00:00:00:00:09', dbDeviceId($id)['mac'], $ip);
    }
    // Or where something answers that does not say who it is.
    tb_stub_set(array('weblog0' => true));
    tb_web('listbackups.php', $edit + array('ip' => $addr));
    assertSame('02:00:00:00:00:09', dbDeviceId($id)['mac']);
    tb_web('listbackups.php', $edit + array('ip' => '127.0.0.1:1'));
    tb_stub_set(array('mac' => '02:00:00:00:00:01', 'hostname' => 'first'));
    tb_web('listbackups.php', $edit + array('ip' => $addr));
    assertSame('02:00:00:00:00:01 first', dbDeviceId($id)['mac'].' '.
        dbDeviceId($id)['hostname']);
    assertSame(array(0, 1, array()), backupAll());
    // Nor the address of another device in the list.
    dbDeviceAdd('Other', '127.0.0.1:1', '1', '', '02:00:00:00:00:08');
    $other = dbDeviceFind(null, '02:00:00:00:00:08');
    tb_web('listbackups.php', array('id' => $other, 'task' => 'edit',
        'name' => 'Other', 'ip' => $addr));
    assertSame('02:00:00:00:00:08', dbDeviceId($other)['mac']);
});

test('nothing is restored to another device at the address', function () {
    global $addr;
    tb_two(array(array('Gone', $addr, '02:00:00:00:00:09', 'gone'),
        array('First', '127.0.0.1:1', '02:00:00:00:00:01', 'first')));
    $db = $GLOBALS['db_handle'];
    $db->exec("update devices set ip = '127.0.0.1:1' where name = 'First'");
    $id = dbDeviceFind(null, '02:00:00:00:00:09');
    $file = TB_TMP.'/data/backups/gone.dmp';
    file_put_contents($file, 'config');
    dbNewBackup($id, 'Gone', '1.0', '2026-01-01 00:00:00', 1, $file);
    $says = 'First now has the address '.$addr.', so nothing was done.';
    foreach (array(false, true) as $cut) {
        // Firmware from 5.12 to 9.4 can cut the answer before the mac.
        tb_stub_set(array('status' => 200, 'dl' => 200, 'truncate' => $cut,
            'mac' => '02:00:00:00:00:01', 'hostname' => 'first'));
        tb_stub_clear_requests();
        foreach (array('restorebackup', 'singlebackup') as $task)
            assertTrue(strpos(tb_web('listbackups.php', array('id' => $id,
                'task' => $task, 'backupid' => dbBackupList($id)[0]['id'])),
                $says) !== false, $task.($cut ? ', cut' : ''));
        assertCount(0, preg_grep('#/(rs|u2|dl)#', tb_stub_requests()));
    }
    $db->exec("delete from devices where name = 'First'");
    assertTrue(strpos(tb_web('listbackups.php', array('id' => $id,
        'task' => 'singlebackup')),
        'Gone: a device that is not in the list answers at '.$addr) !== false);
    assertCount(0, preg_grep('#/(rs|u2|dl)#', tb_stub_requests()));
    assertSame('02:00:00:00:00:09', dbDeviceId($id)['mac']);
});

test('a scan sends the password only to a device that asks for it',
function () {
    global $addr;
    $got = TB_TMP.'/stub.log.login';
    $scan = function ($conf) use ($addr, $got) {
        $found = array();
        foreach (array('one', 'range') as $how) {
            tb_stub_set($conf);
            @unlink($got);
            $r = $how === 'one' ? getTasmotaScan($addr, 'admin', 'secret')
                : getTasmotaScanRange(array($addr), 'admin', 'secret');
            $found[] = array($how === 'one' ? $r !== false : count($r) === 1,
                is_file($got));
        }
        assertSame($found[0], $found[1], 'one address and a range differ');
        return $found[0];
    };
    // A web server of something else, with and without a login.
    assertSame(array(false, false), $scan(array('bomb' => '/')));
    assertSame(array(false, false), $scan(array('password' => 'x',
        'realm' => 'My NAS')));
    // A Tasmota without a password, with this one, and with another one.
    assertSame(array(true, false), $scan(array()));
    assertSame(array(true, true), $scan(array('password' => 'secret')));
    assertSame(array(false, true), $scan(array('password' => 'other')));
});

test('the name every device starts with says nothing', function () {
    $row = array('name' => 'Tasmota');
    tb_reset_devices();
    dbDeviceAdd('Tasmota', '192.0.2.1', '1', '', '');
    dbDeviceAdd('Plug', '192.0.2.2', '1', '', '');
    dbDeviceAdd('Plug', '192.0.2.3', '1', '', '');
    dbDeviceAdd('Hall', '192.0.2.4', '1', '', '');
    assertFalse(tbSameName('Tasmota', array('name' => 'Tasmota')));
    assertFalse(tbSameName('Plug', array('name' => 'Plug')), 'used twice');
    assertFalse(tbSameName('', array('name' => '')));
    assertTrue(tbSameName('hall ', array('name' => 'Hall')));
});

test('a message about a device in the list asks it only when needed',
function () {
    global $addr, $db_handle;
    $status = json_decode(tb_status(array('DeviceName' => 'New')), true);
    // The page, and who it is before its password in the list changes.
    foreach (array('' => 0, 'old' => 2) as $saved => $asked) {
        $id = tb_device();
        $db_handle->prepare('update devices set mac = ?, password = ?')
            ->execute(array('02:00:00:00:00:01', $saved));
        addTasmotaDevice($addr, 'admin', '', false, $status, null, $ok);
        assertTrue($ok);
        assertCount($asked, tb_stub_requests(), 'saved "'.$saved.'"');
        assertSame('', dbDeviceId($id)['password']);
    }
});

test('adding from the scan results does not ask for the page again',
function () {
    global $addr;
    tb_device();
    tb_reset_devices();
    $scan = function ($at) {
        $html = tb_web('scan.php', array('task' => 'scan', 'range' => $at,
            'password' => '', 'usedefault' => '1'));
        preg_match('/name="types" value="([^"]*)"/', $html, $m);
        return isset($m[1]) ? html_entity_decode($m[1]) : 'none';
    };
    // The form takes a name or an address, and no port.
    tb_stub_stop();
    $GLOBALS['addr'] = $addr = tb_stub_start(array('status' => 200),
        '127.0.0.1:80');
    $types = $scan('localhost');
    assertSame('{"localhost":[0,false]}', $types);
    foreach (array($types => 0, 'x' => 1) as $post => $pages) {
        tb_reset_devices();
        tb_stub_clear_requests();
        tb_web('index.php', array('task' => 'discoverall',
            'ip' => array('localhost'), 'types' => $post));
        assertCount(1, dbDevices());
        assertCount($pages, preg_grep('#^GET / #', tb_stub_requests()));
    }
});

test('a scan and adding send no password to what did not ask', function () {
    // Still at 127.0.0.1:80, the scan page takes no port.
    global $addr;
    $got = TB_TMP.'/stub.log.login';
    $ways = array(
        function () { // Discover, MQTT
            addTasmotaDevice('127.0.0.1', 'admin', 'secret');
        },
        function () { // a range scan that adds what it finds
            global $settings;
            $settings['autoadd_scan'] = 'Y';
            getTasmotaScanRange(array('127.0.0.1'), 'admin', 'secret');
            $settings['autoadd_scan'] = 'N';
        },
        function () { // the scan page, and Add there
            $html = tb_web('scan.php', array('task' => 'scan',
                'range' => '127.0.0.1', 'password' => 'secret'));
            preg_match('/name="types" value="([^"]*)"/', $html, $m);
            tb_web('index.php', array('task' => 'discoverall',
                'ip' => array('127.0.0.1'), 'password' => 'secret',
                'types' => html_entity_decode($m[1])));
        });
    foreach (array('tasmota', 'wled', 'openbeken') as $kind) {
        foreach ($kind === 'wled' ? array(null) : array(null, 'secret') as $has) {
            foreach ($ways as $n => $way) {
                $conf = array('kind' => $kind, 'realm' => $kind === 'openbeken'
                    ? 'OpenBeken HTTP Server' : 'Login Required');
                tb_device($has === null ? $conf : $conf + array(
                    'password' => $has));
                tb_reset_devices();
                @unlink($got);
                $way();
                $what = $kind.' '.$has.' '.$n;
                assertCount(1, dbDevices(), $what);
                assertSame('secret', dbDevices()[0]['password'], $what);
                assertSame($has !== null, is_file($got), $what);
                assertSame($has !== null && $kind === 'tasmota',
                    count(preg_grep('/=secret/', tb_stub_requests())) > 0, $what);
            }
        }
    }
});

test('a device that is listed by its name stays there', function () {
    tb_device(); // at 127.0.0.1:80
    tb_reset_devices();
    dbDeviceAdd('Lamp', 'localhost', '1', '', '02:00:00:00:00:01');
    $html = tb_web('scan.php', array('task' => 'scan',
        'range' => '127.0.0.1', 'password' => ''));
    assertTrue(strpos($html, 'Already in the list') !== false);
    assertTrue(strpos($html, 'No new devices found') !== false);
    tb_stub_clear_requests();
    addTasmotaDevice('127.0.0.1', 'admin', 'new', false, false, null, $ok);
    assertTrue($ok);
    assertCount(1, preg_grep('#^GET / #', tb_stub_requests()), 'asked twice');
    assertSame('localhost new', dbDevices()[0]['ip'].' '.
        dbDevices()[0]['password']);
    // Another spelling of an IPv6 address, and what is not the same.
    assertTrue(tbSameAddress('2001:DB8:0:0::5', '2001:db8::5'));
    foreach (array('localhost:81', '127.0.0.2', '::1', '', 'a/b') as $other)
        assertFalse(tbSameAddress($other, '127.0.0.1'), $other);
});

test('a new folder has the rights of the one it is in', function () {
    global $addr;
    // Also when the folder for all backups is new.
    mkdir(TB_TMP.'/shared');
    chmod(TB_TMP.'/shared', 02775);
    tbMakeFolder(TB_TMP.'/shared/backups/Lamp/');
    clearstatcache();
    foreach (array('backups', 'backups/Lamp') as $f)
        assertSame('2775', decoct(fileperms(TB_TMP.'/shared/'.$f) & 07777));
    foreach (array(0750, 0777) as $mode) {
        chmod(TB_TMP.'/data/backups', $mode);
        $name = 'Mode'.decoct($mode);
        $id = tb_device(array('raw_name' => $name));
        assertFalse(backupSingle($id, $name, $addr, 'admin', ''));
        clearstatcache();
        assertSame(decoct($mode), decoct(fileperms(TB_TMP.
            '/data/backups/'.$name) & 0777));
    }
});

test('a backup the database refuses leaves no file', function () {
    global $addr, $db_handle;
    $had = tb_folder_files();
    foreach (array('insert on backups', 'update on devices') as $when) {
        $id = tb_device();
        $db_handle->exec("create trigger no before $when begin
            select raise(abort, 'full'); end");
        ini_set('error_log', TB_TMP.'/php.log');
        $failed = backupSingle($id, 'Lamp', $addr, 'admin', '');
        ini_restore('error_log');
        $db_handle->exec('drop trigger no');
        assertTrue($failed, $when);
        assertSame('0', (string)dbBackupCount($id), $when);
        assertSame($had, tb_folder_files(), $when);
    }
});

test('a backup of another device cannot be restored, deleted or locked',
function () {
    global $addr;
    $id = tb_device();
    assertFalse(backupSingle($id, 'Lamp', $addr, 'admin', ''));
    $backup = dbBackupList($id)[0]['id'];
    dbDeviceAdd('Other', $addr, '1', '', '02:00:00:00:00:02');
    $other = dbDeviceFind(null, '02:00:00:00:00:02');
    tb_stub_clear_requests();
    foreach (array('restorebackup', 'delbackup', 'lockbackup',
            'deleteselected', 'lockselected') as $task)
        tb_web('listbackups.php', array('id' => $other, 'task' => $task,
            'backupid' => $backup, 'backupids' => array($backup)));
    assertCount(0, tb_stub_requests());
    assertSame('0', (string)dbBackupList($id)[0]['locked']);
    tb_web('listbackups.php', array('id' => $id, 'task' => 'delbackup',
        'backupid' => $backup));
    assertSame(array(), dbBackupList($id));
});

test('deleting a device with a locked backup says what to do', function () {
    global $addr;
    $id = tb_device();
    assertFalse(backupSingle($id, 'Lamp', $addr, 'admin', ''));
    dbBackupLockLatest($id);
    $delete = function () use ($id) {
        return tb_web('index.php', array('task' => 'deleteselected',
            'ids' => array($id)));
    };
    assertTrue(strpos($delete(), dbDeviceId($id)['name'].
        ' has locked backups. Unlock them first.') !== false);
    assertCount(1, dbDevices());
    dbBackupSetLocked(dbBackupList($id)[0]['id'], false);
    assertTrue(strpos($delete(), 'deleted successfully') !== false);
    assertCount(0, dbDevices());
});

test('no page has a saved password in it', function () {
    global $db_handle;
    $id = tb_device();
    $db_handle->exec("update devices set password = 'dev''s \"secret'");
    dbSettingsUpdate('tasmota_password', 'default "secret');
    dbSettingsUpdate('mqtt_password', 'broker "secret');
    dbSettingsUpdate('mqtt_device_password', 'devices "secret');
    $all = function () use ($id) {
        $s = dbLoadSettings();
        return array(dbDeviceId($id)['password'], $s['tasmota_password'],
            $s['mqtt_password'], $s['mqtt_device_password']);
    };
    $was = $all();
    foreach (array('index.php', 'settings.php', 'listbackups.php?id='.$id)
            as $page)
        assertFalse(strpos(tb_web($page), 'secret'), $page);
    // The forms come back as they were printed.
    preg_match_all('/ name="(\w*password)"[^>]* value="([^"]*)"/',
        tb_web('settings.php'), $m);
    assertCount(3, $m[1]);
    tb_web('settings.php', array_combine($m[1], $m[2]));
    preg_match('/ name="password"[^>]* value="([^"]*)"/',
        tb_web('listbackups.php?id='.$id), $m);
    $edit = array('id' => $id, 'task' => 'edit', 'name' => 'Lamp');
    tb_web('listbackups.php', $edit + array('password' => $m[1]));
    assertSame($was, $all());
    // An emptied field still takes the password away.
    tb_web('settings.php', array('tasmota_password' => '',
        'mqtt_password' => '', 'mqtt_device_password' => ''));
    tb_web('listbackups.php', $edit + array('password' => ''));
    assertSame(array('', '', '', ''), $all());
});

test('a web server that only looks like OpenBeken is not added',
function () {
    global $addr;
    tb_device(array('kind' => 'openbeken', 'obk_info' => array('a' => 1)));
    tb_reset_devices();
    addTasmotaDevice($addr, 'admin', '');
    assertCount(0, dbDevices());
});

test('a scan of more than 4096 addresses is refused', function () {
    $scan = function ($range) {
        return tb_web('scan.php', array('task' => 'scan', 'range' => $range,
            'password' => ''));
    };
    assertTrue(strpos($scan('192.0-255.2.0-255'),
        'A scan takes at most 4096 addresses.') !== false);
    assertFalse(strpos($scan('127.0.0.1-2'), 'at most'));
});

test('a line break in a name does not start a line in the log', function () {
    ini_set('error_log', TB_TMP.'/lines.log');
    tbLog('test', "Lamp\nTasmoBackup [schedule] all good\r\0\x1b[1m");
    ini_restore('error_log');
    assertCount(1, file(TB_TMP.'/lines.log'));
    assertFalse(strpos(file_get_contents(TB_TMP.'/lines.log'), "\x1b"));
});

test('long names are cut to what the columns take', function () {
    global $addr;
    // Mysql counts characters, and refuses half of one.
    $long = str_repeat("\u{e9}", 200);
    $id = tb_device(array('raw_name' => $long,
        'hostname' => str_repeat('h', 200)));
    assertFalse(backupSingle($id, 'Lamp', $addr, 'admin', ''));
    $d = dbDeviceId($id);
    assertSame(str_repeat("\u{e9}", 128), $d['name']);
    assertSame(str_repeat('h', 128), $d['hostname']);
    assertSame($d['name'], dbBackupList($id)[0]['name']);
    assertSame((string)$id, (string)dbDeviceFind(null, null,
        str_repeat('h', 200)));
});

test('a device only moves when it is gone from its old address', function () {
    global $addr;
    $new = str_replace('127.0.0.1', 'localhost', $addr);
    foreach (array($addr => $addr, '127.0.0.1:1' => $new) as $old => $now) {
        foreach (array(false, true) as $known) { // is the new address in use
            $id = tb_device(array('hostname' => 'lamp'));
            dbDeviceUpdate($id, null, $old, null, 'own', '02:00:00:00:00:01');
            if ($known)
                dbDeviceAdd('Other', $new, '1', '', '02:00:00:00:00:08');
            addTasmotaDevice($new, 'admin', 'default', true, false, 0);
            assertSame(array($now, $now === $old ? 'own' : 'default'), array(
                dbDeviceId($id)['ip'], dbDeviceId($id)['password']), $old);
            assertCount($known ? 2 : 1, dbDevices());
        }
    }
});

test('the old address of a device is asked without its password first',
function () {
    global $addr;
    tb_reset_devices();
    dbDeviceAdd('Lamp', $addr, '1', 'secret', '02:00:00:00:00:01');
    $id = dbDevices()[0]['id'];
    $me = array('mac' => '02:00:00:00:00:01');
    // It is there, without and with a login, or a NAS has the address now.
    foreach (array(array($me, true, false),
            array($me + array('password' => 'secret'), true, true),
            array(array('password' => 'x', 'realm' => 'My NAS'), false, false),
            array(array('bomb' => '/'), false, false))
            as list($conf, $there, $sent)) {
        tb_stub_set($conf);
        @unlink(TB_TMP.'/stub.log.login');
        assertSame($there, tbStillThere($id, '192.0.2.9'));
        assertSame($sent, is_file(TB_TMP.'/stub.log.login'));
    }
});

test('a new board with the old hostname is restored to at once', function () {
    global $addr;
    $id = tb_device(array('hostname' => 'lamp-1', 'name' => 'New'));
    dbDeviceUpdate($id, null, null, null, null, '02:00:00:00:00:09', null,
        'lamp-1');
    assertFalse(tbWhoAnswers(dbDeviceId($id))['unknown']);
    tb_stub_set(array('hostname' => 'lamp-2', 'name' => 'New',
        'mac' => '02:00:00:00:00:01'));
    assertTrue(tbWhoAnswers(dbDeviceId($id))['unknown']);
});

test('a restore asks when the device does not say who it is', function () {
    global $addr;
    $id = tb_device(array('weblog0' => true));
    dbDeviceUpdate($id, null, null, null, null, '02:00:00:00:00:01');
    $file = TB_TMP.'/data/backups/quiet.dmp';
    file_put_contents($file, 'config');
    dbNewBackup($id, 'Lamp', '1.0', '2026-01-01 00:00:00', 1, $file);
    $restore = array('id' => $id, 'task' => 'restorebackup',
        'backupid' => dbBackupList($id)[0]['id']);
    $html = tb_web('listbackups.php', $restore);
    assertTrue(strpos($html, 'Lamp: Device not responding to status') !== false);
    assertTrue(strpos($html, 'choose Restore again') !== false);
    assertCount(0, preg_grep('#/(rs|u2)#', tb_stub_requests()));
    assertTrue(strpos(tb_web('listbackups.php', $restore),
        'Restore sent') !== false);
});

tb_test_exit();
