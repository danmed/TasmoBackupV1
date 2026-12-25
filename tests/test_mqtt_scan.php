<?php
/*
 * MQTT discovery. A message on the broker decides which address gets
 * contacted with the tasmota password, so most of this is about which
 * addresses are taken, for every way firmware has spelled them.
 */

require_once(__DIR__.'/bootstrap.php');
require_once(TB_TMP.'/lib/mqtt.inc.php');

/* Hands out canned messages in place of a broker. */
class tbFakeBroker
{
    public $messages = array();
    public $published = array();
    public $idle = true;
    private $topics;

    public function subscribe($topics) { $this->topics = $topics; }
    public function close() { }
    public function publish($topic, $msg) { $this->published[] = $topic.' '.$msg; }
    public function proc($loop)
    {
        foreach ($this->messages as $m)
            call_user_func($m[0], $m[1], $m[2]);
        $this->messages = array();
    }
}

function tb_net($net)
{
    return json_encode(array('StatusNET' => $net));
}

test('private and link local addresses are taken by default', function () {
    foreach (array('10.0.0.1', '172.16.0.1', '172.31.255.254',
            '192.168.0.1', '169.254.1.1', 'fd00::1', 'fc00::1', 'fe80::1',
            'febf::1') as $ip)
        assertTrue(mqttAddressAllowed($ip), $ip);
});

test('public addresses need the setting', function () {
    global $settings;
    $public = array('192.0.2.1', '198.51.100.1', '203.0.113.1',
        '172.32.0.1', '2001:db8::1');
    foreach ($public as $ip)
        assertFalse(mqttAddressAllowed($ip), $ip.' without the setting');
    $settings['mqtt_public_ip'] = 'N';
    foreach ($public as $ip)
        assertFalse(mqttAddressAllowed($ip), $ip.' with N');
    $settings['mqtt_public_ip'] = 'Y';
    foreach ($public as $ip)
        assertTrue(mqttAddressAllowed($ip), $ip.' with Y');
    assertTrue(mqttAddressAllowed('10.0.0.1'), 'private with Y');
    unset($settings['mqtt_public_ip']);
});

test('nothing that cannot be a device is ever taken', function () {
    global $settings;
    $settings['mqtt_public_ip'] = 'Y';
    foreach (array('', '0.0.0.0', '127.0.0.1', '224.0.0.1', '240.0.0.1',
            '255.255.255.255', '::', '::1', '::ffff:127.0.0.1',
            '::ffff:10.0.0.1', 'ff02::1', 'example.org', '10.0.0.1/x',
            'user@10.0.0.1', '10.0.0.1:8080', '[fd00::1]', '10.0.0.1 ')
            as $ip)
        assertFalse(mqttAddressAllowed($ip), '"'.$ip.'"');
    unset($settings['mqtt_public_ip']);
});

test('an ipv6 address goes into a url in brackets', function () {
    assertSame('[fd00::1]', tbUrlHost('fd00::1'));
    assertSame('[fe80::1%25eth0]', tbUrlHost('fe80::1%eth0'));
    assertSame('[fd00::1]', tbUrlHost('[fd00::1]'));
    foreach (array('10.0.0.1', '10.0.0.1:8080', 'lamp.example.org') as $h)
        assertSame($h, tbUrlHost($h));
});

