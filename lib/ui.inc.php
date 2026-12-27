<?php
/*
 * The page frame and the small pieces the pages share.
 *
 * Scripts and styles only come from files, never from the page itself,
 * so the Content-Security-Policy below stops anything a device might
 * manage to put into a page from running. Pass data to scripts in
 * data- attributes.
 */

/*
 * Stands for a saved password in a form, so the page itself has none. It
 * looks like the dots it always was, and coming back it changes nothing.
 */
define('TB_SAVED', 'tb:saved');

/* The password of a device. What a WLED cannot take as PIN is none. */
function tbDevicePassword($device)
{
    return intval($device['type']) === 1 && !tbIsPin($device['password'])
        ? '' : (string)$device['password'];
}

function tbSavedPassword($password)
{
    return (string)$password === '' ? '"' : TB_SAVED.'" data-saved';
}

function tbIcon($name)
{
    return '<svg class="i" aria-hidden="true"><use href="images/icons.svg?v='.
        rawurlencode($GLOBALS['VERSION']).'#'.$name.'"></use></svg>';
}

function TBHeader($title='', $active='', $redirect=false)
{
    global $settings;

    if (!headers_sent()) {
        header("Content-Security-Policy: default-src 'self'; ".
            "img-src 'self' data:; object-src 'none'; base-uri 'none'; ".
            "form-action 'self'");
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
    }
    $theme = isset($settings['theme']) &&
        in_array($settings['theme'], array('light', 'dark'), true)
        ? $settings['theme'] : 'auto';
    $v = '?v='.rawurlencode($GLOBALS['VERSION']);
?>
<!DOCTYPE html>
<html lang="<?php echo tbHtml(tbLang()); ?>"<?php if (tbLang() === 'he') echo ' dir="rtl"'; ?> data-theme="<?php echo $theme; ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if ($redirect !== false) { ?>
<meta http-equiv="refresh" content="<?php echo intval($redirect); ?>;url=index.php">
<?php } ?>
<title><?php echo $title === '' ? 'TasmoBackup' : tbHtml(sprintf(t('TasmoBackup: %s'), $title)); ?></title>
<link rel="icon" sizes="16x16 32x32 64x64" href="favicon.ico">
<link rel="icon" type="image/png" sizes="192x192" href="favicon/192.png">
<link rel="apple-touch-icon" sizes="180x180" href="favicon/180.png">
<link rel="stylesheet" href="resources/app.css<?php echo $v; ?>">
<script src="resources/theme.js<?php echo $v; ?>"></script>
</head>
<body>
<div class="bar"><div><b>TasmoBackup</b><a href="index.php"<?php if ($active === 'devices') echo ' class="on" aria-current="page"'; ?>><?php echo t('Devices'); ?></a><a href="settings.php"<?php if ($active === 'settings') echo ' class="on" aria-current="page"'; ?>><?php echo t('Settings'); ?></a></div></div>
<main>
<?php
}

function TBFooter()
{
    $v = '?v='.rawurlencode($GLOBALS['VERSION']);
?>
</main>
<div class="by"><a href="https://github.com/danmed/TasmoBackupV1" target="_blank" rel="noopener"><?php echo sprintf(
    t('TasmoBackup %s by Dan Medhurst'), tbHtml($GLOBALS['VERSION'])); ?></a></div>
<dialog id="tb_confirm" role="alertdialog" aria-labelledby="tb_confirm_h" aria-describedby="tb_confirm_p"><form method="dialog"><header><h2 id="tb_confirm_h"></h2></header><div class="in-body"><p id="tb_confirm_p"></p><div class="two"><button class="b" value="no"><?php echo t('Cancel'); ?></button><button class="b main" value="yes"></button></div></div></form></dialog>
<form method="POST" id="tb_act"><?php echo tbCsrfField(); ?><input type="hidden" name="task"><input type="hidden" name="id"><input type="hidden" name="backupid"></form>
<script src="resources/app.js<?php echo $v; ?>"></script>
</body>
</html>
<?php
}

/* What an action did, shown at the top of the page it returns to. */
function tbNote($text, $ok=true)
{
    $lines = array_map('tbHtml', is_array($text) ? $text : array($text));
    return '<div class="note'.($ok ? '' : ' bad').'" role="status"><div>'.
        implode('<br>', $lines).'</div></div>';
}

