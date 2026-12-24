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
if (isset($_POST['mqtt_topic'])) {
    $mqtt_topic=$_POST['mqtt_topic'];
}

$task = isset($_POST['task']) ? $_POST['task'] : '';
$error = '';
$iprange = array();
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

TBHeader(t('Scan'),true,'
$(document).ready(function() {
        $(\'#status\').DataTable({
        "order": [[1, "asc" ]],
        "pageLength": '. (isset($settings['amount'])?$settings['amount']:100) .',
        "stateSave": true,
        "autoWidth": false
} );
} );
',(($error === '' && isset($settings['autoadd_scan']) && $settings['autoadd_scan']=='Y')?1:false));

?>
  <body>
<script language="Javascript">
function toggle(source) {
  checkboxes = document.getElementsByName('ip[]');
  for(var i=0, n=checkboxes.length;i<n;i++) {
    checkboxes[i].checked = source.checked;
  }
}
</script>
    <div class="container-fluid">
    <center><h4><a href="index.php">TasmoBackup</a> - <?php echo t('Scan Results'); ?></h4></center>
<?php if($error !== '') echo '<div class="alert alert-danger">'.tbHtml($error).'</div>'; ?>

	    <form action="index.php" method="POST">
                <?php echo tbCsrfField(); ?>

                <input type="hidden" name="task" value="discoverall">
                <?php if(isset($_POST['user'])) { echo '<input type="hidden" name="user" value="'.tbHtml($_POST['user']).'">'; } ?>
                <?php if(isset($_POST['password'])) { echo '<input type="hidden" name="password" value="'.tbHtml($_POST['password']).'">'; } ?>
    <table class="table table-striped table-bordered" id="status">
    <thead>
    <tr><th><b><?php echo t('ADD'); ?></b></th><th><b><?php echo t('NAME'); ?></b></th><th><b><?php echo t('IP'); ?></b></th></tr>
    </thead>
    <tbody>
<?php

if ($task === 'scan' && $error === '') {
    set_time_limit(0);
    print(str_repeat(" ", 300) . "\n");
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
            $name=t('Unknown');
            $version=$mac=$hostname='';
            statusIdentity($status, $type, $name, $version, $mac, $hostname);
            tbScanRow($ip, $name);
        }
    }
}

if ($task === 'mqtt' && $error === '' && isset($mqtt)) {
    if(!isset($mqtt_topic)) $mqtt_topic=$settings['mqtt_topic'];
    foreach (getTasmotaMQTTScan($mqtt,$mqtt_topic,$user,$password,false) as $found)
        tbScanRow($found['ip'], isset($found['name']) ? $found['name'] : t('Unknown'));
}
?>
</tbody>
    <tr><td colspan="3">&nbsp;</td></tr>
    <tr><td><center><input type='checkbox' name="select-all" id="select-all" onClick="toggle(this)"></center></td><td><?php echo t('Select All'); ?></td><td>&nbsp;</td></tr>
    <tr><td colspan="3"><center><button type=submit class='btn btn-sm btn-success'><?php echo t('Add Devices'); ?></button></center></td></tr>
    </table>
    </form>
    </div>
<?php
TBFooter();
?>
</body>
</html>
