<?php

require_once(__DIR__.'/phpMQTT2.php');


GLOBAL $mqtt_found;
$mqtt_found=[];

function setupMQTT($server, $port, $user, $password, &$answered=false, $keepalive=10)
{
    // A broker drops the older of two clients with the same name, a scan
    // by hand would end the scheduled one.
    $mqtt = new phpMQTT($server, $port, 'TasmoBackup-'.
        bin2hex(random_bytes(4)));
    $mqtt->keepalive = $keepalive;

    $connected = $mqtt->connect(true, NULL, $user, $password);
    $answered = $mqtt->answered;
    if(!$connected) {
        tbDebug('mqtt', 'connect to '.$server.':'.$port.' FAILED'.
            ($user?' as user '.$user:' with no credentials'));
        return false;
    }
    tbDebug('mqtt', 'connected to '.$server.':'.$port);
    return $mqtt;
}

function mqttFromSettings($keepalive=10)
{
    global $settings;

    // Before 2.00.01 an empty field was saved as 0.
    $settings['mqtt_port'] = intval($settings['mqtt_port']) ?: 1883;
    return setupMQTT($settings['mqtt_host'], $settings['mqtt_port'],
        isset($settings['mqtt_user']) ? $settings['mqtt_user'] : '',
        isset($settings['mqtt_password']) ? $settings['mqtt_password'] : '',
        $answered, $keepalive);
}

/* The topic every device listens to. */
function mqttGroupTopic()
{
    global $settings;

    return isset($settings['mqtt_topic']) && $settings['mqtt_topic'] !== ''
        ? $settings['mqtt_topic'] : 'tasmotas';
}

/*
 * An mqtt message names the address that gets contacted with the
 * tasmota password, so by default it has to be a private or a link
 * local one. The mqtt_public_ip setting lets public addresses in too.
 * Host names, loopback, multicast and reserved addresses never pass.
 */
function mqttAddressAllowed($ip)
{
    global $settings;

    if (filter_var($ip, FILTER_VALIDATE_IP) === false)
        return false;
    $bin = inet_pton($ip);
    $first = ord($bin[0]);
    $second = ord($bin[1]);
    if (strlen($bin) === 4) {
        $linklocal = ($first === 169 && $second === 254);
        $public = ($first !== 0 && $first !== 127 && $first < 224);
    } else {
        $linklocal = ($first === 0xfe && ($second & 0xc0) === 0x80);
        $public = (($first & 0xe0) === 0x20); // 2000::/3
    }
    if ($linklocal || filter_var($ip, FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE) === false)
        return true;
    return $public && isset($settings['mqtt_public_ip']) &&
        $settings['mqtt_public_ip']=='Y';
}

/*
 * The address in the StatusNET block of an answer, or '' when it may not be
 * contacted. An ipv6 only esp32 reports IPAddress 0.0.0.0 and has its address in
 * IP6Global. One with only a cable has it in the Ethernet block.
 *   src: tasmota_support/support_command.ino:1053-1064 @v15.1.0 and :1111
 *        @v16.1.0
 */
function mqttAddress($net)
{
    $eth = isset($net['Ethernet']) ? $net['Ethernet'] : null;
    foreach (array(tbStatusValue($net, array('IPAddress','IP')),
            tbStatusValue($net, array('IP6Global')),
            tbStatusValue($eth, array('IPAddress'))) as $v) {
        if (mqttAddressAllowed($v))
            return inet_ntop(inet_pton($v));
    }
    return '';
}

/*
 * Turns one device's collected STATUS replies into the ip / mac / name
 * triple the scan needs. Split out of getTasmotaMQTTScan so it can be
 * tested without a broker; $status is filled in by reference because
 * the caller passes the merged document on to addTasmotaDevice.
 *
 * The ip key has three spellings and none of the boundaries is 5.12.0,
 * which is what the comments here used to claim: "IP" up to v5.5.0,
 * "IPaddress" with a lowercase a for v5.5.1 to v5.6.1, then "IPAddress"
 * from v5.7.0 on. The middle spelling matched neither branch, so those
 * devices were dropped with "reported no ip address" even though their
 * http interface worked. tbStatusValue matches case insensitively,
 * which collapses the last two, and the alias list covers the first.
 *   src: sonoff/sonoff.ino:1783 @v5.5.0, :1808 @v5.6.1,
 *        sonoff/language/en-GB.h D_CMND_IPADDRESS @v5.7.0
 */
