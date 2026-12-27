<?php

require_once(__DIR__.'/lib/functions.inc.php');

global $db_handle;
global $settings;

if (isset($_POST['testmqtt'])) {
    header('Content-Type: application/json');
    echo json_encode(tbTestMqtt(
        isset($_POST['mqtt_host']) ? trim($_POST['mqtt_host']) : '',
        (isset($_POST['mqtt_port']) ? intval($_POST['mqtt_port']) : 0) ?: 1883,
        isset($_POST['mqtt_user']) ? $_POST['mqtt_user'] : '',
        !isset($_POST['mqtt_password']) ? ''
        : ($_POST['mqtt_password'] !== TB_SAVED ? $_POST['mqtt_password']
        : (isset($settings['mqtt_password']) ? $settings['mqtt_password'] : ''))));
    exit;
}
if (isset($_POST["sortoption"])) {
    dbSettingsUpdate('sort',intval($_POST["sortoption"]));
}
if (isset($_POST['mqtt_enabled'])) {
    if (in_array(strtolower($_POST['mqtt_enabled']),array('y','yes','true','t')))
        dbSettingsUpdate('mqtt_enabled','Y');
    else
        dbSettingsUpdate('mqtt_enabled','N');
}
if (isset($_POST['mqtt_host'])) {
    dbSettingsUpdate('mqtt_host',trim($_POST['mqtt_host']));
}
if (isset($_POST['mqtt_port'])) {
    dbSettingsUpdate('mqtt_port',intval($_POST['mqtt_port']) ?: 1883);
}
if (isset($_POST['mqtt_user'])) {
    dbSettingsUpdate('mqtt_user',$_POST['mqtt_user']);
}
if (isset($_POST['mqtt_password']) && $_POST['mqtt_password'] !== TB_SAVED) {
    dbSettingsUpdate('mqtt_password',$_POST['mqtt_password']);
}
if (isset($_POST['mqtt_topic'])) {
    dbSettingsUpdate('mqtt_topic',trim($_POST['mqtt_topic']," \t\n\r\0\v/"));
}
if (isset($_POST['mqtt_topic_format'])) {
    dbSettingsUpdate('mqtt_topic_format',trim($_POST['mqtt_topic_format']," \t\n\r\0\v/"));
}
if (isset($_POST['backup_minhours'])) {
    // Only a 0 turns the schedule off.
    dbSettingsUpdate('backup_minhours',trim($_POST['backup_minhours']) === ''
        ? 23 : intval($_POST['backup_minhours']));
}
if (isset($_POST['backup_maxdays'])) {
    dbSettingsUpdate('backup_maxdays',intval($_POST['backup_maxdays']));
}
if (isset($_POST['backup_maxcount'])) {
    dbSettingsUpdate('backup_maxcount',intval($_POST['backup_maxcount']));
}
// The order of the methods, and a - before each one that is off.
if (preg_grep('/^method_/', array_keys($_POST))) {
    $order = isset($_POST['method_order']) && is_string($_POST['method_order'])
        ? explode(',', $_POST['method_order']) : array();
    $methods = tbMethods();
    foreach (array_unique(array_merge(array_intersect($order,
            array_keys($methods)), array_keys($methods))) as $name) {
        $on = isset($_POST['method_'.$name]) ? in_array(strtolower(
            $_POST['method_'.$name]), array('y', 'yes', 'true', 't'))
            : $methods[$name];
        $save[] = ($on ? '' : '-').$name;
    }
    dbSettingsUpdate('backup_methods', implode(',', $save));
}
if (isset($_POST['mqtt_device_password']) &&
        $_POST['mqtt_device_password'] !== TB_SAVED) {
    dbSettingsUpdate('mqtt_device_password',$_POST['mqtt_device_password']);
}
if (isset($_POST['backup_folder'])) {
    dbSettingsUpdate('backup_folder',trim($_POST['backup_folder']) === ''
        ? 'data/backups/' : $_POST['backup_folder']);
}
if (isset($_POST['tasmota_password']) && $_POST['tasmota_password'] !== TB_SAVED) {
    dbSettingsUpdate('tasmota_password',$_POST['tasmota_password']);
}
if (isset($_POST['autoupdate_name'])) {
    if (in_array(strtolower($_POST['autoupdate_name']),array('y','yes','true','t')))
        dbSettingsUpdate('autoupdate_name','Y');
    else
        dbSettingsUpdate('autoupdate_name','N');
}
if (isset($_POST['autoadd_scan'])) {
    if (in_array(strtolower($_POST['autoadd_scan']),array('y','yes','true','t')))
        dbSettingsUpdate('autoadd_scan','Y');
    else
        dbSettingsUpdate('autoadd_scan','N');
}
if (isset($_POST['mqtt_public_ip'])) {
    if (in_array(strtolower($_POST['mqtt_public_ip']),array('y','yes','true','t')))
        dbSettingsUpdate('mqtt_public_ip','Y');
    else
        dbSettingsUpdate('mqtt_public_ip','N');
}
if (isset($_POST['theme'])) {
    if (in_array(strtolower($_POST['theme']),array('light','dark','auto')))
        dbSettingsUpdate('theme',strtolower($_POST['theme']));
}
if (isset($_POST['use_topic_as_name'])) {
    if (in_array(strtolower($_POST['use_topic_as_name']),array('y','yes','true','t')))
        dbSettingsUpdate('use_topic_as_name','Y');
    else if (in_array(strtolower($_POST['use_topic_as_name']),array('f','full')))
        dbSettingsUpdate('use_topic_as_name','F');
    else
        dbSettingsUpdate('use_topic_as_name','N');
}
if (isset($_POST['hide_mac_column'])) {
    if (in_array(strtolower($_POST['hide_mac_column']),array('y','yes','true','t')))
        dbSettingsUpdate('hide_mac_column','Y');
    else
        dbSettingsUpdate('hide_mac_column','N');
}
if (isset($_POST['language'])) {
    $want = strtolower(trim($_POST['language']));
    if ($want === 'auto' || tbMatchLanguage($want) !== false)
        dbSettingsUpdate('language', $want);
    // Reload the page text in the language just chosen.
    tbSetupLocale();
}
if (isset($_POST['hide_hostname_column'])) {
    if (in_array(strtolower($_POST['hide_hostname_column']),array('y','yes','true','t')))
        dbSettingsUpdate('hide_hostname_column','Y');
    else
        dbSettingsUpdate('hide_hostname_column','N');
}
if (isset($_POST['backup_berry'])) {
    if (in_array(strtolower($_POST['backup_berry']),array('y','yes','true','t')))
        dbSettingsUpdate('backup_berry','Y');
    else
        dbSettingsUpdate('backup_berry','N');
}
$refused = preg_grep('/^access_/', array_keys($_POST))
    ? tbSaveAccess($_POST) : '';