/*
 * Two texts in the room of the longer one, a button shows the second
 * while it works. It must not change its size and push others around.
 */
function tbSwap($text, $busy)
{
    return '<span class="swap"><span>'.tbHtml($text).'</span><span>'.
        tbHtml($busy).'</span></span>';
}

/*
 * One entry of a menu. A link when it has an href, otherwise a button
 * that posts its data- attributes through the form in the footer.
 */
function tbItem($icon, $label, $attr, $class='')
{
    $tag = isset($attr['href']) ? 'a' : 'button';
    $out = '<'.$tag.' class="'.trim('item '.$class).'"';
    if ($tag === 'button')
        $out .= ' type="button"';
    foreach ($attr as $k => $v)
        $out .= $v === true ? ' '.$k : ' '.$k.'="'.tbHtml($v).'"';
    return $out.'>'.tbIcon($icon).'<span>'.tbHtml($label).'</span></'.
        $tag.'>';
}

function tbMenu($label, $items)
{
    static $n = 0;

    $id = 'tb_menu'.(++$n);
    return '<button type="button" class="b icon" popovertarget="'.$id.
        '" aria-label="'.tbHtml($label).'">'.tbIcon('three-dots-vertical').
        '</button><div popover class="menu" id="'.$id.'">'.
        implode('', $items).'</div>';
}

/* A column to sort by. $order is ascending or descending when it starts so. */
function tbSortable($label, $order='none')
{
    return '<th aria-sort="'.$order.'"><button type="button" class="sort">'.
        $label.'</button></th>';
}

/* Below a list, for when the search leaves nothing of it. */
function tbNoMatch()
{
    return '<div class="foot" data-nomatch hidden>'.
        t('No matching records found').'</div>';
}

/* Give the dialog aria-labelledby with the same id. */
function tbDialogHead($id, $title)
{
    return '<header><h2 id="'.$id.'">'.tbHtml($title).'</h2><button type="button" '.
        'class="b icon" data-close aria-label="'.tbHtml(t('Close')).'">'.
        tbIcon('x-lg').'</button></header>';
}

function tbKind($type)
{
    $kinds = array(1 => 'WLED', 2 => 'OpenBeken');
    $type = intval($type);
    return isset($kinds[$type]) ? $kinds[$type] : 'Tasmota';
}

/* "15.1.0(tasmota32)" as array('15.1.0', 'tasmota32'). */
function tbVersionParts($version)
{
    $version = (string)$version;
    $pos = strpos($version, '(');
    if (!$pos)
        return array($version, '');
    return array(substr($version, 0, $pos),
        trim(substr($version, $pos), '()'));
}

/* The warning for a backup that tbWrongPins() is true for. */
function tbWrongPinsText()
{
    return t('This backup is from before Tasmota 9.1. On 16.1 or newer its '.
        'relays and buttons would be wrong. Restore it on Tasmota 9.1 to '.
        '16.0 and update after that.');
}

/*
 * Tasmota 16.1 takes a backup from before 9.1 but no longer converts the
 * pins in it.
 *   src: ConvertGpios(), support_tasmota.ino:2062 @v16.0.0, gone @v16.1.0
 */
function tbWrongPins($backup, $device)
{
    $from = preg_replace('/[^0-9.].*$/', '', $backup['version']);
    return intval($device['type']) === 0 && intval($from) > 0 &&
        version_compare($from, '9.1', '<') && version_compare(
        preg_replace('/[^0-9.].*$/', '', $device['version']), '16.1', '>=');
}

/* The device's own pages. Tasmota, WLED and OpenBeken name them apart. */
function tbDeviceLinks($device)
{
    $base = 'http://'.tbUrlHost($device['ip']);
    $new = array('target' => '_blank', 'rel' => 'noopener');
    $page = array(
        0 => array('/cs', '/up'), // not /u1, that starts the upgrade
        1 => array('', '/update'),
        2 => array('/cmd_tool', '/ota'));
    $type = intval($device['type']);
    list($console, $upgrade) = isset($page[$type]) ? $page[$type] : $page[0];
    $items = array(tbItem('box-arrow-up-right', t('Open device page'),
        array('href' => $base.'/') + $new));
    // Without SetOption128 a Tasmota answers the other two only from its
    // own pages. Its main page has buttons for both.
    if ($type === 0 && (string)$device['http_api'] === '0')
        return $items;
    if ($console !== '')
        $items[] = tbItem('terminal', t('Open console'),
            array('href' => $base.$console) + $new);
    $items[] = tbItem('upload', t('Firmware upgrade'),
        array('href' => $base.$upgrade) + $new);
    return $items;
}

