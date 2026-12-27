<?php
/*
 * Fake Tasmota / WLED device, run by tests through `php -S`.
 *
 * Per request it reads the json file named by TB_STUB_CONF, so a test
 * can change how the device behaves without restarting the server:
 *
 *   wled_cfg / wled_presets   body for /cfg.json and /presets.json,
 *                with _status appended their http status
 *   busy         answer this many /json requests with 503 first
 *   status       http status for /cm?cmnd=status 0 and /json
 *   dl           http status for /dl, /cfg.json, /presets.json
 *   dl_bytes     size of the config dump, 4096 when not set
 *   u2           http status for the /u2 restore upload
 *   body         optional replacement body for the status response
 *   require_referer  when true, every Tasmota endpoint with a check
 *                refuses a request whose Referer does not start with the
 *                address of the device, modelling Tasmota v15.5.0+
 *                default behaviour (SetOption128 / disable_referer_chk
 *                defaults off)
 *   password     when set, everything but the right http login gets 401
 *   delay        seconds before / and /cm are answered
 *   gzip         when true, / comes compressed, as WLED always sends it
 *   redirect     where / sends everybody, as other web servers do
 *   called       more text on that page
 *   raw_name     a friendly name put into the reply as it is
 *   truncate     when true, the Status 0 reply ends in the middle
 *   kind         'wled' or 'openbeken' switches / and /json away from
 *                the Tasmota defaults
 *   ufs          when false, /ufsd and /ufsu answer 404, modelling a
 *                build with no USE_UFILESYS (any esp8266 device)
 *   ufs_files    path => contents for the /ufsd listing and downloads
 *   ufs_status   http status for /ufsd, when its list does not come
 *   ufs_get      http status for each of its files
 *   ufsu_status  http status for the /ufsu berry script upload
 *   obk_info_status / obk_pins_status  http status for /api/info and
 *                GET+POST /api/pins (default 200)
 *   obk_mac / obk_shortname / obk_build / obk_startcmd / obk_roles /
 *   obk_channels   override the corresponding /api/info or /api/pins
 *                field
 *
 * What newer firmware does, each only when it is switched on:
 *
 *   names        array(hostname, address) of the device. The Referer has to
 *                be one of them and then a slash, as since Tasmota v16.1.0
 *   version      StatusFWR.Version, instead of the one of fw
 *   http_api     StatusNET.HTTP_API, null leaves it out as before v10.0.0
 *   ufs_escape   when true, the links of /ufsd are escaped, since v12.1.0
 *   ufs_path     the folder somebody has opened on the file page. Uploads
 *                go there until the next plain /ufsd
 *   upload_page  'en' or 'de', /u2 and /ufsu answer with the page of a
 *                v16.1.0 in that language
 *   ufsu_reject  when true, that page of /ufsu says there is no room
 *   ufsu_303     when true, /ufsu answers 303 to everything, as in v9.3.0 to
 *                v13.3.0. After a file it did not take, /u2 fails
 *   ufs_memory   what a script has in memory for _persist.json. The restart
 *                writes it over the file, unless Berry loaded that one
 *   wled_csrf    when true, /upload is as in WLED 16.1.0 for a device with a
 *                public name, 403 to every Origin and Referer
 *   wled_files   name => contents of more files, /edit lists them. One
 *                that is false is only in the list
 *   wled_pin     the settings PIN. /edit and /upload answer 401 until POST
 *                /json had it. That leaves the file wled_open, a path, and
 *                /settings/lock takes it away
 *   wled_locked  what they answer instead of 401, 500 in v0.14.0
 *   wled_room    bytes that fit on it. /upload says 200 to the rest too
 *   wled_stale   when true, /json does not count an upload before the next
 *                start, as before v16.0.0
 *   obk_state    a json file with what the OpenBeken has been sent, the
 *                parser of /api/pins has its limits then
 *   obk_command_size  what the device has room for, 1568, and 512 up to
 *                1.18.10, on W600 and W800 at 1.18.50 too
 *   obk_unescaped     when true, startcmd is in /api/info as it is, up to
 *                1.18.10
 *   obk_escaped  when true, only quotes and line breaks of it are escaped, as
 *                since then, and no backslash
 *   obk_old      when true, /api/info of 1.15.475 and no channel types
 *   obk_flags    the flags in /api/info
 *   obk_types    the channel types
 *   obk_odd      the status for the channel types and the files
 *   obk_files    path => contents for /api/lfs/, a folder is what comes
 *                before a slash. false for a build without LittleFS, and
 *                404 when it is not set, for a device that has none
 *   obk_lists    folder => the answer to /api/lfs/ for it, as base64. The
 *                one of '*' is for every folder
 *   obk_folders  when true, an upload makes only the first folder of a path,
 *                and its answer has the name without escapes. lfs_mkdir makes
 *                the others, once there is a file system
 *   obk_room     bytes that fit on it, the rest of an upload is lost
 *   obk_cut      when true, only two bytes of each file arrive
 *
 *   break_off    a path, its answer ends after the first bytes of a 200
 */

$conf = array('status' => 200, 'dl' => 200, 'u2' => 200,
    'require_referer' => false, 'obk_info_status' => 200,
    'obk_pins_status' => 200);
