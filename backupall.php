<?PHP

require_once(__DIR__.'/lib/functions.inc.php');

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
