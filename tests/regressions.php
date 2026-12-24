<?php
/*
 * What test_regressions.php and test_regressions_pages.php share: a device
 * in the list, backups it already has, and a way to read the pages.
 */

require_once(__DIR__.'/bootstrap.php');
require_once(__DIR__.'/web.php');
require_once(TB_TMP.'/lib/mqtt.inc.php');

$addr = tb_stub_start(array());
tb_web_start();

/* One device in the list, and the fake one that answers for it. */
function tb_device($conf = array(), $type = 0)
{
    global $addr;
    tb_stub_set($conf + array('status' => 200, 'dl' => 200,
        'mac' => '02:00:00:00:00:01'));
    tb_stub_clear_requests();
    tb_reset_devices();
    dbDeviceAdd('Lamp', $addr, '1', '', '', $type);
    return (int)dbDevices()[0]['id'];
}

function tb_status($status, $version = '15.1.0(tasmota)')
{
    return json_encode(array('Status' => $status,
        'StatusFWR' => array('Version' => $version),
        'StatusNET' => array('Hostname' => 'lamp-1',
            'IPAddress' => '192.0.2.5', 'Mac' => '02:00:00:00:00:01')));
}

function tb_forget($setting)
{
    global $db_handle, $settings;
    $db_handle->prepare('delete from settings where name = ?')
        ->execute(array($setting));
    unset($settings[$setting]);
}

/* A backup from before, with a file. */
function tb_old_backup($id, $days, $locked = false)
{
    static $n = 0;
    $file = TB_TMP.'/data/backups/old'.(++$n).'.dmp';
    file_put_contents($file, 'dump '.$n);
    dbNewBackup($id, 'Lamp', '15.1.0(tasmota)',
        date('Y-m-d H:i:s', time() - $days * 86400), 1, $file);
    foreach (dbBackupList($id) as $b)
        if ($b['filename'] === $file) {
            dbBackupSetLocked($b['id'], $locked);
            return (int)$b['id'];
        }
}

function tb_note_kind($html)
{
    if (!preg_match('#class="note( bad)?"[^>]*><div>(.*?)</div>#s', $html, $m))
        return 'no note';
    return ($m[1] === '' ? 'good: ' : 'bad: ').$m[2];
}

/* The attributes of every tag that has $want among them. */
function tb_tags($html, $want)
{
    $out = array();
    preg_match_all('/<(?:a|button)\b[^>]*>/', $html, $tags);
    foreach ($tags[0] as $tag) {
        preg_match_all('/([\w-]+)="([^"]*)"/', $tag, $m);
        $attr = array_combine($m[1], $m[2]);
        if (array_intersect_assoc($want, $attr) === $want)
            $out[] = $attr;
    }
    return $out;
}