$f = getenv('TB_STUB_CONF');
if ($f && is_readable($f)) {
    $j = json_decode(file_get_contents($f), true);
    if (is_array($j))
        $conf = array_merge($conf, $j);
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$log = getenv('TB_STUB_LOG');
if ($log) {
    file_put_contents($log, $_SERVER['REQUEST_METHOD'].' '.
        $_SERVER['REQUEST_URI'].
        (empty($_SERVER['HTTP_REFERER']) ? ' referer=0' : ' referer=1').
        "\n", FILE_APPEND);
    file_put_contents($log.'.times', microtime(true).' '.$path."\n",
        FILE_APPEND);
}

// Who got a password, for the scan that must not send it to everybody.
if ($log && !empty($_SERVER['PHP_AUTH_PW']))
    file_put_contents($log.'.login', $path."\n", FILE_APPEND);

// Raw request bodies, one base64 line per POST, so a test can check
// exactly what a restore sent without worrying about embedded
// newlines. tb_stub_post_bodies() in stub_device.php reads this.
$postLog = getenv('TB_STUB_POSTLOG');
if ($postLog && $_SERVER['REQUEST_METHOD'] === 'POST') {
    file_put_contents($postLog,
        base64_encode(file_get_contents('php://input'))."\n",
        FILE_APPEND);
}

function tb_stub_fail($code)
{
    http_response_code($code);
    header('Content-Type: text/plain');
    echo "stub failure\n";
}

/*
 * HttpCheckPriviledgedAccess(): the part after http:// has to start with
 * the hostname or the address of the device.
 *
 * What a real device sends back for a refused request (a bare `return;`
 * with no response ever queued) isn't pinned down from source alone, the
 * ESP web server core isn't vendored in the Tasmota repo. Modelled here as
 * an unambiguous rejection rather than guessing a byte-exact wire format,
 * since the app has to treat "did not get an ok" as failure however that
 * shows up.
 *   src: xdrv_01_9_webserver.ino:786-793 @v15.5.0, called for /cm, /dl,
 *        /rs, /u2 there and for /ufsd, /ufsu in xdrv_50_filesystem.ino
 */
// A few hundred kilobytes on the wire, three hundred megabytes unpacked.
if (isset($conf['bomb']) && $path === $conf['bomb']) {
    header('Content-Encoding: gzip');
    $z = deflate_init(ZLIB_ENCODING_GZIP);
    for ($i = 0; $i < 300; $i++)
        echo deflate_add($z, str_repeat('x', 1 << 20), ZLIB_NO_FLUSH);
    echo deflate_add($z, '', ZLIB_FINISH);
    return;
}

$locked = isset($conf['wled_pin']) && !file_exists($conf['wled_open'])
    ? (isset($conf['wled_locked']) ? $conf['wled_locked'] : 401) : false;
if (isset($conf['break_off']) && $path === $conf['break_off'] && !$locked) {
    header('Content-Length: 5000');
    echo '[';
    return;
}
$from = isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '';
if (!empty($conf['require_referer']) && in_array($path, array('/cm', '/dl',
        '/rs', '/u2', '/ufsd', '/ufsu'), true)) {
    if (strpos($from, strtok($_SERVER['HTTP_HOST'], ':')) !== 7)
        return tb_stub_fail(403);
}
//   src: xdrv_01_9_webserver.ino:805-829 @v16.1.0, for /cs and /up too
if (isset($conf['names']) && in_array($path, array('/cm', '/dl', '/rs', '/u2',
        '/ufsd', '/ufsu', '/cs', '/up'), true)) {
    if (stripos($from, $conf['names'][0].'/') !== 7 &&
            strpos($from, $conf['names'][1].'/') !== 7)
        return tb_stub_fail(403);
}

if (isset($conf['password']) &&
        (!isset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW']) ||
        $_SERVER['PHP_AUTH_USER'] !== 'admin' ||
        $_SERVER['PHP_AUTH_PW'] !== $conf['password'])) {
    header('WWW-Authenticate: Basic realm="'.(isset($conf['realm'])
        ? $conf['realm'] : 'Login Required').'"');
    return tb_stub_fail(401);
}

/*
 * Status 0 shaped the way each firmware major actually emits it. The
 * field names and nesting come from the response templates compiled
 * into the released binaries, checked with:
 *   strings tasmota.bin | grep '{"StatusNET":{'
 * against ota.tasmota.com release-13.4.0, release-14.6.0 and
 * release-15.5.0.
 *
 * The differences between majors are real: v13 emits Power as a
 * number, v14 changed it to a string bitmask and added PowerLock, and
 * v15 renders Core with dots instead of underscores. None of them
 * touch a field this app reads, which is the point of testing all
 * three.
 */
function tb_stub_status($fw)
{
    $status = array(
        'Status' => array(
            'Module' => 1,
            'DeviceName' => 'Kitchen Light',
            'FriendlyName' => array('Kitchen Light'),
            'Topic' => 'kitchen',
            'ButtonTopic' => '0',
            'Power' => 1,
            'PowerOnState' => 3,
            'LedState' => 1,
            'SaveData' => 1,
            'SaveState' => 1,
        ),
        'StatusFWR' => array(
            'Version' => '13.4.0(tasmota)',
            'BuildDateTime' => '2024-02-05T10:00:00',
            'Boot' => 7,
            'Core' => '2_7_6',
            'SDK' => '2.2.2-dev(38a443e)',
            'CpuFrequency' => 80,
            'Hardware' => 'ESP8266EX',
        ),
        'StatusLOG' => array('SerialLog' => 2, 'WebLog' => 2),
        'StatusMEM' => array('ProgramSize' => 616, 'Free' => 384,
            'Heap' => 26, 'ProgramFlashSize' => 1024),
        'StatusNET' => array(
            'Hostname' => 'kitchen-1234',
            'IPAddress' => '192.168.1.25',
            'Gateway' => '192.168.1.1',
            'Subnetmask' => '255.255.255.0',
            'DNSServer1' => '192.168.1.1',
            'DNSServer2' => '0.0.0.0',
            'Mac' => 'AA:BB:CC:DD:EE:FF',
            'Webserver' => 2,
            'HTTP_API' => 1,
            'WifiConfig' => 4,
            'WifiPower' => 17.0,
        ),
        'StatusTIM' => array('UTC' => '2026-08-02T12:00:00',
            'Local' => '2026-08-02T12:00:00'),
    );

    if ($fw === '14' || $fw === '15') {
        // v14 turned Power into a string bitmask and added PowerLock
        $status['Status']['Power'] = '1';
        $status['Status']['PowerLock'] = '0';
        $status['StatusFWR']['Version'] = '14.6.0(tasmota)';
        $status['StatusFWR']['Core'] = '2_7_8';
    }
    if ($fw === '15') {
        $status['StatusFWR']['Version'] = '15.5.0(tasmota)';
        $status['StatusFWR']['Core'] = '2.7.8';
        unset($status['StatusMEM']['ProgramFlashSize']);
    }
    if ($fw === 'esp32') {
        $status['StatusFWR']['Version'] = '15.5.0(tasmota)';
        $status['StatusFWR']['Hardware'] = 'ESP32-D0WDQ6';
        $status['StatusNET']['Ethernet'] = array(
            'Hostname' => 'kitchen-eth', 'IPAddress' => '0.0.0.0',
            'Mac' => 'AA:BB:CC:DD:EE:F0');
    }

    // ---- pre-13 shapes ------------------------------------------------
    //
    // Boundaries all come from tests/COMPAT-RESEARCH.md, which cites the
    // firmware file and line at each release tag. Only the fields this
    // app actually reads are modelled; the rest of the blocks above are
    // carried along unchanged so the JSON stays realistic in size.

    // Status.DeviceName does not exist until v8.3.1, so on anything
    // older FriendlyName is what naming falls back to.
    if (in_array($fw, array('3.9.13','3.9.20','5.0','5.7','5.7-nl',
            '5.7-de','5.10','5.12','6.3','6.5','9.3','10.0'), true))
        unset($status['Status']['DeviceName']);

    // FriendlyName is a bare string up to v5.12.0, an array from
    // v5.13.1.  src: sonoff/sonoff.ino:1712 @v5.12.0 vs :1269 @v5.13.1
    if (in_array($fw, array('3.9.13','3.9.20','5.0','5.7','5.7-nl',
            '5.7-de','5.10','5.12'), true))
        $status['Status']['FriendlyName'] = 'Kitchen Light';

    // StatusNET carried Host, not Hostname, before v5.5.1, and the ip
    // key moved IP -> IPaddress -> IPAddress across v5.5.0/v5.5.1/v5.7.0.
    if ($fw === '3.9.13' || $fw === '3.9.20' || $fw === '5.0') {
        $status['StatusNET']['Host'] = $status['StatusNET']['Hostname'];
        unset($status['StatusNET']['Hostname']);
        $status['StatusNET']['IP'] = $status['StatusNET']['IPAddress'];
        unset($status['StatusNET']['IPAddress']);
    }
    if ($fw === '5.5.1' || $fw === '5.6.1') {
        $status['StatusNET']['IPaddress'] = $status['StatusNET']['IPAddress'];
        unset($status['StatusNET']['IPAddress']);
        $status['Status']['FriendlyName'] = 'Kitchen Light';
        unset($status['Status']['DeviceName']);
    }

    // StatusFWR carried Program, not Version, before v5.7.0.
    //   src: sonoff/sonoff.ino:1790 @v5.6.1 vs :1787 @v5.7.0
    $fwrver = array('3.9.13' => '3.9.13', '3.9.20' => '3.9.20',
        '5.0' => '5.0.0', '5.5.1' => '5.5.1', '5.6.1' => '5.6.1',
        '5.7' => '5.7.0', '5.7-nl' => '5.7.0', '5.7-de' => '5.7.0',
        '5.10' => '5.10.0', '5.12' => '5.12.0', '6.3' => '6.3.0',
        '6.5' => '6.5.0', '9.0.0.2' => '9.0.0.2', '9.3' => '9.3.1',
        '10.0' => '10.0.0');
    if (isset($fwrver[$fw])) {
        $status['StatusFWR']['Version'] = $fwrver[$fw];
        if (version_compare($fwrver[$fw], '5.7.0', '<')) {
            $status['StatusFWR']['Program'] =
                $status['StatusFWR']['Version'];
            unset($status['StatusFWR']['Version']);
        }
    }

    // v5.7.0 to v5.10.0 took the wire keys straight from the build's
    // language header, so a Dutch image spells the version key "Versie"
    // and a German one spells the mac key "MAC".
    //   src: language/nl-NL.h:197 and de-DE.h:122 @v5.10.0
    if ($fw === '5.7-nl') {
        $status['StatusFWR']['Versie'] = $status['StatusFWR']['Version'];
        unset($status['StatusFWR']['Version']);
    }
    if ($fw === '5.7-de') {
        $status['StatusNET']['MAC'] = $status['StatusNET']['Mac'];
        unset($status['StatusNET']['Mac']);
    }
    return $status;
}

/*
 * HandleUploadDone() and HandleUploadUFSDone() of v16.1.0. The first one
 * says that the device restarts. $why is one of kUploadErrors.
 *   src: xdrv_01_9_webserver.ino:3581, xdrv_50_filesystem.ino:1555
 */
function tb_stub_upload_page($lang, $why, $restart)
{
    $text = array(
        'en' => array('Failed', 'Successful', 'Not enough space',
            'File invalid', 'Device will restart in a few seconds'),
        'de' => array('fehlgeschlagen', 'erfolgreich', 'Nicht genug Speicherplatz',
            "Datei ung\u{fc}ltig", 'Neustart'));
    $t = $text[$lang];
    return "<html><body><div style='text-align:center;'><b>Upload <font color='#".
        ($why ? 'ff5661\'>'.$t[0].'</font></b><br><br>'.$t[$why]
        : '008000\'>'.$t[1].'</font></b><br>'.($restart
        ? "<br><div style='text-align:center;'>".$t[4].'</div><br>' : '')).
        '</div><br></body></html>';
}

/*
 * The subset of Status 0 that a given "Status <n>" request returns.
 * The real device answers each numbered request with only its own
 * block, which is what makes the app's status2 / status5 fallbacks
 * meaningful. Serving the whole of Status 0 for every cmnd, as this
 * stub used to, made those fallbacks impossible to exercise.
 */
function tb_stub_status_block($status, $n)
{
    $map = array('0' => null, '1' => 'StatusPRM', '2' => 'StatusFWR',
        '3' => 'StatusLOG', '4' => 'StatusMEM', '5' => 'StatusNET',
        '6' => 'StatusMQT', '7' => 'StatusTIM', '11' => 'StatusSTS');
    if ($n === '0')
        return $status;
    // Without a number only the first block comes back.
    //   src: support_command.ino CmndStatus, payload 99 @v8.5.1 and -99
    //        @v9.1.0
    if ($n === '')
        return array('Status' => $status['Status']);
    if (!isset($map[$n]) || $map[$n] === null)
        return array();
    $key = $map[$n];
    if (!isset($status[$key]))
        return array();
    return array($key => $status[$key]);
}

$status = tb_stub_status(isset($conf['fw']) ? (string)$conf['fw'] : '13');

$wled = array(
    'info' => array(
        'ver' => '0.14.0',
        'name' => 'WLED Strip',
        'mac' => 'a1b2c3d4e5f6',
    ),
);

if (!empty($conf['nomac']))
    unset($status['StatusNET']['Mac']);
if (!empty($conf['nohostname']))
    unset($status['StatusNET']['Hostname']);
if (isset($conf['mac']))
    $status['StatusNET']['Mac'] = $conf['mac'];
if (isset($conf['hostname']))
    $status['StatusNET']['Hostname'] = $conf['hostname'];
if (isset($conf['version']))
    $status['StatusFWR']['Version'] = $conf['version'];
if (array_key_exists('http_api', $conf)) {
    $status['StatusNET']['HTTP_API'] = $conf['http_api'];
    if ($conf['http_api'] === null)
        unset($status['StatusNET']['HTTP_API']);
}

if (isset($conf['delay']) && ($path === '/' || $path === '/cm'))
    usleep((int)($conf['delay'] * 1000000));

$obkKind = isset($conf['kind']) && $conf['kind'] === 'openbeken';

if ($path === '/') {
    if ($obkKind) {
        // Real OpenBeken 302-redirects a bare / to /index rather than
        // answering directly (src/httpserver/new_http.c,
        // http_fn_empty_url), that redirect is the scan signature.
        http_response_code(302);
        header('Location: /index');
        return;
    }
    if (isset($conf['redirect'])) {
        http_response_code(302);
        header('Location: '.$conf['redirect']);
        return;
    }
    // what a scan sees, it only looks for the marker word
    if ($conf['status'] != 200)
        return tb_stub_fail($conf['status']);
    header('Content-Type: text/html');
    // Whether the client asked for it or not.
    //   src: wled_server.cpp serveIndex() @v0.13.0, handleStaticContent()
    //        @v16.0.1
    if (!empty($conf['gzip'])) {
        header('Content-Encoding: gzip');
        ob_start('gzencode');
    }
    // Before v5.10.0 the root page named nothing: HTTP_END was only
    // "</div></body></html>" and the version footer carrying
    // D_PROGRAMNAME did not exist yet.
    //   src: sonoff/webserver.ino:279-281 + sonoff.h:23 @v5.10.0
    if (!empty($conf['nomarker'])) {
        echo '<html><head><title>Kitchen Light - Main Menu</title>'.
            '</head><body><div style="text-align:center;">'.
            '<button>Toggle</button>'.
            (empty($conf['nomenu']) ? "<form action='cn' method='get'>".
            '<button>Configuration</button></form>' : '').
            '</div></body></html>';
        return;
    }
    $kind = isset($conf['kind']) && $conf['kind'] === 'wled'
        ? 'WLED' : 'Tasmota';
    echo '<html><head><title>'.$kind.'</title></head><body>'.
        (isset($conf['called']) ? $conf['called'] : '').
        $kind.'</body></html>';
    return;
}

if ($path === '/index') {
    header('Content-Type: text/html');
    echo '<html><head><title>obk</title></head><body>'.
        '<a href="https://github.com/openshwprojects/OpenBK7231T_App/">obk</a>'.
        '</body></html>';
    return;
}

if ($path === '/cm') {
    if ($conf['status'] != 200)
        return tb_stub_fail($conf['status']);
    if (isset($conf['body'])) {
        header('Content-Type: application/json');
        echo $conf['body'];
        return;
    }

    // With WebLog below 2 the device answers every command with HTTP
    // 200 and a WARNING object instead of the block asked for. This is
    // the shape that used to get spliced in as NULL.
    //   src: tasmota/xdrv_01_webserver.ino:3069 @v9.1.0
    if (!empty($conf['weblog0'])) {
        header('Content-Type: application/json');
        echo '{"WARNING":"Enable weblog 2 if response expected"}';
        return;
    }

    if ($obkKind && isset($conf['obk_state'])) {
        // It answers with nothing.
        //   src: cmnd_backlog_old(), cmd_tasmota.c:139 @1.18.331
        $obk = json_decode(file_get_contents($conf['obk_state']), true);
        foreach (explode(';', substr(strstr($_GET['cmnd'], ' '), 1)) as $c) {
            //   src: CMD_LFS_Mount(), our_lfs.c:250, lfs_mkdir()
            if ($c === 'lfs_mount')
                $obk['folders'][''] = true;
            if (preg_match('#^lfs_mkdir (?:(\S*)/)?[^/\s]+$#', $c, $m) &&
                    isset($obk['folders'][isset($m[1]) ? $m[1] : '']))
                $obk['folders'][substr($c, 10)] = true;
            if (preg_match('/^ShortName "([^"]*)"$/', $c, $m))
                $obk['shortName'] = $m[1];
            if (preg_match('/^SetFlag (\d+) ([01])$/', $c, $m))
                $obk['flags'][$m[1]] = (int)$m[2];
        }
        file_put_contents($conf['obk_state'], json_encode($obk));
        return;
    }

    // Honour the requested block. cmnd is "Status 0", "Status 2", ...
    $cmnd = isset($_GET['cmnd']) ? trim($_GET['cmnd']) : 'Status 0';
    $n = '0';
    if (preg_match('/^status\s*(\d*)$/i', $cmnd, $m))
        $n = $m[1] === '' ? '' : $m[1];
    $body = tb_stub_status_block($status, $n);
    // The development builds after 2020-10-05 refused it (#43).
    if ($n === '' && isset($conf['fw']) && $conf['fw'] === '9.0.0.2')
        $body = array('Command' => 'Error');

    // Before the JSON-only era the numbered blocks came back as a
    // plaintext, newline separated "STATUS = {...}" transcript, which
    // jsonTasmotaDecode exists to normalise.
    //   src: sonoff/webserver.ino:1353-1370 @v5.10.0
    if (!empty($conf['plaintext'])) {
        header('Content-Type: text/plain');
        if ($n === '' || $n === '0') {
            $lines = array();
            $labels = array('StatusPRM' => 'STATUS1',
                'StatusFWR' => 'STATUS2', 'StatusLOG' => 'STATUS3',
                'StatusMEM' => 'STATUS4', 'StatusNET' => 'STATUS5',
                'StatusTIM' => 'STATUS7');
            $lines[] = 'STATUS = '.json_encode(
                array('Status' => $status['Status']));
            foreach ($labels as $k => $label) {
                if (isset($status[$k]))
                    $lines[] = $label.' = '.json_encode(array($k => $status[$k]));
            }
            echo implode("\n", $lines);
        } else {
            $label = ($n === '2') ? 'STATUS2' : 'STATUS'.$n;
            echo $label.' = '.json_encode($body);
        }
        return;
    }

    header('Content-Type: application/json');
    // The log buffer every reply goes through cuts long lines.
    //   src: tests/COMPAT-RESEARCH.md, finding 28
    if ($n === '0' && !empty($conf['truncate']))
        echo substr(json_encode($body), 0, 700);
    // EscapeJSONString() came with v8.4.0.
    //   src: support_command.ino:414 @v8.3.1
    else if (isset($conf['raw_name']))
        echo str_replace('"Kitchen Light"', '"'.$conf['raw_name'].'"',
            json_encode($body));
    else
        echo json_encode($body);
    return;
}

if ($path === '/json' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    //   src: wled_server.cpp:553 @main, checkSettingsPIN(), util.cpp:560
    $sent = json_decode(file_get_contents('php://input'), true);
    if (isset($conf['wled_pin'], $sent['pin']) &&
            !isset($_SERVER['HTTP_ORIGIN']) && $from === '') {
        if ($sent['pin'] === $conf['wled_pin'])
            touch($conf['wled_open']);
        else
            @unlink($conf['wled_open']);
    }
    header('Content-Type: application/json');
    echo '{"success":true}';
    return;
}

if ($path === '/edit' && isset($conf['wled_files'])) {
    //   src: createEditHandler(), wled_server.cpp:356 @v16.1.0-rc1
    if ($locked)
        return tb_stub_fail($locked);
    $list = array();
    foreach (array('cfg.json' => '', 'presets.json' => '') +
            $conf['wled_files'] as $name => $content)
        $list[] = array('name' => $name, 'type' => 'file',
            'size' => strlen((string)$content));
    header('Content-Type: application/json');
    echo json_encode($list);
    return;
}

if ($path === '/settings/lock' && isset($conf['wled_pin'])) {
    //   src: serveSettings(), wled_server.cpp:849 @v16.0.1
    @unlink($conf['wled_open']);
    echo '<html><body>Settings locked</body></html>';
    return;
}

/* The bytes of all uploads so far. */
function tb_stub_used()
{
    $log = getenv('TB_STUB_UPLOADLOG');
    $used = 0;
    foreach ($log && is_file($log) ? file($log) : array() as $line)
        $used += strlen(base64_decode(substr(strrchr($line, ' '), 1)));
    return $used;
}

if (!empty($conf['wled_files'][substr($path, 1)])) {
    header('Content-Type: application/json');
    echo $conf['wled_files'][substr($path, 1)];
    return;
}

if ($path === '/json') {
    if ($log && isset($conf['busy']) &&
            substr_count(file_get_contents($log), 'GET /json ') <= $conf['busy'])
        return tb_stub_fail(503);
    if ($conf['status'] != 200)
        return tb_stub_fail($conf['status']);
    header('Content-Type: application/json');
    if (isset($conf['wled_room'])) {
        //   src: json.cpp:821, updateFSInfo() in handleUpload(),
        //        wled_server.cpp:224 @v16.0.1
        $body = json_decode($conf['body'], true);
        $body['info']['fs'] = array('u' => intdiv(empty($conf['wled_stale'])
            ? tb_stub_used() : 0, 1000), 't' => intdiv($conf['wled_room'], 1000));
        $conf['body'] = json_encode($body);
    }
    echo isset($conf['body']) ? $conf['body'] : json_encode($wled);
    return;
}

if ($path === '/dl') {
    if ($conf['dl'] != 200)
        return tb_stub_fail($conf['dl']);
    // In user webserver mode (WebServer 1) Tasmota does not refuse /dl,
    // it renders the main page at HTTP 200 instead.
    //   src: sonoff/webserver.ino:918 + HttpUser :546-553 @v5.10.0
    if (!empty($conf['webserver_user'])) {
        header('Content-Type: text/html');
        echo '<html><head><title>Kitchen Light - Main Menu</title>'.
            '</head><body><div>'.str_repeat('menu ', 400).
            '</div></body></html>';
        return;
    }
    header('Content-Type: application/octet-stream');
    // stand-in config.dmp
    echo str_repeat("\x01\x02\x03\x04", (isset($conf['dl_bytes'])
        ? $conf['dl_bytes'] : 4096) / 4);
    return;
}

if ($path === '/cfg.json' || $path === '/presets.json') {
    $key = 'wled_'.basename($path, '.json');
    $code = isset($conf[$key.'_status']) ? $conf[$key.'_status']
        : $conf['dl'];
    if ($code != 200)
        return tb_stub_fail($code);
    header('Content-Type: application/json');
    echo isset($conf[$key]) ? $conf[$key]
        : '{"stub":"'.trim($path, '/').'"}';
    return;
}

if ($path === '/ufsd') {
    // Tasmota filesystem. A build without USE_UFILESYS has no such
    // route at all, which conf 'ufs' => false models.
    if (empty($conf['ufs']))
        return tb_stub_fail(404);
    if (isset($conf['ufs_status']))
        return tb_stub_fail($conf['ufs_status']);

    $files = isset($conf['ufs_files']) ? $conf['ufs_files']
        : array('/autoexec.be' => "# autoexec\nprint('hi')\n");

    if (isset($_GET['download'])) {
        $want = $_GET['download'];
        if (!isset($files[$want]) || isset($conf['ufs_get']))
            return tb_stub_fail(isset($conf['ufs_get']) ? $conf['ufs_get'] : 404);
        header('Content-Type: application/octet-stream');
        echo $files[$want];
        return;
    }

    // The listing shape comes from UFS_FORM_SDC_DIRb in
    // xdrv_50_filesystem.ino: an anchor per file whose href is
    // ufsd?download=<path>.
    header('Content-Type: text/html');
    echo '<html><body><div>';
    foreach ($files as $p => $content) {
        if (!empty($conf['ufs_escape'])) {
            //   src: UfsListDir(), xdrv_50_filesystem.ino:1737 @v16.1.0
            $link = implode('/', array_map('rawurlencode', explode('/', $p)));
            echo "<pre><a href='ufsd?download=".$link."' file='".
                basename($link)."'>".htmlspecialchars(basename($p)).'</a> '.
                strlen($content)."</pre>\n";
            continue;
        }
        echo "<pre><a href='ufsd?download=".htmlspecialchars($p).
            "' file='".htmlspecialchars(basename($p))."'>".
            htmlspecialchars(basename($p)).'</a>  2026-01-01 00:00:00  '.
            strlen($content)."</pre>\n";
    }
    echo '</div></body></html>';
    return;
}

if ($path === '/ufsu') {
    if (empty($conf['ufs']))
        return tb_stub_fail(404);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isset($conf['ufsu_status']) && $conf['ufsu_status'] != 200)
            return tb_stub_fail($conf['ufsu_status']);
        if (!empty($conf['ufsu_303'])) {
            //   src: xdrv_50_filesystem.ino:1162 @v12.5.0
            header('Location: /ufsu');
            http_response_code(303);
            if (!empty($conf['ufsu_reject']))
                return;
        }
        if (!empty($conf['ufsu_reject'])) {
            echo tb_stub_upload_page($conf['upload_page'], 2, false);
            return;
        }
        // UfsDirectory() goes back to / first, whatever it was asked for.
        //   src: xdrv_50_filesystem.ino:1590 and :1918 @v16.1.0
        $folder = isset($conf['ufs_path']) &&
            strpos(file_get_contents($log), 'GET /ufsd') === false
            ? $conf['ufs_path'].'/' : '';
        // Record what was uploaded so a test can assert on it.
        $log = getenv('TB_STUB_UPLOADLOG');
        if ($log && isset($_FILES['ufsu'])) {
            file_put_contents($log,
                $folder.rawurlencode($_FILES['ufsu']['name']).' '.
                base64_encode(file_get_contents(
                    $_FILES['ufsu']['tmp_name']))."\n",
                FILE_APPEND);
        }
        if (!empty($conf['ufsu_303']))
            return;
        http_response_code(200);
        echo isset($conf['upload_page'])
            ? tb_stub_upload_page($conf['upload_page'], 0, false)
            : 'Upload Successful';
        return;
    }
    http_response_code(200);
    echo 'ufs upload form';
    return;
}

