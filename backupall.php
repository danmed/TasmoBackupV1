<?PHP

// The scheduler in the container calls "php backupall.php --scheduled", so
// the hourly backup needs no web server, name or address to reach itself.
$scheduled = PHP_SAPI === 'cli' && in_array('--scheduled', $argv);
if (PHP_SAPI === 'cli')
    chdir(__DIR__); // the paths in the database are relative to it

require_once(__DIR__.'/lib/functions.inc.php');

if ($scheduled) {
    // Every container on this database has the same schedule.
    if (!dbLock('schedule', 0))
        exit(0);
    $result = backupAll(true, 600);
    if (is_array($result) && $result[1] > 0)
        error_log('TasmoBackup [schedule] backed up '.
            ($result[1] - $result[0]).' of '.$result[1].' devices');
    exit(0);
}

// Any web page can make a browser open this url. Ten minutes between
// two backups of a device keeps that from rotating the old ones out.
$result=backupAll(isset($_REQUEST['docker']), 600);

TBHeader();
if ($result === false) {
    echo tbNote(t('Scheduled backups are turned off.'));
} else {
    list($ok, $text) = tbRunBackupAll($result);
    echo tbNote($text, $ok);
}
TBFooter();
