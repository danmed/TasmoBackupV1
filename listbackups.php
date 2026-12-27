<?php
/* One device: its details, its backups and what can be done with both. */
require_once(__DIR__.'/lib/functions.inc.php');

$id = isset($_POST['id']) ? intval($_POST['id'])
    : (isset($_GET['id']) ? intval($_GET['id']) : 0);
$task = isset($_POST['task']) ? strtolower($_POST['task']) : '';
$backupid = isset($_POST['backupid']) ? intval($_POST['backupid']) : 0;
$picked = isset($_POST['backupids']) && is_array($_POST['backupids'])
    ? array_map('intval', $_POST['backupids']) : array();
$device = dbDeviceId($id);
$mine = function ($bid) use ($id) { // false for a backup of another device
    $b = dbBackupId($bid);
    return $b !== false && intval($b['deviceid']) === $id ? $b : false;
};
$gone = array(false, t('None of the selected backups could be found.'));
$result = null; // array(it worked, text or lines)

if (substr($task, -8) === 'selected' && count($picked) === 0) {
    $result = array(false, t("You didn't select any backups."));
    $task = '';
}
$picked = array_filter($picked, $mine);
switch ($task) {
    case 'singlebackup':
        $result = tbRunBackup(array_filter(array($device)));
        break;
    case 'edit':
        if ($device !== false)
            $result = tbRunEdit($id, $device['ip'],
                isset($_POST['name']) ? $_POST['name'] : $device['name'],
                isset($_POST['ip']) ? trim($_POST['ip']) : $device['ip'],
                isset($_POST['password']) ? $_POST['password'] : NULL);
        break;
    case 'delbackup':
        $backup = $mine($backupid);
        if ($backup !== false && intval($backup['locked']) === 1)
            $result = array(false, t('Locked backups cannot be deleted'));
        else
            $result = $backup !== false && dbBackupDel($backupid)
                ? array(true, t('Backup deleted')) : $gone;
        dbDeviceBackups($id);
        break;
    case 'lockbackup':
    case 'unlockbackup':
        if ($mine($backupid) !== false)
            dbBackupSetLocked($backupid, $task === 'lockbackup');
        break;
    case 'deleteselected':
        $kept = 0;
        foreach ($picked as $bid) {
            if (!dbBackupDel($bid))
                $kept++;
        }
        dbDeviceBackups($id);
        if ($kept > 0)
            $result = array(false, sprintf(tn(
                '%d locked backup was not deleted.',
                '%d locked backups were not deleted.', $kept), $kept));
        break;
    case 'downloadselected':
        downloadSelectedBackupVersions($picked); // exits when it works
        $result = $gone;
        break;
    case 'lockselected':
    case 'unlockselected':
        foreach ($picked as $bid)
            dbBackupSetLocked($bid, $task === 'lockselected');
        break;
    case 'restorebackup':
        $backup = $mine($backupid);
        if ($device === false || $backup === false) {
            $result = $gone;
        } else if (($who = tbWhoAnswers($device)) !== false &&
                $who['other'] !== false) {
            $result = array(false,
                tbMovedText($who['other']['id'], $device['ip']));
        } else if ($who !== false && $who['unknown'] &&
                !tbRestoreConfirmed($id, $who['mac'])) {
            // A new board, or a device that got the address by chance.
            $mac = dbNormalizeMac($who['mac']);
            $result = array(false, array_merge($mac === ''
                ? array(sprintf(t('%s: Device not responding to status '.
                    'request.'), $device['name']))
                : array(sprintf(t('%1$s: a device that is not in the list '.
                    'answers at %2$s.'), $device['name'], $device['ip']),
                    t('MAC address').': '.$mac),
                array(t('Nothing was restored yet, choose Restore again to '.
                    'do it anyway.'))));
        } else if ($who !== false && !tbWrongPins($backup, $device) &&
                tbWrongPins($backup, $who + $device)) {
            // It was updated after its last backup, so the question before
            // this did not say it.
            dbDeviceUpdate($id, NULL, NULL, $who['version']);
            $result = array(false, tbWrongPinsText().' '.t('Nothing was '.
                'restored yet, choose Restore again to do it anyway.'));
        } else if (sleep(1) === 0 && restoreTasmotaBackup($device['ip'], 'admin',
                $device['password'], $backup['filename'], $device['type'])) {
            if ($who !== false && dbNormalizeMac($who['mac']) !== '' &&
                    dbNormalizeMac($who['mac']) !== $device['mac'])
                dbDeviceNewBoard($id, $who['mac'], $who['hostname']);
            $result = array(true, sprintf(t('Restore sent to %s, the '.
                'device reboots to apply it'), $device['ip']));
        } else {
            $result = array(false, sprintf(t('Restore to %s failed, the '.
                'device did not accept the upload'), $device['ip']));
        }
        break;
}