if ($path === '/upload') {
    // WLED restore. server.on("/upload", HTTP_POST, ...) with
    // handleUpload keying off the multipart filename, not the field
    // name. Present v0.13.0 through v16.0.1.
    if ($_SERVER['REQUEST_METHOD'] !== 'POST')
        return tb_stub_fail(404);
    if (isset($conf['upload_status']) && $conf['upload_status'] != 200)
        return tb_stub_fail($conf['upload_status']);
    //   src: handleUpload(), wled_server.cpp:306 @v16.1.0-rc1
    if (!empty($conf['wled_csrf']) &&
            (isset($_SERVER['HTTP_ORIGIN']) || $from !== ''))
        return tb_stub_fail(403);
    if ($locked)
        return tb_stub_fail($locked);
    $log = getenv('TB_STUB_UPLOADLOG');
    if ($log && isset($_FILES['data'])) {
        // PHP strips the directory from ['name'], but WLED keys off the
        // full multipart filename and 0.13.x needs the leading slash,
        // so log ['full_path'] which preserves it verbatim. Before 8.1
        // php has no full_path, there only the test that reads the raw
        // request can tell whether the slash was sent.
        $sent = isset($_FILES['data']['full_path'])
            ? $_FILES['data']['full_path'] : '/'.$_FILES['data']['name'];
        $content = file_get_contents($_FILES['data']['tmp_name']);
        if (isset($conf['wled_room']))
            $content = substr($content, 0,
                max(0, $conf['wled_room'] - tb_stub_used()));
        file_put_contents($log,
            $sent.' '.
            base64_encode($content)."\n",
            FILE_APPEND);
    }
    http_response_code(200);
    // Text the firmware actually returns for a cfg.json upload.
    if (isset($_FILES['data']) &&
            strpos($_FILES['data']['name'], 'cfg.json') !== false)
        echo "Configuration restore successful.\nRebooting...";
    else
        echo 'File Uploaded!';
    return;
}

