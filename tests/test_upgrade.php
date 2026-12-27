<?php
/*
 * Schema upgrade. An install that predates a column has to gain it on
 * the next run, with its rows intact. This builds a second throwaway
 * app pointed at an old shaped database and loads the real db layer
 * against it in a subprocess.
 */

require_once(__DIR__.'/bootstrap.php');

function tb_old_app($create_sql, $seed)
{
    static $n = 0;
    $n++;
    $dir = TB_TMP.'/old'.$n;
    mkdir($dir.'/lib', 0777, true);
    mkdir($dir.'/data', 0777, true);
    mkdir($dir.'/HA_addon', 0777, true);
    foreach (glob(TB_ROOT.'/lib/*.php') as $f)
        copy($f, $dir.'/lib/'.basename($f));
    copy(TB_ROOT.'/HA_addon/config.yaml', $dir.'/HA_addon/config.yaml');
    file_put_contents($dir.'/data/config.inc.php',
        "<?php\n\$DBType='sqlite';\n\$DBServer='';\n\$DBUser='';\n".
        "\$DBPassword='';\n\$DBName='data/olddb';\n");

    $pdo = new PDO('sqlite:'.$dir.'/data/olddb.sqlite3');
    $pdo->exec($create_sql);
    foreach ($seed as $sql)
        $pdo->exec($sql);
    $pdo = null;
    return $dir;
}

function tb_run_in($dir, $php)
{
    $script = $dir.'/probe.php';
    file_put_contents($script,
        "<?php\n\$db_upgrade=true;\n".
        "require_once('".$dir."/lib/functions.inc.php');\n".$php);
    $out = array();
    $rc = 0;
    exec(escapeshellarg(PHP_BINARY).' -d error_log='.
        escapeshellarg($dir.'/php.log').' '.escapeshellarg($script).
        ' 2>&1', $out, $rc);
    return array($rc, implode("\n", $out));
}

// A 1.06 era database: mac and type exist, hostname does not.
$OLD = "CREATE TABLE devices (
            id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
            name varchar(128) NOT NULL,
            ip varchar(64) NOT NULL,
            mac varchar(32) NOT NULL,
            type INTEGER NOT NULL DEFAULT 0,
            version varchar(128) NOT NULL,
            lastbackup datetime DEFAULT NULL,
            noofbackups INTEGER DEFAULT NULL,
            password varchar(128) DEFAULT NULL )";

$SEED = array(
    "INSERT INTO devices (name,ip,mac,type,version) VALUES
        ('Kitchen','192.168.1.25','AA:BB:CC:DD:EE:01',0,'13.4.0')",
    "CREATE TABLE settings (name varchar(128) PRIMARY KEY NOT NULL,
        value varchar(255) NOT NULL)",
    "INSERT INTO settings VALUES ('amount','25')",
);

test('an old database gains the hostname column', function () use (
    $OLD, $SEED) {
    $dir = tb_old_app($OLD, $SEED);
    list($rc, $out) = tb_run_in($dir,
        '$c=array();'.
        'foreach($db_handle->query("pragma table_info(devices)") as $r)'.
        '  $c[]=$r["name"];'.
        'echo implode(",",$c);');
    assertSame(0, $rc, 'the upgrade failed: '.$out);
    assertTrue(strpos($out, 'hostname') !== false,
        'hostname column missing after upgrade, columns: '.$out);
});

test('the upgrade keeps the existing rows and settings', function () use (
    $OLD, $SEED) {
    $dir = tb_old_app($OLD, $SEED);
    list($rc, $out) = tb_run_in($dir,
        'global $settings;'.
        '$d=dbDevices();'.
        'echo count($d),"|",$d[0]["name"],"|",$d[0]["mac"],"|",'.
        '$d[0]["hostname"],"|",$settings["amount"];');
    assertSame(0, $rc, 'the upgrade failed: '.$out);
    assertSame('1|Kitchen|AA:BB:CC:DD:EE:01||25', $out,
        'the migrated row did not survive intact');
});

