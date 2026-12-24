<?php
require_once (__DIR__.'/db.inc.php');
require_once (__DIR__.'/i18n.inc.php');
require_once (__DIR__.'/ui.inc.php');

$strJsonFileContents = file_get_contents(__DIR__.'/../HA_addon/config.json');
$array = json_decode($strJsonFileContents, true);
$GLOBALS['VERSION']=$array['version'];

// Needs the settings, which db.inc.php has just loaded.
tbSetupLocale();
tbCheckCsrf();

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
            $string = preg_replace(array('/\\\\(?!["\\\\\/bfnrtu])/',
                '/(?<![{\[,:\\\\])(?<![{\[,:]\s)"(?!\s*[,:\]}])/'),
                array('\\\\\\\\', '\\\\"'), $string);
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
        if ($redirect !== false && strpos($redirect, '/index') !== false)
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

function getTasmotaScan($ip, $user, $password)
{
    $ip = tbUrlHost($ip);
    $url = 'http://'.rawurlencode($user).':'.rawurlencode($password).'@'. $ip . '/';
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_ENCODING => "",
        CURLOPT_REFERER => 'http://'.$ip.'/',
        CURLOPT_HTTPHEADER => array('Origin: http://'.$ip),
    ));
    $data = tbCurlExec($ch);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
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
    if (looksLikeOldTasmota($ip, $user, $password)) {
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

function getTasmotaScanRange($iprange, $user, $password)
{
    global $settings;

    $result=array();
    $options = array(
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROXY => '',
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
        CURLOPT_ENCODING => "",
    );
    $range=15;
    if($range > count($iprange)) $range=count($iprange);
    tbDebug('scan', 'range scan starting over '.count($iprange).
        ' addresses, '.$range.' at a time');
    $unnamed = array();
    $master = curl_multi_init();
    $pages = array();
    $ask = function ($host) use ($master, $options, $user, $password, &$pages) {
        $ch = curl_init('http://'.rawurlencode($user).':'.
            rawurlencode($password).'@'.$host.'/');
        $options[CURLOPT_REFERER]='http://'.$host.'/';
        $options[CURLOPT_HTTPHEADER]=array('Origin: http://'.$host);
        curl_setopt_array($ch, $options);
        tbCurlLimit($ch, $pages[spl_object_id($ch)], TB_MAX_PAGE);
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
            $data = $pages[spl_object_id($done['handle'])];
            unset($pages[spl_object_id($done['handle'])]);
            // Checked ahead of the 200-only gate below: OpenBeken's
            // bare / redirects (302) instead of answering directly.
            if (looksLikeOpenBeken($done['handle'], $data, $statusCode)) {
                tbDebug('scan', $url['host'].': http '.$statusCode.
                    ', detected OpenBeken (type 2)');
                if (isset($settings['autoadd_scan']) && $settings['autoadd_scan']=='Y') {
                    addTasmotaDevice($url['host'], $user, $password, true, false, 2);
                } else {
                    array_push($result,array($url['host'],2));
                }
            }
            if ($statusCode == 200) {
                if (strpos($data, 'Tasmota') !== false) {
                    tbDebug('scan', $url['host'].
                        ': http 200, detected Tasmota (type 0)');
                    if (isset($settings['autoadd_scan']) && $settings['autoadd_scan']=='Y') {
                        addTasmotaDevice($url['host'], $user, $password, true, false, 0);
                    } else {
                        array_push($result,array($url['host'],0));
                    }
                }
                if (strpos($data, 'WLED') !== false) {
                    tbDebug('scan', $url['host'].
                        ': http 200, detected WLED (type 1)');
                    if (isset($settings['autoadd_scan']) && $settings['autoadd_scan']=='Y') {
                        addTasmotaDevice($url['host'], $user, $password, true, false, 1);
                    } else {
                        array_push($result,array($url['host'],1));
                    }
                }
                if (strpos($data, 'Tasmota') === false &&
                        strpos($data, 'WLED') === false &&
                        preg_match("#action='/?cn'#", $data))
                    $unnamed[] = $url['host'].
                        (isset($url['port']) ? ':'.$url['port'] : '');
            }
            unset($data);
            unset($url);
            unset($statusCode);
            if($i<count($iprange)) {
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
    foreach ($unnamed as $host) {
        if (!looksLikeOldTasmota($host, $user, $password))
            continue;
        tbDebug('scan', $host.': pre-5.10.0 Tasmota (type 0)');
        if (isset($settings['autoadd_scan']) && $settings['autoadd_scan']=='Y') {
            addTasmotaDevice($host, $user, $password, true, false, 0);
        } else {
            array_push($result,array($host,0));
        }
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
        CURLOPT_REFERER => 'http://'.$ip.'/',
        CURLOPT_HTTPHEADER => array('Origin: http://'.$ip),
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
        CURLOPT_REFERER => 'http://'.$ip.'/',
        CURLOPT_HTTPHEADER => array('Origin: http://'.$ip),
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
        CURLOPT_REFERER => 'http://'.$ip.'/',
        CURLOPT_HTTPHEADER => array('Origin: http://'.$ip),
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
        CURLOPT_REFERER => 'http://'.$ip.'/',
        CURLOPT_HTTPHEADER => array('Origin: http://'.$ip),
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

function restoreTasmotaBackup($ip, $user, $password, $filename, $type=0)
{
    $ip = tbUrlHost($ip);
    // Before php 7.4 curl posts an empty form for a missing file, and
    // the device answers that with a 200.
    if (!is_file($filename)) {
        tbDebug('restore', $ip.': '.basename($filename).' is missing');
        return false;
    }
    if (intval($type)===1) { // WLED
        // The backup is the zip getTasmotaBackup built: cfg.json plus
        // presets.json. Both go back via POST /upload.
        $zip = new ZipArchive();
        if ($zip->open($filename) !== true) {
            tbDebug('restore', $ip.': wled backup zip could not be opened');
            return false;
        }
        $cfg = $zip->getFromName('cfg.json');
        $presets = $zip->getFromName('presets.json');
        $zip->close();
        if ($cfg === false || strlen($cfg) < 1) {
            tbDebug('restore', $ip.': wled backup has no cfg.json');
            return false;
        }

        // Presets first. Uploading cfg.json reboots the device from
        // 0.14.0 on, so it has to be the last thing sent.
        if ($presets !== false && strlen($presets) > 0) {
            if (!putWledFile($ip, $user, $password, '/presets.json',
                    $presets)) {
                tbDebug('restore', $ip.': presets upload failed, not '.
                    'sending the config');
                return false;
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
                CURLOPT_REFERER => 'http://'.$ip.'/',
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
        // One POST to /api/pins with the gpio roles/channels and the
        // startup command, which OpenBeken executes immediately. No
        // priming request, no reboot, unlike the Tasmota flow below.
        $backup = json_decode(file_get_contents($filename), true);
        if (!is_array($backup) || !isset($backup['pins']))
            return false;

        $body = array();
        if (isset($backup['pins']['roles']))
            $body['roles'] = $backup['pins']['roles'];
        if (isset($backup['pins']['channels']))
            $body['channels'] = $backup['pins']['channels'];
        if (isset($backup['info']['startcmd']) &&
                strlen($backup['info']['startcmd']) > 0)
            $body['deviceCommand'] = $backup['info']['startcmd'];
        if (count($body) < 1)
            return false;

        $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.'/api/pins';
        $ch = curl_init($url);
        curl_setopt_array($ch, array(
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
            CURLOPT_ENCODING => "",
            CURLOPT_REFERER => 'http://'.$ip.'/',
        ));
        tbCurlExec($ch);
        $err = curl_errno($ch);
        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        tbDebugHttp('restore', $url, $statusCode, $err,
            'openbeken pins+startcmd');
        return (!$err && $statusCode == 200);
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
        file_put_contents($tmp, $dmp);

        // Scripts first, then the config. The config restore reboots
        // the device, so doing it last means the scripts are already
        // in place when it comes back up and runs autoexec.be.
        $scripts = 0;
        $failed = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if (strpos($entry, 'files/') !== 0)
                continue;
            $content = $zip->getFromIndex($i);
            if ($content === false)
                continue;
            if (putTasmotaFile($ip, $user, $password, basename($entry),
                    $content))
                $scripts++;
            else
                $failed++;
        }
        $zip->close();
        tbDebug('restore', $ip.': restored '.$scripts.' berry script(s)'.
            ($failed?', '.$failed.' failed':''));

        if ($failed > 0) {
            // Do not reboot into a half restored script set.
            @unlink($tmp);
            return false;
        }
        $ok = restoreTasmotaBackup($ip, $user, $password, $tmp, 0);
        @unlink($tmp);
        return $ok;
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
        CURLOPT_REFERER => 'http://'.$ip.'/',
        CURLOPT_HTTPHEADER => array('Origin: http://'.$ip),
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
        CURLOPT_REFERER => 'http://'.$ip.'/',
        CURLOPT_HTTPHEADER => array('Origin: http://'.$ip, 'Expect:'),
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

    // HandleUploadDone renders its result page at HTTP 200 whether or
    // not upload_error is set, so the status code says nothing about
    // whether the settings were accepted. The rejections that matter
    // all take that path: CRC validation (v6.1.0), the crc32 branch
    // (v6.7.1) and the config_version chip-family check (v8.3.0) each
    // set upload_error and leave Settings untouched.
    //   src: sonoff/webserver.ino:1162-1192 @v5.10.0,
    //        tasmota/xdrv_01_webserver.ino:2675-2695 @v9.1.0,
    //        tasmota_xdrv_driver/xdrv_01_9_webserver.ino:3472 @v15.5.0
    if (preg_match('/upload\s*failed|file\s*invalid|not\s*compatible|'.
            'magic\s*byte|wrong\s*version/i', (string)$result)) {
        tbDebug('restore', $ip.': the device answered 200 but its page '.
            'reports the upload was rejected, config not changed');
        return false;
    }
    return true;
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
    readfile($tmpfile);
    @unlink($tmpfile);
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
        CURLOPT_REFERER => 'http://'.$ip.'/',
        CURLOPT_HTTPHEADER => array('Origin: http://'.$ip),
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
 * Tasmota filesystem (UFS) access, used for berry scripts (issue #85).
 *
 * Verified against the firmware source, xdrv_50_filesystem.ino:
 *   GET  /ufsd                 directory listing, html, each entry is
 *                              <a href='ufsd?download=/x.be' file='x.be'>
 *   GET  /ufsd?download=<path> the file itself
 *   POST /ufsu?fsz=<bytes>     multipart upload, form field "ufsu",
 *                              the part filename is the target name
 *
 * Unlike a settings restore there is no priming step: the POST handler
 * sets UPL_UFSFILE itself every time. fsz is optional but worth
 * sending, the firmware uses it for a free space check before it
 * starts writing (webserver HandleUploadLoop, UPL_UFSFILE branch).
 *
 * Builds without USE_UFILESYS have no /ufsd at all and answer 404,
 * which is the normal case for esp8266. Callers treat that as "this
 * device has no scripts", not as an error.
 */
function getTasmotaBerryFiles($ip, $user, $password)
{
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
        CURLOPT_REFERER => 'http://'.$ip.'/',
        CURLOPT_HTTPHEADER => array('Origin: http://'.$ip),
    ));
    $data = tbCurlExec($ch);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    if ($err || $statusCode != 200) {
        tbDebugHttp('berry', $url, $statusCode, $err,
            'no filesystem on this device');
        return array();
    }

    $files = array();
    if (preg_match_all("/ufsd\?download=([^'\"&>]+)/i", $data, $m)) {
        foreach ($m[1] as $path) {
            $path = html_entity_decode($path, ENT_QUOTES, 'UTF-8');
            if (strtolower(substr($path, -3)) !== '.be')
                continue;
            if (!in_array($path, $files))
                $files[] = $path;
        }
    }
    tbDebugHttp('berry', $url, $statusCode, $err,
        count($files).' berry script(s) found');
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
        CURLOPT_REFERER => 'http://'.$ip.'/',
        CURLOPT_HTTPHEADER => array('Origin: http://'.$ip),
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
        CURLOPT_REFERER => 'http://'.$ip.'/',
        CURLOPT_HTTPHEADER => array('Origin: http://'.$ip, 'Expect:'),
    ));
    tbCurlExec($ch);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    @unlink($tmp);
    tbDebugHttp('berry', $url, $statusCode, $err,
        'uploaded '.basename($name).' ('.strlen($content).' bytes)');
    // Up to v13.3.0 the device answers a good upload with 303.
    return (!$err && in_array($statusCode, array(200, 303)));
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
 * A PIN-locked device answers 401, which is reported as failure, this
 * app has nowhere to store a WLED settings PIN.
 */
function putWledFile($ip, $user, $password, $name, $content)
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
        CURLOPT_REFERER => 'http://'.$ip.'/',
        CURLOPT_HTTPHEADER => array('Origin: http://'.$ip, 'Expect:'),
    ));
    tbCurlExec($ch);
    $err = curl_errno($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);
    @unlink($tmp);
    tbDebugHttp('restore', $url, $statusCode, $err,
        'wled uploaded '.$name.' ('.strlen($content).' bytes)');
    if ($statusCode == 401 || $statusCode == 500)
        tbDebug('restore', $ip.': upload refused, a WLED settings PIN '.
            'or OTA lock is set and this app cannot unlock it');
    return (!$err && $statusCode == 200);
}

function getTasmotaBackup($ip, $user, $password, $filename, $type=0, $berryFiles=array())
{
    $ip = tbUrlHost($ip);
    //Get Backup

    if(intval($type)===0) { // Tasmota
        // With berry scripts the backup becomes a zip holding
        // config.dmp plus files/<script>.be. Without them it stays a
        // bare config.dmp exactly as before, so nothing changes for a
        // device with no filesystem and old backups still restore.
        $bundling = (is_array($berryFiles) && count($berryFiles) > 0);
        $dmpfile = $bundling
            ? tempnam(sys_get_temp_dir(), 'tbdmp') : $filename;

        $fp = fopen($dmpfile, 'w+');
        if ($fp === false) {
            return false;
        }
        $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.'/dl';
        $options = array(
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT => 60,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
            CURLOPT_ENCODING => "",
            CURLOPT_REFERER => 'http://'.$ip.'/',
            CURLOPT_HTTPHEADER => array('Origin: http://'.$ip),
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

        if ($err || $statusCode != 200) {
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
            return false;
        }
        $zip->addFile($dmpfile, 'config.dmp');
        $saved = 0;
        // The scripts wait in memory until the zip is closed. Together they
        // fit the flash of a device, and one device must not hold the run.
        $left = 4 * TB_MAX_FILE;
        $end = time() + 600;
        foreach ($berryFiles as $path) {
            $content = time() > $end ? false
                : getTasmotaFile($ip, $user, $password, $path, $left);
            $left -= strlen((string)$content);
            if ($content === false) {
                // A script we listed but could not read means an
                // incomplete backup, better to fail than to store a
                // bundle that silently lost a file.
                tbDebug('berry', $ip.': could not read '.$path.
                    ', abandoning this backup');
                $zip->close();
                @unlink($dmpfile);
                @unlink($filename);
                return false;
            }
            $zip->addFromString('files/'.basename($path), $content);
            $saved++;
        }
        // Nothing is written before this, a full disk shows up here.
        $stored = $zip->close();
        @unlink($dmpfile);
        if (!$stored) {
            @unlink($filename);
            return false;
        }
        tbDebug('berry', $ip.': bundled config.dmp plus '.$saved.
            ' berry script(s) into '.basename($filename));
        return true;
    } else if(intval($type)===1) { // WLED
        $options = array(
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT => 60,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
            CURLOPT_ENCODING => "",
            CURLOPT_REFERER => 'http://'.$ip.'/',
            CURLOPT_HTTPHEADER => array('Origin: http://'.$ip),
        );
        // WLED serves both files straight off its filesystem in every
        // version that has them, 0.11 and up.
        //   src: wled00/wled_server.cpp:217 @v0.11.0, :274 @v0.13.0
        $files = array();
        foreach (array('cfg.json', 'presets.json') as $file) {
            $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.'/'.$file.'?download';
            $ch = curl_init($url);
            curl_setopt_array($ch, $options);
            $body = tbCurlExec($ch, TB_MAX_FILE);
            $err = curl_errno($ch);
            $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);
            tbDebugHttp('backup', $url, $statusCode, $err,
                'wled '.$file.' bytes='.strlen($body));
            // Before 0.14.0 there is no presets.json until the first
            // preset is saved.
            if (!$err && $statusCode === 404 && $file === 'presets.json')
                continue;
            if ($err || $statusCode !== 200)
                return false;
            // A 200 can still be empty or an html page.
            if (!is_array(json_decode($body, true, 512,
                    JSON_INVALID_UTF8_IGNORE))) {
                tbDebug('backup', $ip.': '.$file.' is not json, not '.
                    'storing it as a backup');
                return false;
            }
            $files[$file] = $body;
        }

        $zip = new ZipArchive;
        if($zip->open($filename, ZipArchive::CREATE|ZipArchive::OVERWRITE) !== true)
            return false;
        foreach ($files as $file => $body) {
            if($zip->addFromString($file, $body) === FALSE)
                return false;
        }
        return $zip->close();
    } else if(intval($type)===2) { // OpenBeken
        // No Tasmota-dl/WLED-cfg.json equivalent exists: no single
        // portable settings blob. api/info carries identity plus the
        // startup command string, api/pins carries the gpio role and
        // channel assignment a restore actually needs to make the
        // device work again. Saved together as one json file.
        $options = array(
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => 'TasmoBackup '.$GLOBALS['VERSION'],
            CURLOPT_ENCODING => "",
            CURLOPT_REFERER => 'http://'.$ip.'/',
            CURLOPT_HTTPHEADER => array('Origin: http://'.$ip),
        );

        $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.'/api/info';
        $ch = curl_init($url);
        curl_setopt_array($ch, $options);
        $infoData = tbCurlExec($ch);
        $err = curl_errno($ch);
        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        tbDebugHttp('backup', $url, $statusCode, $err,
            'openbeken api/info bytes='.strlen($infoData));
        if ($err || $statusCode != 200)
            return false;
        $info = json_decode($infoData, true);
        if (!is_array($info))
            return false;

        $url = 'http://'.rawurlencode($user).':'.rawurlencode($password)."@".$ip.'/api/pins';
        $ch = curl_init($url);
        curl_setopt_array($ch, $options);
        $pinsData = tbCurlExec($ch);
        $err = curl_errno($ch);
        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        unset($ch);
        tbDebugHttp('backup', $url, $statusCode, $err,
            'openbeken api/pins bytes='.strlen($pinsData));
        if ($err || $statusCode != 200)
            return false;
        $pins = json_decode($pinsData, true);
        if (!is_array($pins))
            return false;

        // states is the live on/off value of every channel at backup
        // time, not a setting. Dropping it so a restore does not force
        // outputs to whatever they happened to be during the backup.
        unset($pins['states']);

        $backup = array('info' => $info, 'pins' => $pins);
        return (file_put_contents($filename,
            json_encode($backup, JSON_UNESCAPED_SLASHES)) !== false);
    }

    return false;
}

function backupCleanup($id)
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
        return dbBackupTrim($id,$days,$count);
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
 * Who answers at the address of a device: its mac and hostname, and in
 * 'other' its row when that is another one of the list. False when nobody
 * answers.
 */
function tbWhoAnswers($device)
{
    $name = $version = $mac = $hostname = '';
    $status = getTasmotaStatus($device['ip'], 'admin', $device['password'],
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
        'other' => $id === false || $id === intval($device['id']) ? false
        : dbDeviceId($id));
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
 * True when it failed. $other is then the id of the device that answered,
 * when it is another one from the list, and 0 when it is in no list.
 */
function backupSingle($id, $name, $ip, $user, $password, $type=0, &$other=null)
{
    $other = null;
    global $settings;

    $backupfolder = $settings['backup_folder'];

    if ($status=getTasmotaStatus($ip, $user, $password, $type)) {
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
        if(($v=trim(tbStatusValue($status,array('build')))) !== '')
            $version=$v;
        if(($v=tbStatusValue($status,array('mac'))) !== '')
            $mac=$v;
    }

    // The caller picked this row by address, and devices move. What the
    // device says about itself decides whose backup this is.
    $row = dbDeviceId($id);
    $owner = $row === false ? false : tbOwner($row, $mac, $hostname);
    if ($owner !== false && $owner !== intval($id)) {
        tbLog('backup', $ip.': '.dbDeviceId($owner)['name'].
            ' answers here and not '.$row['name']);
        $other = $owner;
        return true;
    }
    // A new board in an old device has another mac. The hostname or the
    // name is still the one of this row then.
    if ($owner === false && $row !== false &&
            (string)$row['mac'].$row['hostname'] !== '' &&
            (dbNormalizeHostname($hostname) === '' ||
             dbNormalizeHostname($hostname) !==
             dbNormalizeHostname($row['hostname'])) &&
            !tbSameName($said, $row)) {
        tbLog('backup', $ip.': a device that is not in the list answers '.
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
    $date = date('Y-m-d H:i:s');
    $savedate = preg_replace('/(\s+|:)/', '_', $date);
    $savedate = preg_replace('/[^A-Za-z0-9_\-]/', '', $savedate);

    // Berry scripts (issue #85). Only Tasmota has a filesystem to ask
    // about, and only when the setting is on. A device with no
    // filesystem answers 404 and gets an empty list, which keeps the
    // backup a plain .dmp exactly as before.
    $berryFiles = array();
    if (intval($type)===0 &&
            (!isset($settings['backup_berry']) ||
             $settings['backup_berry']=='Y') &&
            // no /ufsd before v9.3.0
            !(intval($version) > 0 && version_compare(
                preg_replace('/[^0-9.].*$/', '', $version), '9.3.0', '<'))) {
        $berryFiles = getTasmotaBerryFiles($ip, $user, $password);
    }

    $ext='.dmp';
    if(intval($type)===0 && count($berryFiles)>0) $ext='.zip';
    if(intval($type)===1) $ext='.zip';
    if(intval($type)===2) $ext='.json';


    // The version comes from the device like the name and the mac do. A
    // slash in it would move the file out of the backup folder.
    $saveversion = preg_replace('/[^A-Za-z0-9._()+\-]/', '_', $version);

    $saveto = $backupfolder . $savename . "/" . $savemac . "-" . $savedate . '-v' . $saveversion . $ext;

    sleep(1);
    if (getTasmotaBackup($ip, $user, $password, $saveto, $type, $berryFiles)) {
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
            return true;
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
 * One run over all devices at a time, however it was started and in however
 * many containers. The lock ends with the process at the latest.
 */
function tbRunLock($on)
{
    static $file = null;

    if ($GLOBALS['DBType'] === 'mysql') {
        if ($on)
            return dbLock('schedule', 0);
        dbUnlock('schedule');
        return true;
    }
    $file = null; // this closes it
    if (!$on)
        return true;
    // A file of its own, closing the database file would end the locks that
    // sqlite has on it. A share without locks must not stop the backups.
    $name = dirname($GLOBALS['db_file']).'/backupall.lock';
    $file = @fopen($name, 'c') ?: @fopen($name, 'r');
    return !$file || flock($file, LOCK_EX | LOCK_NB, $busy) || !$busy;
}

/* What failed, or false when the schedule is off, or 'busy'. */
function backupAll($docker=false, $minage=0)
{
    if (!tbRunLock(true))
        return 'busy';
    try {
        return backupAllDevices($docker, $minage);
    } finally {
        tbRunLock(false);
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
    $backup = function ($row, $ip) use (&$seen) {
        try {
            $failed = backupSingle($row['id'], $row['name'], $ip, 'admin',
                $row['password'], $row['type'], $other);
        } catch (Throwable $e) {
            // One device must not end the run for all the others.
            tbLog('backup', $ip.': '.$e->getMessage());
            $failed = true;
        }
        if (isset($other))
            $seen[$other] = $row;
        if (!$failed)
            backupCleanup($row['id']);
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
    // Not where they were, but at the address of another device.
    foreach (array_intersect_key($seen, $failednames) as $id => $at) {
        // Only what it says makes it this device. It gets no password that
        // it did not take already.
        if (($row = dbDeviceId($id)) === false || $row['ip'] === $at['ip'] ||
                ((string)$row['password'] !== '' &&
                (string)$row['password'] !== (string)$at['password']) ||
                !$backup($row, $at['ip']))
            continue;
        dbDeviceUpdate($id, NULL, $at['ip']);
        tbLog('backup', $row['name'].' has moved from '.$row['ip'].' to '.
            $at['ip']);
        unset($failednames[$id]);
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
        if(($v=trim(tbStatusValue($status,array('build')))) !== '')
            $version=$v;
        if(($v=tbStatusValue($status,array('mac'))) !== '')
            $mac=$v;
    }
}

/* $ok tells whether the device is in the list now, the text is for people. */
function addTasmotaDevice($ip, $user, $password, $verified=false, $status=false, $type=null, &$ok=null)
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
        if ($row!==false && $row['ip']===$ip && intval($row['type'])===0 &&
                (string)$row['password']===(string)$password) {
            $ok = true;
            return sprintf(t('%1$s: %2$s already exists in the database!'),
                $ip, $row['name']);
        }
    }
    if(!$verified || !isset($type)) {
        if (($type=getTasmotaScan($ip, $user, $password))===false) {
            return sprintf(t('%s: Device not found.'), $ip);
        }
    }
    if ($status!==false) {
        // From an mqtt message, which can be old or forged. It may
        // confirm a row that already has this address and no more. Who
        // else is here, and under what name, the device has to say.
        if ($row!==false && $row['ip']===$ip) {
            $status=array('StatusNET'=>$status['StatusNET']);
        } else {
            $topic=isset($status['Topic'])?$status['Topic']:NULL;
            $status=getTasmotaStatus($ip, $user, $password, $type);
            if (!$status)
                return sprintf(t('%s: Device not responding to status '.
                    'request.'), $ip);
            if (isset($topic))
                $status['Topic']=$topic;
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
            $status=getTasmotaStatus($ip, $user, $password, $type);
        if (isset($status) && $status) {
            if(intval($type)===0) { // Tasmota
                // The isset guards matter: a device that answers with
                // something other than the block we asked for used to
                // leave StatusNET null, which meant no mac, which meant
                // a row with no identity that could never be rematched.
                if (!isset($status['StatusNET'])) {
                    sleep(1);
                    $status5=getTasmotaStatus5($ip, $user, $password);
                    if (isset($status5['StatusNET']))
                        $status['StatusNET']=$status5['StatusNET'];
                    else
                        return sprintf(t('%s: Device not responding to '.
                            'status5 request.'), $ip);
                }
                if(!isset($status['StatusFWR'])) {
                    sleep(1);
                    $status2=getTasmotaStatus2($ip, $user, $password);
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
                tbDebug('discover', $ip.': matched existing device id '.
                    $id.', updating it');
                if (!isset($settings['autoupdate_name']) || (isset($settings['autoupdate_name']) && $settings['autoupdate_name']=='Y'))
                    $newname=$name;
                if(($ok=dbDeviceUpdate($id,$newname,$ip,$version,$password,$mac,$type,$hostname)))
                    return sprintf(t('%1$s: %2$s information has been '.
                        'updated!'), $ip, $name);
                else
                    return sprintf(t('%1$s: %2$s already exists in the '.
                        'database!'), $ip, $name);
            } else {
                tbDebug('discover', $ip.': no existing device matched, '.
                    'adding a new one');
                if (($ok=dbDeviceAdd(isset($name)?$name:$ip, $ip,
                        isset($version)?$version:'', $password, $mac,
                        $type, $hostname))) {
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
            $status=getTasmotaStatus($ip, $user, $password, $type);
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
                if (!isset($settings['autoupdate_name']) || (isset($settings['autoupdate_name']) && $settings['autoupdate_name']=='Y') && isset($name))
                    $newname=$name;
                if(($ok=dbDeviceUpdate($id,isset($newname)?$newname:NULL,$ip,isset($version)?$version:NULL,$password,isset($mac)?$mac:NULL,$type,$hostname)))
                    return sprintf(t('%1$s: %2$s information has been '.
                        'updated!'), $ip, isset($name)?$name:'');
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
    // 192.0.2.x and 192.0.2.1.1 are typing errors, not names. The column
    // in the database takes 64 characters.
    return strlen($host) <= 64 && preg_match('/[a-z]/i', $host) &&
        preg_match('/^(?!\d+\.\d+\.\d+\.)\w([\w.-]*\w)?\.?$/D', $host)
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

    if (!file_exists($file) || filemtime($file) <= time() - 86400) {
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
