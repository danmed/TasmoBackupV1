<?php
/*
 * Problems that were reported or fixed once and that no other file looks
 * after: how devices are found, asked and named, the broker, the schedule.
 * The number is the issue on GitHub, a version is an entry in
 * changelog.log.
 */

require_once(__DIR__.'/regressions.php');

// ---- which name a device gets ---------------------------------------

test('#35 the device name is used, not the friendly name', function () {
    global $addr, $settings;
    $names = array('DeviceName' => 'Desk', 'FriendlyName' => array('Relay'),
        'Topic' => 'desk_1');
    tb_device(array('body' => tb_status($names)));
    addTasmotaDevice($addr, 'admin', '');
    assertSame('Desk', dbDevices()[0]['name']);

    $status = array();
    $found = mqttDeviceIdentity(array('status' => json_encode(array(
        'Status' => $names)), 'status5' => tb_status($names)),
        'stat/desk_1', $status);
    assertSame('Desk', $found['name'], 'over mqtt');
});

test('1.03.19 a device name of only spaces counts as none', function () {
    global $addr;
    foreach (array('', '   ') as $blank) {
        tb_device(array('body' => tb_status(array('DeviceName' => $blank,
            'FriendlyName' => array('Relay'), 'Topic' => 'desk_1'))));
        addTasmotaDevice($addr, 'admin', '');
        assertSame('Relay', dbDevices()[0]['name']);
    }
});

test('1.04.19 each choice of name is stored as it was picked', function () {
    // F fell through to the else of Y and ended up as N.
    $status = array('Topic' => 'stat/house/desk_1', 'Status' => array(
        'DeviceName' => 'Desk', 'Topic' => 'desk_1'));
    foreach (array('Y' => 'desk_1', 'F' => 'house/desk_1', 'N' => 'Desk')
            as $choice => $want) {
        tb_web('settings.php', array('use_topic_as_name' => $choice));
        $stored = dbLoadSettings()['use_topic_as_name'];
        assertSame($choice, $stored);
        $GLOBALS['settings']['use_topic_as_name'] = $stored;
        $name = $version = $mac = $hostname = '';
        statusIdentity($status, 0, $name, $version, $mac, $hostname);
        assertSame($want, $name, 'names by '.$choice);
    }
    tb_forget('use_topic_as_name');
});

test('1.04.02 a name given by hand stays when updates are off', function () {
    global $addr;
    dbSettingsUpdate('autoupdate_name', 'N');
    $id = tb_device();
    addTasmotaDevice($addr, 'admin', '');
    assertSame('Lamp', dbDeviceId($id)['name'], 'after adding it again');
    assertFalse(backupSingle($id, 'Lamp', $addr, 'admin', '', 0));
    assertSame('Lamp', dbDeviceId($id)['name'], 'after a backup');
    tb_forget('autoupdate_name');
});

test('1.04.02 #76 a name given by hand stays, whatever the firmware',
function () {
    global $addr;
    dbSettingsUpdate('autoupdate_name', 'N');
    $got = array();
    foreach (array(1 => 'wled', 2 => 'openbeken') as $type => $kind) {
        $id = tb_device(array('kind' => $kind), $type);
        assertFalse(backupSingle($id, 'Lamp', $addr, 'admin', '', $type));
        $got[$kind] = dbDeviceId($id)['name'];
    }
    tb_forget('autoupdate_name');
    assertSame('{"wled":"Lamp","openbeken":"Lamp"}', json_encode($got));
});

// ---- what a device answers, and what it has to be asked -------------

test('#43 a firmware that refuses Status without a number is read',
function () {
    global $addr;
    $id = tb_device(array('fw' => '9.0.0.2'));
    addTasmotaDevice($addr, 'admin', '');
    assertSame('Kitchen Light', dbDeviceId($id)['name']);
    assertSame('9.0.0.2', dbDeviceId($id)['version']);
    assertCount(1, preg_grep('#/cm#', tb_stub_requests()),
        'more than one status request');
});

test('#44 6.x to 10.x devices are added with all they report', function () {
    global $addr;
    foreach (array('6.3' => '6.3.0', '6.5' => '6.5.0', '9.3' => '9.3.1',
            '10.0' => '10.0.0') as $fw => $version) {
        $id = tb_device(array('fw' => (string)$fw));
        addTasmotaDevice($addr, 'admin', '');
        $d = dbDeviceId($id);
        assertSame(array('Kitchen Light', $version, '02:00:00:00:00:01',
            'kitchen-1234'), array($d['name'], $d['version'], $d['mac'],
            $d['hostname']), $fw);
    }
});