function mqttDeviceIdentity($found, $topic, &$status)
{
    global $settings;

    $tmp = array();
    $status = $status + jsonTasmotaDecode($found['status5']);
    $net = isset($status['StatusNET']) ? $status['StatusNET'] : null;
    if (($v=mqttAddress($net)) !== '')
        $tmp['ip']=$v;
    if (($v=tbStatusValue($net, array('Mac'))) !== '')
        $tmp['mac']=$v;
    if(isset($found['status'])) {
        $status = $status + jsonTasmotaDecode($found['status']);
        if(isset($settings['use_topic_as_name']) && $settings['use_topic_as_name']=='F')
            $tmp['name']=trim(str_replace(array('/stat','stat/'),array('',''),$topic)," \t\r\n\v\0/");
        else if (($v=tasmotaName($status, '')) !== '')
            $tmp['name']=$v;
    }
    if(isset($found['status2'])) {
        $status = $status + jsonTasmotaDecode($found['status2']);
        if (($v=tbStatusValue(isset($status['StatusFWR'])?$status['StatusFWR']:null,
                array('Version','Program','Versie','Wersja'))) !== '')
            $tmp['version']=$v;
    }
    return $tmp;
}

/*
 * With $add null the setting decides whether the devices go into the list. $said
 * gets for each of them then whether it worked, and what to tell about it.
 */
