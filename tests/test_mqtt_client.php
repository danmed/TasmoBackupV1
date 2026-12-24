<?php
/*
 * The MQTT client and the scan against a broker that speaks the protocol,
 * with what other brokers and full networks send. The library has had no
 * changes since 2021 and its open bugs were in here too.
 *
 * A scan listens for ten seconds, so all of them run side by side.
 */

function tb_packet($c)
{
    $need = function ($n) use ($c) {
        for ($r = ''; strlen($r) < $n; $r .= $p)
            if (($p = fread($c, $n - strlen($r))) === '' || $p === false)
                exit;
        return $r;
    };
    $cmd = ord($need(1)) >> 4;
    for ($len = 0, $m = 1; ; $m *= 128) {
        $d = ord($need(1));
        $len += ($d & 127) * $m;
        if ($d < 128)
            break;
    }
    return array($cmd, $len ? $need($len) : '');
}

function tb_message($topic, $msg)
{
    $body = pack('n', strlen($topic)).$topic.$msg;
    $head = '';
    for ($n = strlen($body); ; $n >>= 7) {
        $head .= chr($n > 127 ? $n & 127 | 128 : $n);
        if ($n < 128)
            return "\x30".$head.$body;
    }
}

function tb_reply($n, $ip, $pad = 0)
{
    return tb_message('stat/lamp'.$n.'/STATUS5', json_encode(array(
        'StatusNET' => array('IPAddress' => $ip,
        'Mac' => sprintf('02:00:00:00:%02X:%02X', $n >> 8, $n & 255),
        'Pad' => str_repeat('x', $pad)))));
}

if (isset($argv[2])) {
    // The broker. What it sends to whoever asks for STATUS 0.
    list(, $case, $out) = $argv;
    $answer = '';
    switch ($case) {
    case 'many':
        for ($i = 0; $i < 300; $i++) {
            $answer .= tb_message("stat/lamp$i/STATUS", '{"Status":{'.
                '"DeviceName":"Lamp '.$i.'"}}').
                tb_message("stat/lamp$i/STATUS2",
                '{"StatusFWR":{"Version":"15.1.0(tasmota)"}}').
                tb_reply($i, '10.0.'.($i >> 8).'.'.($i & 255));
        }
        break;
    case 'flood':
        for ($i = 0; $i < 1500; $i++)
            $answer .= tb_reply($i, '10.0.'.($i >> 8).'.'.($i & 255));
        break;
    case 'odd':
        // Nothing, half a topic length, and more than any device sends.
        $answer = "\x30\0\x30\1\0\x30\2\0\0".
            tb_reply(1, '10.0.0.1', 20 << 20).tb_reply(2, '10.0.0.2');
        break;
    case 'gone':
        // Announces a long message and hangs up.
        $answer = "\x30\x80\x80\x40\0\x0estat/a/STATUS5";
        break;
    case 'twice':
        $answer = tb_reply(1, '10.0.0.1').tb_reply(2, '10.0.0.1');
        break;
    case 'brackets':
        $answer = str_replace('stat/lamp1', 'a(1).$b/stat/lamp1',
            tb_message('stat/lamp1/STATUS5', '{"StatusNET":'.
            '{"IPAddress":"10.0.0.1","Mac":"02:00:00:00:00:01"}}'));
        $answer[1] = chr(ord($answer[1]) + 8);
        $answer[3] = chr(ord($answer[3]) + 8);
        break;
    }
    $s = stream_socket_server('tcp://127.0.0.1:0');
    file_put_contents($out.'.tmp', stream_socket_get_name($s, false));
    rename($out.'.tmp', $out);
    for ($n = 1; $c = stream_socket_accept($s, 20); $n++) {
        stream_set_timeout($c, 20);
        list(, $p) = tb_packet($c);
        file_put_contents($out.'.log', ord($p[7])."\n", FILE_APPEND);
        // Like a real one, no password without a username.
        if ((ord($p[7]) & 192) === 64)
            exit;
        fwrite($c, "\x20\2\0\0");
        while (list($cmd, $p) = tb_packet($c)) {
            if ($cmd === 8) {
                if ($case === 'early')
                    for ($i = 1; $i < 4; $i++)
                        fwrite($c, tb_reply($i, '10.0.0.'.$i, 200));
                fwrite($c, "\x90\x0b".substr($p, 0, 2).str_repeat("\0", 9));
                if ($case === 'drop' && $n === 1) {
                    usleep(300000);
                    fclose($c);
                    continue 2;
                }
                if ($case === 'drop')
                    fwrite($c, tb_reply(1, '10.0.0.1'));
            }
            if ($cmd === 3 && $answer !== '' &&
                    preg_match('#cmnd/tasmotas/STATUS0$#', $p)) {
                fwrite($c, $answer);
                $answer = '';
                if ($case === 'gone')
                    exit;
            }
        }
    }
    exit;
}

