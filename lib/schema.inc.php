<?php
/*
 * The database schema, as an ordered list of migrations. Loaded by
 * db.inc.php when the schema_version setting is behind.
 *
 * To change the schema add a function at the end of dbMigrations() and
 * raise TB_SCHEMA_VERSION in db.inc.php. Every migration has to be safe
 * to run again: mysql commits each ALTER on its own, so one that was
 * interrupted starts over from the top.
 */

function dbMigrations()
{
    return array(
        1 => 'dbMigrateTables',
        2 => 'dbMigrateMacAndType',     // from before 1.04 and wled
        3 => 'dbMigrateHostname',       // from before 1.07
        4 => 'dbMigrateMacSpelling',
        5 => 'dbMigrateLocked',         // from before 1.08
        6 => 'dbMigrateHttpApi',        // from before 2.00
        7 => 'dbMigrateTopic',          // from before 2.00.01
    );
}

function dbMigrate($all=false)
{
    global $db_handle;

    $mysql = $GLOBALS['DBType'] === 'mysql';
    // One lock for the whole run. A second container that starts at the
    // same moment waits here and then finds nothing left to do. Where mysql
    // cannot lock, the migrations cope with each other.
    if (!dbLock('upgrade', 60))
        throw new Exception('another TasmoBackup has been upgrading this '.
            'database for over a minute');
    if (!$mysql)
        $db_handle->exec('begin immediate');

    $running = 'reading the version';
    $copy = null;
    try {
        $settings = dbLoadSettings();
        $have = isset($settings['schema_version'])
            ? intval($settings['schema_version']) : 0;
        if (!$mysql && $have < TB_SCHEMA_VERSION) {
            $running = 'copying the database';
            $copy = dbKeepCopy($have);
        }
        foreach (dbMigrations() as $version => $migration) {
            if ($version <= $have && !$all)
                continue;
            $running = 'migration '.$version;
            $migration($mysql);
            if ($version > $have)
                dbSettingsUpdate('schema_version', $version);
        }
        if (!$mysql)
            $db_handle->exec('commit');
    } catch (Exception $e) {
        if (!$mysql) {
            try {
                $db_handle->exec('rollback');
            } catch (PDOException $gone) {
                // A full disk makes sqlite roll back by itself.
            }
            // Nothing has changed, and every request that tries again
            // would add another copy.
            if ($copy !== null)
                @unlink($copy);
        }
        throw new Exception('the upgrade stopped at '.$running.': '.
            $e->getMessage());
    } finally {
        dbUnlock('upgrade');
    }
    if ($copy !== null)
        error_log('TasmoBackup [db] kept a copy of the database in '.$copy);
    if ($have < TB_SCHEMA_VERSION)
        error_log('TasmoBackup [db] schema upgraded from version '.$have.
            ' to '.TB_SCHEMA_VERSION);
}

/*
 * A copy of the sqlite file next to the original, for going back to the
 * release before. Taken over a connection of its own, vacuum cannot run
 * inside the transaction that keeps other writers out.
 */
