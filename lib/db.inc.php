<?php

require_once(__DIR__.'/../data/config.inc.php');
require_once(__DIR__.'/debug.inc.php');
require_once(__DIR__.'/connect.inc.php');

global $db_handle;
global $settings;
global $db_upgrade; // true: check every migration, whatever the version says
global $db_wait;    // seconds to wait for a mysql server that is starting

// The number of the newest migration in schema.inc.php.
define('TB_SCHEMA_VERSION', 7);

$DBType = empty($DBType) ? 'sqlite' : strtolower($DBType);
$GLOBALS['DBType'] = $DBType;
// The way back in for who is locked out, see access.inc.php.
$GLOBALS['AccessOff'] = !empty($AccessOff);

/*
 * The mysql connection. $server goes into the dsn as it is, so
 * "db.example.org;port=3307" works.
 */
function dbOpenMysql($server, $name, $user, $password)
{
    $part = explode(';', $server, 2);
    $host = trim($part[0], '[]');
    $rest = (isset($part[1]) ? ';'.$part[1] : '').';dbname='.$name;
    $open = function ($to) use ($rest, $user, $password) {
        return @new \PDO('mysql:host='.tbBracketIp($to).$rest, $user,
            $password, array(\PDO::ATTR_TIMEOUT => 5));
    };

    // localhost means the unix socket to the mysql driver.
    if ($host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP))
        return $open($host);

    // Written below when only one of the addresses works, so that not
    // every page has to wait for the dead one first.
    $memo = __DIR__.'/../data/mysql-address.json';
    $known = is_file($memo) && filemtime($memo) > time() - 3600
        ? json_decode((string)file_get_contents($memo), true) : null;
    if (isset($known['host'], $known['ip']) && $known['host'] === $server) {
        try {
            return $open($known['ip']);
        } catch (\PDOException $e) {
            // Another server can have this address by now.
            @unlink($memo);
        }
    }
    try {
        return $open($host);
    } catch (\PDOException $e) {
        if ($e->getCode() != 2002)
            throw $e;
        $ip = tbReachableIp($host,
            preg_match('/;port=(\d+)/', $rest, $m) ? $m[1] : 3306);
        if ($ip === '')
            throw $e;
        $db = $open($ip);
        @file_put_contents($memo,
            json_encode(array('host' => $server, 'ip' => $ip)));
        return $db;
    }
}

function dbOpenSqlite($name)
{
    $root = dirname(__DIR__).'/';
    if (empty($name))
        $name = 'data/tasmobackupdb';
    // A bare name is a file next to the pages. Those are read only in the
    // container, and lost with it, so there it belongs into data too.
    if (strpos($name, '/') === false && !is_writable($root) &&
            !file_exists($root.$name.'.sqlite3'))
        $name = 'data/'.$name;
    if (strncmp($name, 'data/', 5) === 0)
        $name = $root.$name;
    $GLOBALS['db_file'] = $name.'.sqlite3';
    return new \PDO('sqlite:'.$name.'.sqlite3');
}

/* The settings table as an array, empty when there is no table yet. */
function dbLoadSettings()
{
    global $db_handle;

    $found = array();
    try {
        $stm = $db_handle->query('select name,value from settings');
        while ($stm && $row = $stm->fetch(PDO::FETCH_ASSOC))
            $found[$row['name']] = $row['value'];
    } catch (PDOException $e) {
        // sqlite says HY000 for every error, mysql 42S02 for this one
        if ($GLOBALS['DBType'] === 'mysql' && $e->getCode() !== '42S02')
            throw $e;
        if ($GLOBALS['DBType'] === 'sqlite' &&
                strpos($e->getMessage(), 'no such table') === false)
            throw $e;
    }
    return $found;
}

/*
 * A lock that every container on the same mysql database shares, released
 * by dbUnlock() or with the connection. Sqlite has its own for writers.
 */
function dbLockName($what)
{
    global $db_handle;

    // The server has one namespace, of 64 characters, for all databases.
    return $db_handle->quote('tasmobackup_'.$what.'_'.md5((string)
        $db_handle->query('select database()')->fetchColumn()));
}

