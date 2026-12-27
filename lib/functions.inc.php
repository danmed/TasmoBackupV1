<?php
require_once (__DIR__.'/db.inc.php');
require_once (__DIR__.'/i18n.inc.php');
require_once (__DIR__.'/ui.inc.php');
require_once (__DIR__.'/access.inc.php');
require_once (__DIR__.'/methods.inc.php');

preg_match('/^version: *"?([^"\s]+)/m',
    file_get_contents(__DIR__.'/../HA_addon/config.yaml'), $array);
$GLOBALS['VERSION']=$array[1];

// Needs the settings, which db.inc.php has just loaded.
tbSetupLocale();
tbCheckAccess();
tbCheckCsrf();
tbPlainFields();

function getBetween($content, $start, $end)
{
    $r = explode($start, $content);
    if (isset($r[1])) {
        $r = explode($end, $r[1]);
        return $r[0];
    }
    return '';
}

/*
 * Device names, versions, hostnames and addresses are reported by the
 * device or arrive in an mqtt message, so they are untrusted input.
 * Every value that is not our own markup goes through here on output.
 * ENT_QUOTES is spelled out because the pages use single quoted
 * attributes, which php before 8.1 does not escape by default.
 */
function tbHtml($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE,
        'UTF-8');
}

/*
 * A device address as the host part of a url. An ipv6 address needs
 * brackets there, and its zone (fe80::1%eth0) a percent encoded %.
 */
function tbUrlHost($ip)
{
    $part = explode('%', (string)$ip, 2);
    if (filter_var($part[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false)
        return $ip;
    return '['.$part[0].(isset($part[1]) ? '%25'.$part[1] : '').']';
}

/*
 * The address in the Referer and the Origin of a request, for a host as
 * tbUrlHost() returns it. Tasmota only takes its own IPv4 address or its
 * hostname, in upper or lower case, since v16.1.0 with nothing but the
 * slash after it.
 *   src: HttpCheckPriviledgedAccess(), xdrv_01_9_webserver.ino @v16.1.0
 */
function tbOrigin($host)
{
    static $known = array();

    if ($host !== '' && $host[0] === '[') {
        $ip = str_replace('%25', '%', trim($host, '[]'));
        // The device made this name up, and it goes into a header.
        $names = preg_grep('/^[\w.-]+$/D',
            array_column(dbDeviceIp($ip), 'hostname'));
        return 'http://'.($names ? reset($names) : $host);
    }
    $name = preg_replace('/:\d+$/D', '', $host);
    if (strpos($name, '.') === false && in_array(strtolower($name),
            array_column(dbDeviceIp($host), 'hostname'), true))
        return 'http://'.$name; // its own hostname needs no DNS
    if (!isset($known[$name]))
        $known[$name] = gethostbyname($name);
    return 'http://'.$known[$name];
}

function tbCsrfToken()
{
    global $settings;

    if (!isset($settings['csrf_token']))
        dbSettingsUpdate('csrf_token', bin2hex(random_bytes(32)));
    return $settings['csrf_token'];
}

function tbCsrfField()
{
    return "<input type='hidden' name='csrf' value='".tbCsrfToken()."'>";
}

/*
 * Keeps other web sites from posting to this app through the browser of
 * someone who can reach it. Browsers send Origin with every cross site
 * POST. Scripts (curl, Node-RED) send neither header and need no token.
 */
function tbCheckCsrf()
{
    if (!isset($_SERVER['REQUEST_METHOD']) ||
            $_SERVER['REQUEST_METHOD'] !== 'POST')
        return;
    if (!isset($_SERVER['HTTP_ORIGIN']) &&
            !isset($_SERVER['HTTP_SEC_FETCH_SITE']))
        return;
    if (isset($_POST['csrf']) && is_string($_POST['csrf']) &&
            hash_equals(tbCsrfToken(), $_POST['csrf']))
        return;
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo t('This request did not come from a TasmoBackup page. '.
        'Reload the page and try again.');
    exit;
}

/*
 * Leaves out a field that comes as a list where a text belongs, name[]=x. Only
 * the rows picked in a list are one.
 */
function tbPlainFields()
{
    $lists = array('ids', 'backupids');
    if (isset($_POST['task']) && $_POST['task'] === 'discoverall')
        $lists[] = 'ip';
    $clean = function (&$fields) use ($lists) {
        foreach ($fields as $name => $value)
            if (is_array($value) && !in_array($name, $lists, true))
                unset($fields[$name]);
    };
    $clean($_GET);
    $clean($_POST);
    $clean($_REQUEST);
}

function jsonTasmotaDecode($json)
{
    $data=json_decode($json,true);
    if(json_last_error() == JSON_ERROR_CTRL_CHAR) {
        $data=json_decode(preg_replace('/[[:cntrl:]]/','',$json),true);
    }
    if(json_last_error() !== JSON_ERROR_NONE) {
	$string = substr( $json, strpos( $json, "STATUS = " ) );
        if( strpos( $string, "POWER = " ) !== FALSE ) {
            $string = substr( $string, strpos( $string, "{" ) );
            $string = substr( $string, 0, strrpos( $string, "}" )+1 );
        }
        if( strpos( $string, "ERGEBNIS = " ) !== FALSE ) {
            $string = substr( $string, strpos( $string, "{" ) );
            $string = substr( $string, 0, strrpos( $string, "}" )+1 );
        }
        if( strpos( $string, "RESULT = " ) !== FALSE ) {
            $string = substr( $string, strpos( $string, "{" ) );
            $string = substr( $string, 0, strrpos( $string, "}" )+1 );
        }
        $remove  = [ PHP_EOL, "\n", "STATUS = ", "}STATUS1 = {", "}STATUS2 = {",
            "}STATUS3 = {", "}STATUS4 = {", "}STATUS5 = {", "}STATUS6 = {",
            "}STATUS7 = {", "}in = {", "}STATUS8 = {", "}STATUS9 = {", "}STATUS10 = {",
            "}STATUS11 = {", "STATUS2 = ", ":nan,", ":nan}", ];
        $replace = [ "", "", "", ",", ",", ",", ",", ",", ",", ",", ",", ",",
            ",", ",", ",", "", ":\"NaN\",", ":\"NaN\"}", ];
        $string = str_replace( $remove, $replace, $string );
        // The literal list above only covers ":nan," and ":nan}". Bare
        // inf came out of the same code path, and neither token is
        // caught inside an array. dtostrfd was a plain passthrough to
        // the core dtostrf until v6.3.0 added the isnan/isinf guard
        // that writes "null" instead.
        //   src: sonoff/support.ino:197-200 @v6.2.1 vs :197-205 @v6.3.0
        $string = preg_replace_callback(
            '/([:\[,]\s*)(-?)(nan|inf)(?=\s*[,\]\}])/i',
            function ($m) {
                return $m[1].'"'.$m[2].
                    (strtolower($m[3]) === 'nan' ? 'NaN' : 'Inf').'"';
            }, $string );
        //remove everything befor ethe first {
        $string = strstr( $string, '{' );
        $data=json_decode($string,true);
        if(json_last_error() !== JSON_ERROR_NONE) {
            // Names went out as they were typed before v8.4.0. A quote
            // that starts or ends nothing is part of one.
            $string = preg_replace(array(
                '/(?<!\\\\)((?:\\\\\\\\)*)\\\\(?!["\\\\\/bfnrtu])/',
                '/(?<![{\[,:\\\\])(?<![{\[,:]\s)"(?!\s*[,:\]}])/'),
                array('$1\\\\\\\\', '\\\\"'), $string);
            $data=json_decode($string,true);
        }
        if(json_last_error() !== JSON_ERROR_NONE) {
            $data=array();
        }
    }
    return is_array($data) ? $data : array();
}

/*
 * Reads one value out of a Status block, tolerating the key spellings
 * old firmware used.
 *
 * Two things move: the key changed outright across releases (StatusFWR
 * carried "Program" before v5.7.0, StatusNET carried "Host" before
 * v5.5.1), and between v5.7.0 and v5.10.0 the wire keys were taken
 * straight from the build's language header, so a Dutch image emits
 * "Versie" and a German one "MAC". v5.11.0 moved the wire keys into
 * i18n.h as D_JSON_* and they have been stable since.
 *
 * Matching is case insensitive, which is what covers de-DE's "MAC"
 * against en-GB's "Mac" and WLED-era "IPaddress" against "IPAddress",
 * because PHP array keys are case sensitive and these differ only in
 * case. The alias list covers the genuine renames.
 *   src: sonoff/sonoff.ino:1790 @v5.6.1 ("Program") vs :1787 @v5.7.0,
 *        sonoff/language/nl-NL.h:197 @v5.10.0 (D_VERSION "Versie"),
 *        sonoff/language/de-DE.h:122 @v5.10.0 (D_MAC "MAC")
 */
function tbStatusValue($block, $names)
{
    if (!is_array($block))
        return '';
    foreach ($names as $want) {
        foreach ($block as $k => $v) {
            if (strcasecmp((string)$k, $want) === 0 && is_scalar($v))
                return (string)$v;
        }
    }
    return '';
}

/*
 * Status.FriendlyName is an array from v5.13.1 on, but a bare string
 * before that. isset($fn[0]) is true for a non-empty PHP string too and
 * $str[0] is its first byte, so indexing it blind renamed a v5.12.0
 * "Kitchen Light" to "K" instead of falling through.
 *   src: sonoff/sonoff.ino:1712 @v5.12.0 (scalar %s) vs :1269 @v5.13.1
 *        (array [%s])
 */
function tasmotaFriendlyName($status)
{
    if (!isset($status['Status']['FriendlyName']))
        return '';
    $fn = $status['Status']['FriendlyName'];
    if (is_array($fn))
        return isset($fn[0]) && is_scalar($fn[0]) ? (string)$fn[0] : '';
    return is_scalar($fn) ? (string)$fn : '';
}

/*
 * The name a Tasmota device goes by: the topic, or the device name and
 * then the friendly name unless the settings ask for the topic.
 */
function tasmotaName($status, $name)
{
    global $settings;

    $block = isset($status['Status']) ? $status['Status'] : null;
    if (($v=tbStatusValue($block, array('Topic'))) !== '')
        $name = $v;
    if (!isset($settings['use_topic_as_name']) ||
            $settings['use_topic_as_name']=='N') {
        if (trim($v=tbStatusValue($block, array('DeviceName'))) !== '')
            $name = $v;
        else if (($v=tasmotaFriendlyName($status)) !== '')
            $name = $v;
    }
    return $name;
}

/*
 * OpenBeken (openshwprojects/OpenBK7231T_App) has no fixed brand
 * string in its page body, the title and h1 are just the user's own
 * device name, same as a renamed Tasmota. But a bare GET / (no query
 * args, exactly what a scan sends) 302-redirects to /index instead of
 * answering directly, unlike Tasmota and WLED which both serve their
 * root page straight at 200. Checked against the actual firmware
 * source (src/httpserver/new_http.c, http_fn_empty_url and the fixed
 * htmlBodyStart github link), not guessed.
 */
function looksLikeOpenBeken($ch, $data, $statusCode)
{
    if (strpos($data, 'openshwprojects/OpenBK7231T_App') !== false)
        return true;
    if ($statusCode >= 300 && $statusCode < 400) {
        $redirect = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        // Not /index.html, that is any web server.
        if ($redirect !== false &&
                parse_url($redirect, PHP_URL_PATH) === '/index')
            return true;
    }
    return false;
}

/*
 * What a device sends has an end. A page or a status is some kilobytes, a
 * device that was taken over could fill the memory or the disk instead and
 * end the run for all the others. Counts what is left after unpacking.
 */
define('TB_MAX_PAGE', 1 << 20);
define('TB_MAX_FILE', 4 << 20);

function tbCurlLimit($ch, &$data, $max, $fp=null)
{
    $data = '';
    $size = 0;
    curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $part) use (
            &$data, &$size, $max, $fp) {
        $size += strlen($part);
        if ($size > $max)
            return 0; // ends the transfer with an error
        if ($fp !== null)
            return (int)fwrite($fp, $part);
        $data .= $part;
        return strlen($part);
    });
}

/* The answer, or false. With $fp it goes into that file. */
function tbCurlExec($ch, $max=TB_MAX_PAGE, $fp=null)
{
    tbCurlLimit($ch, $data, $max, $fp);
    return curl_exec($ch) === false ? false : $data;
}

/*
 * Asks an address for its start page. $login is empty the first time, so that
 * nothing else in the range gets the password. $asks tells that the answer is
 * the login of a Tasmota or an OpenBeken, which may have it then.
 *   src: requestAuthentication(), ESP8266WebServer-impl.h and WebServer.cpp
 *        of the Arduino cores, http_basic_auth.c @1.18.331
 */
function tbScanHandle($host, $user, $login, &$asks, $wait=12)
{
    $asks = false;
    $ch = curl_init('http://'.($login === '' ? '' : rawurlencode($user).':'.
        rawurlencode($login).'@').$host.'/');
    curl_setopt_array($ch, array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => $wait,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_ENCODING => "",
        CURLOPT_REFERER => tbOrigin($host).'/',
        CURLOPT_HTTPHEADER => array('Origin: '.tbOrigin($host)),
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$asks) {
            if (preg_match('/^WWW-Authenticate:.*realm="(Login Required|'.
                    'OpenBeken HTTP Server)"/i', $line))
                $asks = true;
            return strlen($line);
        },
    ));
    return $ch;
}

/*
 * What a device is, or false. $login is the password it got, empty when it
 * did not ask. Tasmota and OpenBeken ask for it on the start page as soon as
 * they have one, in every version, so whoever did not does not need it for
 * its status either.
 */