function getTasmotaMQTTScan($mqtt,$topic,$user=false,$password=false,$slim=false,$add=null,&$said=null)
{
    GLOBAL $mqtt_found,$settings;

    if ($add === null)
        $add = isset($settings['autoadd_scan']) && $settings['autoadd_scan']=='Y';

    $format = isset($settings['mqtt_topic_format'])
        ? $settings['mqtt_topic_format'] : '';

    $topics['+/stat/STATUS'] = array('qos' => 0, 'function' => 'collectMQTTStatus');
    $topics['+/stat/STATUS2'] = array('qos' => 0, 'function' => 'collectMQTTStatus2');
    $topics['+/stat/STATUS5'] = array('qos' => 0, 'function' => 'collectMQTTStatus5');
    $topics['stat/+/STATUS'] = array('qos' => 0, 'function' => 'collectMQTTStatus');
    $topics['stat/+/STATUS2'] = array('qos' => 0, 'function' => 'collectMQTTStatus2');
    $topics['stat/+/STATUS5'] = array('qos' => 0, 'function' => 'collectMQTTStatus5');

    if($format !== '') {
        $custom_topic=str_replace(array('%prefix%','%topic%'),array('stat','+'),$format);
        $topics[$custom_topic.'/STATUS'] = array('qos' => 0, 'function' => 'collectMQTTStatus');
        $topics[$custom_topic.'/STATUS2'] = array('qos' => 0, 'function' => 'collectMQTTStatus2');
        $topics[$custom_topic.'/STATUS5'] = array('qos' => 0, 'function' => 'collectMQTTStatus5');
    }
    tbDebug('mqtt', 'subscribing to: '.implode(', ', array_keys($topics)));
    $mqtt->subscribe($topics);

    // The two usual formats are asked below anyway.
    $custom = !in_array($format,
        array('', '%prefix%/%topic%', '%topic%/%prefix%'));

    $step1=$step2=$step3=$step4=$step5=$step6=true;
    $ts=time();
    while(($i=time()-$ts)<10) {
        if($step1 && !$slim) {
            $step1=false;
            // HomeAssistant swapped
            $mqtt->publish($topic.'/cmnd/STATUS','0');
            if($topic=='tasmotas')
                $mqtt->publish('sonoffs/cmnd/STATUS','0');
        }
        if($step2 && $i>0.60 && !$slim) {
            $step2=false;
            if($custom) {
                $mqtt->publish(str_replace(array('%prefix%','%topic%'),array('cmnd',$topic),$format).'/STATUS','0');
                if($topic=='tasmotas')
                    $mqtt->publish(str_replace(array('%prefix%','%topic%'),array('cmnd','sonoffs'),$format).'/STATUS','0'); 
            }
        }
        if($step3 && $i>1.10 && !$slim) {
            $step3=false;
            $mqtt->publish('cmnd/'.$topic.'/STATUS','0');
            if($topic=='tasmotas')
                $mqtt->publish('cmnd/sonoffs/STATUS','0');
        }

        if($step4 && $i>2.10) {
            $step4=false;
            // Default
            $mqtt->publish($topic.'/cmnd/STATUS','5');
            if($topic=='tasmotas')
                $mqtt->publish('sonoffs/cmnd/STATUS','5');
        }
        if($step5 && $i>2.60) {
            $step5=false;
            if($custom) {
                $mqtt->publish(str_replace(array('%prefix%','%topic%'),array('cmnd',$topic),$format).'/STATUS','5');
                if($topic=='tasmotas')
                    $mqtt->publish(str_replace(array('%prefix%','%topic%'),array('cmnd','sonoffs'),$format).'/STATUS','5');
            }
        }
        if($step6 && $i>3.20) {
            $step6=false;
            $mqtt->publish('cmnd/'.$topic.'/STATUS','5');
            if($topic=='tasmotas')
                $mqtt->publish('cmnd/sonoffs/STATUS','5');
        }
        if ($mqtt->proc(false) === false) {
            tbDebug('mqtt', 'the broker is gone, ending the scan early');
            break;
        }
        // Not between two messages, a hundred devices send hundreds.
        if ($mqtt->idle)
            usleep(30000);
    }
    $mqtt->close();
    tbDebug('mqtt', 'listen window closed, '.count($mqtt_found).
        ' topic(s) replied: '.
        (count($mqtt_found)?implode(', ', array_keys($mqtt_found)):'none'));
    $results=[];
    $seen=array();
    // The broker keeps the answers of an old topic. The one that has just
    // answered comes first, and is the one that counts.
    uasort($mqtt_found, function ($a, $b) {
        return (int)!empty($b['live']) - (int)!empty($a['live']);
    });
    $end=time()+600;
    foreach($mqtt_found as $topic => $found) {
        // Reset per device. Without this one device's ip and mac leak
        // onto the next entry that does not report its own.
        $tmp=array();
        $status=array('Topic'=>$topic);
        if(isset($found['status5'])) {
            $tmp=mqttDeviceIdentity($found, $topic, $status);
            if (!isset($tmp['ip'])) {
                tbDebug('mqtt', $topic.': replied to STATUS5 but reported '.
                    'no ip address that may be contacted, skipping');
                continue;
            }
            // Old topics can still name a device, it is asked once.
            if (isset($seen[$tmp['ip']]))
                continue;
            $seen[$tmp['ip']]=true;
            $tmp['topic']=empty($found['live'])?'':mqttTopicPart($topic);
            tbDebug('mqtt', $topic.': usable, ip='.$tmp['ip'].' mac='.
                (isset($tmp['mac'])?$tmp['mac']:'(none)').' name='.
                (isset($tmp['name'])?$tmp['name']:'(none)'));
            if ($add) {
                // Addresses nobody answers at must not hold up the backups.
                if (time() > $end) {
                    tbLog('mqtt', 'stopped after 10 minutes, '.
                        count($seen).' of '.count($mqtt_found).' done');
                    break;
                }
                try {
                    $text = addTasmotaDevice($tmp['ip'], $user, $password,false,$status,
                        null,$ok,null,$tmp['topic']);
                    $said[] = array($ok, $text);
                } catch (Throwable $e) {
                    // One message must not end the scheduled run.
                    tbLog('mqtt', $tmp['ip'].': '.$e->getMessage());
                }
            } else {
                $results[]=$tmp;
            }
        } else {
            // The gate that made issue #87 impossible to diagnose: a
            // device that answered STATUS but never STATUS5 is dropped
            // here without a word. STATUS5 is what carries the ip.
            tbDebug('mqtt', $topic.': answered ('.
                implode('+', array_diff(array_keys($found), array('live'))).
                ') but no STATUS5, so no ip address, skipping');
        }
    }
    tbDebug('mqtt', 'scan produced '.count($results).' device(s)');
    return $results;
}


/*
 * One reply of a device, by its topic without the last part. A thousand
 * devices is more than anybody has, and a flood must not fill the memory.
 */