function tbDeleteItem($device)
{
    return tbItem('trash3', t('Delete'), array(
        'data-task' => 'delete', 'data-id' => $device['id'],
        'data-action' => 'index.php',
        'data-confirm' => sprintf(t('Delete %s?'), $device['name']),
        'data-text' => t('This also deletes its backups.'),
        'data-yes' => t('Delete')), 'bad');
}

/* "2 hours ago". The exact time goes into a title next to it. */
function tbAgo($value)
{
    $ts = isset($value) ? strtotime($value) : false;
    if ($ts === false || $ts <= 0)
        return t('Never');
    $s = max(0, time() - $ts);
    if ($s < 60)
        return t('Just now');
    if ($s < 3600)
        return sprintf(tn('%d minute ago', '%d minutes ago',
            intval($s / 60)), intval($s / 60));
    if ($s < 172800)
        return sprintf(tn('%d hour ago', '%d hours ago',
            intval($s / 3600)), intval($s / 3600));
    return sprintf(tn('%d day ago', '%d days ago',
        intval($s / 86400)), intval($s / 86400));
}

/*
 * How a last backup compares to the schedule: '', 'warn' after two
 * missed runs, 'bad' after eight, 'none' when there never was one.
 */
function tbBackupState($value)
{
    global $settings;

    $ts = isset($value) ? strtotime($value) : false;
    if ($ts === false || $ts <= 0)
        return 'none';
    $hours = isset($settings['backup_minhours'])
        ? intval($settings['backup_minhours']) : 23;
    if ($hours <= 0)
        return '';
    $age = (time() - $ts) / 3600;
    return $age > $hours * 8 ? 'bad' : ($age > $hours * 2.2 ? 'warn' : '');
}

/*
 * How a number of backups looks: 'bad' for none, 'warn' for one or two.
 * Someone who keeps at most one or two has enough with that many.
 */
function tbCountState($count)
{
    global $settings;

    $keep = isset($settings['backup_maxcount'])
        ? intval($settings['backup_maxcount']) : 0;
    if ($count < 1)
        return 'bad';
    return $count < ($keep > 0 ? min(3, $keep) : 3) ? 'warn' : '';
}

function tbCountCell($count)
{
    $count = intval($count);
    $state = tbCountState($count);
    if ($state === '') // an invisible dot, so that all numbers line up
        return '<td class="x num" data-order="'.$count.
            '"><span class="st plain">'.$count.'</span></td>';
    // Phones have no room for the number, except when it is a problem.
    return '<td class="x low num" data-order="'.$count.'"><span class="st '.
        $state.'"><span class="hide-s">'.$count.'</span><span class="only-s">'.
        tbHtml(sprintf(tn('%d backup', '%d backups', $count), $count)).
        '</span></span></td>';
}

function tbLastBackup($value)
{
    $state = tbBackupState($value);
    return '<span class="st '.$state.'"'.($state === 'none' ? '' :
        ' title="'.tbHtml(tbFormatDateTime($value)).'"').'>'.
        tbHtml(tbAgo($value)).'</span>';
}

/*
 * One device that answered. New ones start ticked. One that is in the
 * list already can be ticked to store this password and its firmware.
 */