function dbLock($what, $seconds)
{
    global $db_handle;

    if ($GLOBALS['DBType'] !== 'mysql')
        return true;
    try {
        return $db_handle->query('select get_lock('.dbLockName($what).', '.
            intval($seconds).')')->fetchColumn() == 1;
    } catch (PDOException $e) {
        return true; // Galera has no get_lock
    }
}

function dbUnlock($what)
{
    global $db_handle;

    if ($GLOBALS['DBType'] !== 'mysql')
        return;
    try {
        $db_handle->query('select release_lock('.dbLockName($what).')');
    } catch (PDOException $e) {
        // The connection is gone, and the lock with it.
    }
}

/*
 * Nothing works without the database. Say so in the log and on the page,
 * the next request tries again.
 */
function dbUnavailable($e)
{
    global $DBType, $DBServer;

    error_log('TasmoBackup [db] '.($DBType === 'mysql'
        ? 'mysql at '.$DBServer : (isset($GLOBALS['db_file'])
        ? 'sqlite file '.$GLOBALS['db_file'] : 'config')).
        ': '.$e->getMessage());
    if (PHP_SAPI === 'cli')
        exit(1);
    if (!headers_sent()) {
        while (ob_get_level() > 0) // half a page
            ob_end_clean();
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        header('Retry-After: 10');
    }
    echo "TasmoBackup cannot use its database right now.\n".
        "The reason is in the log. This page works again once the ".
        "database does.\n";
    exit;
}

// Also for a write that fails later, when the file is read only or the disk
// is full.
if (PHP_SAPI !== 'cli')
    set_exception_handler(function ($e) {
        if ($e instanceof PDOException)
            dbUnavailable($e);
        throw $e;
    });

if ($DBType !== 'sqlite' && $DBType !== 'mysql')
    dbUnavailable(new Exception('the database type is "'.$DBType.
        '", it has to be sqlite or mysql'));

$db_until = time() + (int)$db_wait;
while (true) {
    try {
        $db_handle = $DBType === 'mysql'
            ? dbOpenMysql((string)$DBServer, $DBName, $DBUser, $DBPassword)
            : dbOpenSqlite(isset($DBName) ? $DBName : '');
        break;
    } catch (PDOException $e) {
        // 2002 no connection, 2006 lost it during the login, 1040 too
        // many connections. Anything else does not get better by waiting.
        if ($DBType !== 'mysql' || time() >= $db_until ||
                !in_array($e->getCode(), array(2002, 2006, 1040)))
            dbUnavailable($e);
        if (empty($db_waiting))
            error_log('TasmoBackup [db] waiting up to '.$db_wait.
                ' seconds for mysql at '.$DBServer.': '.$e->getMessage());
        $db_waiting = true;
        sleep(2);
    }
}

// The version is one of the settings every page loads anyway, so a
// database that is behind gets its migrations from the first request that
// reaches it. A mysql server that comes up late needs no restart.
try {
    $settings = dbLoadSettings();
    if ($db_upgrade || !isset($settings['schema_version']) ||
            intval($settings['schema_version']) < TB_SCHEMA_VERSION) {
        require_once(__DIR__.'/schema.inc.php');
        dbMigrate((bool)$db_upgrade);
        $settings = dbLoadSettings();
    }
} catch (Exception $e) {
    dbUnavailable($e);
}

if(!isset($settings['backup_folder']) || $settings['backup_folder'] === '')
    $settings['backup_folder']='data/backups/';
else if(substr($settings['backup_folder'],-1) !== '/')
    $settings['backup_folder'] .= '/';

if(isset($settings['mqtt_topic_format']))
    $settings['mqtt_topic_format']=trim($settings['mqtt_topic_format']," \t\n\r\0\v/");