function getTasmotaScan($ip, $user, $password, $wait=12, &$login=null)
{
    $ip = tbUrlHost($ip);
    $login = '';
    while (true) {
        $ch = tbScanHandle($ip, $user, $login, $asks, $wait);
        $data = tbCurlExec($ch);
        $err = curl_errno($ch);
        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($statusCode != 401 || !$asks || $login === (string)$password)
            break;
        $login = (string)$password;
        sleep(1);
    }
    $url = 'http://'.$ip.'/';
    $isOpenBeken = looksLikeOpenBeken($ch, $data, $statusCode);
    unset($ch);
    tbDebugHttp('scan', $url, $statusCode, $err,
        'bytes='.strlen($data).' openbeken='.($isOpenBeken?'yes':'no'));
    if ($isOpenBeken) {
        tbDebug('scan', $ip.': detected OpenBeken (type 2)');
        return 2;
    }
    if ($err || $statusCode != 200) {
        tbDebug('scan', $ip.': no usable response, not a device');
        return false;
    }
    if (strpos($data, 'Tasmota') !== false) {
        tbDebug('scan', $ip.': detected Tasmota (type 0)');
        return 0;
    }
    if (strpos($data, 'WLED') !== false) {
        tbDebug('scan', $ip.': detected WLED (type 1)');
        return 1;
    }
    // Nothing matched by page content. Before v5.10.0 the root page
    // carried no program name at all: HTTP_END was just
    // "</div></body></html>", and the version footer that embeds
    // D_PROGRAMNAME was only added at v5.10.0. So a working 3.9.13
    // through 5.9.1 device could never be registered by any path,
    // because the manual Discover form and the mqtt autoadd both come
    // through here with $verified false. Ask the device directly.
    //   src: sonoff/webserver.ino:279-281 + sonoff.h:23 @v5.10.0;
    //        HTTP_END has no program name at v5.0.0 through v5.9.1
    // It has the password by now if it wanted one.
    if (looksLikeOldTasmota($ip, $user, $login)) {
        tbDebug('scan', $ip.': no page marker, but it answers Status 0 '.
            'like a pre-5.10.0 Tasmota (type 0)');
        return 0;
    }
    tbDebug('scan', $ip.': answered but no Tasmota/WLED/OpenBeken marker');
    return false;
}

/*
 * Positive identification for firmware too old to name itself on its
 * root page. Only called after the page markers have all missed, so it
 * costs one extra request per unrecognised host, not per scan.
 *
 * A Status 0 reply is proof enough: no other device on the network
 * answers /cm?cmnd=status%200 with a Status block. Old firmware also
 * answers the plaintext "STATUS = {...}" form, which
 * jsonTasmotaDecode already normalises.
 */
function looksLikeOldTasmota($ip, $user, $password)
{
    $status = getTasmotaStatus($ip, $user, $password, 0);
    if (!is_array($status))
        return false;
    if (!isset($status['Status']) && !isset($status['StatusFWR']) &&
            !isset($status['StatusNET']))
        return false;
    sleep(1); // every caller asks this slow device again right away
    return true;
}

/*
 * $said gets for those that go into the list by themselves whether it worked,
 * and what to tell about it. A page that only has the word Tasmota on it, as
 * our own, is not worth a word.
 */
function getTasmotaScanRange($iprange, $user, $password, &$said=null)
{
    global $settings;

    $result = $found = array(); // address, type and the password it got
    $range=15;
    if($range > count($iprange)) $range=count($iprange);
    tbDebug('scan', 'range scan starting over '.count($iprange).
        ' addresses, '.$range.' at a time');
    $unnamed = array();
    $master = curl_multi_init();
    $pages = array();
    $asks = array();
    $sent = array(); // the address and the password it was asked with
    $ask = function ($host, $login='') use ($master, $user, &$pages, &$asks,
            &$sent) {
        $ch = tbScanHandle($host, $user, $login, $is);
        $id = spl_object_id($ch);
        $asks[$id] = &$is;
        $sent[$id] = array($host, $login);
        tbCurlLimit($ch, $pages[$id], TB_MAX_PAGE);
        curl_multi_add_handle($master, $ch);
    };
    for($i=0;$i<$range;$i++)
        $ask($iprange[$i]);
    // No $i-- here. It used to re-queue the 15th address, so that one
    // host was probed twice and listed twice in the scan results.

    do {
        while(($execrun = curl_multi_exec($master, $run)) == CURLM_CALL_MULTI_PERFORM) { ; }
        if($execrun != CURLM_OK) {
            break;
        }
        while($done = curl_multi_info_read($master)) {
            $statusCode = curl_getinfo($done['handle'], CURLINFO_HTTP_CODE);
            $url = parse_url(curl_getinfo($done['handle'], CURLINFO_EFFECTIVE_URL));
            $id = spl_object_id($done['handle']);
            $data = $pages[$id];
            list($host, $login) = $sent[$id];
            $again = $statusCode == 401 && $asks[$id] &&
                $login !== (string)$password;
            unset($pages[$id], $asks[$id], $sent[$id]);
            // Checked ahead of the 200-only gate below: OpenBeken's
            // bare / redirects (302) instead of answering directly.
            if (looksLikeOpenBeken($done['handle'], $data, $statusCode)) {
                tbDebug('scan', $url['host'].': http '.$statusCode.
                    ', detected OpenBeken (type 2)');
                $found[] = array($url['host'], 2, $login);
            }
            if ($statusCode == 200) {
                if (strpos($data, 'Tasmota') !== false) {
                    tbDebug('scan', $url['host'].
                        ': http 200, detected Tasmota (type 0)');
                    $found[] = array($url['host'], 0, $login);
                } else if (strpos($data, 'WLED') !== false) {
                    tbDebug('scan', $url['host'].
                        ': http 200, detected WLED (type 1)');
                    $found[] = array($url['host'], 1, $login);
                }
                if (strpos($data, 'Tasmota') === false &&
                        strpos($data, 'WLED') === false &&
                        preg_match("#action='/?cn'#", $data))
                    $unnamed[] = array($host, $login);
            }
            unset($data);
            unset($url);
            unset($statusCode);
            if ($again) {
                $ask($host, (string)$password);
                $run = 1;
            } else if($i<count($iprange)) {
                $ask($iprange[$i++]);
                // All the others can have ended in this same turn.
                $run = 1;
            }
            curl_multi_remove_handle($master, $done['handle']);
            unset($done);
        }
        // Sleeps until one of them has something to say.
        if ($run)
            curl_multi_select($master, 1.0);
    } while($run);
    curl_multi_close($master);
    // Before v5.10.0 the page does not name the firmware, but it has
    // had the Configuration button since 3.9. Only such a page is asked
    // for its status, that request has the password in the url.
    //   src: HTTP_BTN_MENU1, sonoff/webserver.ino @v3.9.20 to @v5.9.1
    foreach ($unnamed as list($host, $login)) {
        if (!looksLikeOldTasmota($host, $user, $login))
            continue;
        tbDebug('scan', $host.': pre-5.10.0 Tasmota (type 0)');
        $found[] = array($host, 0, $login);
    }
    // Not while the others are still answering, it takes seconds for each.
    foreach ($found as list($host, $type, $login)) {
        if (isset($settings['autoadd_scan']) && $settings['autoadd_scan']=='Y') {
            $text = addTasmotaDevice($host, $user, $password, true, false,
                $type, $ok, $login);
            if ($ok)
                $said[] = array($ok, $text);
            else
                tbDebug('scan', $text);
        } else
            $result[] = array($host, $type, $login);
    }
    tbDebug('scan', 'range scan finished, '.count($result).' device(s) found');
    return $result;
}

function getTasmotaStatus($ip, $user, $password, $type=0)
{
    $ip = tbUrlHost($ip);
    //Get Name
    $url = 'http://' .rawurlencode($user).':'.rawurlencode($password).'@'. $ip . '/cm?cmnd=status%200&user='.rawurlencode($user).'&password=' . rawurlencode($password);
    if(intval($type)===1)
        $url = 'http://' .rawurlencode($user).':'.rawurlencode($password).'@'. $ip . '/json';
    if(intval($type)===2)
        $url = 'http://' .rawurlencode($user).':'.rawurlencode($password).'@'. $ip . '/api/info';
    $options = array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_ENCODING => "",
        CURLOPT_REFERER => tbOrigin($ip).'/',
        CURLOPT_HTTPHEADER => array('Origin: '.tbOrigin($ip)),
    );
    for ($try = 0; $try < 2; $try++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, $options);
        $data = tbCurlExec($ch);
        $err = curl_errno($ch);
        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        tbDebugHttp('status', $url, $statusCode, $err,
            'bytes='.strlen($data));
        // WLED 0.14 and 0.15 answer 503 with Retry-After: 1 while
        // another client reads /json.
        if ($statusCode != 503)
            break;
        sleep(1);
    }
    if ($err || $statusCode != 200) {
        return false;
    }
    // An OpenBeken escapes line breaks and quotes in its startup command
    // and nothing else, up to 1.18.10 not even those.
    //   src: poststr_escapedForJSON(), new_http.c:220 @1.18.331
    if (intval($type)===2)
        $data = strtr(preg_replace('/\\\\(?![nr"])/', '\\\\\\\\', trim($data)),
            array("\n" => '\n', "\r" => '\r', "\t" => '\t'));
    $json=jsonTasmotaDecode($data);
    if(isset($json["Status"]))
        return $json;
    if(isset($json["info"]))
        return $json;
    if(isset($json["mac"]))
        return $json;
    if(intval($type)!==0) // not a WLED or an OpenBeken after all
        return false;
    sleep(1);
    $data=getTasmotaOldStatus($ip, $user, $password);
    if(isset($data['Status'])) {
        $json["Status"]=$data["Status"];
    }
    return $json;
}

function getTasmotaOldStatus($ip, $user, $password)
{
    $ip = tbUrlHost($ip);
    //Get Name
    $url = 'http://' .rawurlencode($user).':'.rawurlencode($password).'@'. $ip . '/cm?cmnd=status&user='.rawurlencode($user).'&password=' . rawurlencode($password);
    $options = array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_ENCODING => "",
        CURLOPT_REFERER => tbOrigin($ip).'/',
        CURLOPT_HTTPHEADER => array('Origin: '.tbOrigin($ip)),
    );
    $ch = curl_init($url);
    curl_setopt_array($ch, $options);
    $data = tbCurlExec($ch);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    tbDebugHttp('status0-old', $url, $statusCode, $err, 'bytes='.strlen($data));
    if ($err || $statusCode != 200) {
        return false;
    }
    return jsonTasmotaDecode($data);
}

function getTasmotaStatus2($ip, $user, $password)
{
    $ip = tbUrlHost($ip);
    //Get Version
    $url = 'http://' . rawurlencode($user).':'.rawurlencode($password).'@'. $ip . '/cm?cmnd=status%202&user='.rawurlencode($user).'&password=' . rawurlencode($password);
    $options = array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_ENCODING => "",
        CURLOPT_REFERER => tbOrigin($ip).'/',
        CURLOPT_HTTPHEADER => array('Origin: '.tbOrigin($ip)),
    );
    $ch = curl_init($url);
    curl_setopt_array($ch, $options);
    $data = tbCurlExec($ch);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    tbDebugHttp('status2', $url, $statusCode, $err, 'bytes='.strlen($data));
    if ($err || $statusCode != 200) {
        return false;
    }
    return jsonTasmotaDecode($data);
}

function getTasmotaStatus5($ip, $user, $password)
{
    $ip = tbUrlHost($ip);
    //Get Mac
    $url = 'http://' . rawurlencode($user).':'.rawurlencode($password).'@'. $ip . '/cm?cmnd=status%205&user='.rawurlencode($user).'&password=' . rawurlencode($password);
    $options = array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_ENCODING => "",
        CURLOPT_REFERER => tbOrigin($ip).'/',
        CURLOPT_HTTPHEADER => array('Origin: '.tbOrigin($ip)),
    );
    $ch = curl_init($url);
    curl_setopt_array($ch, $options);
    $data = tbCurlExec($ch);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    tbDebugHttp('status5', $url, $statusCode, $err, 'bytes='.strlen($data));
    if ($err || $statusCode != 200) {
        return false;
    }
    return jsonTasmotaDecode($data);
}

/*
 * With $mqtt the config goes over the broker. The files need http, $left says
 * how many of them were left out because $files is false or nobody answered. It
 * is -1 when only some of them have arrived, no config may follow those.
 */