function dbKeepCopy($version)
{
    global $db_handle, $db_file;

    if ($db_handle->query("select count(*) from sqlite_master
            where type = 'table'")->fetchColumn() < 1)
        return null;
    $copy = preg_replace('/\.sqlite3$/', '', $db_file).'-schema'.$version.
        '-'.date('Ymd-His').'.sqlite3';
    // Gets its name when it is complete, so that a copy with that name is
    // always good to go back to.
    $part = $db_file.'-copy';
    @unlink($part);
    try {
        dbCopySqlite($part, version_compare($db_handle->query(
            'select sqlite_version()')->fetchColumn(), '3.27', '>='));
    } catch (Exception $e) {
        @unlink($part);
        throw $e;
    }
    rename($part, $copy);
    return $copy;
}

/*
 * Sqlite has "vacuum into" since 3.27, RHEL 8 has 3.26. Not with copy(), closing
 * the file would end the lock that keeps the other writers out.
 */
function dbCopySqlite($part, $vacuum)
{
    global $db_file;

    if ($vacuum) {
        $db = new PDO('sqlite:'.$db_file);
        $db->exec('vacuum into '.$db->quote($part));
        return;
    }
    if (!class_exists('SQLite3'))
        throw new Exception('it needs SQLite 3.27, or the sqlite3 extension '.
            'of PHP');
    $from = new SQLite3($db_file, SQLITE3_OPEN_READONLY);
    $to = new SQLite3($part);
    $done = $from->backup($to);
    $to->close();
    $from->close();
    if (!$done)
        throw new Exception('the copy did not work');
}

function dbAddColumn($mysql, $table, $column, $type)
{
    global $db_handle;

    $names = array();
    if ($mysql) {
        $stm = $db_handle->prepare('select column_name from
            information_schema.columns where table_schema = database()
            and table_name = ?');
        $stm->execute(array($table));
        $names = $stm->fetchAll(PDO::FETCH_COLUMN);
    } else {
        foreach ($db_handle->query('pragma table_info('.$table.')') as $row)
            $names[] = $row['name'];
    }
    if (in_array($column, $names))
        return;
    try {
        $db_handle->exec('alter table '.$table.' add column '.$column.' '.
            $type);
    } catch (PDOException $e) {
        // 1060: another container added it in the meantime
        if (!isset($e->errorInfo[1]) || $e->errorInfo[1] != 1060)
            throw $e;
    }
}

function dbMigrateTables($mysql)
{
    global $db_handle;

    $id = $mysql ? 'int(11) auto_increment primary key not null'
        : 'integer primary key autoincrement not null';
    $bigid = $mysql ? 'bigint(20) auto_increment primary key not null' : $id;
    $int = $mysql ? 'int(11)' : 'integer';

    $db_handle->exec("create table if not exists devices (
        id $id,
        name varchar(128) not null,
        ip varchar(64) not null,
        mac varchar(32) not null default '',
        hostname varchar(128) not null default '',
        type $int not null default 0,
        version varchar(128) not null,
        lastbackup datetime default null,
        noofbackups $int default null,
        password varchar(128) default null,
        http_api $int default null )");
    $db_handle->exec("create table if not exists backups (
        id $bigid,
        deviceid $int not null,
        name varchar(128) not null,
        version varchar(128) not null,
        date datetime default null,
        filename varchar(1080),
        data text,
        locked $int not null default 0".
        ($mysql ? ', index (deviceid,date)' : '')." )");
    if (!$mysql)
        $db_handle->exec('create index if not exists backupsdeviceid
            on backups(deviceid, date)');
    $db_handle->exec('create table if not exists settings (
        name varchar(128) primary key not null,
        value varchar(255) not null )');
}

function dbMigrateMacAndType($mysql)
{
    dbAddColumn($mysql, 'devices', 'mac',
        "varchar(32) not null default ''");
    dbAddColumn($mysql, 'devices', 'type', 'integer not null default 0');
}

function dbMigrateHostname($mysql)
{
    dbAddColumn($mysql, 'devices', 'hostname',
        "varchar(128) not null default ''");
}

/*
 * Rows written before macs were normalised can hold any spelling,
 * aa-bb-cc-dd-ee-ff or aabbccddeeff. Lookups fold case but cannot fold
 * separators in portable sql.
 */
function dbMigrateMacSpelling($mysql)
{
    global $db_handle;

    $upd = $db_handle->prepare('update devices set mac = ? where id = ?');
    foreach ($db_handle->query("select id,mac from devices where mac <> ''")
            ->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mac = dbNormalizeMac($row['mac']);
        if ($mac !== '' && $mac !== $row['mac'])
            $upd->execute(array($mac, $row['id']));
    }
}

function dbMigrateLocked($mysql)
{
    dbAddColumn($mysql, 'backups', 'locked', 'integer not null default 0');
}

function dbMigrateHttpApi($mysql)
{
    dbAddColumn($mysql, 'devices', 'http_api', 'integer default null');
}

function dbMigrateTopic($mysql)
{
    dbAddColumn($mysql, 'devices', 'topic',
        "varchar(128) not null default ''");
}