function mqttCollect($topic, $msg, $part, $retained)
{
    GLOBAL $mqtt_found;

    $name=substr($topic,0,(int)strrpos($topic,'/'));
    if($name==='' || (!isset($mqtt_found[$name]) && count($mqtt_found)>=1000))
        return;
    // An answer from now replaces what the broker has kept, never the other way.
    $live=!empty($mqtt_found[$name]['live']);
    if($retained && $live)
        return;
    if(!$retained && !$live)
        $mqtt_found[$name]=array('live'=>true);
    $mqtt_found[$name][$part]=$msg;
}

function collectMQTTStatus($topic, $msg, $retained=false)
{
    mqttCollect($topic, $msg, 'status', $retained);
}

function collectMQTTStatus2($topic, $msg, $retained=false)
{
    mqttCollect($topic, $msg, 'status2', $retained);
}

function collectMQTTStatus5($topic, $msg, $retained=false)
{
    mqttCollect($topic, $msg, 'status5', $retained);
}

/* The layouts a topic can have, the one of the settings and the usual two. */
function mqttFormats()
{
    global $settings;

    return array_values(array_unique(array_filter(array(
        isset($settings['mqtt_topic_format']) ? $settings['mqtt_topic_format']
            : '', '%prefix%/%topic%', '%topic%/%prefix%'), 'strlen')));
}

/* The topic of a device out of the one it has answered on, or ''. */
function mqttTopicPart($stat)
{
    foreach (mqttFormats() as $format)
        if (preg_match('/^'.str_replace(array('%prefix%', '%topic%'),
                array('stat', '([^\/+#]+)'), preg_quote($format, '/')).'$/D',
                $stat, $m))
            return $m[1];
    return '';
}

/*
 * One Tasmota on the broker. It is asked in every layout a topic can have until
 * it has answered in one of them.
 */
class tbMqttTasmota
{
    const TWO = 'two devices answer on this topic';

    public $topic;
    public $why = ''; // what the device or the broker said against it
    // For a transfer, and for the one before it.
    public $seconds = array('down' => 120, 'up' => 300, 'wait' => 120);
    private $mqtt;
    private $cmnd = array(); // where to ask, by where the answer comes
    private $inbox = array();
    private $deadline = INF; // for all steps of a transfer together
    private $open = ''; // the command of a transfer that has not ended

    public function __construct($mqtt, $topic)
    {
        $this->mqtt = $mqtt;
        $this->topic = $topic;
        $listen = array();
        foreach (mqttFormats() as $format) {
            $at = function ($prefix) use ($format, $topic) {
                return str_replace(array('%prefix%', '%topic%'),
                    array($prefix, $topic), $format).'/';
            };
            $this->cmnd[$at('stat')] = $at('cmnd');
            // What the broker has kept can be from another device.
            $listen[$at('stat').'+'] = array('qos' => 0,
                'function' => function ($topic, $msg, $retained=false) {
                    if (!$retained)
                        $this->inbox[] = array($topic, $msg);
                });
        }
        $mqtt->subscribe($listen);
    }

    public function close()
    {
        $this->mqtt->close();
    }

    /* The whole topic it answers on, as discovery has it. */
    public function at()
    {
        return rtrim((string)key($this->cmnd), '/');
    }

    /*
     * Sends a command and gives every message that comes to $take, with the
     * last part of its topic, until that returns something. Then it listens for
     * $more seconds, for a second device. Null when time is up.
     */
    private function ask($command, $payload, $seconds, $take, $more=0)
    {
        // The broker may have hung up while the files went over http. The
        // first call notices, the second one connects again. What is waiting
        // here is from the transfer of somebody else, that is read away.
        for ($i = 0; $i < 2 || !$this->mqtt->idle && $i < 1000; $i++)
            if ($this->mqtt->proc(false) === false) {
                $this->why = 'the broker is gone';
                return null;
            }
        $this->inbox = array();
        foreach ($this->cmnd as $to)
            $this->mqtt->publish($to.$command, $payload);
        $end = min(microtime(true) + $seconds, $this->deadline);
        $got = null;
        while (true) {
            while ($this->inbox) {
                list($topic, $msg) = array_shift($this->inbox);
                $at = strrpos($topic, '/') + 1;
                $new = $take(substr($topic, $at), $msg);
                if ($new === null)
                    continue;
                if ($more <= 0)
                    $this->inbox = array();
                else if ($got === null)
                    $end = microtime(true) + $more;
                $got = $new;
                $this->cmnd = array_intersect_key($this->cmnd,
                    array(substr($topic, 0, $at) => true));
            }
            // Not while there is something to read. A busy machine can be late,
            // and the answer of a second device waits there.
            $late = microtime(true) - $end;
            $over = $late > 0 && $this->mqtt->idle || $late > 10;
            if ($got !== null && ($more <= 0 || $over))
                return $got;
            if ($over) {
                $this->why = microtime(true) > $this->deadline
                    ? 'it took too long' : 'no answer to '.$command;
                return null;
            }
            if ($this->mqtt->proc(false) === false) {
                $this->why = 'the broker is gone';
                return null;
            }
            if ($this->mqtt->idle && !$this->inbox)
                usleep(20000);
        }
    }