if ($path === '/reset') {
    http_response_code(200);
    echo 'Rebooting now...';
    return;
}

$obk = isset($conf['obk_state']) && is_file($conf['obk_state'])
    ? json_decode(file_get_contents($conf['obk_state']), true) : array();
if (isset($obk['startcmd']))
    $conf['obk_startcmd'] = $obk['startcmd'];

if ($path === '/api/info') {
    // Field names and shape come from
    // src/httpserver/rest_interface.c:http_rest_get_info(), read
    // directly from the openshwprojects/OpenBK7231T_App source.
    if ($conf['obk_info_status'] != 200)
        return tb_stub_fail($conf['obk_info_status']);
    if (isset($conf['obk_info'])) {
        echo json_encode($conf['obk_info']);
        return;
    }
    header('Content-Type: application/json');
    $info = array(
        'uptime_s' => 3600,
        'build' => isset($conf['obk_build']) ? $conf['obk_build']
            : 'OpenBK7231T_1234567_06_02_2026',
        'ip' => '10.10.10.10',
        'mac' => isset($conf['obk_mac']) ? $conf['obk_mac']
            : 'aa:bb:cc:dd:ee:02',
        'flags' => isset($conf['obk_flags']) ? $conf['obk_flags'] : '0',
        'mqtthost' => '0.0.0.0:1883',
        'mqtttopic' => 'obk-kitchen',
        'chipset' => 'BK7231T',
        'webapp' => 'lfs',
        'shortName' => isset($conf['obk_shortname'])
            ? $conf['obk_shortname'] : 'obk-kitchen',
        'startcmd' => isset($conf['obk_startcmd']) ? $conf['obk_startcmd']
            : 'AddChannel 1 0\nSetGPIODirection 6 1',
        'supportsSSDP' => 0,
        'supportsClientDeviceDB' => true,
    );
    if (!empty($conf['obk_old']))
        unset($info['flags'], $info['shortName'], $info['startcmd']);
    //   src: http_rest_get_info(), rest_interface.c:888 @1.17.655,
    //        poststr_escapedForJSON(), new_http.c:220 @1.18.331
    $raw = $info['startcmd'];
    if (!empty($conf['obk_escaped']))
        $raw = strtr($raw, array("\n" => '\n', "\r" => '\r', '"' => '\"'));
    echo empty($conf['obk_unescaped']) && empty($conf['obk_escaped'])
        ? json_encode($info) : str_replace(json_encode($info['startcmd']),
            '"'.$raw.'"', json_encode($info));
    return;
}

