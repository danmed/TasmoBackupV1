<?php
/*
 * Problems that were reported or fixed once and that no other file looks
 * after: where backups go, what becomes of them, and the pages. The number
 * is the issue on GitHub, a version is an entry in changelog.log.
 */

require_once(__DIR__.'/regressions.php');

// ---- where a backup goes, and what becomes of it --------------------

test('#94 a backup folder without a slash at the end is a folder',
function () {
    $folder = TB_TMP.'/data/other';
    tb_web('settings.php', array('backup_folder' => $folder));
    $id = tb_device();
    $html = tb_web('index.php', array('task' => 'singlebackup', 'id' => $id));
    assertSame('good: Lamp: backed up', tb_note_kind($html));
    $file = dbBackupList($id)[0]['filename'];
    assertSame($folder.'/Kitchen_Light', dirname($file));
    assertFileExists($file);
    dbSettingsUpdate('backup_folder', TB_TMP.'/data/backups/');
});

test('#94 an emptied backup folder field means the default folder',
function () {
    // With the slash added it was "/", where the app cannot write.
    dbSettingsUpdate('backup_folder', '');
    exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg('require "'.TB_TMP.
        '/lib/functions.inc.php"; echo $settings["backup_folder"];'), $out);
    dbSettingsUpdate('backup_folder', TB_TMP.'/data/backups/');
    assertSame('data/backups/', implode('', $out));
});

test('#95 a slash in the version of an own build is no folder', function () {
    global $addr;
    $id = tb_device(array('body' => tb_status(array('DeviceName' => 'Desk'),
        '14.1.0(EXAMPLE-03/06/2024)')));
    assertFalse(backupSingle($id, 'Lamp', $addr, 'admin', '', 0));
    $file = dbBackupList($id)[0]['filename'];
    assertSame(TB_TMP.'/data/backups/Desk', dirname($file));
    assertFileExists($file);
});

test('#72 a backup that cannot be stored is not a success', function () {
    global $addr, $settings;
    // Nobody can make a folder there, root included.
    dbSettingsUpdate('backup_folder', '/proc/none/');
    foreach (array('tasmota', 'wled', 'openbeken') as $type => $kind) {
        $id = tb_device(array('kind' => $kind), $type);
        assertTrue(@backupSingle($id, 'Lamp', $addr, 'admin', '', $type),
            $kind);
        assertCount(0, dbBackupList($id), $kind);
        // The page of the device used to complain about the release list.
        tb_web('listbackups.php?id='.$id);
    }
    dbSettingsUpdate('backup_folder', TB_TMP.'/data/backups/');
});

test('#72 a backup with scripts that cannot be stored is no success',
function () {
    // The zip is only written when it is closed, so that is where a missing
    // folder or a full disk shows. Without a look at it the row is made for
    // a file that is not there, and the good backups are pruned for it.
    global $addr;
    dbSettingsUpdate('backup_folder', '/proc/none/');
    $id = tb_device(array('fw' => '15', 'ufs' => true));
    $failed = @backupSingle($id, 'Lamp', $addr, 'admin', '', 0);
    dbSettingsUpdate('backup_folder', TB_TMP.'/data/backups/');
    assertTrue($failed, 'reported as backed up');
    assertCount(0, dbBackupList($id));
});

test('#10 the number in the list follows what is deleted', function () {
    $id = tb_device();
    $first = tb_old_backup($id, 1);
    $second = tb_old_backup($id, 2);
    $count = function () use ($id) {
        preg_match('#<td class="x[^"]*num" data-order="(\d+)">#',
            tb_web('index.php'), $m);
        return array((int)$m[1], (int)dbBackupCount($id));
    };
    assertSame(array(2, 2), $count());
    tb_web('listbackups.php', array('task' => 'delbackup', 'id' => $id,
        'backupid' => $first));
    assertSame(array(1, 1), $count());
    // Somebody cleaned up in the folder. That row can go too.
    unlink(dbBackupId($second)['filename']);
    $html = tb_web('listbackups.php', array('task' => 'delbackup',
        'id' => $id, 'backupid' => $second), array(), $code, 'unlink(');
    assertSame('good: Backup deleted', tb_note_kind($html));
    assertSame(array(0, 0), $count());
});

test('#13 the limit on days keeps what the limit on count would not',
function () {
    $left = function ($days, $count) {
        $id = tb_device();
        foreach (array(1, 2, 3, 10, 20) as $age)
            tb_old_backup($id, $age);
        dbBackupTrim($id, $days, $count);
        return (int)dbBackupCount($id);
    };
    assertSame(3, $left(5, 1), 'younger than five days');
    assertSame(4, $left(5, 4), 'older, but one of the four to keep');
    assertSame(1, $left(0, 1), 'only the count');
    assertSame(3, $left(5, 0), 'only the days');
});

