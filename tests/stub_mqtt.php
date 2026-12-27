<?php
/*
 * A Tasmota on a broker, with what its FileDownload and FileUpload do.
 *   src: CmndFileDownload(), CmndFileUpload(), xdrv_02_1_mqtt_file.ino
 *        @v9.5.0 and @v16.1.0
 *
 *   php stub_mqtt.php <folder>                 is the broker too
 *   php stub_mqtt.php <folder> <host> <port>   goes to a real one
 *
 * conf.json in the folder says what it is like, it is read for every message.
 * What it was asked goes to asked.txt, what was restored to restored.dmp. With
 * "twin" there is a second one on the same topic, with that in its place. "kept"
 * is what the broker has kept, and "hangup" ends a connection so many seconds
 * after STATUS, like a broker that has not heard from us for too long. "stray" is
 * the last word of another transfer, before the answer to a 0. A "tight" one has
 * no memory for base64, the data is missing in that answer then. A "stolen"
 * transfer is ended by somebody else.
 */

class tbFakeTasmota
{
    private $dir;
    private $twin;
    private $id = 0;     // 0 is no transfer
    private $what = '';
    private $binary = false;
    private $data = '';
    private $size = 0;
    private $at = 0;

    public function __construct($dir, $twin = false)
    {
        $this->dir = $dir;
        $this->twin = $twin;
    }

    public function conf()
    {
        $c = json_decode(file_get_contents($this->dir.'/conf.json'), true);
        return ($this->twin ? $c['twin'] : array()) + $c +
            array('topic' => 'lamp', 'format' => '%prefix%/%topic%',
            'password' => '', 'version' => '15.1.0(tasmota)', 'name' => 'Lamp',
            'mac' => '02:00:00:00:00:01', 'hostname' => 'lamp-1',
            'ip' => '127.0.0.1', 'dump64' => base64_encode(str_repeat('config', 700)));
    }

    /* The answers to a command, by the last part of their topic. */
    public function got($command, $msg)
    {
        $c = $this->conf();
        if (!$this->twin)
            file_put_contents($this->dir.'/asked.txt', $command.' '.
                substr($msg, 0, 90)."\n", FILE_APPEND);
        if (isset($c['mute']) && in_array($command, $c['mute']) ||
                isset($c['noabort']) && $msg === '0' && $command !== 'STATUS')
            return array();
        if ($command === 'STATUS') {
            $all = array('STATUS' => array('Status' => array(
                'DeviceName' => $c['name'], 'FriendlyName' => array($c['name']),
                'Topic' => $c['topic'])),
                'STATUS2' => array('StatusFWR' => array(
                'Version' => $c['version'])),
                'STATUS5' => array('StatusNET' => array('Hostname' =>
                $c['hostname'], 'IPAddress' => $c['ip'], 'Mac' => $c['mac'])));
            $out = array();
            foreach ($msg === '5' ? array('STATUS5' => $all['STATUS5']) : $all
                    as $part => $a)
                $out[] = array($part, json_encode($a));
            return $out;
        }
        $names = array('FILEDOWNLOAD' => 'FileDownload',
            'FILEUPLOAD' => 'FileUpload');
        if (!isset($names[$command]) || isset($c['minimal']))
            return array(array('RESULT', '{"Command":"Unknown"}'));
        $say = function ($a) use ($command) {
            return array($command, json_encode($a, JSON_UNESCAPED_SLASHES));
        };
        $word = function ($w) use ($say, $names, $command) {
            return $say(array($names[$command] => $w));
        };
        if (isset($c['group']))
            return array($word('Error 5'));
        $a = json_decode($msg, true);
        $a = is_array($a) ? array_change_key_case($a) : array();
        $out = $command === 'FILEDOWNLOAD'
            ? $this->download($c, $msg, $a, $say, $word)
            : $this->upload($c, $msg, $a, $say, $word);
        if (isset($c['stray']) && $msg === '0')
            array_unshift($out, $word('Done'));
        return $out;
    }