test('an upgraded row is matchable by mac right away', function () use (
    $OLD, $SEED) {
    $dir = tb_old_app($OLD, $SEED);
    list($rc, $out) = tb_run_in($dir,
        // the device moved to a new lease since the upgrade
        'var_export(dbDeviceFind("192.168.99.99","aa:bb:cc:dd:ee:01",'.
        '"kitchen-1234") !== false);');
    assertSame(0, $rc, 'the lookup failed: '.$out);
    assertSame('true', $out,
        'a migrated row could not be matched by its mac');
});

test('#44 a database from before 1.04 gains the mac and the type', function () {
    // Devices could not be added any more, the columns were missing.
    $dir = tb_old_app("CREATE TABLE devices (
            id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
            name varchar(128) NOT NULL,
            ip varchar(64) NOT NULL,
            version varchar(128) NOT NULL,
            lastbackup datetime DEFAULT NULL,
            noofbackups INTEGER DEFAULT NULL,
            password varchar(128) DEFAULT NULL )", array(
        "INSERT INTO devices (name,ip,version) VALUES
            ('Kitchen','192.0.2.5','8.5.0')"));
    list($rc, $out) = tb_run_in($dir,
        'dbDeviceUpdate(dbDeviceFind("192.0.2.5", "02:00:00:00:00:01"),'.
        ' "Hall", "192.0.2.6", "9.0.0", "", "02:00:00:00:00:01", 1);'.
        'dbDeviceAdd("New", "192.0.2.7", "9.0.0", "", "02:00:00:00:00:02");'.
        'foreach (dbDevices() as $d)'.
        ' echo $d["name"], " ", $d["mac"], " ", $d["type"], "|";');
    assertSame(0, $rc, 'the upgrade failed: '.$out);
    assertSame('Hall 02:00:00:00:00:01 1|New 02:00:00:00:00:02 0|', $out);
});

test('running the upgrade twice is harmless', function () use (
    $OLD, $SEED) {
    $dir = tb_old_app($OLD, $SEED);
    list($rc1, $o1) = tb_run_in($dir, 'echo "first";');
    list($rc2, $o2) = tb_run_in($dir, 'echo count(dbDevices());');
    assertSame(0, $rc1, 'first run failed: '.$o1);
    assertSame(0, $rc2, 'second run failed: '.$o2);
    assertSame('1', $o2, 'the second run disturbed the data: '.$o2);
});

test('a database with no tables at all is created from scratch',
function () {
    $dir = tb_old_app('CREATE TABLE placeholder (x int)', array());
    list($rc, $out) = tb_run_in($dir,
        'echo count(dbDevices()),"|";'.
        'echo dbDeviceAdd("New","10.0.0.1","1","","AA:BB:CC:DD:EE:99",'.
        '0,"new-host")?"added":"failed";');
    assertSame(0, $rc, 'a fresh database failed: '.$out);
    assertSame('0|added', $out);
});

test('the upgrade normalises macs stored in other spellings',
function () use ($OLD) {
    $seed = array(
        "INSERT INTO devices (name,ip,mac,type,version) VALUES
            ('Lower','10.0.0.1','aa:bb:cc:dd:ee:01',0,'1')",
        "INSERT INTO devices (name,ip,mac,type,version) VALUES
            ('Bare','10.0.0.2','AABBCCDDEE02',0,'1')",
        "INSERT INTO devices (name,ip,mac,type,version) VALUES
            ('Dashes','10.0.0.3','aa-bb-cc-dd-ee-03',0,'1')",
        "INSERT INTO devices (name,ip,mac,type,version) VALUES
            ('Blank','10.0.0.4','',0,'1')",
    );
    $dir = tb_old_app($OLD, $seed);
    list($rc, $out) = tb_run_in($dir,
        '$m=array();'.
        'foreach(dbDevices() as $d) $m[]=$d["mac"];'.
        'echo implode(",",$m);');
    assertSame(0, $rc, 'the upgrade failed: '.$out);
    assertSame('AA:BB:CC:DD:EE:01,AA:BB:CC:DD:EE:02,AA:BB:CC:DD:EE:03,',
        $out, 'stored macs were not brought into one shape');
});

