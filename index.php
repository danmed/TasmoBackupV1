<?php
require_once(__DIR__.'/lib/functions.inc.php');
require_once(__DIR__.'/lib/mqtt.inc.php');

global $settings;

$task = isset($_POST['task']) ? strtolower($_POST['task']) : '';
$id = isset($_POST['id']) ? intval($_POST['id']) : 0;
$ip = isset($_POST['ip']) ? $_POST['ip'] : '';
$name = isset($_POST['name']) ? $_POST['name'] : NULL;
$password = isset($_POST['password']) ? $_POST['password'] : '';
$user = isset($settings['tasmota_username'])
    ? $settings['tasmota_username'] : 'admin';
if (isset($_POST['user']))
    $user = $_POST['user'];
// Our own forms leave the password out instead of printing the saved
// one. A script that posts an empty password still means empty.
if ($password === '' && isset($_POST['usedefault']) &&
        isset($settings['tasmota_password']))
    $password = $settings['tasmota_password'];

$none = array(false, t("You didn't select any devices."));
$result = null; // array(it worked, text or lines)

switch ($task) {
    case 'discover':
        $text = addTasmotaDevice($ip, $user, $password, false, false, null,
            $ok);
        $result = array($ok, $text);
        break;
    case 'discoverall':
        $result = $none;
        if (is_array($ip) && count($ip) > 0) {
            $result = array(true, array());
            // The scan has seen what each one is and whether it wants the
            // password, no need to ask again.
            $types = isset($_POST['types'])
                ? json_decode((string)$_POST['types'], true) : null;
            foreach ($ip as $i) {
                $type = isset($types[$i][0], $types[$i][1]) &&
                    in_array($types[$i][0], array(0, 1, 2), true)
                    ? $types[$i][0] : null;
                $result[1][] = addTasmotaDevice($i, $user, $password,
                    $type !== null, false, $type, $ok,
                    $type === null || $types[$i][1] ? null : '',
                    isset($types[$i][2]) && is_string($types[$i][2])
                    ? $types[$i][2] : '');
                $result[0] = $result[0] && $ok;
            }
        }
        break;
    case 'edit':
        $old_ip = isset($_POST['oldip']) ? $_POST['oldip'] : '';
        $result = tbRunEdit($id, $old_ip, $name, $ip,
            isset($_POST['password']) ? $password : NULL);
        break;
    case 'download':
        downloadTasmotaBackup(dbBackupId(isset($_POST['backupid'])
            ? intval($_POST['backupid']) : 0));
        // Only a missing backup gets here, the download exits.
        $result = array(false,
            t('None of the selected backups could be found.'));
        break;
    case 'singlebackup':
        $devices = $id > 0 ? array_filter(array(dbDeviceId($id)))
            : dbDeviceIp($ip);
        $result = tbRunBackup($devices);
        break;
    case 'backupall':
        $result = tbRunBackupAll(backupAll());
        break;
    case 'delete':
        $devices = $id > 0 ? array_filter(array(dbDeviceId($id)))
            : array_slice(dbDeviceIp($ip), 0, 1);
        $result = tbRunDelete($devices);
        break;
    case 'deleteselected':
        $result = $none;
        if (count($devices = tbPicked()) > 0)
            $result = tbRunDelete($devices);
        break;
    case 'lockselected':
        $result = $none;
        if (count($devices = tbPicked()) > 0) {
            $result = array(true, array());
            foreach ($devices as $d) {
                $done = dbBackupLockLatest($d['id']);
                $result[0] = $result[0] && $done;
                $result[1][] = sprintf($done ? t('%s: latest backup locked')
                    : t('%s: no backup to lock yet'), $d['name']);
            }
        }
        break;
    case 'downloadselected':
        $result = $none;
        if (count(tbPicked()) > 0) {
            // Exits on success, only having nothing to send returns.
            downloadSelectedBackups($_POST['ids']);
            $result = array(false, t('No backups were available for the '.
                'selected devices.'));
        }
        break;
    case 'sendcommand':
        $command = isset($_POST['command']) ? trim($_POST['command']) : '';
        $result = $none;
        if ($command === '') {
            $result = array(false, t('Enter a command to send.'));
        } else if (count($devices = tbPicked()) > 0) {
            $result = array(true, array());
            foreach ($devices as $d) {
                if (intval($d['type']) === 1) {
                    $result[0] = false;
                    $result[1][] = sprintf(t('%s: WLED devices do not '.
                        'support console commands.'), $d['name']);
                    continue;
                }
                $sent = sendDeviceCommand($d['ip'], 'admin',
                    $d['password'], $command, $d['type']);
                $result[0] = $result[0] && $sent;
                $result[1][] = sprintf($sent ? t('%s: command sent')
                    : t('%s: command failed'), $d['name']);
            }
        }
        break;
}

