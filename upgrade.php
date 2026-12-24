<?php
global $db_upgrade;

$db_upgrade = true;

require_once(__DIR__.'/lib/functions.inc.php');

TBHeader(t('Upgrade'), '', 10);
echo tbNote(t('Upgrade Complete'));
TBFooter();