test('a normalised legacy mac is matchable after the upgrade',
function () use ($OLD) {
    $seed = array(
        "INSERT INTO devices (name,ip,mac,type,version) VALUES
            ('Bare','10.0.0.2','AABBCCDDEE02',0,'1')",
    );
    $dir = tb_old_app($OLD, $seed);
    list($rc, $out) = tb_run_in($dir,
        'var_export(dbDeviceFind("10.9.9.9","aa:bb:cc:dd:ee:02",null)'.
        ' !== false);');
    assertSame('true', $out, 'the migrated mac did not match: '.$out);
});

function tb_copies($dir)
{
    return glob($dir.'/data/olddb-schema*.sqlite3');
}

test('the old database is copied before it changes', function () use (
    $OLD, $SEED) {
    $dir = tb_old_app($OLD, $SEED);
    // What a container that was killed in the middle of it leaves.
    $part = $dir.'/data/olddb.sqlite3-copy';
    file_put_contents($part, 'half a copy');
    list($rc, $out) = tb_run_in($dir, 'echo $settings["schema_version"];');
    assertSame(0, $rc, 'the upgrade failed: '.$out);
    assertSame((string)TB_SCHEMA_VERSION, $out);
    assertFileMissing($part);
    $copies = tb_copies($dir);
    assertCount(1, $copies);
    $pdo = new PDO('sqlite:'.$copies[0]);
    $row = $pdo->query('select * from devices')->fetch(PDO::FETCH_ASSOC);
    assertSame('Kitchen', $row['name']);
    assertFalse(array_key_exists('hostname', $row),
        'the copy was made after the upgrade');

    tb_run_in($dir, '');
    assertCount(1, tb_copies($dir), 'a second start made another copy');
});

test('the copy is whole and keeps the lock, with an old sqlite too',
function () {
    global $db_file, $db_handle;
    if ($GLOBALS['DBType'] === 'mysql')
        return;
    tb_reset_devices();
    dbDeviceAdd('Kitchen', '192.0.2.5', '1', '', '');
    foreach (array_filter(array(true, class_exists('SQLite3') ? false : null),
            'is_bool') as $vacuum) {
        $part = TB_TMP.'/part.sqlite3';
        @unlink($part);
        $old = version_compare($db_handle->query('select sqlite_version()')
            ->fetchColumn(), '3.27', '<');
        if ($vacuum && $old)
            continue;
        $db_handle->exec('begin immediate');
        dbCopySqlite($part, $vacuum);
        // Another process, as a second container is one.
        exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('$d = new PDO('.
            var_export('sqlite:'.$db_file, true).'); $d->setAttribute('.
            'PDO::ATTR_TIMEOUT, 0); try { $d->exec("begin immediate"); echo '.
            '"in"; } catch (PDOException $e) { echo "locked"; }'), $out);
        $db_handle->exec('rollback');
        assertSame('locked', implode($out), 'vacuum '.(int)$vacuum);
        $out = array();
        $copy = new PDO('sqlite:'.$part);
        assertSame('Kitchen', $copy->query('select name from devices')
            ->fetchColumn());
        assertSame('ok', $copy->query('pragma integrity_check')
            ->fetchColumn());
        unset($copy);
    }
    tb_reset_devices();
});

test('a new database leaves no copy behind', function () {
    $dir = tb_old_app('select 1', array());
    list($rc, $out) = tb_run_in($dir, 'echo count(dbDevices());');
    assertSame('0', $out, 'rc '.$rc);
    assertCount(0, tb_copies($dir));
});

test('a page upgrades the database without upgrade.php', function () use (
    $OLD, $SEED) {
    $dir = tb_old_app($OLD, $SEED);
    file_put_contents($dir.'/page.php', "<?php\nrequire_once('".$dir.
        "/lib/functions.inc.php');\necho dbDevices()[0]['hostname'],'|',".
        "\$settings['schema_version'];\n");
    $out = array();
    exec(escapeshellarg(PHP_BINARY).' -d error_log='.
        escapeshellarg($dir.'/php.log').' '.escapeshellarg($dir.'/page.php').
        ' 2>&1', $out, $rc);
    assertSame('|'.TB_SCHEMA_VERSION, implode("\n", $out));
});