    /* The same as getTasmotaStatus() has over http, or false. */
    public function status($seconds=10)
    {
        $this->deadline = INF;
        $got = $macs = array();
        $done = $this->ask('STATUS', '0', $seconds, function ($part, $msg) use (&$got,
                &$macs) {
            if (!in_array($part, array('STATUS', 'STATUS2', 'STATUS5')))
                return null;
            $got[$part] = (array)jsonTasmotaDecode($msg);
            if ($part === 'STATUS5')
                $macs[tbStatusValue(isset($got[$part]['StatusNET'])
                    ? $got[$part]['StatusNET'] : null, array('Mac'))] = true;
            return count($macs) > 1 ? self::TWO
                : (count($got) === 3 ? true : null);
        }, 2);
        if ($done !== true) {
            if (is_string($done)) {
                $this->why = $done;
                tbLog('mqtt', $this->topic.': '.$done);
            } else
                tbDebug('mqtt', $this->topic.': '.$this->why);
            return false;
        }
        $status = array_merge(array(), ...array_values($got));
        return isset($status['Status'], $status['StatusFWR'],
            $status['StatusNET']) ? $status : false;
    }

    /*
     * One step of a transfer. Returns the answer that has all of $keys, true
     * for the one word $done, or false with the reason in $why. The first step
     * waits for a second device that takes it too. With $left it is for so many
     * bytes at most, they come in Data.
     */
    private function step($command, $payload, $keys, $done='', $first=false, $left=0)
    {
        $started = 0;
        $got = $this->ask($command, $payload, 15, function ($part, $msg) use (
                $command, $payload, $keys, $done, $left, &$started) {
            $a = json_decode($msg, true);
            // Newer ones say _1 when there is no transfer.
            //   src: CommandHandler(), support_command.ino:441 @v15.1.0
            if (!is_array($a))
                return $msg === '' || strlen($msg) > $left ||
                    strcasecmp($part, $command) !== 0 ? null
                    : ($msg === '_1' ? 'something else has ended the transfer'
                    : array('Data' => $msg));
            if (isset($a['Command']) && $part === 'RESULT')
                return 'it does not know the command'; // Unknown, or Error
            if (strcasecmp($part, $command) !== 0)
                return null;
            $word = tbStatusValue($a, array($command));
            if (strcasecmp($word, 'Started') === 0)
                return ++$started > 1 ? self::TWO : null;
            // The last word of the transfer before can come after the 0. Error
            // 5 is the answer to everything.
            if ($word !== '')
                return strcasecmp($word, $done) === 0 ? true
                    : ($payload === '0' && $word !== 'Error 5' ? null : $word);
            return $keys && $started < 2 && count(array_intersect_key($a,
                array_flip($keys))) === count($keys) ? $a : null;
        }, $first ? 1 : 0);
        if ($got === null)
            return false;
        if (is_string($got)) {
            $this->why = $got;
            $this->open = ''; // with a word like this the device has ended it
            return false;
        }
        return $got;
    }

    private function start($command, $password, $more, $answer)
    {
        $this->open = $command;
        // One that was cut off is still open on the device, and it answers
        // the next start with the rest of that.
        if (!$this->step($command, '0', array(), 'Aborted'))
            return false;
        $a = $this->step($command, json_encode(array('Password' => $password,
            'Type' => 2) + $more, JSON_UNESCAPED_SLASHES |
            JSON_UNESCAPED_UNICODE), array('Id', $answer), '', true);
        if ($a === false && $this->why === self::TWO)
            foreach ($this->cmnd as $to)
                $this->mqtt->publish($to.$command, '0');
        return $a;
    }