function tbFound($ip, $name, $type, $version, $mac, $hostname)
{
    global $rows, $new;

    $id = dbDeviceFind($ip, $mac, $hostname);
    $row = $id === false ? false : dbDeviceId($id);
    $known = $row !== false && tbSameAddress($row['ip'], $ip);
    if ($known)
        $where = t('Already in the list');
    else {
        $new++;
        $where = $row === false ? '' : sprintf(
            t('In the list as %1$s at %2$s'), $row['name'], $row['ip']);
    }
    if ($name === '')
        $name = $ip;
    list($number, $tag) = tbVersionParts($version);
    $rows .= '<tr data-group="'.($known ? 1 : 0).
        '"><td class="c"><input type="checkbox" name="ip[]" value="'.
        tbHtml($ip).'" form="tb_found"'.($known ? '' : ' checked').
        ' aria-label="'.
        tbHtml(sprintf(t('Select %s'), $name)).'"></td><td class="n" '.
        'data-order="'.tbHtml($name).'"><b class="one">'.tbHtml($name).
        '</b>'.($where === '' ? '' : '<small class="sub">'.tbHtml($where).
        '</small>').'</td><td class="last num"><a href="http://'.
        tbHtml(tbUrlHost($ip)).'/" target="_blank" rel="noopener">'.
        tbHtml($ip).'</a></td><td class="x num" data-order="'.
        tbHtml($version).'">'.tbKind($type).' '.tbHtml(trim($number.' '.
        ($tag === 'tasmota' ? '' : $tag))).'</td></tr>'."\n";
}

/*
 * Tries a broker with settings that need not be saved yet. Opens the
 * port first, so a wrong address is told apart from a wrong login.
 */
function tbTestMqtt($host, $port, $user, $password)
{
    require_once(__DIR__.'/mqtt.inc.php');
    require_once(__DIR__.'/connect.inc.php');

    if ($host === '')
        return array('ok' => false, 'text' => t('Enter a broker first.'));
    $s = tbStreamConnect('tcp', $host, $port, array(), $why);
    if ($s === false)
        return array('ok' => false, 'text' => sprintf(
            t('Cannot reach %1$s: %2$s'), $host.':'.$port, $why));
    fclose($s);
    $mqtt = setupMQTT($host, $port, $user, $password, $answered);
    if ($mqtt === false)
        return array('ok' => false, 'text' => $answered
            ? t('The broker refused the username or password.')
            : t('The broker did not answer.'));
    $mqtt->close();
    return array('ok' => true, 'text' => t('Connected.'));
}

/* The devices ticked in the list, by the ids it posts. */
function tbPicked()
{
    $devices = array();
    if (isset($_POST['ids']) && is_array($_POST['ids'])) {
        foreach ($_POST['ids'] as $id) {
            $d = dbDeviceId(intval($id));
            if ($d !== false)
                $devices[] = $d;
        }
    }
    return $devices;
}

/*
 * The actions below run from more than one page. Each returns
 * array(it worked, what to tell the user).
 */

function tbRunBackup($devices)
{
    $lines = array();
    $ok = count($devices) > 0;
    foreach ($devices as $d) {
        if (!tbMethodsFor($d)) {
            $lines[] = sprintf(t('%s: no backup method that is on works '.
                'with this device.'), $d['name']);
            $ok = false;
            continue;
        }
        $failed = backupSingle($d['id'], $d['name'], $d['ip'], 'admin',
            $d['password'], $d['type'], $other, $info);
        $at = $info['over'] === 'mqtt' ? $d['topic'] : '';
        if ($other > 0)
            $lines[] = tbMovedText($other, $d['ip'], $at);
        else if ($other === 0)
            $lines[] = tbStrangerText($d, $at);
        else
            $lines[] = sprintf($failed ? t('%s: backup failed')
                : (!$info['full'] ? t('%s: backed up')
                : ($info['over'] === 'mqtt'
                ? t('%s: backed up without its files, they need HTTP')
                : t('%s: backed up without its files'))),
                $d['name']).($failed && $info['why']
                ? ' ('.implode('; ', $info['why']).')' : '');
        $ok = $ok && !$failed;
    }
    return array($ok, $lines ? $lines : t('This device is not in the list.'));
}

/*
 * The macs that the last Restore of this device has asked about, when that is
 * not longer ago than ten minutes. Choosing it again is the answer.
 */
function tbRestoreAsked($id)
{
    global $settings;

    $asked = explode(' ', isset($settings['restore_asked'])
        ? $settings['restore_asked'] : '', 3);
    return isset($asked[2]) && $asked[1] === (string)intval($id) &&
        abs(time() - intval($asked[0])) < 600 ? explode(',', $asked[2])
        : array();
}

/*
 * Restores a backup with the first method that works. Each one asks who is
 * there before it sends anything, on the topic it can be another device than at
 * the address.
 */