if (isset($_POST['debug'])) {
    if (in_array(strtolower($_POST['debug']),array('y','yes','true','t')))
        dbSettingsUpdate('debug','Y');
    else
        dbSettingsUpdate('debug','N');
}


function tbSetting($name, $default='')
{
    global $settings;
    return isset($settings[$name]) ? $settings[$name] : $default;
}

function tbRow($label, $control, $help='', $class='')
{
    return '<div class="'.trim('row1 '.$class).'"><div>'.$label.($help === '' ? '' :
        '<span class="sub">'.$help.'</span>').'</div><div>'.$control.
        '</div></div>';
}

/* A switch. $on is the stored value that means switched on. */
function tbSwitch($name, $label, $default, $help='', $on='Y', $class='')
{
    return '<label class="'.trim('row1 line '.$class).'"><div>'.$label.($help === '' ? '' :
        '<span class="sub">'.$help.'</span>').'</div><div>'.
        '<input type="hidden" name="'.$name.'" value="'.
        ($on === 'Y' ? 'N' : 'Y').'"><input type="checkbox" role="switch" '.
        'class="sw" name="'.$name.'" value="'.$on.'"'.
        (tbSetting($name, $default) === $on ? ' checked' : '').
        '></div></label>';
}

/* A few names, and how many more there are. */
function tbNames($rows)
{
    $names = array_column($rows, 'name');
    return tbHtml(implode(', ', array_slice($names, 0, 6))).
        (count($names) > 6 ? ' +'.(count($names) - 6) : '');
}

/*
 * The methods in their order, with what each one is for and which of the
 * devices cannot use it.
 */