test('a Status 0 that ends in the middle is asked for in parts', function () {
    // Finding 28 in COMPAT-RESEARCH.md: it looked like a device that is off.
    global $addr;
    $id = tb_device(array('fw' => '9.3', 'truncate' => true));
    assertFalse(backupSingle($id, 'Lamp', $addr, 'admin', '', 0));
    $d = dbDeviceId($id);
    assertSame(array('Kitchen Light', '9.3.1', '02:00:00:00:00:01'),
        array($d['name'], $d['version'], $d['mac']));
});

test('a quote in the name of an old device does not make it offline',
function () {
    // Finding 28 in COMPAT-RESEARCH.md: before v8.4.0 names were sent as
    // they are, and one block that is not json made the others worthless.
    global $addr;
    $id = tb_device(array('fw' => '6.5', 'raw_name' => '5" strip'));
    assertFalse(backupSingle($id, 'Lamp', $addr, 'admin', '', 0));
});

test('#61 #69 a device that checks the referer does everything', function () {
    // On by default since v15.5.0, for each of these addresses.
    global $addr;
    $id = tb_device(array('fw' => '15', 'require_referer' => true,
        'ufs' => true));
    assertFalse(backupSingle($id, 'Lamp', $addr, 'admin', '', 0), 'backup');
    $file = dbBackupList($id)[0]['filename'];
    assertSame('.zip', substr($file, -4), 'no scripts in the backup');
    assertTrue(restoreTasmotaBackup($addr, 'admin', '', $file, 0), 'restore');
    $html = tb_web('index.php', array('task' => 'sendcommand',
        'ids' => array($id), 'command' => 'Rule1 ON a#b DO c&d ENDON'));
    assertSame('good: Kitchen Light: command sent', tb_note_kind($html));
    $sent = implode("\n", tb_stub_requests());
    foreach (array('/cm', '/ufsd', '/dl', '/ufsu', '/rs', '/u2') as $path)
        assertTrue(strpos($sent, ' '.$path) !== false, $path);
    assertTrue(strpos($sent,
        'cmnd=Rule1%20ON%20a%23b%20DO%20c%26d%20ENDON&') !== false, $sent);

    // Without this the test above would pass with any referer at all.
    foreach (array('', 'http://example.org/') as $from) {
        $ch = curl_init('http://'.$addr.'/dl');
        curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true,
            CURLOPT_REFERER => $from));
        curl_exec($ch);
        assertSame(403, curl_getinfo($ch, CURLINFO_HTTP_CODE), $from);
        unset($ch);
    }
});

test('#66 1.04.25 a wled is added from its compressed page, as a wled',
function () {
    global $addr;
    foreach (array('wled' => '1', '' => '0') as $kind => $type) {
        tb_device(array('kind' => $kind, 'gzip' => true));
        tb_reset_devices();
        $html = tb_web('index.php', array('task' => 'discoverall',
            'ip' => array($addr)));
        assertCount(1, dbDevices(), tb_note_kind($html));
        assertSame($type, (string)dbDevices()[0]['type']);
    }
});

test('1.03.14 a password with special characters reaches the device',
function () {
    global $addr;
    $pw = 'a b@c:d/e?f#g&h+%25"\'\\';
    tb_device(array('password' => $pw));
    tb_reset_devices();
    tb_web('index.php', array('task' => 'discover', 'ip' => $addr,
        'password' => $pw));
    assertCount(1, dbDevices(), 'not found');
    $id = dbDevices()[0]['id'];
    assertSame($pw, dbDeviceId($id)['password']);
    $html = tb_web('index.php', array('task' => 'singlebackup', 'id' => $id));
    assertSame('good: Kitchen Light: backed up', tb_note_kind($html));
    $file = dbBackupList($id)[0]['filename'];
    assertTrue(restoreTasmotaBackup($addr, 'admin', $pw, $file));
    assertTrue(sendDeviceCommand($addr, 'admin', $pw, 'Power'));
    assertFalse(restoreTasmotaBackup($addr, 'admin', 'x', $file));
});

test('1.03.12 a device that does not answer is asked once', function () {
    global $addr;
    // Each request to a device that is off costs the whole timeout, and
    // Home Assistant gave up on the run over it (#28).
    $id = tb_device(array('status' => 500));
    assertTrue(backupSingle($id, 'Lamp', $addr, 'admin', '', 0));
    assertCount(1, tb_stub_requests());
});