function restoreTasmotaBackup($ip, $user, $password, $filename, $type=0, $mqtt=null, $files=true, &$left=0)
{
    $left = 0;
    $ip = tbUrlHost($ip);
    // Before php 7.4 curl posts an empty form for a missing file, and
    // the device answers that with a 200.
    if (!is_file($filename)) {
        tbDebug('restore', $ip.': '.basename($filename).' is missing');
        return false;
    }
    if (intval($type)===1) { // WLED
        // The backup is the zip getTasmotaBackup built: cfg.json,
        // presets.json and the maps, palettes and remotes. All of them
        // go back via POST /upload.
        $zip = new ZipArchive();
        if ($zip->open($filename) !== true) {
            tbDebug('restore', $ip.': wled backup zip could not be opened');
            return false;
        }
        $files = array();
        for ($i = 0; $i < $zip->numFiles; $i++)
            $files[$zip->getNameIndex($i)] = (string)$zip->getFromIndex($i);
        $zip->close();
        if (empty($files['cfg.json'])) {
            tbDebug('restore', $ip.': wled backup has no cfg.json');
            return false;
        }
        $cfg = $files['cfg.json'];
        unset($files['cfg.json']);

        // The others first. Uploading cfg.json reboots the device from
        // 0.14.0 on, so it has to be the last thing sent.
        $files = array_filter($files, 'strlen');
        foreach ($files as $name => $content) {
            if (!putWledFile($ip, $user, $password, '/'.$name, $content)) {
                tbDebug('restore', $ip.': upload of '.$name.' failed, not '.
                    'sending the config');
                return false;
            }
        }
        // It says 200 to a file that did not fit. With half a cfg.json it
        // starts like a new device, without its Wi-Fi.
        //   src: handleUpload(), wled_server.cpp:207 @v16.0.1
        if (array_diff_key($files, array('presets.json' => true))) {
            $status = getTasmotaStatus($ip, $user, $password, 1);
            $info = isset($status['info']) ? $status['info'] : null;
            if (isset($info['fs']['t'], $info['fs']['u'])) {
                $free = 1000 * (intval($info['fs']['t']) -
                    intval($info['fs']['u']));
                // Before 16 no upload changes these numbers.
                if (version_compare(tbStatusValue($info, array('ver')), '16',
                        '<'))
                    $free -= array_sum(array_map('strlen', $files));
                if ($free < strlen($cfg) + 8000) {
                    tbLog('restore', $ip.': no room for cfg.json after the '.
                        'other files, about '.max(0, $free).' bytes are '.
                        'free. Its config was not changed');
                    return false;
                }
            }
        }
        if (!putWledFile($ip, $user, $password, '/cfg.json', $cfg))
            return false;

        // 0.13.x does not set doReboot for cfg.json, so the restored
        // config only takes effect after an explicit reset. 0.14.0+
        // reboots itself and this is skipped.
        $version = substr(strstr(basename($filename, '.zip'), 'v'), 1);
        if ($version !== '' && version_compare($version, '0.14.0', '<')) {
            $rurl = 'http://'.rawurlencode($user).':'.
                rawurlencode($password)."@".$ip.'/reset';
            $rs = curl_init($rurl);
            curl_setopt_array($rs, array(
                CURLOPT_PROXY => '',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_REFERER => tbOrigin($ip).'/',
            ));
            tbCurlExec($rs);
            $rerr = curl_errno($rs);
            $rcode = curl_getinfo($rs, CURLINFO_HTTP_CODE);
            unset($rs);
            tbDebugHttp('restore', $rurl, $rcode, $rerr,
                'wled 0.13.x explicit reboot');
        }
        tbDebug('restore', $ip.': wled config restored');
        return true;
    }

    if (intval($type)===2) { // OpenBeken
        // With files it is a zip that has the json next to them.
        $zip = null;
        $json = '';
        if (strtolower(substr($filename,-4))==='.zip') {
            $zip = new ZipArchive();
            if ($zip->open($filename) === true)
                $json = (string)$zip->getFromName('backup.json');
        } else
            $json = file_get_contents($filename);
        $backup = json_decode($json, true);
        if (!is_array($backup) || !isset($backup['pins']))
            return false;

        $body = array();
        foreach (array('roles', 'channels') as $list) {
            if (isset($backup['pins'][$list]) &&
                    is_array($backup['pins'][$list]))
                $body[$list] = $backup['pins'][$list];
        }
        $command = isset($backup['info']['startcmd'])
            ? $backup['info']['startcmd'] : null;
        if (count($body) < 1 && $command === null)
            return false;

        // Each upload is answered with the size it has on the device now.
        // That is too small when the flash is full, and the status is 200.
        $made = array();
        for ($i = 0; $zip !== null && $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if (strpos($entry, 'files/') !== 0)
                continue;
            $content = (string)$zip->getFromIndex($i);
            // It makes the first folder of a path and no other. lfs_mkdir
            // needs a file system, on a new board there is none yet.
            //   src: http_rest_post_lfs_file(), rest_interface.c:774,
            //        CMD_LFS_Mount(), our_lfs.c:250 @1.18.331
            $folder = dirname(substr($entry, 6));
            $make = '';
            // These would end the command, or be replaced in it.
            if (strpos($folder, '/') && strpbrk($folder, '";$ ') === false) {
                $path = '';
                foreach (explode('/', $folder) as $part) {
                    $path .= ($path === '' ? '' : '/').$part;
                    if (!isset($made[$path]))
                        $make .= ';lfs_mkdir '.$path;
                    $made[$path] = true;
                }
            }
            if ($make !== '')
                sendDeviceCommand($ip, $user, $password,
                    'backlog lfs_mount'.$make, 2);
            $reply = jsonTasmotaDecode((string)askDevice($ip, $user,
                $password, '/api/lfs/'.substr($entry, 6), $content));
            if (!isset($reply['size']) || $reply['size'] !== strlen($content)) {
                tbDebug('restore', $ip.': '.$entry.' did not arrive as a '.
                    'whole, not sending the rest');
                return false;
            }
        }

        // Before the pins, it is the one that can fail for its size. An
        // empty one clears what the device has.
        if ($command !== null && !putStartupCommand($ip, $user, $password,
                $command))
            return false;
        // It parses 128 json tokens at most, and every number is one.
        //   src: http_rest_post_pins(), rest_interface.c:1155 @1.18.331
        $long = array_filter($body, function ($list) {
            return count($list) > 60;
        });
        foreach (array_chunk($body, $long ? 1 : 2, true) as $post) {
            if (askDevice($ip, $user, $password, '/api/pins',
                    json_encode($post)) === false)
                return false;
        }
        // Firmware too old for this one answers it with a page and a 200.
        if (isset($backup['channelTypes']) && askDevice($ip, $user, $password,
                '/api/channelTypes', json_encode(array(
                'types' => $backup['channelTypes']))) === false)
            return false;
        $set = openBekenSettings(isset($backup['info']) ? $backup['info']
            : null);
        if ($set !== '' && !sendDeviceCommand($ip, $user, $password, $set, 2))
            return false;
        // The command only runs at the start.
        return askDevice($ip, $user, $password, '/api/reboot', '') !== false;
    }

    // A Tasmota backup taken from a device with berry scripts is a zip
    // of config.dmp plus files/*.be (issue #85). A plain .dmp is the
    // older shape and still restores, so old backups keep working.
    if (intval($type)===0 && strtolower(substr($filename,-4))==='.zip') {
        $zip = new ZipArchive();
        if ($zip->open($filename) !== true) {
            tbDebug('restore', $ip.': backup zip could not be opened');
            return false;
        }
        $dmp = $zip->getFromName('config.dmp');
        if ($dmp === false) {
            $zip->close();
            tbDebug('restore', $ip.': backup zip has no config.dmp');
            return false;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'tbrst');
        if ($tmp === false || file_put_contents($tmp, $dmp) !== strlen($dmp)) {
            // Nothing was sent, half of it would be worse.
            $zip->close();
            if ($tmp !== false)
                unlink($tmp);
            tbLog('restore', $ip.': no room for config.dmp in '.
                sys_get_temp_dir());
            return false;
        }

        // Scripts first, then the config. The config restore reboots
        // the device, so doing it last means the scripts are already
        // in place when it comes back up and runs autoexec.be.
        $scripts = 0;
        $failed = 0;
        $skipped = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if (strpos($entry, 'files/') !== 0)
                continue;
            $content = $zip->getFromIndex($i);
            if ($content === false)
                continue;
            $name = substr($entry, 6);
            if (substr($entry, -1) === '/')
                continue; // a folder, when somebody packed the zip again
            if (strpos($name, '/') !== false) {
                $skipped++; // it would replace one in /
                continue;
            }
            if (!$files) {
                $left++;
                continue;
            }
            // An upload goes to the folder that somebody opened last on
            // the file page of the device. This page goes back to /.
            if ($scripts + $failed === 0)
                getTasmotaBerryFiles($ip, $user, $password);
            $ok = putTasmotaFile($ip, $user, $password, $name, $content);
            // The restart saves the values in memory to this file, so they
            // have to be the new ones by then.
            //   src: event(), tasmota_class.be:816, Persist.load(),
            //        persist.be, CmndBrRun(), xdrv_52_9_berry.ino @v16.1.0
            if ($ok && $name === '_persist.json')
                $ok = sendDeviceCommand($ip, $user, $password,
                    'Br import persist persist.load()');
            if ($ok)
                $scripts++;
            else if ($mqtt !== null && $scripts === 0) {
                // It does not take the first one, and the config can go
                // another way.
                $files = false;
                $left++;
            } else
                $failed++;
        }
        $zip->close();
        if ($skipped > 0)
            tbLog('restore', $ip.': '.$skipped.' file(s) in folders are not '.
                'restored, a restore only writes to the main folder');
        tbDebug('restore', $ip.': restored '.$scripts.' berry script(s)'.
            ($failed?', '.$failed.' failed':''));

        if ($failed > 0) {
            // Do not reboot into a half restored script set.
            $left = $scripts > 0 ? -1 : 0;
            @unlink($tmp);
            return false;
        }
        $ok = restoreTasmotaBackup($ip, $user, $password, $tmp, 0, $mqtt);
        @unlink($tmp);
        return $ok;
    }

    if ($mqtt !== null) {
        $data = (string)file_get_contents($filename);
        return $data !== '' && mqttTransfer('restore', function ($password) use (
            $mqtt, $data) { return $mqtt->upload($password, $data); }, $mqtt);
    }

    // GET /rs first to set upload_file_type=UPL_SETTINGS on the device.
    // Tasmota v15.5.0 flipped SetOption128 (disable_referer_chk) to
    // default off, so /rs is now referer-gated by default and a
    // request with no Referer is silently refused. Without this the
    // device never arms settings mode and the /u2 upload below still
    // returns 200 while writing nothing.
    $rs = curl_init('http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.'/rs');
    curl_setopt_array($rs, array(
        CURLOPT_PROXY => '',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_REFERER => tbOrigin($ip).'/',
        CURLOPT_HTTPHEADER => array('Origin: '.tbOrigin($ip)),
    ));
    $rsData = tbCurlExec($rs);
    $rsErr = curl_errno($rs);
    $rsCode = curl_getinfo($rs, CURLINFO_HTTP_CODE);
    unset($rs);
    tbDebugHttp('restore', 'http://'.$ip.'/rs', $rsCode, $rsErr,
        'arming settings mode');
    if ($rsErr || $rsCode != 200) {
        tbDebug('restore', $ip.': /rs refused, not uploading. On '.
            'Tasmota v15.5+ the referer check is on by default '.
            '(SetOption128)');
        // Refused (referer check, wrong password, device offline): do
        // not proceed to /u2, it would report a false success.
        return false;
    }
	
    $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.'/u2';

    $cfile = new CURLFile($filename,'application/octet-stream','config.dmp');
    $fields = array('u2' => $cfile);

    $options = array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $fields,
        CURLOPT_HTTPHEADER => array('Content-Type: multipart/form-data'),
        CURLOPT_ENCODING => "",
        CURLOPT_REFERER => tbOrigin($ip).'/',
        CURLOPT_HTTPHEADER => array('Origin: '.tbOrigin($ip), 'Expect:'),
    );
    $ch = curl_init($url);
    curl_setopt_array($ch, $options);

    $result=tbCurlExec($ch);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    tbDebugHttp('restore', $url, $statusCode, $err,
        'uploaded '.basename($filename));
    if ($err || $statusCode != 200)
        return false;

    if (tbUploadRejected($result)) {
        tbDebug('restore', $ip.': the device answered 200 but its page '.
            'reports the upload was rejected, config not changed');
        return false;
    }
    return true;
}

/*
 * Tasmota answers an upload with 200 whether it took it or not, and says
 * which in the language of the build. Only the markup is the same in all of
 * them: the reason is text, and after a success comes a <div> or nothing.
 * v6.5.0 and older have a color name for a failure.
 *   src: HandleUploadDone(), sonoff/webserver.ino:1120 @v5.0.0 and :1177
 *        @v5.10.0, xdrv_01_webserver.ino:1898 @v6.6.0,
 *        xdrv_01_9_webserver.ino:3581 @v16.1.0, HandleUploadUFSDone(),
 *        xdrv_50_filesystem.ino:1548 @v16.1.0
 */
function tbUploadRejected($page)
{
    return preg_match('@<font color=\'(red\'|#[^<]*</font></b><br><br>(?!<div))@i',
        (string)$page) === 1;
}

/*
 * The name a single backup downloads as. Split out from
 * downloadTasmotaBackup so it can be tested without streaming a file
 * and exiting. The extension follows the stored file: it used to be
 * hardcoded to .dmp, which already mislabelled WLED (.zip) and
 * OpenBeken (.json) backups, and now also Tasmota berry bundles.
 */
function backupDownloadName($backup)
{
    $filename = $backup['name'] . '-' . $backup['version'] . '-' . $backup['date'];
    $filename = preg_replace('/(\s+|:|\.|\()/', '_', $filename);
    $filename = preg_replace('/[^A-Za-z0-9_\-]/', '', $filename);
    $ext = strtolower(pathinfo($backup['filename'], PATHINFO_EXTENSION));
    if (!preg_match('/^[a-z0-9]{1,5}$/', $ext))
        $ext = 'dmp';
    return $filename.'.'.$ext;
}

function downloadTasmotaBackup($backup)
{
    if(is_array($backup) && file_exists($backup['filename'])) {
        header("Cache-Control: no-cache private",true);
        header("Content-Description: Backup");
        header('Content-disposition: attachment; filename="'.
            backupDownloadName($backup).'"',true);
        header("Content-Type: application/octet-stream",true);
        header("Content-Transfer-Encoding: binary",true);
        header('Content-Length: '. filesize($backup['filename']),true);
        readfile($backup['filename']);
        exit(0);
    }
    return false;
}

