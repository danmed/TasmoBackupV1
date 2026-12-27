<?php
/*
 * Creates the database, or brings it up to date. Every page does the same
 * when it finds an old schema_version. This one checks all of it again,
 * and on the command line it waits for a mysql server that is starting.
 */
global $settings;
global $db_upgrade;
global $db_wait;

if (PHP_SAPI === 'cli') {
    chdir(__DIR__);
    $db_upgrade = true;
    $db_wait = 60;
    require_once(__DIR__.'/lib/functions.inc.php');
    // A config from 1.x has the values of its first start in it. Say so
    // when somebody has changed the environment and wonders.
    foreach (array('DBTYPE' => $DBType, 'DBNAME' => $DBName ?? '') + ($DBType === 'mysql'
            ? array('MYSQL_SERVER' => $DBServer, 'MYSQL_USERNAME' => $DBUser,
                'MYSQL_PASSWORD' => $DBPassword) : array()) as $name => $value)
        if ((string)getenv($name) !== '' && ($name === 'MYSQL_PASSWORD'
                ? getenv($name) !== (string)$value
                : strcasecmp(getenv($name), (string)$value) !== 0))
            error_log('TasmoBackup [db] '.$name.($name === 'MYSQL_PASSWORD'
                ? ' is not the one in data/config.inc.php, which is used. '
                : ' is "'.getenv($name).'" but data/config.inc.php says "'.
                    $value.'" and is used. ').
                'Delete that file to use the environment.');
    echo "The database is up to date\n";
    exit(0);
}

// This ends for who may not be here, before the work starts.
require_once(__DIR__.'/lib/functions.inc.php');
require_once(__DIR__.'/lib/schema.inc.php');
try {
    dbMigrate(true);
} catch (Exception $e) {
    dbUnavailable($e);
}

TBHeader(t('Upgrade'), '', 10);
echo tbNote(t('Upgrade complete'));
TBFooter();
