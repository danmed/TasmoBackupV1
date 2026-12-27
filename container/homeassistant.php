<?php
// Writes the add-on options into the config, as root, the file with the
// options belongs to it.
$o = json_decode((string)file_get_contents('/data/options.json'), true);
if (!is_array($o))
    exit(1);
$o += array('DBTYPE' => 'sqlite', 'DBNAME' => 'data/tasmobackupdb',
    'MYSQL_SERVER' => '', 'MYSQL_USERNAME' => '', 'MYSQL_PASSWORD' => '');
$config = "<?php\n/* Written from the add-on options on every start. */\n";
foreach (array('DBType' => 'DBTYPE', 'DBServer' => 'MYSQL_SERVER',
        'DBUser' => 'MYSQL_USERNAME', 'DBPassword' => 'MYSQL_PASSWORD',
        'DBName' => 'DBNAME') as $name => $option)
    $config .= '$'.$name.' = '.var_export((string)$o[$option], true).";\n";
$config .= '$AccessOff = '.
    var_export(!empty($o['ACCESS_OFF']), true).";\n";
// Through another name, a full disk must not empty the old config.
exit(file_put_contents('/data/config.new.php', $config) &&
    rename('/data/config.new.php', '/data/config.inc.php') ? 0 : 1);
