<?php
/*
 * Connections by name and by address, lib/connect.inc.php. What happens
 * when one of two address families is dead needs a network of its own, see
 * tests/image/run.sh.
 */

require_once(__DIR__.'/bootstrap.php');
require_once(TB_TMP.'/lib/mqtt.inc.php');

function tb_listen($on)
{
    $s = @stream_socket_server('tcp://'.$on.':0', $errno, $error);
    if ($s === false)
        return array(false, 0);
    $name = stream_socket_get_name($s, false);
    return array($s, intval(substr($name, strrpos($name, ':') + 1)));
}

test('only an ipv6 address gets brackets', function () {
    assertSame('[2001:db8::1]', tbBracketIp('2001:db8::1'));
    assertSame('192.0.2.1', tbBracketIp('192.0.2.1'));
    assertSame('db.example.org', tbBracketIp('db.example.org'));
});

test('the address that answers is found', function () {
    list($s, $port) = tb_listen('127.0.0.1');
    assertSame('127.0.0.1', tbReachableIp('127.0.0.1', $port));
    fclose($s);
    assertSame('', tbReachableIp('127.0.0.1', $port), 'nothing listens');
});

test('a stream opens by address and by name', function () {
    list($s, $port) = tb_listen('127.0.0.1');
    foreach (array('127.0.0.1', 'localhost') as $host) {
        $c = tbStreamConnect('tcp', $host, $port, array(), $error);
        assertTrue(is_resource($c), $host.': '.$error);
        fclose($c);
    }
    fclose($s);
});

test('ipv6 works with and without brackets', function () {
    list($s, $port) = tb_listen('[::1]');
    if ($s === false)
        return; // this machine has none
    foreach (array('::1', '[::1]') as $host) {
        $c = tbStreamConnect('tcp', $host, $port, array(), $error);
        assertTrue(is_resource($c), $host.': '.$error);
        fclose($c);
    }
    fclose($s);
});

test('a failed connection says why and raises no warning', function () {
    list($s, $port) = tb_listen('127.0.0.1');
    fclose($s);
    foreach (array('127.0.0.1', 'localhost', 'no-such-host.invalid') as $host) {
        assertFalse(tbStreamConnect('tcp', $host, $port, array(), $error));
        assertTrue($error !== '', 'no reason for '.$host);
    }
});

test('a broker that is down gives false', function () {
    list($s, $port) = tb_listen('127.0.0.1');
    fclose($s);
    ini_set('error_log', TB_TMP.'/php.log');
    assertFalse(setupMQTT('localhost', $port, '', ''));
    ini_restore('error_log');
});

test('a broker that says nothing is given up on', function () {
    list($s, $port) = tb_listen('127.0.0.1');
    ini_set('error_log', TB_TMP.'/php.log');
    $mqtt = new phpMQTT('127.0.0.1', $port, 'test');
    $mqtt->timeout = 1;
    $at = microtime(true);
    assertFalse($mqtt->connect());
    // The timeout it has by itself is ten seconds.
    assertTrue(microtime(true) - $at < 9, 'it waited too long');
    assertFalse($mqtt->answered);
    ini_restore('error_log');
    fclose($s);
});

test('a broker that goes away ends the scan, not the run', function () {
    $f = TB_TMP.'/once';
    file_put_contents($f.'.php', '<?php
        $s = stream_socket_server("tcp://127.0.0.1:0");
        file_put_contents($argv[1].".tmp", stream_socket_get_name($s, false));
        rename($argv[1].".tmp", $argv[1].".at");
        $c = stream_socket_accept($s, 20);
        fread($c, 64);
        fwrite($c, "\x20\x02\x00\x00");
        // The subscription comes in two pieces.
        for ($got = 0; $got < 100; $got += strlen(fread($c, 1024)));');
    $proc = proc_open('exec '.escapeshellarg(PHP_BINARY).' '.
        escapeshellarg($f.'.php').' '.escapeshellarg($f), array(), $pipes);
    for ($i = 0; $i < 200 && !file_exists($f.'.at'); $i++)
        usleep(50000);
    list($host, $port) = explode(':', file_get_contents($f.'.at'));
    ini_set('error_log', TB_TMP.'/php.log');
    $mqtt = setupMQTT($host, $port, '', '');
    assertTrue($mqtt !== false, 'no login');
    $at = microtime(true);
    assertSame(array(), getTasmotaMQTTScan($mqtt, 'tasmotas', '', '', true));
    // It listens for ten seconds otherwise.
    assertTrue(microtime(true) - $at < 9, 'it went on without a broker');
    ini_restore('error_log');
    proc_close($proc);
});

tb_test_exit();
