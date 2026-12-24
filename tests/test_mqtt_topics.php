<?php
/*
 * MQTT discovery with the topic layouts people use. The device behind the
 * fake broker follows the rules of a real one: it hears what goes to its
 * own command topic or to its group, and the scan hears only what matches
 * a topic it has subscribed to.
 *
 * A scan listens for ten seconds, so all of them run side by side.
 */

if (isset($argv[2])) {
    // One scan, in a throwaway app of its own.
    list(, $app, $layout, $group) = $argv;
    require_once($app.'/lib/functions.inc.php');
    require_once($app.'/lib/mqtt.inc.php');

    class tbTopicBroker
    {
        public $device, $group, $idle = true;
        private $wants = array(), $out = array();

        public function subscribe($topics) { $this->wants = $topics; }
        public function close() { }

        private function topic($prefix, $name)
        {
            return str_replace(array('%prefix%', '%topic%'),
                array($prefix, $name), $this->device);
        }

        public function publish($topic, $payload)
        {
            if ($topic !== $this->topic('cmnd', $this->group).'STATUS' &&
                    $topic !== $this->topic('cmnd', 'lamp').'STATUS')
                return;
            $all = array(
                '0' => array('STATUS', array('Status' => array(
                    'DeviceName' => 'Desk', 'Topic' => 'lamp'))),
                '5' => array('STATUS5', array('StatusNET' => array(
                    'IPAddress' => '192.0.2.5',
                    'Mac' => '02:00:00:00:00:01'))));
            foreach ($payload === '0' ? $all : array($all[$payload]) as $r)
                $this->out[] = array($this->topic('stat', 'lamp').$r[0],
                    json_encode($r[1]));
        }

        public function proc($loop)
        {
            foreach ($this->out as $m)
                foreach ($this->wants as $filter => $what)
                    if (preg_match('#^'.str_replace('\+', '[^/]+',
                            preg_quote($filter, '#')).'$#', $m[0]))
                        call_user_func($what['function'], $m[0], $m[1]);
            $this->out = array();
        }
    }
    $b = new tbTopicBroker();
    // What the device itself has is always written with the last slash.
    $b->device = $layout === '' ? '%prefix%/%topic%/'
        : rtrim($layout, '/').'/';
    $b->group = $group;
    echo json_encode(getTasmotaMQTTScan($b, mqttGroupTopic(), 'admin', ''));
    exit;
}

require_once(__DIR__.'/bootstrap.php');

$cases = array(
    'the default layout' => array('', 'tasmotas'),
    '1.03.11 devices that still have the old group topic' =>
        array('', 'sonoffs'),
    'the prefix behind the topic' => array('%topic%/%prefix%/', 'tasmotas'),
    '#59 something between the two' =>
        array('%prefix%/sonoff/%topic%', 'tasmotas'),
    '#56 the prefix at the end of a longer topic' =>
        array('tasmota/%topic%/%prefix%', 'tasmotas'),
    '#15 a folder in front, with the last slash' =>
        array('iot/tasmota/%prefix%/%topic%/', 'tasmotas'),
    '1.04.17 the old group topic in a layout of its own' =>
        array('iot/%topic%/x/%prefix%', 'sonoffs'),
);
$run = array();
foreach ($cases as $name => $c) {
    $app = TB_TMP.'/scan'.count($run);
    foreach (array('lib', 'data', 'HA_addon') as $dir) {
        mkdir($app.'/'.$dir, 0777, true);
        foreach (array_merge(glob(TB_TMP.'/'.$dir.'/*.php'),
                glob(TB_TMP.'/'.$dir.'/*.yaml')) as $f)
            copy($f, $app.'/'.$dir.'/'.basename($f));
    }
    $db = new PDO('sqlite:'.$app.'/data/testdb.sqlite3');
    $db->exec('create table settings (name varchar(128) primary key not null,
        value varchar(255) not null)');
    $add = $db->prepare('insert into settings values (?, ?)');
    $add->execute(array('mqtt_public_ip', 'Y'));
    if ($c[0] !== '')
        $add->execute(array('mqtt_topic_format', $c[0]));
    $db = $add = null;
    $pipes = array();
    $proc = proc_open('exec '.escapeshellarg(PHP_BINARY).
        ' -d error_log=/dev/null '.implode(' ', array_map('escapeshellarg',
        array(__FILE__, $app, $c[0], $c[1]))),
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    $run[$name] = array($proc, $pipes);
}
foreach ($run as $name => $r) {
    $out = stream_get_contents($r[1][1]);
    $err = stream_get_contents($r[1][2]);
    proc_close($r[0]);
    test($name, function () use ($out, $err) {
        assertSame('', $err);
        $found = json_decode($out, true);
        assertCount(1, $found, 'answered '.$out);
        assertSame('192.0.2.5', $found[0]['ip']);
        assertSame('Desk', $found[0]['name']);
    });
}

tb_test_exit();
