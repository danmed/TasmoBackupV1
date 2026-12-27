<?php
/*
 * The scan page from the address box to the list of devices. It asks port
 * 80 and nothing else, so the fake device gets an address of its own there.
 */

require_once(__DIR__.'/bootstrap.php');
require_once(__DIR__.'/web.php');

$net = '127.'.mt_rand(2, 250).'.'.mt_rand(1, 250).'.';
$ip = $net.'15';
try {
    tb_stub_start(array(), $ip.':80');
} catch (Exception $e) {
    echo "  skipped, this user cannot listen on port 80\n";
    tb_test_exit();
}
tb_web_start();

function tb_scan($range, $conf = array())
{
    tb_stub_set($conf + array('status' => 200, 'dl' => 200,
        'mac' => '02:00:00:00:00:01'));
    tb_stub_clear_requests();
    $html = tb_web('scan.php', array('task' => 'scan', 'range' => $range,
        'password' => '', 'usedefault' => '1'));
    assertTrue(strpos($html, '</html>') !== false, 'the page was cut off');
    preg_match('#<div class="head done"><h1>(.*?)</h1>#', $html, $m);
    preg_match_all('#<tr data-group="(\d)">.*?name="ip\[\]" value="([^"]*)"'.
        '.*?<b class="one">([^<]*)</b>(?:<small class="sub">([^<]*)</small>)?#s',
        $html, $rows, PREG_SET_ORDER);
    return array(isset($m[1]) ? $m[1] : 'no result', array_map(
        function ($r) { return array_slice($r, 1); }, $rows), $html);
}

test('#65 #98 #106 one address finds one device, and it can be added',
function () use ($ip) {
    foreach (array($ip, ' '.$ip.' ') as $range) {
        list($title, $rows) = tb_scan($range);
        assertSame('1 new device found', $title);
        assertSame(array(array('0', $ip, 'Kitchen Light')), $rows);
    }
    tb_web('index.php', array('task' => 'discoverall',
        'ip' => array($rows[0][1])));
    assertSame($ip, dbDevices()[0]['ip']);
});

test('#16 1.07 a range finds the device in it, once', function () use (
    $net, $ip) {
    // Fifteen addresses are asked at a time, and the fifteenth was asked
    // and listed twice.
    tb_reset_devices();
    list($title, $rows) = tb_scan($net.'1-17');
    assertSame('1 new device found', $title);
    assertCount(1, $rows);
    assertCount(1, preg_grep('#^GET / #', tb_stub_requests()));
    list($title) = tb_scan($net.'17-19');
    assertSame('No new devices found', $title);
});

test('#98 a second scan works, and tells what is new from what is not',
function () use ($ip) {
    // It left a blank page once there were devices in the list.
    dbDeviceAdd('Lamp', $ip, '1', '', '02:00:00:00:00:01');
    list($title, $rows) = tb_scan($ip);
    assertSame('No new devices found', $title);
    assertSame(array(array('1', $ip, 'Kitchen Light', 'Already in the list')),
        $rows);
    // Another device got the address.
    list($title, $rows) = tb_scan($ip, array('mac' => '02:00:00:00:00:02',
        'hostname' => 'other-1'));
    assertSame('1 new device found', $title);
});

test('1.09 the posted login is no markup next to a result', function () use (
    $ip) {
    // It is only put into the page when there is something to add.
    $evil = '\'"><script>alert(1)</script>';
    tb_stub_set(array('status' => 200));
    $html = tb_web('scan.php', array('task' => 'scan', 'range' => $ip,
        'user' => $evil, 'password' => $evil));
    assertTrue(strpos($html, 'id="tb_found"') !== false, 'nothing found');
    assertSame(2, substr_count($html, htmlspecialchars($evil, ENT_QUOTES)));
    assertTrue(strpos($html, $evil) === false, 'it is markup');
});