    private function download($c, $msg, $a, $say, $word)
    {
        $out = array();
        if (isset($c['stolen']) && $msg === '')
            $this->id = 0; // somebody else has ended it
        if ($this->id && $this->what === 'down') {
            if ($this->at < $this->size) {
                $part = substr($this->data, $this->at,
                    isset($c['drip']) ? 1 : ($this->binary ? 4096 : 2980));
                $this->at += strlen($part);
                if (isset($c['cut']))
                    return array();
                $out[] = $this->binary ? array('FILEDOWNLOAD', $part)
                    : $say(array('Id' => $this->id, 'Data' =>
                    isset($c['tight']) ? '' : base64_encode($part)));
                if ($msg !== '0')
                    return $out;
            } else {
                $out[] = $say(array('Id' => $this->id, 'Md5' =>
                    isset($c['badsum']) ? md5('x') : md5($this->data)));
                $this->id = 0;
                $out[] = $word($msg === '0' ? 'Aborted' : 'Done');
                return $out;
            }
        }
        if (isset($a['type'])) {
            if (!isset($a['password']) || $a['password'] !== $c['password'])
                return array($word('Error 1'));
            $this->what = 'down';
            $this->binary = !empty($a['binary']);
            $this->id = 117;
            $this->data = base64_decode($c['dump64']);
            $this->size = strlen($this->data);
            $this->at = 0;
            return array($word('Started'), $say(array('File' => 'Config_'.
                $c['name'].'_15.1.0.dmp', 'Id' => 117, 'Type' => 2,
                'Size' => $this->size)));
        }
        if ($msg !== '0')
            return array(array('FILEDOWNLOAD', '_1'));
        $this->id = 0;
        $out[] = $word('Aborted');
        return $out;
    }

    private function upload($c, $msg, $a, $say, $word)
    {
        $id = isset($a['id']) ? $a['id'] : 0;
        $max = $say(array('Id' => $id, 'MaxSize' => 870));
        if ($this->id === 0 && $id && isset($a['size'], $a['type'])) {
            if (!isset($a['password']) || $a['password'] !== $c['password'])
                return array($word('Error 1'));
            $this->what = 'up';
            $this->id = $id;
            $this->size = $a['size'];
            $this->data = '';
            return array($word('Started'), $max);
        }
        if ($this->id === 0 && $msg !== '0')
            return array(array('FILEUPLOAD', '_1'));
        if ($this->id === 0 || $this->id !== $id) {
            $this->id = 0;
            return array($word('Aborted'));
        }
        if (isset($a['data'])) {
            // More than its buffer has room for never gets here.
            if (strlen($msg) > 1200)
                return array();
            $this->data .= substr(base64_decode($a['data']), 0,
                $this->size - strlen($this->data));
        }
        if (strlen($this->data) < $this->size || !isset($a['md5']))
            return array($max);
        $this->id = 0;
        if (isset($c['badsum']) || strcasecmp($a['md5'], md5($this->data)))
            return array($word('MD5 mismatch'));
        file_put_contents($this->dir.($this->twin ? '/twin.dmp'
            : '/restored.dmp'), $this->data);
        return array($word('Done'));
    }

    /* The command in a topic, or null when it is for somebody else. */
    public function mine($topic)
    {
        $c = $this->conf();
        foreach (array($c['topic'], 'tasmotas') as $name) {
            $at = str_replace(array('%prefix%', '%topic%'),
                array('cmnd', $name), $c['format']).'/';
            if (strpos($topic, $at) === 0)
                return substr($topic, strlen($at));
        }
        return null;
    }

    public function stat($part)
    {
        $c = $this->conf();
        return str_replace(array('%prefix%', '%topic%'), array('stat',
            $c['topic']), $c['format']).'/'.$part;
    }
}

if (realpath($argv[0]) !== __FILE__ || !isset($argv[1]))
    return;