function dbSettingsUpdate($name,$value)
{
    global $db_handle;
    global $settings;
    $stm = $db_handle->prepare("REPLACE INTO settings(name,value) VALUES(:name,:value)");
    if(!$stm->execute(array(':value'=>$value,':name'=>$name)))
        return false;
    $settings[$name]=$value;
    return true;
}

/*
 * Device identity.
 *
 * A device is matched on mac first, then hostname, then ip. Only the
 * mac and the hostname survive a dhcp lease change, the ip is the last
 * resort and is what used to hand out a second row for a device that
 * simply moved.
 *
 * Both are compared case insensitively. Tasmota reports the mac
 * uppercase, WLED reports it lowercase and without separators, and
 * hostnames are case insensitive by definition, so a stored value can
 * easily differ in case from the one being looked up. sqlite compares
 * text case sensitively, MySQL usually does not, so the comparison is
 * folded here to make both backends behave the same.
 */

function dbNormalizeMac($mac)
{
    if(!isset($mac))
        return '';
    $mac=strtoupper(preg_replace('/[^0-9A-Fa-f]/','',$mac));
    if(strlen($mac)!=12)
        return '';
    return implode(':',str_split($mac,2));
}

function dbNormalizeHostname($hostname)
{
    if(!isset($hostname))
        return '';
    return dbFit(strtolower(trim($hostname," \t\n\r\0\x0B.")));
}

/*
 * What a device reports, cut to what a name, version or hostname column
 * takes. Mysql refuses the whole row when it is longer.
 */
function dbFit($text)
{
    return preg_match('/^.{0,128}/us', (string)$text, $m) ? $m[0]
        : substr((string)$text, 0, 128);
}

