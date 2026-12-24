<?php
global $settings;
global $db_upgrade;

$db_upgrade = true;

require_once(__DIR__.'/lib/functions.inc.php');

TBHeader(t('Upgrade'),true,false,10);

?>
  <body>
    <div class="container-fluid">
<?php echo t('Upgrade Complete'); ?>

    </div>
<?php
TBFooter();
?>
</body>
</html>

