<?PHP

// The scheduler in the container calls "php backupall.php --scheduled", so
// the hourly backup needs no web server, name or address to reach itself.
$scheduled = PHP_SAPI === 'cli' && in_array('--scheduled', $argv);
if (PHP_SAPI === 'cli')
    chdir(__DIR__); // the paths in the database are relative to it

require_once(__DIR__.'/lib/functions.inc.php');

if ($scheduled) {
    $result = backupAll(true, 600);
    if (is_array($result) && $result[1] > 0)
        tbLog('schedule', 'backed up '.
            ($result[1] - $result[0]).' of '.$result[1].' devices'.
            ($result[2] ? ', failed: '.implode(', ', $result[2]) : ''));
    exit(0);
}

// Any web page can make a browser open this url. Within ten minutes it
// only tells how the last run went, so nobody can overload the devices
// with it or rotate the old backups out.
$last = isset($settings['page_run'])
    ? array_map('intval', explode(' ', $settings['page_run'])) : array(0);
if (count($last) === 3 && abs(time() - $last[0]) < 600) {
    $result = array($last[1], $last[2], array());
} else {
    $result = backupAll(isset($_REQUEST['docker']), 600);
    if (is_array($result))
        dbSettingsUpdate('page_run', time().' '.$result[0].' '.$result[1]);
}

TBHeader();
if ($result === false) {
    echo tbNote(t('Scheduled backups are turned off.'));
} else {
    list($ok, $text) = tbRunBackupAll($result);
    echo tbNote($text, $ok);
}
TBFooter();