    /*
     * Ends a transfer that the device still has open, until then it keeps the
     * whole file in its memory. Waits for the answer, or the next one who is
     * waiting for a transfer takes it for its own.
     */
    public function stop()
    {
        $why = $this->why;
        if ($this->open !== '' && $why !== 'the broker is gone') {
            $this->deadline = microtime(true) + 2;
            $this->step($this->open, '0', array(), 'Aborted');
        }
        $this->open = '';
        $this->why = $why;
    }

    /*
     * The settings, as in a .dmp file, or false. They come as bytes. For base64
     * an esp8266 with TLS has not enough memory, it leaves the data out of its
     * answer then and goes on with the next part.
     *   src: CmndFileDownload(), xdrv_02_1_mqtt_file.ino @v9.5.0 to @v16.1.0,
     *        ResponseAppend_P(), support.ino @v12.0.2
     */
    public function download($password)
    {
        $this->deadline = microtime(true) + $this->seconds['down'];
        $file = $this->start('FILEDOWNLOAD', $password, array('Binary' => 1),
            'Size');
        if ($file === false)
            return false;
        $size = intval($file['Size']);
        $data = '';
        while ($size > 0 && $size <= TB_MAX_FILE && strlen($data) < $size) {
            $a = $this->step('FILEDOWNLOAD', '', array(), '', false,
                $size - strlen($data));
            if ($a === false)
                return false;
            $data .= $a['Data'];
        }
        $a = $this->step('FILEDOWNLOAD', '', array('Id', 'Md5'));
        if ($a === false)
            return false;
        $this->open = '';
        if (strlen($data) === $size && $size > 0 &&
                strcasecmp((string)$a['Md5'], md5($data)) === 0)
            return $data;
        $this->why = 'the settings did not arrive as a whole';
        return false;
    }

    /* Restores them. The device checks the sum before it takes them. */
    public function upload($password, $data)
    {
        $this->deadline = microtime(true) + $this->seconds['up'];
        $id = random_int(1, 255);
        $a = $this->start('FILEUPLOAD', $password, array('File' => 'config.dmp',
            'Id' => $id, 'Size' => strlen($data)), 'MaxSize');
        for ($at = 0; $a !== false && $at < strlen($data); $at += $max) {
            // Not too long for the topic, and never nothing.
            $max = min(max(intval($a['MaxSize']), 16), 4096);
            $a = $this->step('FILEUPLOAD', json_encode(array('Id' => $id,
                'Data' => base64_encode(substr($data, $at, $max))),
                JSON_UNESCAPED_SLASHES), array('Id', 'MaxSize'));
        }
        return $a !== false && $this->step('FILEUPLOAD', json_encode(array(
            'Id' => $id, 'Md5' => md5($data))), array(), 'Done') === true;
    }
}

/*
 * Runs a transfer with the password the devices have on the broker, and then
 * without one, a broker that lets everybody in does not need it. A device can do
 * one at a time and drops it when the next one starts, so they take turns.
 */
function mqttTransfer($what, $run, $device)
{
    global $settings;

    $password = '';
    foreach (array('mqtt_password', 'mqtt_device_password') as $name)
        if (isset($settings[$name]) && $settings[$name] !== '')
            $password = $settings[$name];
    $got = false;
    if (tbLock('mqtt', true, $device->seconds['wait'])) {
        try {
            $got = $run($password);
            if ($got === false && $password !== '' && $device->why === 'Error 1')
                $got = $run('');
            if ($got === false)
                $device->stop();
        } finally {
            tbLock('mqtt', false);
        }
    } else
        $device->why = 'another transfer is still running';
    // It looks for each of its group topics anywhere in the topic.
    //   src: CommandHandler(), support_command.ino @v12.0.2 and @v15.1.0
    if ($got !== false)
        $device->why = '';
    else if ($device->why === 'Error 5')
        $device->why = 'Error 5, a group topic is a part of its topic';
    if ($got === false)
        tbLog($what, $device->topic.' over mqtt: '.($device->why === 'Error 1'
            ? 'the device has another mqtt password' : $device->why));
    return $got;
}