$show_hostname = !(isset($settings['hide_hostname_column']) &&
    $settings['hide_hostname_column']=='Y');
$show_mac = isset($settings['hide_mac_column']) &&
    $settings['hide_mac_column']=='N';
$mqtt = tbUseMqtt();

$devices = dbDevicesSort();
$overdue = $never = 0;
foreach ($devices as $d) {
    $state = tbBackupState($d['lastbackup']);
    if ($state === 'none')
        $never++;
    else if ($state !== '')
        $overdue++;
}

// The setting stores 0 name, 1 ip, 3 version, 4 last backup.
$sort = isset($settings['sort']) ? intval($settings['sort']) : 0;
$sorted = function ($n) use ($sort) {
    if ($n === 0 && !in_array($sort, array(1, 3, 4)))
        return 'ascending';
    return $n === $sort ? 'ascending' : 'none';
};

TBHeader('', 'devices');
if ($result !== null)
    echo tbNote($result[1], $result[0]);

if (count($devices) === 0) {
?>
<div class="box empty"><h2><?php echo t('No devices yet'); ?></h2><p><?php echo t('Find the Tasmota, WLED and OpenBeken devices on your network to start backing them up.'); ?></p><button type="button" class="b main" data-open="tb_add"><?php echo tbIcon('plus-lg').t('Add devices'); ?></button></div>
<?php
} else {
?>
<div class="top">
<div class="tools" id="tb_tools">
<div class="find"><?php echo tbIcon('search'); ?><input type="search" id="tb_find" placeholder="<?php echo tbHtml(t('Search')); ?>" aria-label="<?php echo tbHtml(t('Search')); ?>"></div>
<?php if ($overdue + $never > 0) { ?>
<div class="pick"><button type="button" class="on" aria-pressed="true" data-state=""><?php echo tbHtml(sprintf(t('All %d'), count($devices))); ?></button><?php
    if ($overdue > 0)
        echo '<button type="button" aria-pressed="false" data-state="warn bad">'.tbHtml(sprintf(t('Overdue %d'), $overdue)).'</button>';
    if ($never > 0)
        echo '<button type="button" aria-pressed="false" data-state="none">'.tbHtml(sprintf(t('Never backed up %d'), $never)).'</button>';
?></div>
<?php } ?>
<span class="gap hide-s"></span>
<button type="button" class="b" data-task="backupall" data-busy><?php echo tbIcon('arrow-repeat').tbSwap(t('Back up all'), t('Backing up...')); ?></button>
<button type="button" class="b main" data-open="tb_add"><?php echo tbIcon('plus-lg').t('Add devices'); ?></button>
</div>
<dialog id="tb_command" aria-labelledby="tb_command_h"><?php echo tbDialogHead('tb_command_h', t('Send a command')); ?><div class="in-body">
<label class="f"><?php echo t('Console command'); ?><input class="in" name="command" form="tb_bulk" required autofocus autocomplete="off" placeholder="Power1 ON"><small><?php echo t('Runs on every selected Tasmota and OpenBeken device.'); ?></small></label>
<button class="b main" form="tb_bulk" name="task" value="sendcommand" data-busy><?php echo tbIcon('terminal').tbSwap(t('Send'), t('Sending...')); ?></button></div></dialog>
<form method="POST" action="index.php" id="tb_bulk" class="tools sel off">
<?php echo tbCsrfField(); ?>

<b data-count="<?php echo tbHtml(t('%d selected')); ?>"></b><span class="gap"></span>
<button type="button" class="b sm only-s" data-all><?php echo t('Select all'); ?></button>
<button class="b sm" name="task" value="downloadselected" formnovalidate><?php echo tbIcon('download').t('Download'); ?></button>
<button class="b sm" name="task" value="lockselected" formnovalidate><?php echo tbIcon('lock-fill').t('Lock latest'); ?></button>
<button type="button" class="b sm" data-open="tb_command"><?php echo tbIcon('terminal').t('Command'); ?></button>
<button class="b sm bad" name="task" value="deleteselected" formnovalidate data-names data-confirm="<?php echo tbHtml(t('Delete the selected devices?')); ?>" data-text="<?php echo tbHtml(t('This also deletes their backups.')); ?>" data-yes="<?php echo tbHtml(t('Delete')); ?>"><?php echo tbIcon('trash3').t('Delete'); ?></button>
<button type="button" class="b icon" data-clear aria-label="<?php echo tbHtml(t('Clear selection')); ?>"><?php echo tbIcon('x-lg'); ?></button>
</form>
</div>
<div class="box"><table class="t" data-list="devices">
<thead><tr><th class="c"><input type="checkbox" aria-label="<?php echo tbHtml(t('Select all')); ?>"></th><?php echo tbSortable(t('Name'), $sorted(0)).
    tbSortable(t('IP address'), $sorted(1)).
    ($show_mac ? tbSortable(t('MAC address')) : '').
    tbSortable(t('Firmware'), $sorted(3)).
    tbSortable(t('Last backup'), $sorted(4)).tbSortable(t('Backups')); ?><th class="r"></th></tr></thead>
<tbody>
<?php
    foreach ($devices as $d) {
        $page = 'listbackups.php?id='.intval($d['id']);
        list($version, $tag) = tbVersionParts($d['version']);
        $menu = array_merge(array(
            tbItem('arrow-repeat', t('Back up now'), array(
                'data-task' => 'singlebackup', 'data-id' => $d['id'],
                'data-busy' => t('Backing up...'))),
            tbItem('pencil', t('Edit'), array('href' => $page.'&edit=1')),
            '<hr>'), tbDeviceLinks($d), array('<hr>', tbDeleteItem($d)));
?>
<tr data-state="<?php echo tbBackupState($d['lastbackup']); ?>"><td class="c"><input type="checkbox" name="ids[]" value="<?php echo intval($d['id']); ?>" form="tb_bulk" aria-label="<?php echo tbHtml(sprintf(t('Select %s'), $d['name'])); ?>"></td>
<td class="n" data-order="<?php echo tbHtml($d['name']); ?>"><a class="dev" href="<?php echo tbHtml($page); ?>"><span><b><?php echo tbHtml($d['name']); ?></b><?php if ($show_hostname && (string)$d['hostname'] !== '') echo '<small>'.tbHtml($d['hostname']).'</small>'; ?></span></a></td>
<td class="x num"><?php echo tbHtml($d['ip']); ?></td><?php if ($show_mac) echo '<td class="x num">'.tbHtml($d['mac']).'</td>'; ?>

<td class="x num fw" data-order="<?php echo tbHtml($d['version']); ?>"><?php echo tbKind($d['type']).' '.tbHtml($version); if ($tag !== '' && $tag !== 'tasmota') echo ' <span class="sub inline">'.tbHtml($tag).'</span>'; ?></td>
<td class="last" data-order="<?php echo tbHtml($d['lastbackup']); ?>"><?php echo tbLastBackup($d['lastbackup']); ?></td>
<?php echo tbCountCell($d['noofbackups']); ?>

<td class="r"><?php echo tbMenu(sprintf(t('Actions for %s'), $d['name']), $menu); ?></td></tr>
<?php
    }
?>
</tbody></table><?php echo tbNoMatch(); ?><div class="foot"><?php echo tbHtml(sprintf(tn('%d device', '%d devices', count($devices)), count($devices))); ?></div></div>
<?php
}
?>
<dialog id="tb_add" aria-labelledby="tb_add_h"><?php echo tbDialogHead('tb_add_h', t('Add devices')); ?><form method="POST" action="scan.php" class="in-body">
<?php echo tbCsrfField(); ?>

