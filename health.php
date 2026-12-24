<?php
/*
 * For the container health check and kubernetes probes: 200 when php and
 * the database work, db.inc.php answers 503 when the database does not.
 */
require_once(__DIR__.'/lib/db.inc.php');

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
echo "ok\n";
