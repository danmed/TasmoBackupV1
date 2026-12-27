<?php
/*
 * Who may open the pages. TasmoBackup has no login, so there are two rules for
 * installs behind a proxy that has one. Both are off until somebody turns them
 * on under Settings > Advanced, every network is built in another way.
 *
 * They are checked in here and not in an .htaccess, which nginx and the apache
 * of the container do not read. health.php stays open, it says nothing.
 */

/*
 * An address without what a server can add to it: the zone of a link-local
 * one, and ::ffff: before an IPv4 one when it takes both over one socket.
 */
function tbPlainAddress($ip)
{
    return preg_replace(array('/%[^\/]*/', '/^::ffff:(?=\d+\.)/i'), '', $ip);
}

/* The addresses and networks of a list, or false when one of them is none. */
function tbAddressList($text)
{
    $out = array();
    foreach (tbSplitList($text) as $one) {
        $part = explode('/', tbPlainAddress($one), 2);
        $ip = filter_var($part[0], FILTER_VALIDATE_IP) === false ? false
            : inet_pton($part[0]);
        $bits = $ip === false ? 0 : 8 * strlen($ip);
        if ($ip === false || isset($part[1]) &&
                (!preg_match('/^\d{1,3}$/D', $part[1]) || $part[1] > $bits))
            return false;
        $out[] = array($ip, isset($part[1]) ? intval($part[1]) : $bits);
    }
    return $out;
}

function tbInAddressList($ip, $text)
{
    $ip = tbPlainAddress($ip);
    if (filter_var($ip, FILTER_VALIDATE_IP) === false)
        return false;
    $ip = inet_pton($ip);
    foreach (tbAddressList($text) ?: array() as list($net, $bits)) {
        $whole = intdiv($bits, 8);
        if (strlen($ip) === strlen($net) &&
                strncmp($ip, $net, $whole) === 0 && ($bits % 8 === 0 ||
                (ord($ip[$whole]) ^ ord($net[$whole])) >> 8 - $bits % 8 === 0))
            return true;
    }
    return false;
}

/* A header of this request, or null. */
function tbRequestHeader($name)
{
    $key = 'HTTP_'.strtoupper(strtr($name, '-', '_'));
    return isset($_SERVER[$key]) ? (string)$_SERVER[$key] : null;
}

/*
 * Whether the sidebar of Home Assistant sent this request. One of these is
 * enough, they come and go: X-Ingress-Path is gone from 2027.12 on, the prefix
 * is new in 2026.12.
 *   src: _init_header(), components/hassio/ingress.py @2024.12.0 to @2026.12.0
 */
function tbFromHomeAssistant()
{
    foreach (array('X-Forwarded-Prefix', 'X-Ingress-Path') as $name)
        if (strpos((string)tbRequestHeader($name), '/api/hassio_ingress/') === 0)
            return true;
    return tbRequestHeader('X-Hass-Source') === 'core.ingress';
}

/*
 * The groups of the user who is logged in to Home Assistant, system-admin for
 * an administrator. None when it does not say, before 2026.10.4 it never did.
 *   src: _init_header(), supervisor/api/ingress.py @2026.10.4
 */
function tbUserGroups()
{
    return tbSplitList((string)tbRequestHeader('X-Remote-User-Groups'));
}

function tbSplitList($text)
{
    return preg_split('/[\s,;]+/', $text, -1, PREG_SPLIT_NO_EMPTY);
}

/* Those of $rules are the settings, or the ones that are to be saved. */
function tbAccessAllowed($rules)
{
    $get = function ($name) use ($rules) {
        return isset($rules[$name]) ? (string)$rules[$name] : '';
    };
    if ($get('access_ip_use') === 'Y' && !tbInAddressList(
            isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '',
            $get('access_ip')))
        return false;
    if ($get('access_header_use') !== 'Y')
        return true;
    if ($get('access_header') === 'home-assistant')
        return tbFromHomeAssistant() && ($get('access_group_use') !== 'Y' ||
            array_intersect(tbSplitList($get('access_group')),
                tbUserGroups()));
    $value = tbRequestHeader($get('access_header'));
    return $value !== null && ($get('access_value') === '' ||
        stripos($value, $get('access_value')) !== false);
}

/* Ends a request that the rules do not let in. */
function tbCheckAccess()
{
    global $settings;

    if (PHP_SAPI === 'cli' || !empty($GLOBALS['AccessOff']) ||
            tbAccessAllowed($settings))
        return;
    tbLog('access', 'refused '.(isset($_SERVER['REMOTE_ADDR'])
        ? $_SERVER['REMOTE_ADDR'] : '').', see Settings > Advanced');
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo t('The access rules of TasmoBackup refuse this request.')."\n";
    exit;
}

/*
 * The headers of this request, without those of the browser. Each one has the
 * value to look for and the one to show. Only those that are always about the
 * proxy get a value to look for. Any other can be about this visitor or this
 * page, and that would lock out everybody else. A secret is not shown.
 */