/*
 * One zip holding the most recent backup of each device id passed in,
 * for the bulk "Download Selected" action. A device with no backups
 * yet is skipped rather than failing the whole download. Streams the
 * zip and exits on success, same convention as downloadTasmotaBackup,
 * so a caller only has to handle the failure case.
 */
/*
 * Streams a zip built from $entries (each an array with 'path' and
 * 'name' keys) and exits on success, same convention as
 * downloadTasmotaBackup: a caller only has to handle the false case.
 * Shared by the device list's "Download Selected" (one backup per
 * device) and the per-device backup listing's "Download Selected"
 * (specific versions of one device).
 */
function downloadZipOf($entries, $zipnameprefix, $description)
{
    if (!is_array($entries) || count($entries) < 1)
        return false;

    $tmpfile = tempnam(sys_get_temp_dir(), 'tbzip');
    $zip = new ZipArchive();
    if ($zip->open($tmpfile, ZipArchive::OVERWRITE) !== true) {
        @unlink($tmpfile);
        return false;
    }

    $added = 0;
    $usednames = array();
    foreach ($entries as $entry) {
        if (!file_exists($entry['path']))
            continue;
        $entryname = $entry['name'];
        // Two entries can share a name, keep every one.
        if (isset($usednames[$entryname])) {
            $usednames[$entryname]++;
            $entryname = $usednames[$entryname].'-'.$entryname;
        } else {
            $usednames[$entryname] = 1;
        }
        $zip->addFile($entry['path'], $entryname);
        $added++;
    }

    if (!$zip->close() || $added < 1) {
        @unlink($tmpfile);
        return false;
    }

    header("Cache-Control: no-cache private",true);
    header("Content-Description: ".$description,true);
    header('Content-disposition: attachment; filename="'.$zipnameprefix.'-'.
        date('Ymd-His').'.zip"',true);
    header("Content-Type: application/zip",true);
    header("Content-Transfer-Encoding: binary",true);
    header('Content-Length: '. filesize($tmpfile),true);
    // Gone from the folder before the first byte is sent. When the browser
    // stops the download, the script ends right there.
    $fp = fopen($tmpfile, 'rb');
    @unlink($tmpfile);
    fpassthru($fp);
    exit(0);
}

function downloadSelectedBackups($ids)
{
    if (!is_array($ids) || count($ids) < 1)
        return false;

    $entries = array();
    foreach ($ids as $id) {
        $device = dbDeviceId(intval($id));
        if ($device === false)
            continue;
        $backups = dbBackupList($device['id']);
        if (!is_array($backups) || count($backups) < 1)
            continue;
        $latest = $backups[0];
        $entries[] = array(
            'path' => $latest['filename'],
            'name' => preg_replace('/[^A-Za-z0-9_\-]/', '_', $device['name']).
                '-'.basename($latest['filename']),
        );
    }
    return downloadZipOf($entries, 'tasmobackup-selected',
        'Selected device backups');
}

/*
 * The bulk download on the per-device backup listing: specific backup
 * versions of one device, picked individually rather than "latest
 * per device".
 */
function downloadSelectedBackupVersions($ids)
{
    if (!is_array($ids) || count($ids) < 1)
        return false;

    $entries = array();
    foreach ($ids as $id) {
        $backup = dbBackupId(intval($id));
        if ($backup === false)
            continue;
        $entries[] = array(
            'path' => $backup['filename'],
            'name' => basename($backup['filename']),
        );
    }
    return downloadZipOf($entries, 'tasmobackup-versions',
        'Selected backup versions');
}

/*
 * A free text console command, sent to every selected device that
 * supports one. Tasmota and OpenBeken both expose the identical
 * GET /cm?cmnd=... model (OpenBeken's http_fn_cm was written to match
 * Tasmota's), WLED has no equivalent single command string, callers
 * should skip type 1 before calling this rather than rely on it
 * failing gracefully.
 */
function sendDeviceCommand($ip, $user, $password, $command, $type=0)
{
    $ip = tbUrlHost($ip);
    if (intval($type)===1) // WLED: no free text command api
        return false;

    $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.
        '/cm?cmnd='.rawurlencode($command).
        '&user='.rawurlencode($user).'&password='.rawurlencode($password);
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_ENCODING => "",
        CURLOPT_REFERER => tbOrigin($ip).'/',
        CURLOPT_HTTPHEADER => array('Origin: '.tbOrigin($ip)),
    ));
    tbCurlExec($ch);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    // Only the command name, its argument can be a password.
    tbDebugHttp('command', 'http://'.$ip.'/cm', $statusCode, $err,
        'cmnd='.strtok($command, ' '));
    return (!$err && $statusCode == 200);
}

/*
 * Tasmota filesystem (UFS) access, used for berry scripts (issue #85) and
 * the other files that belong to the setup of a device. Not for logs, the
 * private key in tlskey, or what the extension manager installs again.
 *
 * Verified against the firmware source, xdrv_50_filesystem.ino:
 *   GET  /ufsd                 directory listing, html, each entry is
 *                              <a href='ufsd?download=/x.be' file='x.be'>
 *   GET  /ufsd?download=<path> the file itself
 *   POST /ufsu?fsz=<bytes>     multipart upload, form field "ufsu",
 *                              the part filename is the target name
 *
 * Before the first upload GET /ufsd is needed: up to v15.4 only that page
 * tells the device that the next upload is a file (UfsDirectory(), since
 * v15.5.0 HandleUploadUFSLoop() does it), and it goes back to /. fsz is
 * optional but worth sending, the firmware uses it for a free space check
 * before it starts writing (webserver HandleUploadLoop, UPL_UFSFILE branch).
 *
 * An upload cannot say which folder it is for, so only what is in / is
 * listed here. $left is the number of files that are in folders.
 *
 * Builds without USE_UFILESYS have no /ufsd at all and answer 404,
 * which is the normal case for esp8266. Callers treat that as "this
 * device has no scripts", not as an error.
 */
function getTasmotaBerryFiles($ip, $user, $password, &$left=0, &$known=null)
{
    $left = 0;
    $known = false;
    $ip = tbUrlHost($ip);
    $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.'/ufsd';
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_ENCODING => "",
        CURLOPT_REFERER => tbOrigin($ip).'/',
        CURLOPT_HTTPHEADER => array('Origin: '.tbOrigin($ip)),
    ));
    $data = tbCurlExec($ch);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    // Not when it does not let us in, or has a problem of its own.
    $known = !$err && $statusCode != 401 && $statusCode < 500;
    if ($err || $statusCode != 200) {
        tbDebugHttp('berry', $url, $statusCode, $err,
            'no filesystem on this device');
        if (!$known)
            tbLog('berry', $ip.': its list of files did not arrive, going '.
                'on without them');
        return array();
    }

    $files = array();
    if (preg_match_all("/ufsd\?download=([^'\"&>]+)/i", $data, $m)) {
        foreach ($m[1] as $path) {
            $path = rawurldecode(html_entity_decode($path, ENT_QUOTES,
                'UTF-8'));
            if (strpos($path, '/.extensions/') === 0 || !preg_match(
                    '/\.(be|bec|tapp)$|^(autoexec\.bat|config\.sys|'.
                    'display\.(ini|bat)|sml_meter\.def|modbus\.json|'.
                    'pages\.jsonl|_persist\.json|'.
                    '_matter_(device|fabrics)\.json)$/i', basename($path)))
                continue;
            // Windows takes a backslash for a folder when it unpacks a zip.
            if (strpbrk(ltrim($path, '/'), '/\\'))
                $left++;
            else if (!in_array($path, $files))
                $files[] = $path;
        }
    }
    tbDebugHttp('berry', $url, $statusCode, $err,
        count($files).' file(s) to back up');
    return $files;
}

function getTasmotaFile($ip, $user, $password, $path, $max=TB_MAX_FILE)
{
    $ip = tbUrlHost($ip);
    $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.
        '/ufsd?download='.rawurlencode($path);
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_ENCODING => "",
        CURLOPT_REFERER => tbOrigin($ip).'/',
        CURLOPT_HTTPHEADER => array('Origin: '.tbOrigin($ip)),
    ));
    $data = tbCurlExec($ch, $max);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    tbDebugHttp('berry', $url, $statusCode, $err,
        'bytes='.strlen($data));
    if ($err || $statusCode != 200)
        return false;
    return $data;
}

function putTasmotaFile($ip, $user, $password, $name, $content)
{
    $ip = tbUrlHost($ip);
    // Written to a temp file because CURLFile needs a path, and the
    // multipart part filename is what the device saves it as.
    $tmp = tempnam(sys_get_temp_dir(), 'tbufs');
    if ($tmp === false || file_put_contents($tmp, $content) === false)
        return false;

    $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.
        '/ufsu?fsz='.strlen($content);
    $cfile = new CURLFile($tmp, 'application/octet-stream',
        basename($name));
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => array('ufsu' => $cfile),
        CURLOPT_ENCODING => "",
        CURLOPT_REFERER => tbOrigin($ip).'/',
        CURLOPT_HTTPHEADER => array('Origin: '.tbOrigin($ip), 'Expect:'),
    ));
    $result = tbCurlExec($ch);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    @unlink($tmp);
    tbDebugHttp('berry', $url, $statusCode, $err,
        'uploaded '.basename($name).' ('.strlen($content).' bytes)');
    // v9.3.0 to v13.3.0 send the browser on to the file page. When they did
    // not take the file, they do not take the config either and say why.
    //   src: Xdrv50(), xdrv_50_filesystem.ino:1162 @v12.5.0,
    //        HandleUploadLoop(), xdrv_01_9_webserver.ino:2704 @v12.5.0
    return !$err && in_array($statusCode, array(200, 303)) &&
        !tbUploadRejected($result);
}

/*
 * Writes one file to a WLED device's filesystem.
 *
 * This is the same request WLED's own Security settings page makes:
 * POST /upload, multipart/form-data, form field "data", with the
 * multipart filename set to the destination path. The handler keys off
 * the multipart filename, not the field name, and 0.13.x does not
 * normalise a missing leading slash, so $name must start with one.
 * Route present v0.13.0 through v16.0.1.
 *   src: wled00/wled_server.cpp handleUpload(),
 *        wled00/data/settings_sec.htm uploadFile()
 *
 * Uploading cfg.json reboots the device by itself from 0.14.0 onward.
 * A PIN-locked device answers 401, and 500 in v0.14.0. It is asked again
 * after unlockWled(), and not opened before that: a password that is not its
 * PIN would lock a device that somebody has opened.
 */
function putWledFile($ip, $user, $password, $name, $content, $unlock=true)
{
    $ip = tbUrlHost($ip);
    $tmp = tempnam(sys_get_temp_dir(), 'tbwled');
    if ($tmp === false || file_put_contents($tmp, $content) === false)
        return false;

    $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.
        '/upload';
    // The third CURLFile argument is the multipart filename, which is
    // what WLED uses as the destination path.
    $cfile = new CURLFile($tmp, 'application/json', $name);
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => array('data' => $cfile),
        CURLOPT_ENCODING => "",
        // No Origin and no Referer. WLED 16.1.0 refuses both unless the
        // name in them is a local one.
        //   src: isTrustedSource(), wled_server.cpp:162 @v16.1.0-rc1
        CURLOPT_HTTPHEADER => array('Expect:'),
    ));
    tbCurlExec($ch);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    @unlink($tmp);
    tbDebugHttp('restore', $url, $statusCode, $err,
        'wled uploaded '.$name.' ('.strlen($content).' bytes)');
    if (in_array($statusCode, array(401, 500)) && $unlock &&
            unlockWled($ip, $user, $password))
        return putWledFile($ip, $user, $password, $name, $content, false);
    if (in_array($statusCode, array(401, 403, 500)))
        tbDebug('restore', $ip.': upload refused. When a settings PIN is '.
            'set on the WLED, save it as the PIN of the device here');
    return (!$err && $statusCode == 200);
}

/*
 * One request to a WLED or an OpenBeken, a POST when there is something to
 * send. The answer, or false, and in $got what curl knows about it, with its
 * error number as errno, a transfer can break off after a 200. It has no
 * Referer, neither of them needs one. Curl must not unpack anything: an
 * OpenBeken marks its .gz files as compressed, and they are backed up as
 * they are.
 */
function askDevice($ip, $user, $password, $path, $post=null, &$got=null, $max=TB_MAX_PAGE)
{
    $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".
        tbUrlHost($ip).$path;
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
    ));
    if ($post !== null)
        curl_setopt_array($ch, array(
            CURLOPT_POSTFIELDS => $post,
            CURLOPT_HTTPHEADER => array('Content-Type: application/json',
                'Expect:'),
        ));
    $data = tbCurlExec($ch, $max);
    $err = curl_errno($ch);
    $got = curl_getinfo($ch) + array('errno' => $err);
    unset($ch);
    // Without what comes after the path, a command can have a password.
    tbDebugHttp('device', strtok($url, '?'), $got['http_code'], $err,
        'sent='.$got['request_size'].' bytes='.strlen($data));
    return $err || $got['http_code'] != 200 ? false : $data;
}

/*
 * Sends the saved password to a WLED as its settings PIN, which opens it
 * for 15 minutes. Only when it can be one, the default password of the
 * settings is saved with a WLED too. The answer does not tell whether it was
 * right.
 *   src: checkSettingsPIN(), util.cpp:560 @main
 */
function unlockWled($ip, $user, $password)
{
    return tbIsPin($password) &&
        askDevice($ip, $user, $password, '/json', json_encode(array(
        'pin' => (string)$password))) !== false;
}

function tbIsPin($password)
{
    return preg_match('/^\d{4}$/D', (string)$password) === 1;
}