<input type="hidden" name="usedefault" value="1">
<?php if ($mqtt) { ?>
<div class="seg"><label><input type="radio" name="task" value="scan" data-part checked><?php echo t('Scan the network'); ?></label><label><input type="radio" name="task" value="mqtt" data-part><?php echo t('Ask over MQTT'); ?></label></div>
<?php } else { ?>
<input type="hidden" name="task" value="scan">
<?php } ?>
<label class="f" data-for="scan"><?php echo t('Address or range'); ?><input class="in num" name="range" required autofocus autocomplete="off"><small><?php echo tbHtml(sprintf(t('For example %1$s or %2$s'), '192.168.1.20', '192.168.1.1-255')); ?></small></label>
<?php if ($mqtt) { ?>
<label class="f" data-for="mqtt" hidden><?php echo t('Group topic'); ?><input class="in" name="mqtt_topic" disabled value="<?php echo tbHtml(mqttGroupTopic()); ?>"></label>
<?php } ?>
<label class="f"><?php echo t('Device password'); ?><input class="in" type="password" name="password" autocomplete="new-password"><small><?php echo t('Leave empty to use the default password from the settings.'); ?></small></label>
<button class="b main" data-busy><?php echo tbIcon('search').tbSwap(t('Find devices'), t('Searching...')); ?></button></form></dialog>
<?php
TBFooter();