test('1.03.10 devices are only added by a scan that is told to', function ()
use ($ip) {
    // Any value counted as yes, the N from the settings page as well.
    foreach (array('N' => 0, 'Y' => 1) as $auto => $count) {
        foreach (array('' => 0, 'wled' => 1, 'openbeken' => 2)
                as $kind => $type) {
            tb_reset_devices();
            dbSettingsUpdate('autoadd_scan', $auto);
            list($title, $rows) = tb_scan($ip, array('kind' => $kind));
            assertCount($count, dbDevices(), $auto.' '.$kind);
            assertCount(1 - $count, $rows, $auto.' '.$kind);
            if ($count) {
                assertSame('1 device added', $title);
                // Each request can be one too many for a small device (#38).
                assertCount(1, preg_grep('#^GET / #', tb_stub_requests()));
                assertSame((string)$type, (string)dbDevices()[0]['type']);
            }
        }
    }
    // One of the list that has a new address is no new device, but it was found.
    foreach (array($ip, preg_replace('/15$/', '14-16', $ip)) as $range) {
        tb_reset_devices();
        dbDeviceAdd('Lamp', '127.0.0.1:1', '1', '', '02:00:00:00:00:01');
        assertTrue(strpos(tb_scan($range)[2], '<div>'.$ip.': Kitchen Light '.
            'has moved here from 127.0.0.1:1.</div>') !== false, $range);
        assertSame($ip, dbDevices()[0]['ip']);
    }
    // Other web servers are no devices, also not when they name one.
    foreach (array(array('redirect' => '/index.html'), array('body' => 'x'))
            as $conf) {
        tb_reset_devices();
        $html = tb_scan(preg_replace('/15$/', '14-16', $ip), $conf)[2];
        assertFalse(strpos($html, 'class="note'), json_encode($conf));
        assertCount(0, dbDevices());
    }
    // One device is one, whatever it is called.
    tb_reset_devices();
    list($title, , $html) = tb_scan(preg_replace('/15$/', '14-16', $ip),
        array('called' => 'WLED strip'));
    assertSame('1 device added', $title);
    assertSame(1, substr_count($html, '15: Kitchen Light'));
    dbSettingsUpdate('autoadd_scan', 'N');
});

test('#96 the page says that it is searching while it does', function ()
use ($ip) {
    tb_stub_set(array('status' => 200, 'delay' => 1.5));
    $said = $done = 0;
    $ch = curl_init($GLOBALS['tb_web'].'scan.php');
    curl_setopt_array($ch, array(
        CURLOPT_POSTFIELDS => 'task=scan&range='.$ip,
        CURLOPT_WRITEFUNCTION => function ($ch, $part) use (&$said, &$done) {
            if (strpos($part, 'Searching...') !== false)
                $said = microtime(true);
            if (strpos($part, 'new device found') !== false)
                $done = microtime(true);
            return strlen($part);
        }));
    curl_exec($ch);
    unset($ch);
    assertTrue($said > 0 && $done > 0, 'one of the two never came');
    assertTrue($done - $said > 0.3, 'it came with the result');
});

test('#16 a scan goes on when fifteen addresses fail at once', function ()
use ($net) {
    tb_stub_stop();
    tb_stub_start(array(), $net.'35:80');
    tb_reset_devices();
    assertCount(1, tb_scan($net.'1-40')[1]);
});

test('#106 1.09 one device is found by its name or its IPv6 address',
function () {
    // Localhost is the one name that everybody has.
    foreach (array('localhost' => '127.0.0.1:80', '::1' => '[::1]:80',
            ' [::1] ' => '[::1]:80') as $typed => $at) {
        tb_stub_stop();
        tb_stub_start(array(), $at);
        tb_reset_devices();
        list($title, $rows) = tb_scan($typed);
        assertSame('1 new device found', $title, $typed);
        assertSame(array(array('0', trim($typed, ' []'), 'Kitchen Light')),
            $rows);
        tb_web('index.php', array('task' => 'discoverall',
            'ip' => array($rows[0][1])));
        assertCount(1, dbDevices(), $typed);
    }
    // The last one was at ::1, and this name has only that one now.
    assertTrue(tbSameAddress('localhost', '::1'));
    assertFalse(tbSameAddress('localhost', '2001:db8::1'));
    list($title) = tb_scan('nothing.invalid');
    assertSame('No new devices found', $title);
});

tb_test_exit();