test('a scan finds each firmware generation and drops the rest',
function () {
    // Address keys per release, sonoff/sonoff.ino StatusNET:
    //   v5.0.0-v5.5.0 Host/IP, v5.5.1-v5.6.1 Hostname/IPaddress,
    //   v5.7.0 on Hostname/IPAddress. German 5.7-5.10 spells MAC.
    //   v6.3.0 and up are the v5.12.0 shape.
    global $settings;
    $settings['autoadd_scan'] = 'N';
    $settings['mqtt_topic_format'] = 'home/%prefix%/%topic%';
    $b = new tbFakeBroker();
    $s5 = 'collectMQTTStatus5';
    $s = 'collectMQTTStatus';
    $b->messages = array(
        array($s5, 'stat/v50/STATUS5', tb_net(array('Host' => 'v50',
            'IP' => '10.0.0.50', 'Mac' => '5C:CF:7F:00:00:50'))),
        array($s, 'stat/v50/STATUS', '{"Status":{"Module":1, '.
            '"FriendlyName":"Kitchen Light", "Topic":"v50"}}'),
        array($s5, 'stat/v56/STATUS5', tb_net(array('Hostname' => 'v56',
            'IPaddress' => '10.0.0.56', 'Mac' => '5C:CF:7F:00:00:56'))),
        array($s5, 'stat/v59de/STATUS5', tb_net(array('Hostname' => 'v59',
            'IPAddress' => '10.0.0.59', 'MAC' => '5C:CF:7F:00:00:59'))),
        array($s5, 'stat/v63/STATUS5', tb_net(array('Hostname' => 'v63',
            'IPAddress' => '10.0.0.63', 'Mac' => '5C:CF:7F:00:00:63'))),
        array($s, 'stat/v63/STATUS', '{"Status":{"Module":1,'.
            '"FriendlyName":["Hall"],"Topic":"v63"}}'),
        array($s5, 'stat/six/STATUS5', tb_net(array('Hostname' => 'six',
            'IPAddress' => '0.0.0.0', 'Mac' => '5C:CF:7F:00:00:66',
            'IP6Global' => 'FD00:0:0::66', 'IP6Local' => 'fe80::66%st1'))),
        array($s5, 'stat/public/STATUS5', tb_net(array(
            'IPAddress' => '192.0.2.1'))),
        array($s5, 'stat/host/STATUS5', tb_net(array(
            'IPAddress' => 'example.org'))),
        array($s5, 'stat/number/STATUS5', '5'),
        array($s5, 'stat/topic/STATUS5', '{"Topic":["x"],"StatusNET":'.
            '{"IPAddress":"10.0.0.70"}}'),
        array($s5, 'stat/text/STATUS5', '"x"'),
        array($s5, 'stat/list/STATUS5', tb_net(array(
            'IPAddress' => array('10.0.0.1')))),
        array($s, 'stat/only/STATUS', '{"Status":{"Topic":"only"}}'),
    );
    $found = array();
    foreach (getTasmotaMQTTScan($b, 'tasmotas', 'admin', 'pw') as $d)
        $found[$d['ip']] = isset($d['name']) ? $d['name'] : '';
    ksort($found);
    assertSame(array('10.0.0.50' => 'Kitchen Light', '10.0.0.56' => '',
        '10.0.0.59' => '', '10.0.0.63' => 'Hall', '10.0.0.70' => '',
        'fd00::66' => ''),
        $found, json_encode($found));
    unset($settings['mqtt_topic_format']);

    // Every device is asked on the topic it listens to, and only once.
    foreach (array('0', '5') as $n)
        foreach (array('tasmotas/cmnd', 'cmnd/tasmotas',
                'home/cmnd/tasmotas') as $t)
            assertCount(1, array_keys($b->published,
                $t.'/STATUS '.$n), $t.' '.$n);
    assertSame(array(), preg_grep('#(^|/)stat/#', $b->published));
});

test('an emptied topic format counts as none', function () {
    global $settings, $mqtt_found;
    $mqtt_found = array();
    $settings['mqtt_topic_format'] = '';
    $b = new tbFakeBroker();
    getTasmotaMQTTScan($b, 'tasmotas', 'admin', 'pw', true);
    assertTrue(count($b->published) > 0);
    assertSame(array(), preg_grep('#^/#', $b->published));
    unset($settings['mqtt_topic_format']);
});

test('the full topic survives when it is used as the name', function () {
    global $settings;
    $settings['use_topic_as_name'] = 'F';
    $status = array('Topic' => 'stat/house/lamp');
    $tmp = mqttDeviceIdentity(array('status5' => '{"Topic":["x"],'.
        '"StatusNET":{"IPAddress":"10.0.0.1"}}', 'status' =>
        '{"Status":{"Topic":"lamp"}}'), 'stat/house/lamp', $status);
    assertSame('house/lamp', $tmp['name']);
    $name = $version = $mac = $hostname = '';
    statusIdentity($status, 0, $name, $version, $mac, $hostname);
    assertSame('house/lamp', $name);
    unset($settings['use_topic_as_name']);
});

test('a long login does not break the connect packet', function () {
    // Over 127 bytes the length takes two bytes, and only two bytes of
    // the three byte header used to be sent.
    $out = TB_TMP.'/connect.txt';
    $srv = TB_TMP.'/broker.php';
    file_put_contents($srv, '<?php
        $s = stream_socket_server("tcp://127.0.0.1:0");
        file_put_contents($argv[1].".port", stream_socket_get_name($s, false));
        $c = stream_socket_accept($s, 20);
        fread($c, 1);
        for ($len = 0, $m = 1; ; $m *= 128) {
            $d = ord(fread($c, 1)); $len += ($d & 127) * $m;
            if ($d < 128) break;
        }
        stream_set_timeout($c, 2);
        for ($got = ""; strlen($got) < $len; $got .= $r)
            if (($r = fread($c, $len - strlen($got))) === "" || $r === false) break;
        file_put_contents($argv[1], $len." ".strlen($got)." ".substr($got, 2, 4));
        fwrite($c, "\x20\x02\x00\x00"); sleep(1);');
    $proc = proc_open(escapeshellarg(PHP_BINARY).' '.escapeshellarg($srv).
        ' '.escapeshellarg($out), array(), $pipes);
    for ($i = 0; $i < 100 && !file_exists($out.'.port'); $i++)
        usleep(50000);
    usleep(50000);
    list($host, $port) = explode(':', file_get_contents($out.'.port'));
    $mqtt = setupMQTT($host, $port, 'user', str_repeat('p', 200));
    assertTrue($mqtt !== false, 'the broker refused the login');
    proc_close($proc);
    list($len, $got, $magic) = explode(' ', file_get_contents($out));
    assertSame($len, $got);
    assertSame('MQTT', $magic);
});

tb_test_exit();
