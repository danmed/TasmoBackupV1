<?php
/*
 * Serves the throwaway copy of the app with php -S, so a test can post
 * to the real pages the way a browser does. Every php warning and
 * deprecation ends up in the page, and tb_web() fails on one.
 */

$GLOBALS['tb_web'] = null;

function tb_web_start()
{
    foreach (glob(TB_ROOT.'/*.php') as $f)
        copy($f, TB_TMP.'/'.basename($f));
    // A fresh release list keeps index.php from asking github for it.
    file_put_contents(TB_TMP.
        '/data/backups/github-tasmota-release-data.json', json_encode(array(
            array('tag_name' => 'v15.1.0',
                'html_url' => 'https://example.test/v15.1.0'),
            array('tag_name' => 'v14.0.0',
                'html_url' => 'https://example.test/v14.0.0'))));

    for ($try = 0; $try < 20; $try++) {
        $port = mt_rand(20000, 60000);
        $pipes = array();
        $proc = proc_open('exec '.escapeshellarg(PHP_BINARY).
            ' -d display_errors=1 -d html_errors=0 -d error_reporting=-1'.
            ' -S 127.0.0.1:'.$port.' -t '.escapeshellarg(TB_TMP),
            array(1 => array('file', '/dev/null', 'w'),
                  2 => array('file', TB_TMP.'/web.err', 'a')), $pipes);
        for ($i = 0; $i < 100; $i++) {
            usleep(50000);
            $s = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
            if ($s) {
                fclose($s);
                $GLOBALS['tb_web'] = 'http://127.0.0.1:'.$port.'/';
                register_shutdown_function(function () use ($proc) {
                    proc_terminate($proc);
                    proc_close($proc);
                });
                return;
            }
            if (!proc_get_status($proc)['running'])
                break; // port taken, try another
        }
        proc_terminate($proc);
        proc_close($proc);
    }
    throw new Exception('could not start the web server');
}

function tb_web($page, $post = null, $headers = array(), &$code = null,
    $expect = '')
{
    $ch = curl_init($GLOBALS['tb_web'].$page);
    curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers));
    if ($post !== null)
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    // $expect names a warning the test provokes on purpose.
    preg_match_all('/^.*\b(?:Warning|Deprecated|Notice|Fatal error|'.
        'Parse error)\b: .*$/m', $body, $m);
    foreach ($m[0] as $line) {
        if ($expect === '' || strpos($line, $expect) === false)
            throw new Exception($page.' raised: '.trim($line));
    }
    return $body;
}