test('#13 #74 back up all removes what is over the limit', function () {
    global $addr;
    $id = tb_device();
    foreach (array(3, 4, 5) as $age)
        $last = tb_old_backup($id, $age);
    dbSettingsUpdate('backup_maxcount', '2');
    assertSame(array(0, 1, array()), backupAll());
    $list = dbBackupList($id);
    assertCount(2, $list);
    assertSame(date('Y-m-d'), substr($list[0]['date'], 0, 10),
        'the new one went');
    assertFalse(dbBackupId($last), 'the oldest stayed');
    tb_forget('backup_maxcount');
});

test('1.07 a run in which every device fails removes nothing', function () {
    $id = tb_device(array('dl' => 500));
    foreach (array(5, 4, 3) as $age)
        tb_old_backup($id, $age);
    dbSettingsUpdate('backup_maxcount', '1');
    assertSame(array(1, 1, array('Lamp')), backupAll());
    assertCount(3, dbBackupList($id));
    assertSame(date('Y-m-d', time() - 3 * 86400),
        substr(dbDeviceId($id)['lastbackup'], 0, 10));
    tb_forget('backup_maxcount');
});

test('#74 #88 many backups are locked and deleted at once', function () {
    $id = tb_device();
    $all = array();
    foreach (array(1, 2, 3) as $age)
        $all[] = tb_old_backup($id, $age);
    $do = function ($task, $ids) use ($id) {
        return tb_note_kind(tb_web('listbackups.php', array('task' => $task,
            'id' => $id, 'backupids' => $ids)));
    };
    $do('lockselected', array($all[0], $all[1]));
    $do('unlockselected', array($all[1]));
    assertSame('bad: 1 locked backup was not deleted.',
        $do('deleteselected', $all));
    assertCount(1, dbBackupList($id));
    assertSame($all[0], (int)dbBackupList($id)[0]['id']);
    assertSame('1', (string)dbDeviceId($id)['noofbackups']);
});

test('#34 a download says which device, version and date it is', function () {
    $id = tb_device();
    foreach (array('dmp', 'zip', 'json') as $ext) {
        $file = TB_TMP.'/data/backups/x.'.$ext;
        file_put_contents($file, "\x01\x02".$ext);
        dbNewBackup($id, 'Desk lamp', '15.1.0(tasmota)',
            '2026-01-02 03:04:05', 1, $file);
        $backup = dbBackupList($id)[0]['id'];
        $head = '';
        $ch = curl_init($GLOBALS['tb_web'].'index.php');
        curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => 'task=download&backupid='.$backup,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$head) {
                $head .= $line;
                return strlen($line);
            }));
        assertSame("\x01\x02".$ext, curl_exec($ch));
        unset($ch);
        assertTrue(stripos($head, 'attachment; filename="Desk_lamp-'.
            '15_1_0_tasmota-2026-01-02_03_04_05.'.$ext.'"') !== false, $head);
        dbBackupDel($backup);
    }
});

test('#24 #107 each backup has a restore button that works', function () {
    global $addr;
    $id = tb_device();
    $backup = tb_old_backup($id, 1);
    $buttons = tb_tags(tb_web('listbackups.php?id='.$id),
        array('data-task' => 'restorebackup', 'data-id' => (string)$id,
            'data-backupid' => (string)$backup));
    assertTrue(count(array_filter($buttons, function ($b) {
        return strpos($b['class'], 'item') === false;
    })) === 1, 'it is only in the menu');
    $restore = function () use ($id, $backup) {
        return tb_note_kind(tb_web('listbackups.php', array(
            'task' => 'restorebackup', 'id' => $id, 'backupid' => $backup)));
    };
    tb_stub_clear_requests();
    assertSame('good: Restore sent to '.$addr.', the device reboots to '.
        'apply it', $restore());
    // It is asked once who it is, and then it gets the config.
    $sent = tb_stub_requests();
    assertTrue(strpos(array_shift($sent), 'GET /cm?cmnd=status%200&') === 0);
    assertSame(array('GET /rs referer=1', 'POST /u2 referer=1'), $sent);
    tb_stub_set(array('u2_reject' => true));
    assertSame('bad', substr($restore(), 0, 3));
});