if (isset($conf['obk_odd']) && ($path === '/api/channelTypes' ||
        strpos($path, '/api/lfs/') === 0))
    return tb_stub_fail($conf['obk_odd']);

if ($path === '/api/channelTypes') {
    //   src: rest_interface.c:983 and :1290 @1.18.331. An api it does not
    //        know is answered with a page, :177
    if (!empty($conf['obk_old'])) {
        echo '<!DOCTYPE html><html><body>GET of api/channelTypes</body></html>';
        return;
    }
    header('Content-Type: application/json');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (isset($conf['obk_state']))
            file_put_contents($conf['obk_state'], json_encode(
                json_decode(file_get_contents('php://input'), true) + $obk));
        echo '{"success":200, "msg":"OK"}';
        return;
    }
    echo json_encode(array('typenames' => array('Default', 'Error'),
        'types' => isset($conf['obk_types']) ? $conf['obk_types']
            : array_fill(0, 64, 0)));
    return;
}

if (strpos($path, '/api/lfs/') === 0 && isset($conf['obk_files'])) {
    //   src: rest_interface.c:480-760 @1.18.331. The path is taken as it is.
    if ($conf['obk_files'] === false) {
        echo '<!DOCTYPE html><html><body>'.$path.'</body></html>';
        return;
    }
    $name = substr(strtok($_SERVER['REQUEST_URI'], '?'), 9);
    foreach (array($name, '*') as $n) {
        if (isset($conf['obk_lists'][$n]) &&
                $_SERVER['REQUEST_METHOD'] === 'GET') {
            echo base64_decode($conf['obk_lists'][$n]);
            return;
        }
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = file_get_contents('php://input');
        if (!empty($conf['obk_folders'])) {
            //   src: http_rest_post_lfs_file(), rest_interface.c:774
            $obk['folders'][''] = true;
            if (strpos($name, '/'))
                $obk['folders'][strtok($name, '/')] = true;
            $in = strpos($name, '/') ? dirname($name) : '';
            if (isset($obk['folders'][$in]))
                $obk['files'][$name] = $body;
            else
                http_response_code(500);
            file_put_contents($conf['obk_state'], json_encode($obk));
            echo '{"fname":"'.$name.'",'.(isset($obk['folders'][$in])
                ? '"size":'.strlen($body) : '"error":-2').'}';
            return;
        }
        if (isset($conf['obk_room']))
            $body = substr($body, 0, $conf['obk_room']);
        $obk['files'][$name] = $body;
        file_put_contents($conf['obk_state'], json_encode($obk));
        header('Content-Type: application/json');
        echo json_encode(array('fname' => $name, 'size' => strlen($body)));
        return;
    }
    if (isset($conf['obk_files'][$name])) {
        if (substr($name, -2) === 'gz')
            header('Content-Encoding: gzip');
        echo empty($conf['obk_cut']) ? $conf['obk_files'][$name]
            : substr($conf['obk_files'][$name], 0, 2);
        return;
    }
    $list = array('.' => 2, '..' => 2);
    $in = $name === '' ? '' : $name.'/';
    foreach ($conf['obk_files'] as $file => $content) {
        if ($in !== '' && strpos($file, $in) !== 0)
            continue;
        $rest = substr($file, strlen($in));
        $list[strtok($rest, '/')] = strpos($rest, '/') === false ? 1 : 2;
    }
    if (count($list) === 2 && $in !== '')
        return tb_stub_fail(404);
    header('Content-Type: application/json');
    $out = array();
    foreach ($list as $n => $type)
        $out[] = array('name' => (string)$n, 'type' => $type, 'size' =>
            $type === 1 ? strlen($conf['obk_files'][$in.$n]) : 0);
    echo json_encode(array('dir' => $name, 'content' => $out));
    return;
}

