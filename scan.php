<?php
require_once(__DIR__.'/lib/functions.inc.php');
require_once(__DIR__.'/lib/mqtt.inc.php');

global $settings;

$password='';
$user='admin';
if(isset($settings['tasmota_username'])) $user=$settings['tasmota_username'];
if (isset($_POST['user'])) {
    $user=$_POST['user'];
}
if (isset($_POST['password'])) {
    $password=$_POST['password'];
}
$usedefault = ($password === '' && isset($_POST['usedefault']) &&
    isset($settings['tasmota_password']));
if ($usedefault)
    $password=$settings['tasmota_password'];
if (isset($_POST['mqtt_topic'])) {
    $mqtt_topic=$_POST['mqtt_topic'];
}

$task = isset($_POST['task']) ? $_POST['task'] : '';
$error = '';
if ($task === 'scan') {
    $range = tbParseRange(isset($_POST['range']) ? $_POST['range'] : '');
    if ($range === false)
        $error = sprintf(t('Enter an address range like %s'),
            '192.168.1.1-255');
}
if ($task === 'mqtt' && isset($settings['mqtt_host']) &&
        isset($settings['mqtt_port']) && strlen($settings['mqtt_host'])>1) {
    $mqtt=setupMQTT($settings['mqtt_host'], $settings['mqtt_port'], $settings['mqtt_user'], $settings['mqtt_password']);
    if ($mqtt === false)
        $error = sprintf(t('Could not connect to the MQTT broker %s'),
            $settings['mqtt_host'].':'.$settings['mqtt_port']);
}


$auto = isset($settings['autoadd_scan']) && $settings['autoadd_scan']=='Y';
$before = count(dbDevices());
$rows = '';
$new = 0;

// Show the page before the search, which can take minutes.
if (!headers_sent())
    header('X-Accel-Buffering: no');
TBHeader(t('Scan Results'), 'devices');
echo '<a class="back" href="index.php">'.tbIcon('chevron-left').
    t('Devices').'</a>';
if ($error !== '') {
    echo tbNote($error, false);
} else if ($task !== '') {
    echo '<div class="wait head"><h1>'.t('Searching...').'</h1></div>';
    if (ob_get_level() > 0)
        ob_flush();
    flush();
    set_time_limit(0);
}

if ($task === 'scan' && $error === '') {
    $iprange = array();
    for ($octet1=$range[0][0]; $octet1<=$range[0][1]; $octet1++) {
        for ($octet2=$range[1][0]; $octet2<=$range[1][1]; $octet2++) {
            for ($octet3=$range[2][0]; $octet3<=$range[2][1]; $octet3++) {
                for ($octet4=$range[3][0]; $octet4<=$range[3][1]; $octet4++) {
                    $iprange[] = $octet1.".".$octet2.".".$octet3.".".$octet4;
                }
            }
        }
    }
    foreach (getTasmotaScanRange($iprange, $user, $password) as $found) {
        list($ip, $type) = $found;
        if ($status=getTasmotaStatus($ip, $user, $password, $type)) {
            $name=$version=$mac=$hostname='';
            statusIdentity($status, $type, $name, $version, $mac, $hostname);
            tbFound($ip, $name, $type, $version, $mac, $hostname);
        }
    }
}

if ($task === 'mqtt' && $error === '' && isset($mqtt)) {
    if(!isset($mqtt_topic)) $mqtt_topic=$settings['mqtt_topic'];
    foreach (getTasmotaMQTTScan($mqtt,$mqtt_topic,$user,$password,false) as $d)
        tbFound($d['ip'], isset($d['name']) ? $d['name'] : '', 0,
            isset($d['version']) ? $d['version'] : '',
            isset($d['mac']) ? $d['mac'] : '', '');
}

if ($error === '' && $task !== '') {
    $added = count(dbDevices()) - $before;
    if ($auto)
        $title = sprintf(tn('%d device added', '%d devices added', $added),
            $added);
    else
        $title = $new === 0 ? t('No new devices found')
            : sprintf(tn('%d new device found', '%d new devices found',
                $new), $new);
    $list = array('order' => array(array(0, 'asc'), array(1, 'asc')),
        'columns' => array(
        array('orderable' => false, 'targets' => 0),
        array('type' => 'ip-address', 'targets' => 2),
        array('type' => 'version', 'targets' => 3)),
        'language' => json_decode(tbDataTablesLanguage(), true));
?>
<div class="head done"><h1><?php echo tbHtml($title); ?></h1><span class="sp"></span>
<?php if ($rows !== '') { ?>
<form method="POST" action="index.php" id="tb_found"><?php echo tbCsrfField(); ?><input type="hidden" name="task" value="discoverall"><input type="hidden" name="user" value="<?php echo tbHtml($user); ?>"><?php
    if ($usedefault)
        echo '<input type="hidden" name="usedefault" value="1">';
    else
        echo '<input type="hidden" name="password" value="'.tbHtml($password).'">';
?><button class="b main" data-needs-pick data-busy="<?php echo tbHtml(t('Adding...')); ?>"><?php echo tbIcon('plus-lg'); ?><span data-count="<?php echo tbHtml(t('Add %d selected')); ?>"><?php echo t('Add devices'); ?></span></button></form>
<?php } ?>
</div>
<?php if ($rows !== '') { ?>
<div class="box"><table class="t" data-list="<?php echo tbHtml(json_encode($list)); ?>">
<thead><tr><th class="c"><input type="checkbox" aria-label="<?php echo tbHtml(t('Select all')); ?>"></th><th><?php echo t('Name'); ?></th><th><?php echo t('IP address'); ?></th><th><?php echo t('Firmware'); ?></th></tr></thead>
<tbody>
<?php echo $rows; ?>
</tbody></table></div>
<?php }
}
TBFooter();