/*
 * Closes it again. This page is as old as the PIN.
 *   src: SUBPAGE_LOCK in serveSettings(), wled_server.cpp:630 @v0.14.0 and
 *        :849 @v16.0.1
 */
function lockWled($ip, $user, $password)
{
    global $tb_http;

    $why = $tb_http;
    askDevice($ip, $user, $password, '/settings/lock');
    $tb_http = $why; // it is not what the backup failed on
}

/*
 * The maps, palettes and remotes of a WLED, as name => whether it was in the
 * list of files, or false when it does not answer. A WLED that keeps its list
 * to itself names maps and palettes in its info, but also map 0 when it has
 * no file, and a palette for every gap between two. $opened tells that it was
 * locked and is open now.
 *   src: createEditHandler(), wled_server.cpp:356, enumerateLedmaps(),
 *        util.cpp:675, loadCustomPalettes(), colors.cpp:264 @v16.0.1
 */
function getWledFiles($ip, $user, $password, $info, &$opened=false)
{
    $opened = false;
    $list = askDevice($ip, $user, $password, '/edit?list=/', null, $got);
    if (in_array($got['http_code'], array(401, 500)) &&
            unlockWled($ip, $user, $password)) {
        $list = askDevice($ip, $user, $password, '/edit?list=/', null, $got);
        $opened = !in_array($got['http_code'], array(401, 500));
    }
    if ($got['errno'])
        return false;
    $list = json_decode((string)$list, true);
    $files = array();
    if (is_array($list)) {
        foreach (preg_grep('#^/?(ledmap\d{0,2}|2d-gaps|palette\d{1,3}|ir|'.
                'remote|remote433)\.json$#D', array_filter(
                array_column($list, 'name'), 'is_string')) as $name)
            $files[ltrim($name, '/')] = true;
        return $files;
    }
    // The info has them since 0.14.0.
    tbLog('backup', $ip.': it keeps its list of files to itself, '.
        (isset($info['maps']) || isset($info['cpalcount']) ? '' :
        'LED maps, ').'2D gaps and remotes are not in the backup');
    if (isset($info['maps']) && is_array($info['maps'])) {
        foreach (array_column($info['maps'], 'id') as $id)
            $files['ledmap'.(intval($id) ?: '').'.json'] = false;
    }
    $palettes = min(129, intval(tbStatusValue($info, array('cpalcount'))));
    for ($i = 0; $i < $palettes; $i++)
        $files['palette'.$i.'.json'] = false;
    return $files;
}

/*
 * The files on the LittleFS of an OpenBeken as path => size, or false when
 * that cannot be told. Without a file system it answers 404, and with a page
 * when it was built without the code for one. $known is false when there are
 * more than these.
 *   src: http_rest_get_lfs_file(), rest_interface.c:480 @1.18.331
 */
function getOpenBekenFiles($ip, $user, $password, &$known=null)
{
    $known = true;
    $files = $odd = $cut = array();
    $folders = array('');
    $seen = 0;
    $end = time() + 600;
    while (count($folders) > 0) {
        $folder = array_shift($folders);
        if (time() > $end)
            return false;
        $data = (string)askDevice($ip, $user, $password,
            '/api/lfs/'.$folder, null, $got);
        if ($got['errno'])
            return false;
        if ($folder === '' && ($got['http_code'] === 404 ||
                preg_match('/^\s*</', $data)))
            return $files;
        $list = jsonTasmotaDecode($data);
        foreach (isset($list['content']) && is_array($list['content'])
                ? $list['content'] : array(null) as $e) {
            // An error comes at the end of the list. The rest of the backup
            // does not need them.
            if (!isset($e['name'], $e['type'], $e['size']) ||
                    !is_string($e['name'])) {
                $cut[] = '/'.$folder;
                break;
            }
            if ($e['name'] === '.' || $e['name'] === '..')
                continue;
            if (++$seen > 1000) {
                tbLog('backup', $ip.': it has more than 1000 files and '.
                    'folders, backing it up without them');
                $known = false;
                return array();
            }
            $path = ($folder === '' ? '' : $folder.'/').$e['name'];
            // It takes the path as it is in the request, so there is no
            // way to ask for a name with one of the others in it. Windows
            // takes a backslash for a folder when it unpacks a zip.
            if (!preg_match('/^[!"$-.0->@-[\]-~]+$/D', $e['name']))
                $odd[] = $path;
            else if (intval($e['type']) === 2)
                $folders[] = $path;
            else
                $files[$path] = intval($e['size']);
        }
    }
    if ($odd)
        tbLog('backup', $ip.': '.count($odd).' file(s) with a name that '.
            'cannot be asked for are not in the backup, the first is '.
            $odd[0]);
    if ($cut)
        tbLog('backup', $ip.': the list of files in '.count($cut).
            ' folder(s) cannot be read to its end, what is missing there is '.
            'not in the backup, the first is '.$cut[0]);
    $known = !$cut;
    return $files;
}

/*
 * "1.18.331(BK7231T)" like a Tasmota has it, out of "Built on Dec 24 2026
 * 09:45:39 version 1.18.331". The whole text when it is not like that.
 */
function openBekenVersion($status)
{
    $build = trim(tbStatusValue($status, array('build')));
    if (!preg_match('/ version (\S+)$/D', $build, $m))
        return $build;
    $chip = tbStatusValue($status, array('chipset'));
    return $m[1].($chip === '' ? '' : '('.$chip.')');
}

/*
 * The short name and the flags of an OpenBeken as one command, '' when the
 * backup has neither. One SetFlag for each, "flags" sets 64 and /api/info
 * has the first 32. They fit one packet together. An older firmware leaves
 * out what it does not know.
 *   src: CFG_SetFlag(), new_cfg.c:560, cmnd_backlog(), cmd_tasmota.c:174
 *        @1.18.331
 */
function openBekenSettings($info)
{
    $set = array();
    $name = tbStatusValue($info, array('shortName'));
    // These would end the command, or be replaced in it.
    if ($name !== '' && strpbrk($name, "\";\\$\r\n") === false)
        $set[] = 'ShortName "'.$name.'"';
    $flags = tbStatusValue($info, array('flags'));
    for ($i = 0; $flags !== '' && $i < 32; $i++)
        $set[] = 'SetFlag '.$i.' '.(intval($flags) >> $i & 1);
    return $set ? 'backlog '.implode(';', $set) : '';
}

/*
 * Sets what an OpenBeken runs when it starts. Its web page takes every
 * character, deviceCommand of /api/pins drops a command over 128 of them
 * and keeps the escapes of the json.
 *   src: http_fn_startup_command(), http_fns.c:2077, and
 *        tryGetTokenString(), rest_interface.c:89 @1.18.331
 */
function putStartupCommand($ip, $user, $password, $command)
{
    $ok = askDevice($ip, $user, $password,
        '/startup_command?startup_cmd=1&data='.rawurlencode($command),
        null, $got) !== false;
    // It cuts a longer command to 511 characters and says that it changed,
    // up to 1.18.10, and on W600 and W800 in newer versions too. And it stops
    // reading at the end of the first short packet, a request over 1400 bytes
    // needs two.
    //   src: http_fn_startup_command(), http_fns.c:1585 @1.17.655,
    //        initCommandLine, new_pins.h:1375 @1.18.50,
    //        tcp_client_thread(), new_tcp_server.c:78 @1.18.331
    if (strlen($command) <= 511 && $got['request_size'] <= 1400)
        return $ok;
    $info = getTasmotaStatus($ip, $user, $password, 2);
    if (isset($info['startcmd']) && $info['startcmd'] === $command)
        return true;
    tbDebug('restore', $ip.': the startup command of '.strlen($command).
        ' bytes did not arrive');
    return false;
}

/*
 * Reads the files of a device into the zip, false when one is missing. They
 * wait in memory until the zip is closed. Together they fit the flash of a
 * device, and one device must not hold the run.
 */
function tbZipFiles($zip, $ip, $paths, $get)
{
    $left = 4 * TB_MAX_FILE;
    $end = time() + 600;
    foreach ($paths as $path) {
        $content = time() > $end ? false : $get($path, $left);
        if ($content === false) {
            // A file we listed but could not read means an incomplete
            // backup, better to fail than to store a bundle that
            // silently lost it.
            tbLog('backup', $ip.': could not read '.$path.
                ', abandoning this backup');
            return false;
        }
        $left -= strlen($content);
        $zip->addFromString('files/'.ltrim($path, '/'), $content);
    }
    return true;
}

/* The reason of a backup that failed here and not at the device. */
define('TB_NOT_STORED', 'it could not be stored');

function tbNotStored()
{
    global $tb_http;

    $tb_http = TB_NOT_STORED;
    return false;
}

/* The settings of a Tasmota over http, into a file. */
function getTasmotaDump($ip, $user, $password, $dmpfile)
{
    $fp = fopen($dmpfile, 'w+');
    if ($fp === false)
        return tbNotStored();
    $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.'/dl';
    $options = array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_ENCODING => "",
        CURLOPT_REFERER => tbOrigin($ip).'/',
        CURLOPT_HTTPHEADER => array('Origin: '.tbOrigin($ip)),
    );
    $ch = curl_init($url);
    curl_setopt_array($ch, $options);
    tbCurlExec($ch, TB_MAX_FILE, $fp);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    fclose($fp);
    unset($ch);
    tbDebugHttp('backup', $url, $statusCode, $err,
        'wrote '.(file_exists($dmpfile)?filesize($dmpfile):0).
        ' bytes to '.basename($dmpfile));
    return !$err && $statusCode == 200;
}

/*
 * $files is what getTasmotaBerryFiles(), getWledFiles() or
 * getOpenBekenFiles() found, $status the answer that said who this is.
 */
function getTasmotaBackup($ip, $user, $password, $filename, $type=0, $files=array(), $status=null, $mqtt=null)
{
    $ip = tbUrlHost($ip);
    //Get Backup

    if(intval($type)===0) { // Tasmota
        // With berry scripts the backup becomes a zip holding
        // config.dmp plus files/<script>.be. Without them it stays a
        // bare config.dmp exactly as before, so nothing changes for a
        // device with no filesystem and old backups still restore.
        $bundling = (is_array($files) && count($files) > 0);
        $dmpfile = $bundling
            ? tempnam(sys_get_temp_dir(), 'tbdmp') : $filename;

        if ($mqtt !== null) {
            $data = mqttTransfer('backup', array($mqtt, 'download'), $mqtt);
            $got = $data !== false && (file_put_contents($dmpfile, $data) ===
                strlen($data) || tbNotStored());
        } else
            $got = getTasmotaDump($ip, $user, $password, $dmpfile);
        if (!$got) {
            if ($bundling)
                @unlink($dmpfile);
            return false;
        }

        // A dump is an opaque binary blob. In user webserver mode
        // (WebServer 1) Tasmota does not refuse /dl, it renders the
        // main page instead, so a 200 alone is not evidence of a
        // config. Storing that HTML used to count as a good backup and
        // let backupCleanup prune the real ones.
        //   src: sonoff/webserver.ino:918 + HttpUser :546-553 @v5.10.0,
        //        tasmota_xdrv_driver/xdrv_01_9_webserver.ino:776 @v15.5.0
        $head = '';
        if (($hf = @fopen($dmpfile, 'rb')) !== false) {
            $head = (string)fread($hf, 16);
            fclose($hf);
        }
        $dsize = file_exists($dmpfile) ? filesize($dmpfile) : 0;
        if ($dsize < 1 || preg_match('/^\s*</', $head)) {
            tbDebug('backup', $ip.': /dl returned '.$dsize.' bytes of '.
                (preg_match('/^\s*</', $head) ? 'html, the device is '.
                'probably in WebServer 1 (user) mode' : 'nothing').
                ', not storing it as a config');
            @unlink($dmpfile);
            return false;
        }

        if (!$bundling)
            return true;

        // Config is in hand, now collect the scripts alongside it.
        $zip = new ZipArchive();
        if ($zip->open($filename, ZipArchive::CREATE|ZipArchive::OVERWRITE) !== true) {
            @unlink($dmpfile);
            return tbNotStored();
        }
        $zip->addFile($dmpfile, 'config.dmp');
        if (!tbZipFiles($zip, $ip, $files, function ($path, $max) use ($ip,
                $user, $password) {
            return getTasmotaFile($ip, $user, $password, $path, $max);
        })) {
            $zip->close();
            @unlink($dmpfile);
            @unlink($filename);
            return false;
        }
        // Nothing is written before this, a full disk shows up here.
        $stored = $zip->close();
        @unlink($dmpfile);
        if (!$stored) {
            @unlink($filename);
            return tbNotStored();
        }
        tbDebug('berry', $ip.': bundled config.dmp plus '.count($files).
            ' file(s) into '.basename($filename));
        return true;
    } else if(intval($type)===1) { // WLED
        // WLED serves its files straight off its filesystem in every
        // version that has them, 0.11 and up.
        //   src: wled00/wled_server.cpp:217 @v0.11.0, :274 @v0.13.0
        // Before 0.14.0 there is no presets.json until the first preset
        // is saved.
        $got = array();
        $left = 4 * TB_MAX_FILE;
        $end = time() + 600;
        foreach (array('cfg.json' => true, 'presets.json' => false) +
                $files as $file => $listed) {
            $body = askDevice($ip, $user, $password, '/'.$file.'?download',
                null, $answer, min($left, TB_MAX_FILE));
            if ($body === false && $answer['http_code'] === 404 && !$listed)
                continue;
            if ($body === false || time() > $end)
                return false;
            $left -= strlen($body);
            // A 200 can still be empty or an html page. What people wrote
            // themselves need not be json as strict as this.
            if (isset($files[$file]) ? preg_match('/^\s*</', $body)
                    : !is_array(json_decode($body, true, 512,
                    JSON_INVALID_UTF8_IGNORE))) {
                tbDebug('backup', $ip.': '.$file.' is not json, not '.
                    'storing it as a backup');
                return false;
            }
            $got[$file] = $body;
        }

        $zip = new ZipArchive;
        if($zip->open($filename, ZipArchive::CREATE|ZipArchive::OVERWRITE) !== true)
            return tbNotStored();
        foreach ($got as $file => $body) {
            if($zip->addFromString($file, $body) === FALSE)
                return tbNotStored();
        }
        return $zip->close() || tbNotStored();
    } else if(intval($type)===2) { // OpenBeken
        // No Tasmota-dl/WLED-cfg.json equivalent exists: no single
        // portable settings blob. The status is api/info, it carries
        // identity plus the startup command string, api/pins carries the
        // gpio role and channel assignment a restore actually needs to
        // make the device work again. Saved together as one json file, in
        // a zip when there are files.
        $pinsData = askDevice($ip, $user, $password, '/api/pins');
        if ($pinsData === false)
            return false;
        $pins = json_decode($pinsData, true);
        if (!is_array($pins))
            return false;

        // states is the live on/off value of every channel at backup
        // time, not a setting. Dropping it so a restore does not force
        // outputs to whatever they happened to be during the backup.
        unset($pins['states']);

        $backup = array('info' => $status, 'pins' => $pins);
        // Before 1.15.475 it answers this with a page.
        $data = (string)askDevice($ip, $user, $password,
            '/api/channelTypes', null, $got);
        if ($got['errno'])
            return false;
        $types = json_decode($data, true);
        if (isset($types['types']) && is_array($types['types']))
            $backup['channelTypes'] = $types['types'];
        else if (!preg_match('/^\s*</', $data))
            tbLog('backup', $ip.': its channel types cannot be read and are '.
                'not in the backup');
        $json = json_encode($backup, JSON_UNESCAPED_SLASHES);
        if (count($files) < 1)
            return file_put_contents($filename, $json) !== false ||
                tbNotStored();

        $zip = new ZipArchive();
        if ($zip->open($filename, ZipArchive::CREATE|ZipArchive::OVERWRITE) !== true)
            return tbNotStored();
        $zip->addFromString('backup.json', $json);
        $whole = tbZipFiles($zip, $ip, array_keys($files), function ($path,
                $max) use ($ip, $user, $password, $files) {
            $content = askDevice($ip, $user, $password, '/api/lfs/'.$path,
                null, $got, $max);
            // The answer has no length, so a cut one looks complete.
            return $content === false || strlen($content) < $files[$path]
                ? false : $content;
        });
        return ($zip->close() || tbNotStored()) && $whole;
    }

    return false;
}