test('#100 #101 #110 the first page makes the database', function () {
    // It was only made by upgrade.php, and nothing worked where the start
    // script could not run that. "no such table: settings", or no page.
    $dir = tb_old_app('select 1', array());
    unlink($dir.'/data/olddb.sqlite3');
    file_put_contents($dir.'/page.php', "<?php\nrequire_once('".$dir.
        "/lib/functions.inc.php');\ndbSettingsUpdate('mqtt_host', 'mq');\n".
        "echo dbDeviceAdd('Lamp', '192.0.2.5', '1', '', '') ? 'added' : '';\n".
        "echo count(dbDevices()), dbLoadSettings()['mqtt_host'];\n");
    $out = array();
    exec(escapeshellarg(PHP_BINARY).' -d error_log='.
        escapeshellarg($dir.'/php.log').' '.escapeshellarg($dir.'/page.php').
        ' 2>&1', $out, $rc);
    assertSame('added1mq', implode("\n", $out));
});

test('a migration that fails changes nothing and says why', function () use (
    $OLD, $SEED) {
    // backups as a view: the first four migrations work, the last cannot.
    $dir = tb_old_app($OLD, array_merge($SEED, array(
        'CREATE VIEW backups AS SELECT id AS deviceid, name AS date FROM devices')));
    list($rc, $out) = tb_run_in($dir, 'echo "went on";');
    assertSame(1, $rc, 'it went on: '.$out);
    $log = file_get_contents($dir.'/php.log');
    assertTrue(strpos($log, 'the upgrade stopped at migration') !== false, $log);
    $pdo = new PDO('sqlite:'.$dir.'/data/olddb.sqlite3');
    $names = array();
    foreach ($pdo->query('pragma table_info(devices)') as $r)
        $names[] = $r['name'];
    assertFalse(in_array('hostname', $names), 'half of the upgrade stayed');
    assertSame('0', (string)$pdo->query("select count(*) from settings
        where name = 'schema_version'")->fetchColumn());
    assertCount(0, tb_copies($dir), 'every try would leave a copy');
});

test('no room for the copy means no upgrade', function () use ($OLD, $SEED) {
    $dir = tb_old_app($OLD, $SEED);
    // sqlite cannot write a file where a folder is, whoever runs the test
    $php = file_get_contents($dir.'/lib/schema.inc.php');
    file_put_contents($dir.'/lib/schema.inc.php', str_replace(
        "'-copy';", "'/no/such/copy';", $php, $n));
    assertSame(1, $n);
    list($rc, $out) = tb_run_in($dir, 'echo "went on";');
    assertSame(1, $rc, 'it went on: '.$out);
    assertTrue(strpos(file_get_contents($dir.'/php.log'),
        'the upgrade stopped at copying the database') !== false);
});

test('a database newer than the app is left alone', function () use (
    $OLD, $SEED) {
    $dir = tb_old_app($OLD, $SEED);
    tb_run_in($dir, 'dbSettingsUpdate("schema_version", 99);');
    list($rc, $out) = tb_run_in($dir, 'echo $settings["schema_version"];');
    assertSame('99', $out);
    assertCount(1, tb_copies($dir));
});

test('an unknown database type is named, not guessed', function () {
    $dir = tb_old_app('select 1', array());
    file_put_contents($dir.'/data/config.inc.php',
        "<?php\n\$DBType='mariadb';\n\$DBName='x';\n");
    list($rc, $out) = tb_run_in($dir, 'echo "went on";');
    assertSame(1, $rc, 'it went on: '.$out);
    assertTrue(strpos(file_get_contents($dir.'/php.log'),
        'it has to be sqlite or mysql') !== false);
});

tb_test_exit();