function tbMethodRows()
{
    $devices = dbDevices();
    $methods = tbMethods();
    $names = array('http' => 'HTTP', 'mqtt' => 'MQTT');
    $about = array('http' => t('Straight from the device, settings and files.'),
        'mqtt' => t('The settings of a Tasmota 9.5 or newer. Everybody who '.
            'reads along on the broker sees the passwords in them.'));
    $lost = array_filter($devices, function ($d) { return !tbMethodsFor($d); });
    $out = tbRow(t('Backup methods'), '<input type="hidden" '.
        'name="method_order" value="'.implode(',', array_keys($methods)).'">',
        t('The first one that works is used, for '.
        'a restore too.').($lost ? '<span class="bad">'.sprintf(
        t('No method for %s, they get no backups.'), tbNames($lost)).
        '</span>' : ''), 'ways');
    foreach ($methods as $name => $on) {
        $not = array('firmware' => array(), 'topic' => array());
        foreach ($devices as $d) {
            if (($why = tbMethodLacks($name, $d)) !== '')
                $not[$why][] = $d;
        }
        $warn = array();
        if ($name === 'mqtt' && !tbUseMqtt())
            $warn[] = t('MQTT is off or has no broker, see below.');
        if ($not['firmware'])
            $warn[] = sprintf(t('%1$d of %2$d devices cannot use it: %3$s'),
                count($not['firmware']), count($devices),
                tbNames($not['firmware']));
        if ($not['topic'])
            $warn[] = sprintf(t('%1$d of %2$d devices have no topic yet, a '.
                'backup over HTTP or a search over MQTT finds it: %3$s'),
                count($not['topic']), count($devices),
                tbNames($not['topic']));
        $out .= '<div class="row1 line way" data-way="'.$name.'"><div>'.
            '<b class="n">'.$names[$name].'</b><span class="sub">'.
            $about[$name].'</span>'.($warn ? '<span class="sub'.
            ($on ? ' warn' : '').'">'.implode('</span><span class="sub'.
            ($on ? ' warn' : '').'">', $warn).'</span>' : '').
            '</div><div><button '.
            'type="button" class="b icon" data-up aria-label="'.tbHtml(sprintf(
            t('Move %s up'), $names[$name])).'">'.tbIcon('arrow-up').
            '</button><input type="hidden" name="method_'.$name.'" value="N">'.
            '<input type="checkbox" role="switch" class="sw" name="method_'.
            $name.'" value="Y" aria-label="'.$names[$name].'"'.
            ($on ? ' checked' : '').'></div></div>';
    }
    return $out;
}

function tbText($name, $default='', $type='text')
{
    return '<input class="in" type="'.$type.'" name="'.$name.
        '" autocomplete="'.($type === 'password' ? 'new-password' : 'off').
        '" value="'.($type === 'password'
        ? tbSavedPassword(tbSetting($name, $default))
        : tbHtml(tbSetting($name, $default)).'"').'>';
}

/* A number with its unit. 0 shows as empty when that is what it means. */
function tbNumber($name, $default, $unit='', $emptyzero=false)
{
    $value = tbSetting($name, $default);
    if ($emptyzero && intval($value) === 0)
        $value = '';
    return '<span class="unit"><input class="in num short" type="number" '.
        'min="0" name="'.$name.'" value="'.tbHtml($value).'">'.$unit.
        '</span>';
}

function tbChoice($name, $choices, $current)
{
    $out = '<select class="in" name="'.$name.'">';
    foreach ($choices as $value => $label)
        $out .= '<option value="'.tbHtml($value).'"'.
            ((string)$value === (string)$current ? ' selected' : '').'>'.
            tbHtml($label).'</option>';
    return $out.'</select>';
}

$theme = tbSetting('theme', 'auto');
$seg = '<div class="seg">';
foreach (array('auto' => t('Automatic'), 'light' => t('Light'),
        'dark' => t('Dark')) as $value => $label)
    $seg .= '<label><input type="radio" name="theme" value="'.$value.'"'.
        ($theme === $value ? ' checked' : '').'>'.$label.'</label>';
$seg .= '</div>';
$languages = array('auto' => t('Automatic (browser)')) + tbLanguages();
$language = strtolower(tbSetting('language', 'auto'));
foreach (array_keys($languages) as $code) {
    if (strtolower($code) === $language)
        $language = $code;
}