function backupCleanup($id, $keep=0)
{
    global $settings;

    $backupfolder = $settings['backup_folder'];

    $days=0;
    $count=0;
    if(isset($settings['backup_maxdays']))
        $days=intval($settings['backup_maxdays']);
    if(isset($settings['backup_maxcount']))
        $count=intval($settings['backup_maxcount']);
    if($days>0 || $count>0)
        return dbBackupTrim($id,$days,$count,false,$keep);
    return true;
}

/*
 * A folder with the owner and the rights of the one it is in, for a web
 * server and a cron job that run as different users.
 */
function tbMakeFolder($dir)
{
    if (is_dir($dir))
        return;
    $in = dirname($dir);
    if ($in !== $dir)
        tbMakeFolder($in);
    mkdir($dir, 0755);
    @chown($dir, fileowner($in));
    @chgrp($dir, filegroup($in));
    @chmod($dir, fileperms($in) & 07777 | 0700); // chown clears some bits
}

/*
 * Who answers at the address of a device: its mac, hostname and version, and
 * in 'other' its row when that is another one of the list. 'unknown' says that
 * nothing it says is about this device, one with WebLog 0 says nothing. False
 * when nobody answers. With $mqtt it is who answers on the topic of the device.
 */
function tbWhoAnswers($device, $mqtt=null)
{
    $name = $version = $mac = $hostname = '';
    $status = $mqtt !== null ? $mqtt->status()
        : getTasmotaStatus($device['ip'], 'admin', $device['password'],
            $device['type']);
    if (!is_array($status))
        return false;
    if (intval($device['type']) === 0 && !isset($status['StatusNET'])) {
        // Old firmware can cut the long answer.
        sleep(1);
        $status5 = getTasmotaStatus5($device['ip'], 'admin',
            $device['password']);
        if (isset($status5['StatusNET']))
            $status['StatusNET'] = $status5['StatusNET'];
    }
    statusIdentity($status, $device['type'], $name, $version, $mac, $hostname);
    $id = tbOwner($device, $mac, $hostname);
    return array('mac' => $mac, 'hostname' => $hostname,
        'version' => $version,
        'unknown' => $id === false && tbIsStranger($device, $name, $hostname),
        'other' => $id === false ||
        $id === intval($device['id']) ? false : dbDeviceId($id));
}

/*
 * The password to store with a device that a scan found again. A WLED shows
 * its page without its PIN, so that page does not tell that another password
 * is right. NULL keeps the saved PIN, it changes on the page of the device.
 */
function tbScanPassword($id, $type, $password)
{
    $row = dbDeviceId($id);
    return intval($type) === 1 && $row !== false && tbIsPin($row['password'])
        ? NULL : $password;
}

/* The id of the row a device belongs to. Old lists can have it twice. */
function tbOwner($row, $mac, $hostname)
{
    if (dbNormalizeMac($mac) !== '' &&
            dbNormalizeMac($mac) === dbNormalizeMac($row['mac']))
        return intval($row['id']);
    $id = dbDeviceFind(NULL, $mac, $hostname);
    return $id === false ? false : intval($id);
}

/*
 * Whether the device and the row have the same name, and one that says
 * something. Not the name every device starts with, or one used twice.
 */
function tbSameName($said, $row)
{
    $same = function ($name) use ($said) {
        return strcasecmp(trim((string)$name), trim($said)) === 0;
    };
    return trim($said) !== '' && $same($row['name']) &&
        !preg_match('/^(tasmota|sonoff|wled)\d?$/i', trim($said)) &&
        count(array_filter(array_column(dbDevices(), 'name'), $same)) === 1;
}

/*
 * A new board in an old device has another mac. It still is the device of the
 * row when the hostname or the name is the same.
 */
function tbIsStranger($row, $said, $hostname)
{
    $hostname = dbNormalizeHostname($hostname);
    return (string)$row['mac'].$row['hostname'] !== '' &&
        ($hostname === '' ||
            $hostname !== dbNormalizeHostname($row['hostname'])) &&
        !tbSameName($said, $row);
}

/* The newest backup of a device that has files in it, or 0. */
function tbNewestWithFiles($id)
{
    foreach (dbBackupList($id) as $b)
        if (substr($b['filename'], -4) === '.zip')
            return intval($b['id']);
    return 0;
}

/*
 * True when it failed. $other is then the id of the device that answered,
 * when it is another one from the list, and 0 when it is in no list. $info says
 * more: 'over' is how that one answered, 'there' who has the address, 'full'
 * the newest backup with files when this one had to do without them, and 'why'
 * what was wrong with each method. $only is the one method to use.
 */
function backupSingle($id, $name, $ip, $user, $password, $type=0, &$other=null, &$info=null, $only=null)
{
    $other = null;
    $info = array('over' => 'http', 'there' => null, 'full' => 0,
        'why' => array());
    $row = dbDeviceId($id);
    $methods = tbMethodsFor(($row === false ? array('version' => '') : $row) +
        array('type' => $type));
    if ($only !== null)
        $methods = array_values(array_intersect($methods, array($only)));
    if (!$methods)
        tbLog('backup', $ip.': no method that is on works with this device');
    foreach ($methods as $n => $method) {
        $next = isset($methods[$n + 1]) ? ', trying '.$methods[$n + 1] : '';
        $topic = $method === 'mqtt' ? tbTopicOf($row) : '';
        $mqtt = $method === 'mqtt' ? tbMqttDevice($topic) : null;
        if ($method === 'mqtt' && $mqtt === null) {
            $why = $topic === '' ? 'no answer that has its topic'
                : 'the broker is down, or refuses the login';
            $info['why'][] = 'MQTT: '.$why;
            tbLog('backup', $ip.': no backup over mqtt ('.$why.')'.$next);
            continue;
        }
        $GLOBALS['tb_http'] = '';
        // Its files come over http, unless that has just failed.
        $failed = backupBy($id, $name, $ip, $user, $password, $type, $at, $mqtt,
            !in_array('http', array_slice($methods, 0, $n)),
            $info['full'], $there);
        if ($mqtt !== null)
            $mqtt->close();
        if (!$failed) {
            if ($there !== null)
                $info['there'] = $there;
            $info['over'] = $method;
            $other = null;
            return false;
        }
        if ($at !== null && $method === 'http')
            $info['there'] = $at;
        if ($at !== null && $other === null) {
            $other = $at;
            $info['over'] = $method;
        }
        $why = $GLOBALS['tb_http'] === 'status 200'
            ? 'not the answer it should be' : $GLOBALS['tb_http'];
        if ($mqtt !== null && $mqtt->why !== '')
            $why = $mqtt->why;
        else if ($mqtt !== null && $why !== '' && $why !== TB_NOT_STORED)
            $why = 'its files over HTTP, '.$why;
        if ($at !== null) // backupBy() has said it
            $why = '';
        if ($why !== '')
            $info['why'][] = strtoupper($method).': '.($why === 'Error 1'
                ? t('the device has another MQTT password') : $why);
        tbLog('backup', $ip.': no backup over '.$method.
            ($why === '' ? '' : ' ('.$why.')').$next);
    }
    return true;
}