test('#38 1.03.20 a device gets a second before the download', function () {
    global $addr;
    $id = tb_device(array('dl_bytes' => 20000));
    assertFalse(backupSingle($id, 'Lamp', $addr, 'admin', '', 0));
    $at = array();
    foreach (tb_stub_times() as $t)
        $at[$t[1]] = $t[0];
    assertTrue($at['/dl'] - max(array_diff_key($at, array('/dl' => 0))) > 0.9,
        'the download came right behind the last request');
    // An esp32 dump is larger than the 4096 bytes of an esp8266.
    assertSame(20000, filesize(dbBackupList($id)[0]['filename']));
});

test('#68 #80 a device that was updated shows its new version', function () {
    global $addr;
    $id = tb_device(array('fw' => '9.3'));
    addTasmotaDevice($addr, 'admin', '');
    assertSame('9.3.1', dbDeviceId($id)['version']);
    tb_stub_set(array('status' => 200, 'fw' => '10.0',
        'mac' => '02:00:00:00:00:01'));
    tb_web('index.php', array('task' => 'discoverall', 'ip' => array($addr)));
    assertCount(1, dbDevices());
    assertSame('10.0.0', dbDeviceId($id)['version']);
});

// ---- the broker and the schedule ------------------------------------

test('1.04.13 a broker with a short name is a broker', function () {
    global $settings;
    $keep = $settings;
    $settings['mqtt_port'] = '1883';
    foreach (array('mq' => true, 'broker.example.org' => true, '' => false)
            as $host => $on) {
        $settings['mqtt_host'] = $host;
        assertSame($on, tbUseMqtt(), '"'.$host.'"');
    }
    $settings = $keep;
});

test('#59 two scans at once have names of their own', function () {
    // A broker ends the older of two connections with the same name. The
    // log was full of broken pipes and nothing was found.
    $out = TB_TMP.'/names';
    file_put_contents($out.'.php', '<?php
        $s = stream_socket_server("tcp://127.0.0.1:0");
        file_put_contents($argv[1], stream_socket_get_name($s, false));
        for ($i = 0; $i < 2; $i++) {
            $c[$i] = stream_socket_accept($s, 10);
            fread($c[$i], 1024);
            fwrite($c[$i], "\x20\x02\x00\x00");
        }
        sleep(1);');
    $proc = proc_open('exec '.escapeshellarg(PHP_BINARY).' '.
        escapeshellarg($out.'.php').' '.escapeshellarg($out), array(), $pipes);
    for ($i = 0; $i < 100 && !@filesize($out); $i++) {
        usleep(50000);
        clearstatcache();
    }
    list($host, $port) = explode(':', file_get_contents($out));
    $one = setupMQTT($host, $port, '', '');
    $two = setupMQTT($host, $port, '', '');
    proc_terminate($proc);
    proc_close($proc);
    assertTrue($one !== false && $two !== false, 'could not connect');
    assertNotEquals($one->clientid, $two->clientid);
});

test('#48 the scheduled run works by itself and from any folder',
function () {
    // It died on setupMQTT() once a broker was set, and before that it
    // looked for its files in the folder it was called from.
    global $addr;
    $id = tb_device();
    dbSettingsUpdate('autoadd_scan', 'Y');
    dbSettingsUpdate('mqtt_host', '127.0.0.1');
    dbSettingsUpdate('mqtt_port', '1');
    dbSettingsUpdate('backup_folder', 'data/backups/');
    $log = TB_TMP.'/cli.log';
    exec('cd / && '.escapeshellarg(PHP_BINARY).' -d log_errors=1 -d error_log='.
        escapeshellarg($log).' '.escapeshellarg(TB_TMP.'/backupall.php').
        ' --scheduled 2>&1', $out, $rc);
    $said = implode("\n", $out).(is_file($log) ? file_get_contents($log) : '');
    dbSettingsUpdate('backup_folder', TB_TMP.'/data/backups/');
    foreach (array('autoadd_scan', 'mqtt_host', 'mqtt_port') as $name)
        tb_forget($name);
    assertSame(0, $rc, $said);
    assertTrue(strpos($said, 'PHP ') === false, $said);
    assertTrue(strpos($said, 'backed up 1 of 1 devices') !== false, $said);
    $file = dbBackupList($id)[0]['filename'];
    assertSame(0, strpos($file, 'data/backups/'), $file);
    assertFileExists(TB_TMP.'/'.$file);
});

tb_test_exit();