function tbRunRestore($device, $backup)
{
    $methods = tbMethodsFor($device);
    if (!$methods)
        return array(false, sprintf(t('%s: no backup method that is on works '.
            'with this device.'), $device['name']));
    $said = null; // what matters more than that another one failed as well
    $shown = null; // the mac in it, when it is the question about a stranger
    $yes = array(); // those that this click has answered it for
    foreach ($methods as $n => $method) {
        $mqtt = $method === 'mqtt' ? tbMqttDevice(tbTopicOf($device)) : null;
        if ($method === 'http' || $mqtt !== null)
            $result = tbRestoreBy($device, $backup, $mqtt, $again, $stranger, $yes);
        else {
            $again = 'failed';
            $result = array(false, sprintf(t('Restore to %s failed, the '.
                'device did not accept the upload'), $device['name']));
        }
        if ($mqtt !== null)
            $mqtt->close();
        if ($again === '')
            return $result;
        if ($again === 'other' && $said === null) {
            $said = $result;
            $shown = $stranger;
        }
        if (isset($methods[$n + 1]))
            tbLog('restore', $device['ip'].': no restore over '.$method.
                ', trying '.$methods[$n + 1]);
    }
    // Only a question that somebody has seen can be answered.
    if ($shown !== null)
        dbSettingsUpdate('restore_asked', time().' '.$device['id'].' '.
            implode(',', array_merge($yes, array($shown))));
    return $said !== null ? $said : $result;
}

/*
 * $again is '' when that was it. With 'failed' another method can still work,
 * and with 'other' as well, when it was not this device that answered.
 */
function tbRestoreBy($device, $backup, $mqtt, &$again, &$stranger, &$yes)
{
    $again = 'other';
    $stranger = null;
    $left = 0;
    $id = $device['id'];
    $at = $mqtt !== null ? $mqtt->topic : '';
    $who = tbWhoAnswers($device, $mqtt);
    if ($who !== false && $who['other'] !== false)
        return array(false, tbMovedText($who['other']['id'], $device['ip'],
            $at));
    $mac = $who === false ? '' : dbNormalizeMac($who['mac']);
    $unknown = $who === false ? $mqtt === null : $who['unknown'];
    $asked = $unknown && in_array($mac, tbRestoreAsked($id), true);
    if ($asked)
        $yes[] = $mac;
    if ($unknown && !$asked) {
        // A new board, or a device that got the address by chance. Or one that
        // does not say who it is, a restore can still be what it needs.
        $stranger = $mac;
        return array(false, array_merge($mac === ''
            ? array(sprintf(t('%s: Device not responding to status '.
                'request.'), $device['name']))
            : array(tbStrangerText($device, $at), t('MAC address').': '.$mac),
            array(t('Nothing was restored yet, choose Restore again to '.
                'do it anyway.'))));
    }
    $again = '';
    if ($who !== false && !tbWrongPins($backup, $device) &&
            tbWrongPins($backup, $who + $device)) {
        // It was updated after its last backup, so the question before
        // this did not say it.
        dbDeviceUpdate($id, NULL, NULL, $who['version']);
        return array(false, tbWrongPinsText().' '.t('Nothing was '.
            'restored yet, choose Restore again to do it anyway.'));
    }
    sleep(1);
    // On its topic it is this device. Who has the address is another question,
    // and that is where the files go.
    $files = $mqtt === null || ($who !== false &&
        substr($backup['filename'], -4) === '.zip' && tbSameOverHttp(
        $device['ip'], 'admin', $device['password'], $mac));
    // The address can be the one of another device by now.
    $where = $mqtt === null ? $device['ip'] : $device['name'];
    if (($mqtt === null || $who !== false) && restoreTasmotaBackup(
            $device['ip'], 'admin', $device['password'], $backup['filename'],
            $device['type'], $mqtt, $files, $left)) {
        dbSettingsUpdate('restore_asked', '');
        if ($mac !== '' && $mac !== $device['mac'])
            dbDeviceNewBoard($id, $who['mac'], $who['hostname']);
        $sent = sprintf(t('Restore sent to %s, the '.
            'device reboots to apply it'), $where);
        return array(true, $left < 1 ? $sent : array($sent, sprintf(tn(
            '%d file of the backup was left out, files need HTTP.',
            '%d files of the backup were left out, files need HTTP.', $left),
            $left)));
    }
    $again = $left < 0 ? '' : 'failed';
    return array(false, sprintf(t('Restore to %s failed, the '.
        'device did not accept the upload'), $where));
}