/* One of them. Without $files the address of the list has just failed. */
function backupBy($id, $name, $ip, $user, $password, $type, &$other, $mqtt, $files, &$full, &$there)
{
    $other = null;
    $full = 0;
    $there = null;
    global $settings;

    $backupfolder = $settings['backup_folder'];
    $where = $mqtt !== null ? 'topic '.$mqtt->topic : $ip;

    if ($status=$mqtt !== null ? $mqtt->status()
            : getTasmotaStatus($ip, $user, $password, $type)) {
        if(intval($type)===0) { // Tasmota
            // These need the same isset the discovery path already has
            // at addTasmotaDevice. getTasmotaStatus2/5 return whatever
            // jsonTasmotaDecode produced, which can be a truthy array
            // that does not hold the block we asked for. A device with
            // WebLog 0 answers every /cm with HTTP 200 and
            // {"WARNING":"Enable weblog 2 if response expected"}, which
            // used to splice in NULL and file a version-less, mac-less
            // backup that then let backupCleanup prune the good ones.
            //   src: tasmota/xdrv_01_webserver.ino:3069 @v9.1.0
            if (!isset($status['StatusFWR'])) {
                sleep(1);
                $status2=getTasmotaStatus2($ip, $user, $password);
                if (isset($status2['StatusFWR']))
                    $status['StatusFWR']=$status2['StatusFWR'];
                else {
                    tbDebug('backup', $ip.': no StatusFWR after a '.
                        'status2 retry, refusing to file an '.
                        'unidentified backup');
                    return true; // Device Offline
                }
            }
	    if (!isset($status['StatusNET'])) {
                sleep(1);
                $status5=getTasmotaStatus5($ip, $user, $password);
                if (isset($status5['StatusNET']))
                    $status['StatusNET']=$status5['StatusNET'];
                else {
                    tbDebug('backup', $ip.': no StatusNET after a '.
                        'status5 retry, refusing to file an '.
                        'unidentified backup');
                    return true; // Device Offline
                }
            }
        }
        if(intval($type)===1) { // WLED
            if (!isset($status['info']['ver']))
                return true;
        }
        if(intval($type)===2) { // OpenBeken
            if (!isset($status['mac']))
                return true;
        }
    } else {
        tbDebug('backup', $ip.': no status response, treating as offline');
        return true; // Device Offline
    }

    $version = '';
    $mac = '';
    $hostname = '';
    $said = ''; // the name the device has for itself
    $rename = !isset($settings['autoupdate_name']) ||
        $settings['autoupdate_name']=='Y';
    if(intval($type)===0) { // Tasmota
        // Read through tbStatusValue, same as statusIdentity, so the
        // pre-v5.7.0 "Program" key and the localized "Versie"/"MAC"
        // spellings resolve instead of warning and leaving these null.
        $version = tbStatusValue($status['StatusFWR'],
            array('Version','Program','Versie','Wersja'));
        $mac = strtoupper(tbStatusValue($status['StatusNET'],
            array('Mac')));
        $hostname = tbStatusValue($status['StatusNET'],
            array('Hostname','Host'));

        $said = tasmotaName($status, '');
        if ($rename) {
            if(isset($settings['use_topic_as_name']) && $settings['use_topic_as_name']=='F') {
            // Empty
            } else {
                $name=tasmotaName($status, $name);
            }
        }
    } else if (intval($type)===1) { // WLED
        $info=isset($status['info'])?$status['info']:null;
        $said = trim(tbStatusValue($info,array('name')));
        if($rename && $said !== '')
            $name=$said;
        if(($v=trim(tbStatusValue($info,array('ver')))) !== '')
            $version=$v;
        if(($v=trim(tbStatusValue($info,array('mac')))) !== '')
            $mac=implode(':',str_split(str_replace(array('.',':'),array('',''),$v),2));
    } else if (intval($type)===2) { // OpenBeken
        $said = trim(tbStatusValue($status,array('shortName')));
        if($said !== '') {
            if ($rename)
                $name=$said;
            $hostname=$said;
        }
        if(($v=openBekenVersion($status)) !== '')
            $version=$v;
        if(($v=tbStatusValue($status,array('mac'))) !== '')
            $mac=$v;
    }

    // The caller picked this row by address, and devices move. What the
    // device says about itself decides whose backup this is.
    $row = dbDeviceId($id);
    $owner = $row === false ? false : tbOwner($row, $mac, $hostname);
    if ($owner !== false && $owner !== intval($id)) {
        tbLog('backup', $where.': '.dbDeviceId($owner)['name'].
            ' answers here and not '.$row['name']);
        $other = $owner;
        return true;
    }
    if ($owner === false && $row !== false &&
            tbIsStranger($row, $said, $hostname)) {
        tbLog('backup', $where.': a device that is not in the list answers '.
            'here, '.($mac !== '' ? $mac : 'without a mac').', and not '.
            $row['name']);
        $other = 0;
        return true;
    }
    $name = dbFit($name);
    $version = dbFit($version);

    $savename = preg_replace('/\s+/', '_', $name);
    $savename = preg_replace('/[^A-Za-z0-9_\-]/', '', $savename);
    $savemac = preg_replace('/[^A-Za-z0-9_\-]/','', $mac);

    tbMakeFolder($backupfolder . $savename);

    // Berry scripts (issue #85) and other files, only when the setting is
    // on. A device with no filesystem gets an empty list, which keeps the
    // backup a plain .dmp or .json exactly as before.
    $ask = $files;
    $files = array();
    $opened = false;
    $left = 0;
    if (!isset($settings['backup_berry']) || $settings['backup_berry']=='Y') {
        if ($mqtt !== null) {
            $known = false;
            if ($ask && tbSameOverHttp($ip, $user, $password, $mac, $there))
                $found = getTasmotaBerryFiles($ip, $user, $password, $left,
                    $known);
            $files = $known ? $found : array();
            $full = $known ? 0 : tbNewestWithFiles($id);
            if (!$known && ($full || stripos($version, 'tasmota32') !== false))
                tbLog('backup', $name.': only its settings are in the backup, '.
                    'files need HTTP');
        } else if(intval($type)===1)
            $files = getWledFiles($ip, $user, $password, $status['info'],
                $opened);
        else if(intval($type)===2) {
            $files = getOpenBekenFiles($ip, $user, $password, $known);
            $full = $known ? 0 : tbNewestWithFiles($id);
        } else if(intval($type)===0 &&
                // no /ufsd before v9.3.0
                !(intval($version) > 0 && version_compare(
                    preg_replace('/[^0-9.].*$/', '', $version), '9.3.0', '<'))) {
            $files = getTasmotaBerryFiles($ip, $user, $password, $left, $known);
            $full = $known ? 0 : tbNewestWithFiles($id);
        }
    }
    if ($left > 0)
        tbLog('backup', $ip.': '.$left.' file(s) in folders are not in the '.
            'backup, a restore only writes to the main folder');
    if ($files === false) {
        if ($opened)
            lockWled($ip, $user, $password);
        tbDebug('backup', $ip.': it does not say which files it has');
        return true;
    }

    $ext='.dmp';
    if(intval($type)===2) $ext='.json';
    if(intval($type)===1 || count($files)>0) $ext='.zip';


    // The version comes from the device like the name and the mac do. A
    // slash in it would move the file out of the backup folder.
    $saveversion = preg_replace('/[^A-Za-z0-9._()+\-]/', '_', $version);

    // The scheduled run and a click can be in the same second, and each needs a
    // file of its own.
    do {
        $date = date('Y-m-d H:i:s');
        $savedate = preg_replace('/(\s+|:)/', '_', $date);
        $savedate = preg_replace('/[^A-Za-z0-9_\-]/', '', $savedate);
        $saveto = $backupfolder . $savename . "/" . $savemac . "-" . $savedate . '-v' . $saveversion . $ext;
        $own = @fopen($saveto, 'x');
        sleep(1);
    } while (!$own && file_exists($saveto));
    if ($own)
        fclose($own);

    $stored = getTasmotaBackup($ip, $user, $password, $saveto, $type, $files,
        $status, $mqtt);
    if ($opened) // by itself it stays open for 15 minutes
        lockWled($ip, $user, $password);
    if ($stored) {
        $directory = $backupfolder . $savename . "/";
/*
        // Initialize filecount variavle
        $filecount = 0;

        $files2 = glob($directory . "*");

        if ($files2) {
            $noofbackups = count($files2);
            #echo $noofbackups;
        }
*/
        if (!dbNewBackup($id, $name, $version, $date, 1, $saveto, $mac, $type, $hostname)) {
            tbLog('backup', $ip.': downloaded but not stored, the database '.
                'refused it');
            unlink($saveto); // no page would ever show it
            tbNotStored();
            return true;
        }
        if (intval($type)===0) {
            dbDeviceHttpApi($id, tbStatusValue($status['StatusNET'],
                array('HTTP_API')));
            dbDeviceTopic($id, tbStatusValue(isset($status['Status'])
                ? $status['Status'] : null, array('Topic')));
        }
        tbDebug('backup', $ip.': saved '.$saveto);
        return false;
    }
    // The download failed. Returning false here reported the backup as
    // a success, and let backupCleanup prune older good backups even
    // though nothing new was saved.
    tbDebug('backup', $ip.': download failed, discarding partial file');
    if (file_exists($saveto))
        unlink($saveto);
    return true;
}

/*
 * MQTT is on when there is a broker, unless it was switched off. The
 * switch came later than the broker settings, so not set means on.
 */
function tbUseMqtt()
{
    global $settings;

    return isset($settings['mqtt_host']) && isset($settings['mqtt_port']) &&
        strlen($settings['mqtt_host']) > 1 &&
        (!isset($settings['mqtt_enabled']) || $settings['mqtt_enabled']=='Y');
}

/*
 * One at a time, however it was started and in however many containers. False
 * when somebody else still has it after $seconds. The lock ends with the process
 * at the latest.
 */
function tbLock($what, $on, $seconds=0)
{
    static $files = array();

    if ($GLOBALS['DBType'] === 'mysql') {
        if ($on)
            return dbLock($what, $seconds);
        dbUnlock($what);
        return true;
    }
    unset($files[$what]); // this closes it
    if (!$on)
        return true;
    // A file of its own, closing the database file would end the locks that
    // sqlite has on it. A share without locks must not stop the backups.
    $name = dirname($GLOBALS['db_file']).'/'.$what.'.lock';
    $file = @fopen($name, 'c') ?: @fopen($name, 'r');
    $end = microtime(true) + $seconds;
    while ($file && !flock($file, LOCK_EX | LOCK_NB, $busy) && $busy) {
        if (microtime(true) >= $end)
            return false;
        usleep(100000);
    }
    $files[$what] = $file;
    return true;
}

/* What failed, or false when the schedule is off, or 'busy'. */
function backupAll($docker=false, $minage=0)
{
    if (!tbLock('backupall', true))
        return 'busy';
    try {
        return backupAllDevices($docker, $minage);
    } finally {
        tbLock('backupall', false);
    }
}

function backupAllDevices($docker, $minage)
{
    global $db_handle;
    global $settings;

    // 23 is the default the settings page shows. Defaulting to 0 here
    // meant a never-saved setting silently skipped every scheduled
    // backup while a manual Backup All still worked.
    $hours=23;
    if(isset($settings['backup_minhours']))
        $hours=intval($settings['backup_minhours']);
    if($docker && $hours==0) // 0 disables scheduled backups
        return false;
    if ($docker && isset($settings['autoadd_scan']) && $settings['autoadd_scan']=='Y') { // auto scan on schedule
        if(tbUseMqtt()) {
            require_once(__DIR__.'/mqtt.inc.php');
            $mqtt=mqttFromSettings();
            $username='admin';
            if(isset($settings['tasmota_username'])) $username=$settings['tasmota_username'];
            $password='';
            if(isset($settings['tasmota_password'])) $password=$settings['tasmota_password'];
            if($mqtt) getTasmotaMQTTScan($mqtt,mqttGroupTopic(),$username,$password,true);
        }
    }
    tbDebug('backupall', ($docker?'scheduled':'manual').
        ' run starting, minimum '.$hours.'h between backups');
    $stm = $db_handle->prepare("select * from devices where lastbackup < :date or lastbackup is NULL ");
    $due = date('Y-m-d H:i:s',time()-max(3600*$hours,$minage));
    $stm->execute(array(":date" => $due));
    $totalcount = 0;
    $failednames = array(); // id => name
    $seen = array(); // id => the row it answered for
    $backup = function ($row, $ip, $only=null) use (&$seen) {
        try {
            $failed = backupSingle($row['id'], $row['name'], $ip, 'admin',
                $row['password'], $row['type'], $other, $info, $only);
        } catch (Throwable $e) {
            // One device must not end the run for all the others.
            tbLog('backup', $ip.': '.$e->getMessage());
            $failed = true;
        }
        if (isset($info['there']))
            $seen[$info['there']] = $row;
        // One without its files does not push out the last one that has them.
        if (!$failed)
            backupCleanup($row['id'], $info['full']);
        return !$failed;
    };
    // All at once, an open select keeps every writer out of a sqlite
    // database until the last device has answered.
    foreach ($stm->fetchAll(PDO::FETCH_ASSOC) as $db_field) {
        // It may have been edited, deleted or backed up by hand since the
        // run began.
        if (($db_field = dbDeviceId($db_field['id'])) === false ||
                (string)$db_field['lastbackup'] >= $due)
            continue;
        $totalcount++;
        if (!$backup($db_field, $db_field['ip']))
            $failednames[$db_field['id']] = $db_field['name'];
    }
    // Not where they were, but at the address of another device. One that has
    // its backup already, over MQTT, only gets the address.
    foreach ($seen as $id => $at) {
        // Only what it says makes it this device. It gets no password that
        // it did not take already.
        if (($row = dbDeviceId($id)) === false || $row['ip'] === $at['ip'] ||
                ((string)$row['password'] !== '' &&
                (string)$row['password'] !== (string)$at['password']) ||
                isset($failednames[$id]) && !$backup($row, $at['ip'], 'http'))
            continue;
        unset($failednames[$id]);
        // One that has only missed its turn keeps the address of the list, that
        // can be a name or the one in a vpn.
        if (tbSameAddress($row['ip'], $at['ip']) ||
                tbStillThere($id, $at['ip']))
            continue;
        dbDeviceUpdate($id, NULL, $at['ip']);
        tbLog('backup', $row['name'].' has moved from '.$row['ip'].' to '.
            $at['ip']);
    }
    $errorcount = count($failednames);
    tbDebug('backupall', 'finished, '.$errorcount.' failed of '.
        $totalcount.' attempted');
    return array($errorcount,$totalcount,array_values($failednames));
}

/*
 * Pulls the identity out of a status response. Both discovery paths
 * used to carry their own copy of this, which is how they drifted
 * apart.
 */
function statusIdentity($status, $type, &$name, &$version, &$mac, &$hostname)
{
    global $settings;

    if(intval($type)===0) { // Tasmota
        if(isset($settings['use_topic_as_name']) && $settings['use_topic_as_name']=='F' && isset($status['Topic'])) {
            $name=trim(str_replace(array('/stat','stat/'),array('',''),$status['Topic'])," \t\r\n\v\0/");
        } else {
            $name=tasmotaName($status, $name);
        }
        if (($v=tbStatusValue(isset($status['StatusFWR'])?$status['StatusFWR']:null,
                array('Version','Program','Versie','Wersja'))) !== '')
            $version=$v;
        if (($v=tbStatusValue(isset($status['StatusNET'])?$status['StatusNET']:null,
                array('Mac'))) !== '')
            $mac=strtoupper($v);
        if (($v=tbStatusValue(isset($status['StatusNET'])?$status['StatusNET']:null,
                array('Hostname','Host'))) !== '')
            $hostname=$v;
    } else if (intval($type)===1) { // WLED
        $info=isset($status['info'])?$status['info']:null;
        if(($v=trim(tbStatusValue($info,array('name')))) !== '')
            $name=$v;
        if(($v=trim(tbStatusValue($info,array('ver')))) !== '')
            $version=$v;
        if(($v=trim(tbStatusValue($info,array('mac')))) !== '')
            $mac=implode(':',str_split(str_replace(array('.',':'),array('',''),$v),2));
    } else if (intval($type)===2) { // OpenBeken
        // shortName doubles as both the friendly name and the mDNS
        // hostname, OpenBeken has no separate concept of the two.
        // mac is already lowercase colon separated, dbNormalizeMac
        // handles any case/format so no reformatting is needed here.
        if(($v=trim(tbStatusValue($status,array('shortName')))) !== '') {
            $name=$v;
            $hostname=$v;
        }
        if(($v=openBekenVersion($status)) !== '')
            $version=$v;
        if(($v=tbStatusValue($status,array('mac'))) !== '')
            $mac=$v;
    }
}

/*
 * Whether two addresses are the same. The list can have a name, or another
 * spelling of an IPv6 address.
 */
function tbSameAddress($listed, $ip)
{
    if ($listed === $ip)
        return true;
    if (filter_var($ip, FILTER_VALIDATE_IP) === false)
        return false;
    // Not a name with a port, that is another web server at the address.
    // Php itself only looks up IPv4, for the other one curl has to connect.
    if (filter_var($listed, FILTER_VALIDATE_IP) === false &&
            tbParseHost($listed) === $listed) {
        require_once(__DIR__.'/connect.inc.php');
        $listed = strpos($ip, ':') === false ? gethostbyname($listed)
            : tbReachableIp($listed, 80);
    }
    return @inet_pton($listed) === inet_pton($ip);
}