TBHeader(t('Settings'), 'settings');
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST')
    echo tbNote($refused === '' ? t('Settings saved') : $refused,
        $refused === '');
if ($GLOBALS['AccessOff'])
    echo tbNote(t('The access rules do nothing now, the configuration switches '.
        'them off.'), false);
?>
<form method="POST" action="settings.php" class="set">
<?php echo tbCsrfField(); ?>

<div class="head stick"><h1><?php echo t('Settings'); ?></h1><span class="sp"></span><button class="b main"><?php echo tbIcon('check-lg').t('Save'); ?></button></div>
<h2 class="first"><?php echo t('Appearance'); ?></h2><div class="box">
<?php
echo tbRow(t('Theme'), $seg,
    t('Automatic follows your system, and in Home Assistant its theme.'));
echo tbRow(t('Language'), tbChoice('language', $languages, $language));
echo tbRow(t('Sort devices by'), tbChoice('sortoption', array(
    0 => t('Name'), 1 => t('IP address'), 3 => t('Firmware'),
    4 => t('Last backup')), tbSetting('sort', 0)));
echo tbSwitch('hide_hostname_column', t('Show hostname'), 'N', '', 'N');
echo tbSwitch('hide_mac_column', t('Show MAC address'), 'Y', '', 'N');
?>
</div>
<h2><?php echo t('Backups'); ?></h2><div class="box">
<?php
echo tbRow(t('Back up every'), tbNumber('backup_minhours', 23, t('hours')),
    t('0 turns scheduled backups off'));
echo tbRow(t('Keep for'), tbNumber('backup_maxdays', '', t('days'), true),
    t('Empty keeps them forever. Locked backups always stay.'));
echo tbRow(t('Keep at most'), tbNumber('backup_maxcount', '',
    t('per device'), true),
    t('With days set too, only backups older than that are deleted, and at '.
        'least this many stay.'));
echo tbMethodRows();
?>
</div>
<h2><?php echo t('Devices'); ?></h2><div class="box">
<?php
echo tbRow(t('Default password'), tbText('tasmota_password', '', 'password'));
echo tbRow(t('Name devices by'), tbChoice('use_topic_as_name', array(
    'N' => t('Device name'), 'Y' => t('MQTT topic'),
    'F' => t('Full MQTT topic')), tbSetting('use_topic_as_name', 'N')));
echo tbSwitch('autoupdate_name', t('Update names on backup'), 'Y');
echo tbSwitch('autoadd_scan', t('Add new devices automatically'), 'N',
    t('Sends the default password to devices found over MQTT.'));
echo tbRow(t('Export devices'), '<button class="b" form="tb_export">'.
    tbIcon('download').t('CSV').'</button>',
    t('Includes the saved passwords.'));
?>
</div>
<h2>MQTT</h2><div class="box">
<?php
echo tbSwitch('mqtt_enabled', t('Use MQTT'), tbUseMqtt() ? 'Y' : 'N',
    t('Finds Tasmota devices through your broker.'));
echo tbRow(t('Broker'), tbText('mqtt_host'), '', 'mq');
echo tbRow(t('Port'), tbNumber('mqtt_port', 1883), '', 'mq');
echo tbRow(t('Username'), tbText('mqtt_user'), '', 'mq');
echo tbRow(t('Password'), tbText('mqtt_password', '', 'password'), '', 'mq');
echo tbRow(t('Password of the devices'), tbText('mqtt_device_password', '',
    'password'), t('Only for backups over MQTT, which send it through the '.
    'broker. Empty sends the one above.'), 'mq');
echo tbRow('<span class="sub" id="tb_mqtt_said" role="status"></span>',
    '<button type="button" class="b" data-mqtt-test data-failed="'.
    tbHtml(t('The broker did not answer.')).'">'.
    tbSwap(t('Test connection'), t('Testing...')).'</button>', '', 'mq');
?>
</div>
<details class="adv"<?php if ($refused !== '' || $GLOBALS['AccessOff']) echo ' open'; ?>><summary><?php echo t('Advanced'); ?></summary><div class="box">
<?php
echo tbSwitch('backup_berry', t('Include device files'), 'Y',
    t('Scripts, apps and display settings of Tasmota32, LED maps and '.
        'palettes of WLED, files of OpenBeken.'));
