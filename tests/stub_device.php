<?php
/*
 * Starts and controls the fake device in tests/stub_server.php.
 *
 * tb_stub_start() returns the host:port to store in a device row, the
 * app builds its urls straight off that field so a port works fine.
 */

$GLOBALS['tb_stub'] = null;

function tb_stub_conf_file()
{
    return TB_TMP.'/stub.json';
}

function tb_stub_set($conf)
{
    file_put_contents(tb_stub_conf_file(), json_encode($conf));
}

function tb_stub_requests()
{
    $log = TB_TMP.'/stub.log';
    if (!file_exists($log))
        return array();
    return array_values(array_filter(
        explode("\n", file_get_contents($log))));
}

function tb_stub_clear_requests()
{
    @unlink(TB_TMP.'/stub.log');
    @unlink(TB_TMP.'/stub.log.times');
}

/* When each request came in, as array(seconds, path). */
function tb_stub_times()
{
    $out = array();
    foreach (file(TB_TMP.'/stub.log.times', FILE_IGNORE_NEW_LINES) as $l) {
        list($at, $path) = explode(' ', $l, 2);
        $out[] = array((float)$at, $path);
    }
    return $out;
}

/*
 * The raw bodies of the POSTs the stub received, without the empty ones.
 * For checking exactly what a restore sent (roles/channels for OpenBeken),
 * not just that a request happened.
 */
function tb_stub_post_bodies()
{
    $log = TB_TMP.'/stub.postlog';
    if (!file_exists($log))
        return array();
    return array_map('base64_decode', array_values(array_filter(
        explode("\n", file_get_contents($log)))));
}

function tb_stub_clear_post_bodies()
{
    @unlink(TB_TMP.'/stub.postlog');
}

/*
 * Files uploaded to the stub's /ufsu, as name => contents. Lets a test
 * check exactly which berry scripts a restore pushed and with what
 * body, not merely that a request happened.
 */
function tb_stub_uploaded_files()
{
    $log = TB_TMP.'/stub.uploadlog';
    if (!file_exists($log))
        return array();
    $out = array();
    foreach (explode("\n", file_get_contents($log)) as $line) {
        if (trim($line) === '')
            continue;
        $parts = explode(' ', $line, 2);
        $out[$parts[0]] = isset($parts[1]) ? base64_decode($parts[1]) : '';
    }
    return $out;
}

function tb_stub_clear_uploaded_files()
{
    @unlink(TB_TMP.'/stub.uploadlog');
}

/*
 * $listen asks for a certain address and port. The scan page only talks to
 * port 80, a test of it needs a device there.
 */
function tb_stub_start($conf = array(), $listen = null)
{
    if ($GLOBALS['tb_stub'] !== null)
        return $GLOBALS['tb_stub']['addr'];

    tb_stub_set($conf);
    // The test files run side by side, and there is one 127.0.0.1:80.
    if ($listen === '127.0.0.1:80' || $listen === '[::1]:80') {
        static $turn = null;
        $turn = $turn ?: fopen(sys_get_temp_dir().'/tasmobackup-port80', 'c');
        flock($turn, LOCK_EX);
    }
    $php = PHP_BINARY;
    $env = array(
        'TB_STUB_CONF' => tb_stub_conf_file(),
        'TB_STUB_LOG' => TB_TMP.'/stub.log',
        'TB_STUB_POSTLOG' => TB_TMP.'/stub.postlog',
        'TB_STUB_UPLOADLOG' => TB_TMP.'/stub.uploadlog',
        'PATH' => getenv('PATH'),
    );

    for ($try = 0; $try < ($listen === null ? 20 : 1); $try++) {
        list($host, $port) = $listen === null
            ? array('127.0.0.1', mt_rand(20000, 60000))
            : array(substr($listen, 0, strrpos($listen, ':')),
                substr(strrchr($listen, ':'), 1));
        $cmd = 'exec '.escapeshellarg($php).' -S '.$host.':'.$port.' '.
            escapeshellarg(__DIR__.'/stub_server.php');
        $pipes = array();
        $proc = proc_open($cmd,
            array(1 => array('file', '/dev/null', 'w'),
                  2 => array('file', TB_TMP.'/stub.err', 'a')),
            $pipes, TB_TMP, $env);
        if (!is_resource($proc))
            continue;

        for ($i = 0; $i < 100; $i++) {
            usleep(50000);
            if (!proc_get_status($proc)['running'])
                break; // port taken, try another
            $s = @fsockopen($host, $port, $e1, $e2, 0.2);
            if ($s) {
                fclose($s);
                $GLOBALS['tb_stub'] = array(
                    'proc' => $proc, 'addr' => $host.
                    ($listen === null ? ':'.$port : ''));
                register_shutdown_function('tb_stub_stop');
                return $GLOBALS['tb_stub']['addr'];
            }
        }
        proc_terminate($proc);
        proc_close($proc);
    }
    throw new Exception('could not start the stub device server');
}

function tb_stub_stop()
{
    if ($GLOBALS['tb_stub'] === null)
        return;
    proc_terminate($GLOBALS['tb_stub']['proc']);
    proc_close($GLOBALS['tb_stub']['proc']);
    $GLOBALS['tb_stub'] = null;
}