if ($path === '/startup_command') {
    //   src: http_fn_startup_command(), http_fns.c:2077 @1.18.331
    if (!empty($_GET['startup_cmd']) && isset($conf['obk_state'])) {
        $obk['startcmd'] = substr($_GET['data'], 0,
            (isset($conf['obk_command_size']) ? $conf['obk_command_size']
            : 1568) - 1);
        file_put_contents($conf['obk_state'], json_encode($obk));
    }
    echo '<html><body><h3>Command changed!</h3></body></html>';
    return;
}

if ($path === '/api/reboot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    echo '{"reboot":3}';
    return;
}

if ($path === '/api/pins') {
    if ($conf['obk_pins_status'] != 200)
        return tb_stub_fail($conf['obk_pins_status']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Real device replies 200 with {"success":200,"msg":"OK"},
        // http_rest_error() sets the real HTTP status code, not just
        // a body flag (rest_interface.c:http_rest_error()).
        header('Content-Type: application/json');
        if (isset($conf['obk_state'])) {
            $sent = file_get_contents('php://input');
            $lists = json_decode($sent, true);
            // One token for the object, for each key, list, number and text.
            $tokens = 1;
            foreach ($lists as $v)
                $tokens += 2 + (is_array($v) ? count($v) : 0);
            if ($tokens > 128)
                return tb_stub_fail(400);
            // The text of the json as it is, and nothing over 128 of it.
            //   src: tryGetTokenString(), rest_interface.c:89 @1.18.331
            if (preg_match('/"deviceCommand":"((?:[^"\\\\]|\\\\.)*)"/', $sent, $m) &&
                    strlen($m[1]) <= 128)
                $obk['startcmd'] = $m[1];
            unset($lists['deviceCommand']);
            file_put_contents($conf['obk_state'],
                json_encode($lists + $obk));
        }
        echo '{"success":200, "msg":"OK"}';
        return;
    }
    // src/httpserver/rest_interface.c:http_rest_get_pins()
    header('Content-Type: application/json');
    echo json_encode(array(
        'rolenames' => array('None', 'Relay', 'Button'),
        'roles' => isset($conf['obk_roles']) ? $conf['obk_roles']
            : array(0, 0, 0, 0, 0, 0, 1, 2),
        'channels' => isset($conf['obk_channels']) ? $conf['obk_channels']
            : array(0, 0, 0, 0, 0, 0, 1, 0),
        'states' => array(0, 0, 0, 0, 0, 0, 1, 0),
    ));
    return;
}