echo tbRow(t('Backup folder'), tbText('backup_folder'));
echo tbRow(t('MQTT group topic'), tbText('mqtt_topic', 'tasmotas'), '', 'mq');
echo tbRow(t('MQTT topic format'),
    tbText('mqtt_topic_format', '%prefix%/%topic%'), '', 'mq');
echo tbSwitch('mqtt_public_ip', t('Allow public IP addresses'), 'N',
    t('When off, MQTT only finds devices on private and link-local addresses.'),
    'Y', 'mq');
echo tbSwitch('debug', t('Debug log'), 'N',
    t('Written to the container log.'));
?>
</div>
<h2><?php echo t('Access'); ?></h2><div class="box">
<?php
// What was typed stays in the form when it was refused.
$access = tbAccessRules($refused === '' ? $settings
    : array_map('strval', array_filter($_POST, 'is_scalar')) + $settings);
$headers = tbProxyHeaders();
$choices = array_combine(array_keys($headers), array_keys($headers));
if (!isset($choices[$access['access_header']]))
    $choices[$access['access_header']] = $access['access_header'];
if ($access['access_header'] === 'home-assistant' || tbFromHomeAssistant())
    $choices = array('home-assistant' => t('Home Assistant, any version')) +
        $choices;
// Coming back to the one that is in use brings back what was typed for it.
$headers += array_fill_keys(array_keys($choices), array('', ''));
$headers[$access['access_header']][0] = $access['access_value'];
foreach (array('access_ip_use', 'access_header_use', 'access_group_use') as $name)
    $settings[$name] = $access[$name];
echo tbSwitch('access_ip_use', t('Only allow these addresses'), 'N',
    t('Of your proxy, or a network such as 192.0.2.0/24. Everybody else is '.
        'refused.'));
echo tbRow(t('IP address'), '<input class="in num" type="text" name="access_ip" '.
    'maxlength="255" autocomplete="off" value="'.tbHtml($access['access_ip']).
    '">', (tbProxyAddress() === '' ? ''
    : sprintf(t('This page came from %s.'), tbHtml(tbProxyAddress())).' ').
    t('A proxy in a container can get another address when it restarts. Enter '.
        'its network then.'), 'by-ip');
echo tbSwitch('access_header_use', t('Only allow requests with a header'), 'N',
    t('Your proxy has to add it. Anybody who can reach TasmoBackup without the '.
        'proxy can fake it, so allow only the address of the proxy too.'));
$pick = '<select class="in" name="access_header">';
foreach ($choices as $name => $label)
    $pick .= '<option value="'.tbHtml($name).'" data-is="'.
        tbHtml($headers[$name][0]).'" data-now="'.
        tbHtml($headers[$name][1]).'"'.
        ($name === $access['access_header'] ? ' selected' : '').'>'.
        tbHtml($label).'</option>';
echo tbRow(t('Header'), $pick.'</select>', t('The list has the headers of this '.
    'request. Open this page through the proxy to see those of the proxy.'),
    'by-header');
echo tbRow(t('Its value contains'), '<input class="in" type="text" name="access_value" '.
    'maxlength="128" autocomplete="off" value="'.
    tbHtml($access['access_value']).'" placeholder="'.
    tbHtml($headers[$access['access_header']][1]).'">', t('Remove version numbers, or '.
    'the next update of the proxy locks you out.').' '.
    t('Empty takes every value.'), 'by-header by-value');
if (tbUserGroups() || $access['access_group_use'] === 'Y') {
    echo tbSwitch('access_group_use', t('Only allow these user groups'), 'N',
        t('Groups of Home Assistant. Administrators are in system-admin.'),
        'Y', 'by-header by-ha');
    echo tbRow(t('User groups'), '<input class="in" type="text" '.
        'name="access_group" maxlength="255" autocomplete="off" value="'.
        tbHtml($access['access_group']).'">', !tbUserGroups() ? ''
        : sprintf(t('You are in %s.'), tbHtml(implode(', ', tbUserGroups()))),
        'by-header by-ha by-group');
}
?>
</div></details></form>
<form method="POST" action="export.php" id="tb_export"><?php echo tbCsrfField(); ?><input type="hidden" name="export" value="export"></form>
<?php
TBFooter();