$device = dbDeviceId($id);
if ($device === false) {
    TBHeader(t('Backups'), 'devices');
    echo tbNote(t('This device is not in the list.'), false);
    echo '<a class="b" href="index.php">'.tbIcon('chevron-left').
        t('Devices').'</a>';
    TBFooter();
    return;
}

list($version, $tag) = tbVersionParts($device['version']);
$firmware = tbHtml(trim(tbKind($device['type']).' '.$version.' '.
    ($tag === 'tasmota' ? '' : $tag)));
foreach (getGithubTasmotaReleaseData() as $release) {
    if (intval($device['type']) === 0 &&
            $release['tag_name'] === 'v'.$version)
        $firmware = '<a href="'.tbHtml($release['html_url']).
            '" target="_blank" rel="noopener">'.$firmware.'</a>';
}
// A WLED has no password, but a PIN that locks its settings.
$secret = intval($device['type']) === 1 ? t('Settings PIN') : t('Password');
$backups = dbBackupList($id);
TBHeader($device['name'], 'devices');
if ($result !== null)
    echo tbNote($result[1], $result[0]);
?>
<a class="back" href="index.php"><?php echo tbIcon('chevron-left').t('Devices'); ?></a>
<div class="head"><h1><?php echo tbHtml($device['name']); ?></h1><span class="sp"></span>
<button type="button" class="b hide-s" data-open="tb_edit"><?php echo tbIcon('pencil').t('Edit'); ?></button>
<button type="button" class="b main" data-task="singlebackup" data-id="<?php echo $id; ?>" data-busy><?php echo tbIcon('arrow-repeat').tbSwap(t('Back up now'), t('Backing up...')); ?></button>
<div><?php echo tbMenu(sprintf(t('Actions for %s'), $device['name']),
    array_merge(array(tbItem('pencil', t('Edit'),
        array('data-open' => 'tb_edit'), 'only-s')),
        tbDeviceLinks($device), array('<hr>', tbDeleteItem($device)))); ?></div></div>