function tbProxyHeaders()
{
    $out = array();
    foreach ($_SERVER as $key => $value) {
        if (strpos($key, 'HTTP_') !== 0 ||
                preg_match('/^HTTP_(ACCEPT|AUTHORIZATION|CACHE_CONTROL|'.
                    'CONNECTION|CONTENT|COOKIE|DNT|IF_|ORIGIN|PRAGMA|PRIORITY|'.
                    'PROXY_AUTH|PURPOSE|REFERER|SAVE_DATA|SEC_|TE$|UPGRADE|'.
                    'USER_AGENT)/', $key))
            continue;
        $name = str_replace(' ', '-', ucwords(strtolower(
            strtr(substr($key, 5), '_', ' '))));
        $value = strlen((string)$value) > 128 ||
            preg_match('/TOKEN|SECRET|PASS|KEY|JWT|ASSERTION/', $key)
            ? '' : (string)$value;
        $out[$name] = array(in_array($name, array('Host', 'Via',
            'X-Forwarded-Host', 'X-Forwarded-Port', 'X-Forwarded-Proto',
            'X-Forwarded-Server')) ? $value : '', $value);
    }
    ksort($out);
    return $out;
}

/*
 * The address of the proxy, '' when the request does not say that there is one.
 * A web server can put the visitor in its place, who is in the header then.
 */
function tbProxyAddress()
{
    $for = tbRequestHeader('X-Forwarded-For');
    if ($for === null || !isset($_SERVER['REMOTE_ADDR']))
        return '';
    // Some proxies write a port behind it, or a word when they do not know.
    foreach (tbSplitList($for) as $one)
        if (tbInAddressList($_SERVER['REMOTE_ADDR'], preg_replace(
                '/^\[(.*)\](:\d+)?$|^([\d.]+):\d+$/', '$1$3', $one)))
            return '';
    return tbPlainAddress($_SERVER['REMOTE_ADDR']);
}

/*
 * The rules to show on the settings page. What nobody has filled in yet comes
 * from this request.
 */
function tbAccessRules($rules)
{
    $headers = tbProxyHeaders();
    $known = array_values(array_intersect(array('X-Forwarded-Host', 'Via',
        'X-Forwarded-Proto', 'X-Forwarded-For', 'X-Real-Ip', 'Forwarded'),
        array_keys($headers)));
    $ha = tbFromHomeAssistant();
    if (!isset($rules['access_ip']) || $rules['access_ip'] === '')
        $rules['access_ip'] = tbProxyAddress();
    if (!isset($rules['access_header']) || $rules['access_header'] === '') {
        $rules['access_header'] = $ha ? 'home-assistant'
            : ($known ? $known[0] : 'Host');
        $rules['access_value'] = isset($headers[$rules['access_header']])
            ? $headers[$rules['access_header']][0] : '';
    }
    if (!isset($rules['access_group']) || $rules['access_group'] === '')
        $rules['access_group'] = in_array('system-admin', tbUserGroups())
            ? 'system-admin' : implode(', ', tbUserGroups());
    return $rules + array('access_ip_use' => 'N', 'access_header_use' => 'N',
        'access_value' => '', 'access_group_use' => 'N');
}

/* Saves the rules of a form. Returns why not, or ''. */
function tbSaveAccess($form)
{
    global $settings;
    global $db_handle;

    $rules = array();
    foreach (array('access_ip', 'access_header', 'access_value', 'access_group',
            'access_ip_use', 'access_header_use', 'access_group_use') as $name)
        $rules[$name] = isset($form[$name]) && is_string($form[$name])
            ? trim($form[$name])
            : (isset($settings[$name]) ? $settings[$name] : '');
    foreach (array('access_ip_use', 'access_header_use', 'access_group_use')
            as $name)
        $rules[$name] = in_array(strtolower($rules[$name]), array('y', 'yes',
            'true', 't'), true) ? 'Y' : 'N';
    // The value column takes 255 characters.
    $rules['access_value'] = dbFit($rules['access_value']);
    if ($rules['access_ip_use'] === 'Y' && (strlen($rules['access_ip']) > 255 ||
            !tbAddressList($rules['access_ip'])))
        return t('Fill in IP addresses or networks, such as 192.0.2.0/24.');
    if (strlen($rules['access_group']) > 255 || !tbAccessAllowed($rules))
        return t('The access rules were not saved, they would have locked you '.
            'out right away.');
    // A rule that is off gets a new suggestion the next time.
    if ($rules['access_ip_use'] !== 'Y')
        $rules['access_ip'] = '';
    if ($rules['access_header_use'] !== 'Y')
        $rules['access_header'] = $rules['access_value'] = '';
    if ($rules['access_header'] !== 'home-assistant')
        $rules['access_group_use'] = 'N';
    if ($rules['access_group_use'] !== 'Y')
        $rules['access_group'] = '';
    // All of them or none, half a rule could refuse everybody.
    $db_handle->beginTransaction();
    foreach ($rules as $name => $value)
        dbSettingsUpdate($name, $value);
    $db_handle->commit();
    return '';
}