/* The address to store, NULL keeps the name that the list has for it. */
function tbNewAddress($id, $ip)
{
    $row = dbDeviceId($id);
    return $row !== false && tbSameAddress($row['ip'], $ip) ? NULL : $ip;
}

/* What to say about a device of the list that was found at $ip. */
function tbFoundText($id, $ip, $name)
{
    $row = dbDeviceId($id);
    if ((string)$name === '') // it has only said who it is
        $name = $row['name'];
    return tbSameAddress($row['ip'], $ip)
        ? sprintf(t('%1$s: %2$s information has been updated!'), $ip, $name)
        : sprintf(t('%1$s: %2$s has moved here from %3$s.'), $ip, $name,
            $row['ip']);
}

/*
 * True when a device of the list still answers at its old address. Whoever
 * says to be it at another one is not, or there are two with one mac. Something
 * else can have the old address by now, so it is looked at before it gets the
 * password. It is often gone, five seconds are enough for three tries.
 */
function tbStillThere($id, $ip)
{
    $row = dbDeviceId($id);
    if ($row === false || !tbMethods()['http'] ||
            tbSameAddress($row['ip'], $ip) ||
            dbNormalizeMac($row['mac']) === '' ||
            getTasmotaScan($row['ip'], 'admin', $row['password'], 5,
                $login) === false)
        return false;
    $who = tbWhoAnswers(array('password' => $login) + $row);
    if ($who === false ||
            dbNormalizeMac($who['mac']) !== dbNormalizeMac($row['mac']))
        return false;
    tbLog('discover', $ip.': says to be '.$row['name'].', which still '.
        'answers at '.$row['ip']);
    return true;
}

/*
 * $ok tells whether the device is in the list now, the text is for people.
 * $login is the password that a scan has given it, which can be none. $topic is
 * where MQTT discovery has found it. That is asked when HTTP is off or fails.
 */
function addTasmotaDevice($ip, $user, $password, $verified=false, $status=false, $type=null, &$ok=null, $login=null, $topic='')
{
    global $settings;

    $ok = false;

    if ($status !== false) {
        // A message about a device that is in the list just like this has
        // nothing new, so the device is not asked.
        $name=$version=$mac=$hostname='';
        statusIdentity($status,0,$name,$version,$mac,$hostname);
        $id=dbDeviceFind(NULL,$mac,$hostname);
        $row=($id===false)?false:dbDeviceId($id);
        if ($row!==false && tbSameAddress($row['ip'],$ip) &&
                intval($row['type'])===0 &&
                (string)$row['password']===(string)$password) {
            $ok = true;
            tbKeepTopic($id, $topic);
            return sprintf(t('%1$s: %2$s already exists in the database!'),
                $ip, $row['name']);
        }
    }
    $asked = false; // it was over the broker, just now
    if(!$verified || !isset($type)) {
        $type = tbMethods()['http'] ? getTasmotaScan($ip, $user, $password, 12,
            $login) : false;
        if ($type===false && tbMethods()['mqtt'] &&
                ($mqtt=tbMqttDevice($topic))!==null) {
            $said = $mqtt->status();
            $mqtt->close();
            if ($said!==false) {
                $status = $said+array('Topic'=>$mqtt->at());
                $asked = true;
                $type = 0;
            }
        }
        if ($type===false) {
            return sprintf(t('%s: Device not found.'), $ip);
        }
    }
    if (!isset($login))
        $login=$password;
    $keep = function ($id, $status) use ($type, $topic) {
        $said = intval($type)===0 && isset($status['Status'])
            ? tbStatusValue($status['Status'], array('Topic')) : '';
        tbKeepTopic($id, $said !== '' ? $said : $topic);
    };
    if ($status!==false && !$asked) {
        // From an mqtt message, which can be old or forged. It may
        // confirm a row that already has this address and no more. Who
        // else is here, and under what name, the device has to say.
        if ($row!==false && $row['ip']===$ip) {
            // It has another password in the list. The one that just opened the
            // page can be the one of whoever has the address by now.
            if (!tbSameOverHttp($ip, $user, $login, $mac)) {
                $ok = true;
                tbKeepTopic($id, $topic);
                return sprintf(t('%1$s: %2$s already exists in the '.
                    'database!'), $ip, $row['name']);
            }
            $status=array('StatusNET'=>$status['StatusNET']);
        } else {
            $full=isset($status['Topic'])?$status['Topic']:NULL;
            $status=getTasmotaStatus($ip, $user, $login, $type);
            if (!$status)
                return sprintf(t('%s: Device not responding to status '.
                    'request.'), $ip);
            if (isset($full))
                $status['Topic']=$full;
        }
    }
    // Left as null when the device did not tell us, so an update does
    // not overwrite a good stored value with a placeholder.
    $name=NULL;
    $version=NULL;
    $mac='';
    $hostname='';
    $newname=NULL;
    if (!dbDeviceExist($ip)) {
        if ($status===false)
            $status=getTasmotaStatus($ip, $user, $login, $type);
        if (isset($status) && $status) {
            if(intval($type)===0) { // Tasmota
                // The isset guards matter: a device that answers with
                // something other than the block we asked for used to
                // leave StatusNET null, which meant no mac, which meant
                // a row with no identity that could never be rematched.
                if (!isset($status['StatusNET'])) {
                    sleep(1);
                    $status5=getTasmotaStatus5($ip, $user, $login);
                    if (isset($status5['StatusNET']))
                        $status['StatusNET']=$status5['StatusNET'];
                    else
                        return sprintf(t('%s: Device not responding to '.
                            'status5 request.'), $ip);
                }
                if(!isset($status['StatusFWR'])) {
                    sleep(1);
                    $status2=getTasmotaStatus2($ip, $user, $login);
                    if (isset($status2['StatusFWR']))
                        $status['StatusFWR']=$status2['StatusFWR'];
                    else
                        return sprintf(t('%s: Device not responding to '.
                            'status2 request.'), $ip);
                }
            }
            statusIdentity($status,$type,$name,$version,$mac,$hostname);
            tbDebug('discover', $ip.': identity mac='.
                ($mac!==''?$mac:'(none)').' hostname='.
                ($hostname!==''?$hostname:'(none)').' type='.$type);
            if (($id=dbDeviceFind($ip,$mac,$hostname))>0) {
                if (($ok=tbStillThere($id, $ip)))
                    return sprintf(t('%1$s: %2$s already exists in the '.
                        'database!'), $ip, dbDeviceId($id)['name']);
                $keep($id, $status);
                tbDebug('discover', $ip.': matched existing device id '.
                    $id.', updating it');
                $text = tbFoundText($id, $ip, $name);
                if (!isset($settings['autoupdate_name']) || (isset($settings['autoupdate_name']) && $settings['autoupdate_name']=='Y'))
                    $newname=$name;
                if(($ok=dbDeviceUpdate($id,$newname,tbNewAddress($id,$ip),$version,$asked?NULL:tbScanPassword($id,$type,$password),$mac,$type,$hostname)))
                    return $text;
                else
                    return sprintf(t('%1$s: %2$s already exists in the '.
                        'database!'), $ip, $name);
            } else {
                tbDebug('discover', $ip.': no existing device matched, '.
                    'adding a new one');
                if (($ok=dbDeviceAdd(isset($name)?$name:$ip, $ip,
                        isset($version)?$version:'', $password, $mac,
                        $type, $hostname))) {
                    $keep(dbDeviceFind($ip, $mac, $hostname), $status);
                    return sprintf(t('%1$s: %2$s Added Successfully!'),
                        $ip, $name);
                }
            }
            return sprintf(t('%1$s: Error adding %2$s to the '.
                'database.'), $ip, $name);
        }
        return sprintf(t('%s: Device not responding to status request.'),
            $ip);
    } else {
        // A row already carries this ip. That is not proof it is the
        // same device: dhcp hands a freed address to the next device,
        // and the old owner still holds the row. Ask the device who it
        // is before deciding. When it was scanned over mqtt the status
        // is already in hand, so this costs no extra request there.
        if ($status===false)
            $status=getTasmotaStatus($ip, $user, $login, $type);
        if (isset($status) && $status) {
            statusIdentity($status,$type,$name,$version,$mac,$hostname);

            // dbDeviceFind decides what counts as the same device: a
            // reported identity never falls back to a plain ip match,
            // it can only adopt a row that has no identity at all.
            tbDebug('discover', $ip.': address already known, device '.
                'reports mac='.($mac!==''?$mac:'(none)').' hostname='.
                ($hostname!==''?$hostname:'(none)'));
            $id=dbDeviceFind($ip,$mac,$hostname);
            if ($id>0) {
                if (($ok=tbStillThere($id, $ip)))
                    return sprintf(t('%1$s: %2$s already exists in the '.
                        'database!'), $ip, dbDeviceId($id)['name']);
                $keep($id, $status);
                $text = tbFoundText($id, $ip, isset($name)?$name:'');
                if (!isset($settings['autoupdate_name']) || (isset($settings['autoupdate_name']) && $settings['autoupdate_name']=='Y') && isset($name))
                    $newname=$name;
                if(($ok=dbDeviceUpdate($id,isset($newname)?$newname:NULL,tbNewAddress($id,$ip),isset($version)?$version:NULL,$asked?NULL:tbScanPassword($id,$type,$password),isset($mac)?$mac:NULL,$type,$hostname)))
                    return $text;
                else
                    return sprintf(t('%1$s: %2$s already exists in the '.
                        'database!'), $ip, isset($name)?$name:'');
            }
            // Known address, unknown device: it is a different device
            // that inherited the address, so it gets its own row.
            tbDebug('discover', $ip.': a different device now holds this '.
                'address, adding it as a new device');
            if (($ok=dbDeviceAdd(isset($name)?$name:$ip, $ip,
                    isset($version)?$version:'', $password, $mac,
                    $type, $hostname))) {
                $keep(dbDeviceFind($ip, $mac, $hostname), $status);
                return sprintf(t('%1$s: %2$s Added Successfully!'),
                    $ip, isset($name)?$name:'');
            }
        }
    }
    return sprintf(t('%s: This device already exists in the database!'),
        $ip);
}


/*
 * Four octets, each a number or a from-to pair. Returns an array of
 * array(from, to), or false when the text is not a range.
 */
function tbParseRange($text)
{
    $octets = explode('.', trim($text));
    if (count($octets) !== 4)
        return false;
    $range = array();
    foreach ($octets as $octet) {
        if (!preg_match('/^(\d{1,3})(?:\s*-\s*(\d{1,3}))?$/', trim($octet), $m))
            return false;
        $from = intval($m[1]);
        $to = isset($m[2]) ? intval($m[2]) : $from;
        if ($from > $to || $to > 255)
            return false;
        $range[] = array($from, $to);
    }
    return $range;
}

/* One device, by name or by an IPv6 address. False when it is neither. */
function tbParseHost($text)
{
    $host = trim($text, " \t\r\n[]");
    if (filter_var(explode('%', $host)[0], FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV6) !== false)
        return $host;
    // 192.0.2.x and 192.0.2.1.1 are typing errors, not names, but
    // 192.0.2.1.example.com is one. The column in the database takes 64
    // characters.
    return strlen($host) <= 64 && preg_match('/[a-z]/i', $host) &&
        preg_match('/^(?!(\d+\.){3}[^.]*$)\w([\w.-]*\w)?\.?$/D', $host)
        ? $host : false;
}

/*
 * A spreadsheet runs a cell that starts with one of these as a formula.
 * The name, hostname and version come from the device.
 */
function tbCsvRow($row)
{
    foreach (array('name', 'hostname', 'version') as $col) {
        // Excel splits at ; in some languages, that starts a cell too.
        $row[$col] = preg_replace('/;(?=\s*[=+\-@])/', ',', (string)$row[$col]);
        if (preg_match('/^[=+\-@\t\r]/', $row[$col]))
            $row[$col] = "'".$row[$col];
    }
    return $row;
}

/*
 * The Tasmota releases as tag_name and html_url. Asked for once a day.
 * The answer from github is 10 MB, only these two are kept.
 */
function getGithubTasmotaReleaseData()
{
    global $settings;

    $folder = $settings['backup_folder'];
    $file = $folder.'github-tasmota-release-data.json';
    if (!is_dir($folder))
        return array();
    $list = file_exists($file)
        ? json_decode((string)file_get_contents($file), true) : null;
    $slim = is_array($list) && (!$list || (is_array(reset($list)) &&
        count(reset($list)) === 2));

    // Without a place to keep it, every page would ask for it again.
    if ((!file_exists($file) || filemtime($file) <= time() - 86400) &&
            is_writable(file_exists($file) ? $file : $folder)) {
        $ch = curl_init('https://api.github.com/repos/arendst/Tasmota/releases');
        curl_setopt_array($ch, array(
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FAILONERROR => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => 'TasmoBackup',
        ));
        $new = json_decode((string)curl_exec($ch), true);
        unset($ch);
        if (is_array($new)) {
            $list = $new;
            $slim = false;
        } else {
            touch($file); // keep the last good list and try tomorrow
        }
    }
    if (!is_array($list))
        return array();
    if (!$slim) {
        $out = array();
        foreach ($list as $r) {
            if (isset($r['tag_name'], $r['html_url']))
                $out[] = array('tag_name' => $r['tag_name'],
                    'html_url' => $r['html_url']);
        }
        $list = $out;
        $seen = file_exists($file) ? filemtime($file) : time();
        file_put_contents($file, json_encode($list));
        if (!isset($new) || !is_array($new))
            touch($file, $seen);
    }
    return $list;
}