function dbDeviceFind($ip=NULL,$mac=NULL,$hostname=NULL)
{
    global $db_handle;

    $mac=dbNormalizeMac($mac);
    $hostname=dbNormalizeHostname($hostname);
    $haveip=(isset($ip) && $ip !== "");

    if($mac !== "") {
        $stm = $db_handle->prepare("select id from devices where upper(mac) = :mac");
        $stm->bindValue(':mac', $mac, PDO::PARAM_STR);
        if ($stm->execute()) {
            if (($data=$stm->fetchColumn()) > 0 )
                return $data;
        }
    }

    if($hostname !== "") {
        // Hostnames are not guaranteed unique, two devices can carry
        // the same one. A hostname match is only trusted when it does
        // not contradict a mac we already know, otherwise the pair
        // would collapse onto one row and overwrite each other.
        $stm = $db_handle->prepare("select id from devices
            where lower(hostname) = :hostname
            and (:mac = '' or mac = '' or mac is null
                 or upper(mac) = :mac)");
        $stm->bindValue(':hostname', $hostname, PDO::PARAM_STR);
        $stm->bindValue(':mac', $mac, PDO::PARAM_STR);
        if ($stm->execute()) {
            if (($data=$stm->fetchColumn()) > 0 )
                return $data;
        }
    }

    if($mac !== "" || $hostname !== "") {
        // The device said who it is and no row claims that identity.
        // The only row this can still be is one carrying no identity of
        // its own, an install from before the mac column or a device
        // that never reported one. Adopt that row and let the caller
        // fill it in. Anything else at this address is a different
        // device that inherited a freed lease, and it must not take
        // over the row that already belongs to someone.
        if($haveip) {
            $stm = $db_handle->prepare("select id from devices where ip = :ip
                and (mac = '' or mac is null)
                and (hostname = '' or hostname is null)");
            $stm->bindValue(':ip', $ip, PDO::PARAM_STR);
            if ($stm->execute()) {
                if (($data=$stm->fetchColumn()) > 0)
                    return $data;
            }
        }
        return false;
    }

    // Nothing but an address to go on.
    if($haveip) {
        $stm = $db_handle->prepare("select id from devices where ip = :ip");
        $stm->bindValue(':ip', $ip, PDO::PARAM_STR);
        if ($stm->execute()) {
            if (($data=$stm->fetchColumn()) > 0)
                return $data;
        }
    }
    return false;
}

function dbDeviceExist($ip=NULL,$mac=NULL,$hostname=NULL)
{
    return dbDeviceFind($ip,$mac,$hostname) !== false;
}

function dbDeviceIp($ip)
{
    global $db_handle;
    $stm = $db_handle->prepare("select * from devices where ip = :ip");
    $stm->bindValue(':ip', $ip, PDO::PARAM_STR);
    if (!$stm->execute()) {
        return false;
    }
    return $stm->fetchAll(PDO::FETCH_ASSOC);
}

function dbDeviceMac($mac)
{
    global $db_handle;
    $stm = $db_handle->prepare("select * from devices where upper(mac) = :mac");
    $stm->bindValue(':mac', dbNormalizeMac($mac), PDO::PARAM_STR);
    if (!$stm->execute()) {
        return false;
    }
    return $stm->fetchAll(PDO::FETCH_ASSOC);
}

function dbDeviceHostname($hostname)
{
    global $db_handle;
    $stm = $db_handle->prepare("select * from devices where lower(hostname) = :hostname");
    $stm->bindValue(':hostname', dbNormalizeHostname($hostname), PDO::PARAM_STR);
    if (!$stm->execute()) {
        return false;
    }
    return $stm->fetchAll(PDO::FETCH_ASSOC);
}

function dbDeviceId($id)
{
    global $db_handle;
    $stm = $db_handle->prepare("select * from devices where id = :id");
    $stm->bindValue(':id', $id, PDO::PARAM_INT);
    if (!$stm->execute()) {
        return false;
    }
    return $stm->fetch(PDO::FETCH_ASSOC);
}

function dbDevices()
{
    global $db_handle;
    $stm = $db_handle->prepare("select * from devices");
    if (!$stm->execute()) {
        return false;
    }
    return $stm->fetchAll(PDO::FETCH_ASSOC);
}

function dbBackupId($id)
{
    global $db_handle;

    $stm = $db_handle->prepare("select * from backups where id = :id ");
    $stm->bindValue(':id', $id, PDO::PARAM_INT);
    if (!$stm->execute()) {
        return false;
    }
    return $stm->fetch(PDO::FETCH_ASSOC);
}

function dbBackupList($id,$days=0)
{
    global $db_handle;

    $days=intval($days);
    $stm = $db_handle->prepare("select * from backups where deviceid = :id ".
        ($days>0 ? "and date < :date " : "")."order by date desc");
    $stm->bindValue(':id', $id, PDO::PARAM_INT);
    if($days>0)
        $stm->bindValue(':date', date('Y-m-d H:i:s',time()-(86400*$days)), PDO::PARAM_STR);
    if (!$stm->execute()) {
        return false;
    }
    return $stm->fetchAll(PDO::FETCH_ASSOC);
}

function dbBackupCount($id,$unlockedOnly=false)
{
    global $db_handle;

    $cond = $unlockedOnly ? " and (locked = 0 or locked is null)" : "";
    $stm = $db_handle->prepare("select count(*) from backups where deviceid = :id".$cond);
    $stm->bindValue(':id', $id, PDO::PARAM_INT);
    if (!$stm->execute()) {
        return false;
    }
    return $stm->fetchColumn();
}

function dbBackupSetLocked($backupid, $locked)
{
    global $db_handle;
    $stm = $db_handle->prepare("update backups set locked = :locked where id = :id");
    $stm->bindValue(':locked', $locked?1:0, PDO::PARAM_INT);
    $stm->bindValue(':id', intval($backupid), PDO::PARAM_INT);
    return $stm->execute() && $stm->rowCount() > 0;
}

function dbBackupLockLatest($deviceid)
{
    $list = dbBackupList($deviceid);
    if (!is_array($list) || count($list) < 1)
        return false;
    return dbBackupSetLocked($list[0]['id'], true);
}

function dbBackupTrim($id,$days,$count,$all=false,$keep=0)
{
    global $db_handle;

    $days=intval($days);
    $count=intval($count);
    if($days==0 && $count==0 && !$all)
        return true;

    $result=dbBackupList($id,$days);
    if(!is_array($result))
        return false;
    // Locked backups are excluded outright: never a removal candidate,
    // and never counted against the max-count budget either, locking
    // one is meant to preserve it on top of the normal rotation, not
    // shrink how many regular backups that rotation otherwise keeps.
    // $keep is one that stays this time, in the same way.
    $before=count($result);
    $result=array_values(array_filter($result, function($b) use ($keep) {
        return intval($b['locked'])!==1 && intval($b['id'])!==intval($keep);
    }));
    $lockedCount=$before-count($result);
    if(count($result)<1)
        return true;
    if($count>0) {
        $unlocked=dbBackupCount($id,true);
        // The locked ones are not in there, and neither is a kept one.
        if($keep>0 && ($kept=dbBackupId($keep)) && intval($kept['locked'])!==1)
            $unlocked--;
        $count=($unlocked-$count); // Number to save - total backups - Number over age = number to remove
        if($count>count($result))
            $count=count($result);
    } else {
        $count=count($result);
    }
    if($count>0) {
        tbDebug('cleanup', 'device '.$id.': removing '.$count.
            ' backup(s), '.$lockedCount.' locked one(s) protected');
        for(;$count>0;$count--) {
            $backup=array_pop($result);
            tbDebug('cleanup', 'device '.$id.': deleting '.
                basename($backup['filename']));
            unlink($backup['filename']);
            $stm = $db_handle->prepare("delete from backups where id = :id");
            $stm->execute(array(":id" => $backup['id']));
        }
        dbDeviceBackups($id);
    }
    return true;
}

function dbBackupDel($id)
{
    global $db_handle;
    $stm = $db_handle->prepare("select * from backups where id = :id");
    $stm->bindValue(':id',$id, PDO::PARAM_INT);
    if(!$stm->execute())
        return false;
    $row=$stm->fetch(PDO::FETCH_ASSOC);
    if(!is_array($row)) // nothing to delete, do not report success
        return false;
    if(intval($row['locked'])===1) { // locked backups are never deleted
        tbDebug('cleanup', 'refusing to delete backup '.$id.
            ' ('.basename($row['filename']).'), it is locked');
        return false;
    }
    if(isset($row['filename']))
        unlink($row['filename']);
    $stm = $db_handle->prepare("delete from backups where id = :id");
    $stm->bindValue(':id',$id, PDO::PARAM_INT);
    return $stm->execute();
}

function dbDevicesListBackups($count)
{
    global $db_handle;
    $stm = $db_handle->prepare("select id from devices where noofbackups > :count ");
    $stm->bindValue(':count', $count, PDO::PARAM_INT);
    if (!$stm->execute()) {
        return false;
    }
    return $stm->fetchAll(PDO::FETCH_ASSOC);
}

function dbDevicesSort()
{
    global $db_handle;
    $stm = $db_handle->prepare("select * from devices order by name desc");
    if (!$stm->execute()) {
        return false;
    }
    return $stm->fetchAll(PDO::FETCH_ASSOC);
}

function dbDeviceAdd($name, $ip, $version, $password, $mac, $type=0, $hostname='')
{
    global $db_handle;
    $stm = $db_handle->prepare("INSERT INTO devices (name,ip,mac,hostname,type,version,password) VALUES (:name, :ip, :mac, :hostname, :type, :version, :password)");
    $stm->bindValue(':name', dbFit($name), PDO::PARAM_STR);
    $stm->bindValue(':ip', $ip, PDO::PARAM_STR);
    $stm->bindValue(':mac', dbNormalizeMac($mac), PDO::PARAM_STR);
    $stm->bindValue(':hostname', dbNormalizeHostname($hostname), PDO::PARAM_STR);
    $stm->bindValue(':type', $type, PDO::PARAM_INT);
    $stm->bindValue(':version', dbFit($version), PDO::PARAM_STR);
    $stm->bindValue(':password', $password, PDO::PARAM_STR);

    return $stm->execute();
}

function dbDeviceRename($oldip, $name, $ip, $password, $mac=NULL)
{
    // Resolve a single row first. Updating straight off the address
    // rewrote every row that happened to share the old ip, and it
    // reported success even when it matched nothing at all.
    $id=dbDeviceFind($oldip,$mac,NULL);
    return $id!==false && dbDeviceUpdate($id,$name,$ip,NULL,$password);
}

/* The user says that another board is this device now. */
function dbDeviceNewBoard($id, $mac, $hostname)
{
    global $db_handle;

    $db_handle->prepare('update devices set mac = ?, hostname = ? where id = ?')
        ->execute(array(dbNormalizeMac($mac), dbNormalizeHostname($hostname), $id));
}

/* Where a Tasmota is on the broker, only asked for in its own answers. */
function dbDeviceTopic($id, $topic)
{
    global $db_handle;

    // Compared here, mysql takes Lamp and lamp for the same.
    $row = dbDeviceId($id);
    if ($row !== false && (string)$topic !== '' &&
            strpbrk($topic, "+#\0") === false && $row['topic'] !== dbFit($topic))
        $db_handle->prepare('update devices set topic = ? where id = ?')
            ->execute(array(dbFit($topic), $id));
}

/*
 * Whether a Tasmota opens its console and upgrade page from a link of ours,
 * '1' or '0' as it says, and '' when it did not say.
 */
function dbDeviceHttpApi($id, $value)
{
    global $db_handle;

    $db_handle->prepare('update devices set http_api = ? where id = ?')
        ->execute(array($value === '' ? null : ($value === '0' ? 0 : 1),
        $id));
}

function dbDeviceDelById($id)
{
    global $db_handle;
    $id=intval($id);
    if($id==0)
        return false;
    // Without its device no page would show a locked backup any more.
    if(dbBackupCount($id) > dbBackupCount($id,true))
        return false;
    dbBackupTrim($id,0,0,true);
    $stm = $db_handle->prepare("delete from devices where id = :id");
    $stm->bindValue(':id', $id, PDO::PARAM_INT);
    // execute() is true whenever the statement ran without error, even
    // when no row matched the id, rowCount() is what actually says
    // whether a device was deleted.
    return $stm->execute() && $stm->rowCount() > 0;
}

function dbDeviceDel($ip)
{
    global $db_handle;
    $stm = $db_handle->prepare("select id from devices where ip = :ip");
    $stm->bindValue(':ip', $ip, PDO::PARAM_STR);
    if (!$stm->execute())
        return false;
    return dbDeviceDelById($stm->fetchColumn());
}

function dbDeviceUpdate($id=NULL,$name=NULL,$ip=NULL,$version=NULL,$password=NULL,$mac=NULL,$type=NULL,$hostname=NULL)
{
    global $db_handle;

    // Built as a list and joined, the old string concatenation left a
    // trailing comma whenever password was the field left out.
    if(isset($mac))
        $mac=dbNormalizeMac($mac);
    if(isset($hostname))
        $hostname=dbNormalizeHostname($hostname);

    $set=array();
    if(isset($version))
        $set[]='version = :version';
    if(isset($ip))
        $set[]='ip = :ip';
    if(isset($name))
        $set[]='name = :name';
    if(isset($mac) && $mac !== '')
        $set[]='mac = :mac';
    if(isset($hostname) && $hostname !== '')
        $set[]='hostname = :hostname';
    if(isset($type))
        $set[]='type = :type';
    if(isset($password))
        $set[]='password = :password';
    if(count($set)<1)
        return false;
    $setcond=implode(', ',$set);
    if(isset($id)) {
        $stm = $db_handle->prepare('UPDATE devices SET '.$setcond.' WHERE id = :id');
    } else if(isset($mac) && $mac !== '' && isset($ip)) {
        $stm = $db_handle->prepare('UPDATE devices SET '.$setcond.' WHERE (upper(mac) = :mac ) or (ip = :ip and mac = \'\')');
    }
    if(isset($stm)) {
        if(isset($version))
            $stm->bindValue(':version', dbFit($version), PDO::PARAM_STR);
        if(isset($password))
            $stm->bindValue(':password', $password, PDO::PARAM_STR);
        if(isset($mac) && $mac !== '')
            $stm->bindValue(':mac', $mac, PDO::PARAM_STR);
        if(isset($hostname) && $hostname !== '')
            $stm->bindValue(':hostname', $hostname, PDO::PARAM_STR);
        if(isset($type))
            $stm->bindValue(':type', $type, PDO::PARAM_INT);
        if(isset($name))
            $stm->bindValue(':name', dbFit($name), PDO::PARAM_STR);
        if(isset($ip))
            $stm->bindValue(':ip', $ip, PDO::PARAM_STR);
        if(isset($id))
            $stm->bindValue(':id', $id, PDO::PARAM_INT);
        return $stm->execute();
    }
    return false;
}

function dbDeviceBackups($id,$date=NULL,$version=NULL,$name=NULL,$mac=NULL,$type=NULL,$hostname=NULL)
{
    global $db_handle;

    $count = dbBackupCount($id);
    if(isset($mac))
        $mac=dbNormalizeMac($mac);
    if(isset($hostname))
        $hostname=dbNormalizeHostname($hostname);

    $set=array();
    if(isset($version))
        $set[]='version = :version';
    if(isset($date))
        $set[]='lastbackup = :date';
    if(isset($name))
        $set[]='name = :name';
    if(isset($mac) && $mac !== '')
        $set[]='mac = :mac';
    if(isset($hostname) && $hostname !== '')
        $set[]='hostname = :hostname';
    if(isset($type))
        $set[]='type = :type';
    $set[]='noofbackups = :noofbackups';
    $stm = $db_handle->prepare('UPDATE devices SET '.implode(', ',$set).' WHERE id = :id');
    if(isset($version))
        $stm->bindValue(':version', dbFit($version), PDO::PARAM_STR);
    if(isset($mac) && $mac !== '')
        $stm->bindValue(':mac', $mac, PDO::PARAM_STR);
    if(isset($hostname) && $hostname !== '')
        $stm->bindValue(':hostname', $hostname, PDO::PARAM_STR);
    if(isset($type))
        $stm->bindValue(':type', $type, PDO::PARAM_INT);
    if(isset($name))
        $stm->bindValue(':name', dbFit($name), PDO::PARAM_STR);
    if(isset($date))
        $stm->bindValue(':date', $date, PDO::PARAM_STR);
    $stm->bindValue(':noofbackups', $count, PDO::PARAM_STR);
    $stm->bindValue(':id', $id, PDO::PARAM_INT);
    return $stm->execute();
}

function dbNewBackup($id, $name, $version, $date, $noofbackups, $filename, $mac=NULL, $type=NULL, $hostname=NULL)
{
    global $db_handle;
    if(!isset($version) || strlen($version)<2) { $version='Unknown'; }
    // Both or none, on false the caller deletes the file.
    try {
        $db_handle->beginTransaction();
        $stm = $db_handle->prepare("INSERT INTO backups(deviceid,name,version,date,filename) VALUES(:deviceid, :name, :version, :date, :filename)");
        $stm->bindValue(':deviceid', $id, PDO::PARAM_INT);
        $stm->bindValue(':name', dbFit($name), PDO::PARAM_STR);
        $stm->bindValue(':version', dbFit($version), PDO::PARAM_STR);
        $stm->bindValue(':date', $date, PDO::PARAM_STR);
        $stm->bindValue(':filename', $filename, PDO::PARAM_STR);
        $stm->execute();
        dbDeviceBackups($id,$date,$version,$name,$mac,$type,$hostname);
        return $db_handle->commit();
    } catch (PDOException $e) {
        tbLog('db', $e->getMessage());
        try {
            $db_handle->rollBack();
        } catch (PDOException $gone) {
            // The connection went away, and what was not committed too.
        }
        return false;
    }
}

