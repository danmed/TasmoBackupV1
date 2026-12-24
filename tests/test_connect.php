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

tb_test_exit();
