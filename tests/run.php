<?php
/*
 * Test runner.
 *
 *   php tests/run.php            run everything
 *   php tests/run.php db backup  run tests/test_db.php and test_backup.php
 *
 * Each file runs in its own php process, with a folder, a database and ports
 * of its own, so up to eight of them run side by side.
 */

$want = array_slice($argv, 1);
$files = glob(__DIR__.'/test_*.php');
sort($files);

if ($want) {
    $files = array_values(array_filter($files, function ($f) use ($want) {
        foreach ($want as $w)
            if (strpos(basename($f), $w) !== false)
                return true;
        return false;
    }));
    if (!$files) {
        fwrite(STDERR, "no test files matched\n");
        exit(2);
    }
}

$failed = $running = array();
$count = count($files);
$start = microtime(true);
$jobs = min(8, max(2, (int)shell_exec('nproc 2>/dev/null')));
while ($files || $running) {
    while ($files && count($running) < $jobs) {
        $out = tmpfile();
        $f = array_shift($files);
        $running[$f] = array(proc_open(array(PHP_BINARY, $f),
            array(1 => $out, 2 => $out), $pipes), $out);
    }
    usleep(50000);
    foreach ($running as $f => list($proc, $out)) {
        $now = proc_get_status($proc);
        if ($now['running'])
            continue;
        proc_close($proc);
        unset($running[$f]);
        rewind($out);
        $text = stream_get_contents($out);
        echo basename($f)."\n".$text."\n";
        // The app ends the process with 0 in places, a file has to reach its
        // last line.
        if ($now['exitcode'] !== 0 ||
                !preg_match('/^  \d+ passed, 0 failed$/m', $text))
            $failed[] = basename($f);
    }
}

printf("%d file(s) in %.1fs\n", $count, microtime(true) - $start);
if ($failed) {
    echo "FAILED: ".implode(', ', $failed)."\n";
    exit(1);
}
echo "all green\n";