/* Who answers in place of a device, at its address or on its topic. */
function tbStrangerText($device, $topic='')
{
    return $topic !== '' ? sprintf(t('%1$s: a device that is not in the list '.
        'answers on the topic %2$s.'), $device['name'], $topic)
        : sprintf(t('%1$s: a device that is not in the list '.
        'answers at %2$s.'), $device['name'], $device['ip']);
}

function tbMovedText($id, $ip, $topic='')
{
    if ($topic !== '')
        return sprintf(t('%1$s answers on the topic %2$s, so nothing was done.'),
            dbDeviceId($id)['name'], $topic);
    return sprintf(t('%1$s now has the address %2$s, so nothing was done.'),
        dbDeviceId($id)['name'], $ip);
}

function tbRunBackupAll($result)
{
    if ($result === 'busy')
        return array(false, t('All devices are already being backed up.'));
    list($failed, $total, $names) = $result;
    if ($total === 0)
        return array(true, t('All backups are up to date'));
    if ($failed === 0)
        return array(true, sprintf(tn(
            '%d backup completed successfully!',
            'All %d backups completed successfully!', $total), $total));
    return array(false, array_filter(array(
        sprintf(t('%1$d of %2$d backups failed.'),
            $failed, $total), implode(', ', $names))));
}

function tbRunDelete($devices)
{
    $lines = array();
    $ok = count($devices) > 0;
    foreach ($devices as $d) {
        $why = '';
        try {
            $done = dbDeviceDelById($d['id']);
        } catch (PDOException $e) {
            $done = false;
            $why = ' : '.$e->getMessage();
        }
        $lines[] = sprintf($done
            ? t('%s deleted successfully from the database.')
            : (dbBackupCount($d['id']) > dbBackupCount($d['id'], true)
            ? t('%s has locked backups. Unlock them first.')
            : t('Error deleting %s')), $d['name']).$why;
        $ok = $ok && $done;
    }
    return array($ok, $lines ? $lines : t('This device is not in the list.'));
}

/* An address or a name, with or without a port. */
function tbIsAddress($ip)
{
    if (!is_string($ip) || strlen($ip) > 64)
        return false;
    if (preg_match('/^([^:]+|\[.*\]):(\d+)$/D', $ip, $m)) {
        if ($m[2] < 1 || $m[2] > 65535)
            return false;
        $ip = $m[1];
    }
    // Only an IPv6 address may be in brackets.
    $host = preg_replace('/^\[(.*:.*)\]$/D', '$1', $ip);
    return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ||
        tbParseHost($host) === $host;
}

/*
 * By id when there is one, two rows can share an address. A name or a
 * password of NULL keeps the stored one.
 */
function tbRunEdit($id, $old_ip, $name, $ip, $password)
{
    if ($password === TB_SAVED)
        $password = NULL;
    $row = $id > 0 ? dbDeviceId($id) : false;
    // The one it has can stay, it may be a path on another web server.
    if ($ip === '' || $ip !== ($row === false ? $old_ip : $row['ip']) &&
            !tbIsAddress($ip))
        return array(false, t('A device needs an address.'));
    if ($id > 0) {
        $done = $row !== false &&
            dbDeviceUpdate($id, $name, $ip, NULL, $password);
        // Whoever is at the new address is this device from now on, unless
        // it is another one of the list.
        if ($done && $row['ip'] !== $ip &&
                tbMethods()['http'] &&
                ($who = tbWhoAnswers(dbDeviceId($id))) !== false &&
                $who['other'] === false && dbNormalizeMac($who['mac']) !== '')
            dbDeviceNewBoard($id, $who['mac'], $who['hostname']);
    } else
        $done = dbDeviceRename($old_ip, $name, $ip, $password);
    return $done
        ? array(true, sprintf(t('%s updated successfully'),
            $name === NULL ? $ip : $name))
        : array(false, sprintf(t('Error updating record for %1$s %2$s'),
            $old_ip, $name));
}