$device = new tbFakeTasmota($argv[1]);
$twin = new tbFakeTasmota($argv[1], true);
if (isset($argv[3])) {
    require_once(__DIR__.'/../lib/connect.inc.php');
    require_once(__DIR__.'/../lib/phpMQTT2.php');
    $mqtt = new phpMQTT($argv[2], $argv[3], 'lamp');
    for ($i = 0; $i < 60 && !@$mqtt->connect(); $i++)
        usleep(500000);
    $mqtt->subscribe(array('#' => array('qos' => 0, 'function' =>
        function ($topic, $msg) use ($mqtt, $device) {
            if (($command = $device->mine($topic)) !== null)
                foreach ($device->got($command, $msg) as list($part, $say))
                    $mqtt->publish($device->stat($part), $say);
        })));
    while ($mqtt->proc(false) !== false)
        if ($mqtt->idle)
            usleep(5000);
    exit(1);
}

function tb_mqtt_length($n)
{
    for ($s = ''; ; $n >>= 7) {
        $s .= chr($n > 127 ? $n & 127 | 128 : $n);
        if ($n < 128)
            return $s;
    }
}

$server = stream_socket_server('tcp://127.0.0.1:0');
file_put_contents($argv[1].'/port.tmp', substr(strrchr(
    stream_socket_get_name($server, false), ':'), 1));
rename($argv[1].'/port.tmp', $argv[1].'/port');
$clients = array();
$last = time();
while (true) {
    $read = array_merge(array($server), array_column($clients, 'c'));
    $w = $e = null;
    $n = stream_select($read, $w, $e, 0, 200000);
    // Only our side, closing it all would take the last answers along.
    foreach ($clients as $k => $one)
        if (isset($one['until']) && microtime(true) > $one['until']) {
            stream_socket_shutdown($one['c'], STREAM_SHUT_WR);
            $clients[$k]['gone'] = true;
            unset($clients[$k]['until']);
        }
    if ($n)
        $last = time();
    else if (time() - $last > 60)
        exit;
    else
        continue;
    foreach ($read as $s) {
        if ($s === $server) {
            $c = stream_socket_accept($server);
            $clients[(int)$c] = array('c' => $c, 'in' => '');
            continue;
        }
        $more = fread($s, 65536);
        if ((string)$more === '') {
            unset($clients[(int)$s]);
            fclose($s);
            continue;
        }
        $clients[(int)$s]['in'] .= $more;
        $in = &$clients[(int)$s]['in'];
        while (preg_match('/^(.)([\x80-\xff]{0,3}[\0-\x7f])/s', $in, $m)) {
            for ($len = $i = 0; $i < strlen($m[2]); $i++)
                $len += (ord($m[2][$i]) & 127) << 7 * $i;
            $head = 1 + strlen($m[2]);
            if (strlen($in) < $head + $len)
                break;
            $body = substr($in, $head, $len);
            $in = (string)substr($in, $head + $len);
            if (isset($clients[(int)$s]['gone']))
                continue;
            $kind = ord($m[1]) >> 4;
            if ($kind === 1)
                fwrite($s, "\x20\2\0\0");
            if ($kind === 8) {
                fwrite($s, "\x90\3".substr($body, 0, 2)."\0");
                $c = $device->conf();
                foreach (isset($c['kept']) ? $c['kept'] : array() as $to => $say) {
                    $b = pack('n', strlen($to)).$to.$say;
                    fwrite($s, "\x31".tb_mqtt_length(strlen($b)).$b);
                }
            }
            if ($kind !== 3)
                continue;
            $t = unpack('n', $body)[1];
            $c = $device->conf();
            foreach (isset($c['twin']) ? array($device, $twin) : array($device)
                    as $d) {
                $command = $d->mine(substr($body, 2, $t));
                if ($command === null)
                    continue;
                foreach ($d->got($command, (string)substr($body, 2 + $t))
                        as list($part, $say)) {
                    $to = $d->stat($part);
                    $b = pack('n', strlen($to)).$to.$say;
                    fwrite($s, "\x30".tb_mqtt_length(strlen($b)).$b);
                }
                if (isset($c['hangup']) && $command === 'STATUS')
                    $clients[(int)$s]['until'] = microtime(true) + $c['hangup'];
            }
        }
        unset($in);
    }
}