require_once(__DIR__.'/bootstrap.php');

if (isset($argv[1])) {
    // The scan, its answer goes to the test as json.
    require_once(TB_TMP.'/lib/mqtt.inc.php');
    $out = TB_TMP.'/broker';
    $broker = proc_open('exec '.escapeshellarg(PHP_BINARY).
        ' -d memory_limit=256M '.escapeshellarg(__FILE__).' '.
        escapeshellarg($argv[1]).' '.escapeshellarg($out), array(), $pipes);
    for ($i = 0; $i < 200 && !file_exists($out); $i++)
        usleep(50000);
    list($host, $port) = explode(':', file_get_contents($out));
    if ($argv[1] === 'brackets')
        $settings['mqtt_topic_format'] = 'a(1).$b/%prefix%/%topic%';
    $at = time();
    $zero = $argv[1] === 'twice' ? '0' : '';
    $mqtt = setupMQTT($host, $port, $zero,
        $argv[1] === 'early' ? 'pw' : $zero);
    $found = $mqtt === false ? 'no login'
        : getTasmotaMQTTScan($mqtt, 'tasmotas', 'admin', '');
    proc_terminate($broker);
    proc_close($broker);
    echo json_encode(array('found' => $found, 'topics' => count($mqtt_found),
        'flags' => file($out.'.log', FILE_IGNORE_NEW_LINES),
        'seconds' => time() - $at, 'mb' => memory_get_peak_usage() >> 20));
    exit;
}

$run = array();
foreach (array('many', 'flood', 'odd', 'twice', 'brackets', 'early', 'drop',
        'gone') as $case) {
    $pipes = array();
    $proc = proc_open('exec '.escapeshellarg(PHP_BINARY).' -d error_log='.
        '/dev/null '.escapeshellarg(__FILE__).' '.$case,
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    $run[$case] = array($proc, $pipes);
}
$got = array();
foreach ($run as $case => $r) {
    $out = stream_get_contents($r[1][1]);
    $err = stream_get_contents($r[1][2]);
    proc_close($r[0]);
    $got[$case] = json_decode($out, true);
    if ($err !== '' || !is_array($got[$case]))
        $got[$case] = array('found' => $err.$out, 'topics' => -1,
            'flags' => array(), 'mb' => -1);
}
$ips = function ($case) use ($got) {
    if (!is_array($got[$case]['found']))
        return $got[$case]['found'];
    return implode(' ', array_column($got[$case]['found'], 'ip'));
};

test('a scan finds all of three hundred devices', function () use ($got) {
    // It took one message every 30 ms and stopped at 87 devices.
    assertCount(300, $got['many']['found']);
    foreach ($got['many']['found'] as $d)
        assertTrue(isset($d['name'], $d['version'], $d['mac']),
            json_encode($d));
});

test('a flood of answers is cut off', function () use ($got) {
    assertSame(1000, $got['flood']['topics']);
});

test('empty and huge messages are skipped', function () use ($got, $ips) {
    assertSame('10.0.0.2', $ips('odd'));
    assertTrue($got['odd']['mb'] < 10, $got['odd']['mb'].' MB');
});

test('two topics of one device are one device', function () use ($ips) {
    assertSame('10.0.0.1', $ips('twice'));
});

test('a topic format may have brackets, dots and dollars',
function () use ($ips) {
    assertSame('10.0.0.1', $ips('brackets'));
});

test('answers can come before the broker confirms the subscription',
function () use ($ips) {
    assertSame('10.0.0.1 10.0.0.2 10.0.0.3', $ips('early'));
});

test('a password without a username is not sent', function () use ($got) {
    assertSame(array('2'), $got['early']['flags']);
});

test('0 is a user name and a password like any other', function () use ($got) {
    assertSame(array('194'), $got['twice']['flags']);
});

test('a broker that hangs up in a long message ends the scan',
function () use ($got) {
    assertSame(array(), $got['gone']['found']);
    assertTrue($got['gone']['seconds'] < 7,
        'took '.$got['gone']['seconds'].' s');
});

test('a lost connection comes back and leaves nothing on the broker',
function () use ($got, $ips) {
    // Without the clean flag it keeps a session for every random name.
    assertSame('10.0.0.1', $ips('drop'));
    assertSame(array('2', '2'), $got['drop']['flags']);
});

tb_test_exit();