test('1.03.06 nothing is deleted or restored without a question', function () {
    $id = tb_device();
    tb_old_backup($id, 1);
    $asked = 0;
    foreach (array('index.php', 'listbackups.php?id='.$id) as $page) {
        $html = tb_web($page);
        foreach (array(array('data-task' => 'delete'),
                array('data-task' => 'delbackup'),
                array('data-task' => 'restorebackup'),
                array('value' => 'deleteselected')) as $what)
            foreach (tb_tags($html, $what) as $b) {
                assertTrue(!empty($b['data-confirm']) &&
                    !empty($b['data-yes']), $page.' '.implode($what));
                $asked++;
            }
    }
    // Two in the list, five on the page of a device with one backup.
    assertSame(7, $asked);
});

// ---- pages and settings ---------------------------------------------

test('#55 every field of the settings page is stored', function () {
    global $db_handle;
    $keep = dbLoadSettings();
    $html = tb_web('settings.php');
    assertSame(1, preg_match('#<form[^>]*class="set">(.*?)</form>#s',
        $html, $form));
    preg_match_all('/<(input|select)\b([^>]*)>(.*?)(?=<input|<select|$)/s',
        $form[1], $m, PREG_SET_ORDER);
    $post = $want = array();
    foreach ($m as $f) {
        preg_match('/\bname=["\'](\w+)["\']/', $f[2], $name);
        $name = $name[1];
        if (strpos($name, 'method_') === 0)
            continue; // these are one setting, see test_methods.php
        preg_match('/\btype=["\'](\w+)["\']/', $f[2], $type);
        $type = $f[1] === 'select' ? 'select' : $type[1];
        if ($type === 'hidden')
            continue;
        if ($type === 'checkbox')
            $v = isset($keep[$name]) && $keep[$name] === 'Y' ? 'N' : 'Y';
        else if ($type === 'radio')
            $v = 'dark';
        else if ($type === 'number')
            $v = '7';
        else if ($type === 'select')
            $v = preg_match_all('/<option value="([^"]*)"/', $f[3], $o)
                ? end($o[1]) : '';
        else
            // The address and the name of this server, others lock us out.
            $v = $name === 'backup_folder' ? $keep[$name]
                : (strpos($name, 'access_') === 0 ? '127.0.0.1'
                : 'a "'.$name.'" & <b>');
        $post[$name] = $v;
        $want[$name === 'sortoption' ? 'sort' : $name] = $v;
    }
    assertTrue(count($want) >= 20, 'only '.count($want).' fields found');
    tb_web('settings.php', $post);
    $got = dbLoadSettings();
    foreach ($want as $name => $v)
        assertSame(strtolower($v), strtolower(isset($got[$name])
            ? $got[$name] : '(not stored)'), $name);
    foreach (array_keys($want) as $name)
        tb_forget($name);
    foreach ($keep as $name => $v)
        dbSettingsUpdate($name, $v);
});

