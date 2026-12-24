<?php
require_once(__DIR__.'/lib/functions.inc.php');

$ip = '';
if (isset($_POST['ip'])) {
    $ip = $_POST['ip'];
}

TBHeader(t('Edit Device'),true,'
$(document).ready(function() {
        $(\'#status\').DataTable({
        "order": [[0, "asc" ]],
        "pageLength": '. (isset($settings['amount'])?$settings['amount']:100) .',
        "stateSave": true,
        "autoWidth": false
} );
} );
',true);
?>
  <body>
    <div class="container-fluid">
      <center><h4><a href="index.php">TasmoBackup</a> - <?php echo t('Edit'); ?></h4></center>
    <table class="table table-striped table-bordered" id="status">
    <thead>
        <tr><th><b><?php echo t('NAME'); ?></th><th><?php echo t('IP'); ?></th><th><?php echo t('AUTH'); ?></th><th><?php echo t('SUBMIT'); ?></th></tr>
    </thead>
    <tbody>

<?php
$relcount = 1;

    $devices = dbDeviceIp($ip);
    foreach ($devices as $db_field) {
        $id = $relcount;
        $name = tbHtml($db_field['name']);
        $ip = tbHtml($db_field['ip']);
        $password = tbHtml($db_field['password']);
?>
<tr valign='middle'>
<form method='POST' action='index.php'>
<input type='hidden' name='task' value='edit'>
<input type='hidden' name='oldip' value='<?php echo $ip; ?>'>
  <td><center><input type='text' name='name' value='<?php echo $name; ?>'></center></td>
  <td><center><input type='text' name='ip' value='<?php echo $ip; ?>'></center></td>
  <td><center><input type='password' name='password' value='<?php echo $password; ?>'></center></td>
  <td><center><button type='submit' class='btn btn-sm btn-success'><?php echo t('Submit'); ?></button></center></td>
</form>
</tr>
<?php
        $relcount ++;
    }

?>
           </tbody>
    </table>
    </div>
<?php
TBFooter();
