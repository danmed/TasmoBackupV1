<?php
if (PHP_SAPI !== 'cli')
    exit(1);
/* Devices and backups for the browser test, run inside the container. */
$db_upgrade = true;
require '/var/www/html/lib/functions.inc.php';

$hostile = '<img src=x onerror="window.pwned=1">\'"&';
$devices = array( // name, hostname, ip, version, type, age of the last backup in hours
    array('Attic fan', 'attic-fan-4411', '192.0.2.41', '15.1.0(tasmota)', 0, 2),
    array('Back door light', 'back-door-0713', '192.0.2.17', '15.1.0(tasmota)', 0, 2),
    array('Bookshelf strip', '', '192.0.2.62', '0.15.5', 1, 2),
    array('Coffee machine', 'coffee-2290', '192.0.2.29', '14.4.1(tasmota)', 0, 2),
    array('Freezer', 'freezer-5120', '192.0.2.51', '15.1.0(tasmota)', 0, 96),
    array('Garage door', 'garage-door-3307', '192.0.2.33', '15.1.0(tasmota32)', 0, 2),
    array('Garden pump', 'obk-pump', '192.0.2.70', '1.18.110', 2, 2),
    array('Hall switch', 'hall-switch-1804', '192.0.2.18', '13.4.0(tasmota)', 0, 2),
    array('Old heater plug', 'sonoff-0921', '192.0.2.21', '6.7.1(sonoff)', 0, 552),
    array('Porch lights', '', '192.0.2.64', '16.0.1', 1, null),
    array($hostile, 'x"><script>window.pwned=1</script>', '2001:db8::99', '1'.$hostile.'(t"\'<b>)', 0, 2),
);
foreach (array('backup_minhours' => '23', 'tasmota_password' => 'defaultpw') as $k => $v)
    dbSettingsUpdate($k, $v);
foreach ($devices as $n => $d) {
    $mac = sprintf('02:00:00:00:10:%02X', $n + 1);
    dbDeviceAdd($d[0], $d[2], $d[3], $n % 3 ? 'pw' : '', $mac, $d[4], $d[1]);
    $id = dbDeviceFind(null, $mac);
    for ($i = 3; $d[5] !== null && $i >= 0; $i--) {
        $file = '/var/www/html/data/backups/seed-'.$n.'-'.$i.'.dmp';
        file_put_contents($file, 'x');
        dbNewBackup($id, $d[0], $d[3], date('Y-m-d H:i:s',
            time() - 3600 * $d[5] - 86400 * $i), 1, $file);
    }
}
echo count(dbDevices()), " devices\n";