<div class="box facts">
<div><span><?php echo t('IP address'); ?></span><a class="num" href="http://<?php echo tbHtml(tbUrlHost($device['ip'])); ?>/" target="_blank" rel="noopener"><?php echo tbHtml($device['ip']); ?></a></div>
<?php if ((string)$device['hostname'] !== '') { ?>
<div><span><?php echo t('Hostname'); ?></span><a href="http://<?php echo tbHtml($device['hostname']); ?>/" target="_blank" rel="noopener"><?php echo tbHtml($device['hostname']); ?></a></div>
<?php } if ((string)$device['mac'] !== '') { ?>
<div><span><?php echo t('MAC address'); ?></span><i class="num"><?php echo tbHtml($device['mac']); ?></i></div>
<?php } ?>
<div><span><?php echo t('Firmware'); ?></span><?php echo $firmware; ?></div>
<div><span><?php echo $secret; ?></span><?php echo tbDevicePassword($device) !== '' ? t('Saved') : t('None'); ?></div>
<div><span><?php echo t('Last backup'); ?></span><?php echo str_replace(array('<span', '</span>'), array('<i', '</i>'), tbLastBackup($device['lastbackup'])); ?></div>
</div>
<?php if (count($backups) === 0) { ?>
<div class="box empty"><h2><?php echo t('No backups yet'); ?></h2><p><?php echo t('Back up now to make the first one.'); ?></p></div>
<?php } else { ?>
<div class="top">
<div class="tools" id="tb_tools"><b><?php echo t('Backups'); ?></b></div>
<form method="POST" action="listbackups.php?id=<?php echo $id; ?>" id="tb_bulk" class="tools sel off">
<?php echo tbCsrfField(); ?>

<input type="hidden" name="id" value="<?php echo $id; ?>">
<b data-count="<?php echo tbHtml(t('%d selected')); ?>"></b><span class="gap"></span>
<button type="button" class="b sm only-s" data-all><?php echo t('Select all'); ?></button>
<button class="b sm" name="task" value="downloadselected"><?php echo tbIcon('download').t('Download'); ?></button>
<button class="b sm" name="task" value="lockselected"><?php echo tbIcon('lock-fill').t('Lock'); ?></button>
<button class="b sm" name="task" value="unlockselected"><?php echo tbIcon('unlock').t('Unlock'); ?></button>
<button class="b sm bad" name="task" value="deleteselected" data-names data-confirm="<?php echo tbHtml(t('Delete the selected backups?')); ?>" data-text="<?php echo tbHtml(t('Locked backups are kept.')); ?>" data-yes="<?php echo tbHtml(t('Delete')); ?>"><?php echo tbIcon('trash3').t('Delete'); ?></button>
<button type="button" class="b icon" data-clear aria-label="<?php echo tbHtml(t('Clear selection')); ?>"><?php echo tbIcon('x-lg'); ?></button>
</form>
</div>
<div class="box"><table class="t" data-list>
<thead><tr><th class="c"><input type="checkbox" aria-label="<?php echo tbHtml(t('Select all')); ?>"></th><?php echo tbSortable(t('Backup'), 'descending').tbSortable(t('Version')); ?><th class="r"></th></tr></thead>
<tbody>
<?php
    foreach ($backups as $b) {
        $when = tbFormatDateTime($b['date']);
        $locked = intval($b['locked']) === 1;
        $by = array('data-id' => $id, 'data-backupid' => $b['id']);
        $restore = $by + array('data-task' => 'restorebackup',
            'data-confirm' => sprintf(t('Restore this backup to %s?'), $device['name']),
            'data-text' => sprintf(t('The device gets the settings from '.
                'the backup of %s. Its current settings are lost.'), $when).
                (tbWrongPins($b, $device) ? ' '.tbWrongPinsText() : ''),
            'data-yes' => t('Restore'), 'data-busy' => t('Restoring...'));
        $download = $by + array('data-task' => 'download',
            'data-action' => 'index.php');
        $menu = array(
            tbItem('arrow-counterclockwise', t('Restore'), $restore, 'only-s'),
            tbItem('download', t('Download'), $download, 'only-s'),
            $locked
                ? tbItem('unlock', t('Unlock'), $by + array('data-task' => 'unlockbackup'))
                : tbItem('lock-fill', t('Lock'), $by + array('data-task' => 'lockbackup')),
            tbItem('trash3', t('Delete'), $by + ($locked
                ? array('disabled' => true,
                    'title' => t('Locked backups cannot be deleted'))
                : array('data-task' => 'delbackup',
                    'data-confirm' => t('Delete this backup?'),
                    'data-text' => $when, 'data-yes' => t('Delete'))), 'bad'));
        $attr = function ($list) {
            $out = '';
            foreach ($list as $k => $v)
                $out .= $v === true ? ' '.$k : ' '.$k.'="'.tbHtml($v).'"';
            return $out;
        };
        list($version, $tag) = tbVersionParts($b['version']);
?>
<tr><td class="c"><input type="checkbox" name="backupids[]" value="<?php echo intval($b['id']); ?>" form="tb_bulk" aria-label="<?php echo tbHtml(sprintf(t('Select %s'), $when)); ?>"></td>
<td class="n num" data-order="<?php echo tbHtml($b['date']); ?>"><b class="one"><?php echo tbHtml($when); ?></b><?php if ($locked) echo '<span class="sub lock">'.tbIcon('lock-fill').t('Locked').'</span>'; if ($b['name'] !== $device['name']) echo '<small class="sub">'.tbHtml($b['name']).'</small>'; ?></td>
<td class="last num fw" data-order="<?php echo tbHtml($b['version']); ?>"><span class="sub inline same"><?php echo tbHtml(trim($version.' '.($tag === 'tasmota' ? '' : $tag))); ?></span></td>
<td class="r go"><button type="button" class="b sm hide-s"<?php echo $attr($restore); ?>><?php echo tbIcon('arrow-counterclockwise').tbSwap(t('Restore'), t('Restoring...')); ?></button> <button type="button" class="b sm hide-s"<?php echo $attr($download); ?>><?php echo tbIcon('download').t('Download'); ?></button><?php echo tbMenu(sprintf(t('Actions for %s'), $when), $menu); ?></td></tr>
<?php
    }
?>
</tbody></table><div class="foot"><?php echo tbHtml(sprintf(tn('%d backup', '%d backups', count($backups)), count($backups))); ?></div></div>
<?php } ?>
<dialog id="tb_edit" aria-labelledby="tb_edit_h"<?php if (isset($_GET['edit']) && $task === '') echo ' data-show'; ?>><?php echo tbDialogHead('tb_edit_h', sprintf(t('Edit %s'), $device['name'])); ?><form method="POST" action="listbackups.php?id=<?php echo $id; ?>" class="in-body">
<?php echo tbCsrfField(); ?>

<input type="hidden" name="task" value="edit"><input type="hidden" name="id" value="<?php echo $id; ?>">
<label class="f"><?php echo t('Name'); ?><input class="in" name="name" required autofocus value="<?php echo tbHtml($device['name']); ?>"></label>
<label class="f"><?php echo t('IP address'); ?><input class="in num" name="ip" required value="<?php echo tbHtml($device['ip']); ?>"></label>
<label class="f"><?php echo $secret; ?><input class="in" type="password" name="password" autocomplete="new-password" value="<?php echo tbSavedPassword(tbDevicePassword($device)); ?>></label>
<button class="b main" data-busy><?php echo tbIcon('check-lg').tbSwap(t('Save'), t('Saving...')); ?></button></form></dialog>
<?php
TBFooter();