if ($path === '/cs' || $path === '/up') {
    echo '<html><body>the console or the upgrade page</body></html>';
    return;
}

if ($path === '/rs') {
    http_response_code(200);
    echo 'ok';
    return;
}

if ($path === '/u2') {
    if ($conf['u2'] != 200)
        return tb_stub_fail($conf['u2']);
    http_response_code(200);
    // The error of the file is still there.
    //   src: HandleUploadLoop(), xdrv_01_9_webserver.ino:2704 @v12.5.0
    if (!empty($conf['ufsu_303']) && !empty($conf['ufsu_reject']) &&
            strpos(file_get_contents($log), 'POST /ufsu') !== false) {
        echo tb_stub_upload_page('en', 2, true);
        return;
    }
    // Persist.save() at the restart, tasmota_class.be:816 @v16.1.0
    if (isset($conf['ufs_memory']) && !preg_match('#POST /ufsu.*GET /cm\?'.
            'cmnd=Br%20import%20persist%20persist\.load%28%29&.*POST /u2#s',
            file_get_contents($log)))
        file_put_contents(getenv('TB_STUB_UPLOADLOG'), '_persist.json '.
            base64_encode($conf['ufs_memory'])."\n", FILE_APPEND);
    // HandleUploadDone renders its result page at 200 whether or not
    // upload_error is set, so a rejected upload looks identical at the
    // status line and differs only in the body.
    //   src: tasmota/xdrv_01_webserver.ino:2675-2695 @v9.1.0
    if (isset($conf['upload_page'])) {
        echo tb_stub_upload_page($conf['upload_page'],
            empty($conf['u2_reject']) ? 0 : 3, true);
        return;
    }
    if (!empty($conf['u2_reject'])) {
        echo '<html><body><div style="text-align:center;">'.
            "<b>Upload Failed</b><br><font color='red'>".
            'File invalid</font></div></body></html>';
        return;
    }
    echo 'Upload Successful';
    return;
}

tb_stub_fail(404);