test('#55 settings that cannot be stored get an answer', function () {
    global $db_handle;
    // What sqlite says when the file belongs to somebody else, for root too.
    $db_handle->exec("create trigger locked before insert on settings begin
        select raise(abort, 'attempt to write a readonly database'); end");
    $html = tb_web('settings.php', array('mqtt_host' => 'mq'), array(),
        $code, 'Fatal error');
    $db_handle->exec('drop trigger locked');
    assertTrue(strpos($html, 'Uncaught') === false,
        'an uncaught exception, that is an empty page in the container');
    assertSame(503, $code);
    assertTrue(strpos($html, 'cannot use its database') !== false, $html);
});

test('#98 #106 the box for new devices says that one address is enough',
function () {
    // Two people did not find out. They looked for a button of its own, the
    // readme has it as the first feature.
    preg_match('#<label class="f" data-for="scan".*?</label>#s',
        tb_web('index.php'), $box);
    $box = $box[0];
    preg_match_all('/\b\d+\.\d+\.\d+\.\d+(?:-\d+)?/', $box, $m);
    assertTrue(count(preg_grep('/-/', $m[0], PREG_GREP_INVERT)) > 0,
        'no example of one address in '.$box);
});

test('#60 #76 the mac and the hostname show when they are asked for',
function () {
    $id = tb_device();
    dbDeviceUpdate($id, null, null, null, null, '02:00:00:00:00:01', null,
        'lamp-1');
    foreach (array('N' => true, 'Y' => false) as $hide => $shown) {
        tb_web('settings.php', array('hide_mac_column' => $hide,
            'hide_hostname_column' => $hide));
        $html = tb_web('index.php');
        assertSame($shown, strpos($html, '02:00:00:00:00:01') !== false);
        assertSame($shown, strpos($html, 'lamp-1') !== false);
    }
    $html = tb_web('listbackups.php?id='.$id);
    assertTrue(strpos($html, '02:00:00:00:00:01') !== false &&
        strpos($html, 'lamp-1') !== false, 'the device page always has them');
});

test('#47 no page has php in it or text in front of it', function () {
    $id = tb_device();
    tb_old_backup($id, 1);
    foreach (array('index.php', 'settings.php', 'scan.php', 'upgrade.php',
            'backupall.php', 'listbackups.php', 'listbackups.php?id='.$id,
            'listbackups.php?edit=1&id='.$id) as $page) {
        $html = tb_web($page);
        assertSame(0, strpos($html, '<!DOCTYPE html>'), $page);
        assertSame(0, preg_match('/<\?php|\?>/i', $html), $page);
    }
});

test('#67 an update is not hidden by the cache of the browser', function () {
    // The sorting was fixed, and stayed broken for whoever had been there
    // before. Scripts and styles are kept for an hour.
    $version = $GLOBALS['VERSION'];
    assertTrue(strpos(file_get_contents(TB_ROOT.'/HA_addon/config.yaml'),
        'version: "'.$version.'"') !== false);
    preg_match_all('#(?:href|src)="((?:resources|images)/[^"]+)"#',
        tb_web('index.php'), $m);
    assertTrue(count($m[1]) >= 3);
    foreach ($m[1] as $link)
        assertSame('v='.$version, (string)parse_url($link, PHP_URL_QUERY),
            $link);
});

test('2.0 every page is sent with the policy against scripts', function () {
    $id = tb_device();
    foreach (array('index.php', 'settings.php', 'scan.php', 'upgrade.php',
            'backupall.php', 'listbackups.php?id='.$id) as $page) {
        $headers = array_change_key_case(get_headers(
            $GLOBALS['tb_web'].$page, true));
        $policy = isset($headers['content-security-policy'])
            ? $headers['content-security-policy'] : '';
        assertTrue(strpos($policy, "default-src 'self'") === 0, $page);
        assertTrue(strpos($policy, 'unsafe') === false &&
            strpos($policy, 'script-src') === false, $page.': '.$policy);
        assertSame('nosniff', $headers['x-content-type-options'], $page);
    }
});

test('2.0 only the page of a device asks github for releases', function () {
    $list = TB_TMP.'/data/backups/github-tasmota-release-data.json';
    $keep = file_get_contents($list);
    tb_device();
    unlink($list);
    foreach (array('index.php', 'settings.php', 'scan.php', 'backupall.php')
            as $page)
        tb_web($page);
    // An answer is stored there, and so is the fact that there was none.
    $asked = file_exists($list);
    file_put_contents($list, $keep);
    assertFalse($asked);
});

test('#106 the pictures in the readme are ours and are there', function () {
    // They were on another host and showed the interface of 2020, with an
    // Add button that was long gone.
    preg_match_all('/!\[[^\]]*\]\(([^)]+)\)/',
        file_get_contents(TB_ROOT.'/README.md'), $m);
    $shown = preg_grep('#^https://www\.ko-fi\.com/#', $m[1], PREG_GREP_INVERT);
    assertTrue(count($shown) > 0, 'no picture at all');
    foreach ($shown as $link) {
        $f = preg_replace('#^https://raw\.githubusercontent\.com/danmed/'.
            'TasmoBackupV1/master/#', '', $link);
        assertSame(0, preg_match('#^https?:#', $f), $link);
        assertFileExists(TB_ROOT.'/'.$f);
    }
});

test('a list in place of a text is no error', function () {
    // name[]=x, php makes a list of it.
    $id = tb_device();
    foreach (array('index.php', 'listbackups.php?id='.$id, 'scan.php',
            'settings.php') as $page)
        foreach (array('task', 'ip', 'name', 'password', 'user', 'range',
                'command', 'id', 'mqtt_host', 'backup_folder') as $field) {
            tb_web($page, array($field => array('x')) + ($field === 'task'
                ? array() : array('task' => $page === 'scan.php' ? 'scan'
                : 'discover')), array(), $code);
            assertSame(200, $code, $page.' '.$field);
        }
    tb_web('listbackups.php?id[]='.$id, null, array(), $code);
    assertTrue($code < 500, 'code '.$code);
    // What is picked in a list still comes as one.
    tb_web('index.php', array('task' => 'deleteselected', 'ids' => array($id)));
    assertCount(0, dbDevices());
});

test('the versions of Tasmota are only asked for when they can be kept',
function () {
    if (function_exists('posix_getuid') && posix_getuid() === 0) {
        echo "       root can write everywhere, not tested\n";
        return;
    }
    $GLOBALS['settings']['backup_folder'] = $dir = TB_TMP.'/locked/';
    mkdir($dir, 0555);
    $start = microtime(true);
    assertSame(array(), getGithubTasmotaReleaseData());
    assertTrue(microtime(true) - $start < 0.5);
    rmdir($dir);
});

tb_test_exit();
