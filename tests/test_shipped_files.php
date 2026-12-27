<?php
/*
 * Files that have shipped wrong: the Home Assistant app, the examples, the
 * readme, and php files with something around their tags. The number is the
 * issue on GitHub, a version is an entry in changelog.log.
 */

require_once(__DIR__.'/bootstrap.php');

function tb_file($name)
{
    $text = @file_get_contents(TB_ROOT.'/'.$name);
    if ($text === false)
        throw new Exception($name.' is missing');
    return $text;
}

/*
 * The part of yaml that config.yaml and repository.yaml use: one level of
 * maps and lists, quoted or plain values, and a map written as json. Any
 * other line is an error, so nothing is skipped without notice.
 */
function tb_yaml($name)
{
    $value = function ($v) {
        if ($v !== '' && ($v[0] === '{' || $v[0] === '"')) {
            $out = json_decode($v, true);
            if ($out === null)
                throw new Exception('cannot read '.$v);
            return $out;
        }
        $plain = array('true' => true, 'false' => false, 'null' => null);
        return array_key_exists($v, $plain) ? $plain[$v]
            : (ctype_digit($v) ? (int)$v : $v);
    };
    $out = array();
    $in = null;
    foreach (explode("\n", rtrim(tb_file($name))) as $n => $line) {
        if (preg_match('/^([\w-]+):\s*(\S.*)?$/', $line, $m)) {
            $in = $m[1];
            if (array_key_exists($in, $out))
                throw new Exception($name.' has '.$in.' twice');
            $out[$in] = isset($m[2]) ? $value($m[2]) : array();
        } else if (preg_match('/^  - (\S.*)$/', $line, $m) && $in !== null) {
            $out[$in][] = $value($m[1]);
        } else if (preg_match('#^  ([\w/-]+): (\S.*)$#', $line, $m) &&
                $in !== null) {
            $out[$in][$m[1]] = $value($m[2]);
        } else {
            throw new Exception($name.':'.($n + 1).' cannot be read: '.$line);
        }
    }
    return $out;
}

function tb_php_files()
{
    $out = array();
    foreach (array('*.php', 'lib/*.php', 'container/*.php') as $where)
        foreach (glob(TB_ROOT.'/'.$where) as $f)
            $out[] = substr($f, strlen(TB_ROOT) + 1);
    return $out;
}

$app = tb_yaml('HA_addon/config.yaml');

// ---- the home assistant app -----------------------------------------

test('1.06.01 the supervisor finds one config and one repository', function () {
    // It reads every config.* with one of these endings, and takes one of
    // them when two have the same slug.
    foreach (array('HA_addon/config', 'repository') as $f)
        assertSame(array(TB_ROOT.'/'.$f.'.yaml'),
            glob(TB_ROOT.'/'.$f.'.*'), $f);
});

test('every option has a name in the settings of the app', function () use (
    $app) {
    $text = tb_file('HA_addon/translations/en.yaml');
    preg_match_all('/^  (\w+):\n    name: \S/m', $text, $m);
    assertSame(array_keys($app['schema']), $m[1]);
    foreach (array_keys($app['ports']) as $port)
        assertTrue(strpos($text, "\n  ".$port.': ') !== false, $port);
    assertSame('password?', $app['schema']['MYSQL_PASSWORD']);
});

test('#112 only architectures that home assistant still has', function ()
use ($app) {
    // armhf, armv7 and i386 were dropped, and each gives a warning.
    assertTrue(count($app['arch']) > 0);
    assertSame(array(), array_values(array_diff($app['arch'],
        array('aarch64', 'amd64'))));
    // Docker says arm64.
    $said = str_replace('aarch64', 'arm64', $app['arch']);
    sort($said);
    preg_match('/^ARCHS \?= (.*)$/m', tb_file('Makefile'), $m);
    $made = explode(' ', $m[1]);
    sort($made);
    assertSame($said, $made, 'the Makefile builds something else');
    preg_match_all('/\{arch: (\w+), runner:/',
        tb_file('.github/workflows/build.yml'), $m);
    $made = array_values(array_unique($m[1]));
    sort($made);
    assertSame($said, $made, 'the workflow builds something else');
});

test('the tests run on the php that is in the image', function () {
    preg_match('/^PHP \?= (\S+)$/m', tb_file('Makefile'), $made);
    preg_match('/^ARG PHP=(\d)(\d)$/m', tb_file('Dockerfile'), $m);
    assertSame($m[1].'.'.$m[2], $made[1]);
});

test('the app has what the supervisor asks for', function () use ($app) {
    foreach (array('name', 'version', 'slug', 'description', 'arch',
            'startup', 'boot', 'options', 'schema') as $key)
        assertTrue(!empty($app[$key]), $key.' is missing');
    // The tag of the image, the Makefile makes one for each part of it.
    assertSame(1, preg_match('/^\d+\.\d\d\.\d\d$/', $app['version']));
    foreach ($app['options'] as $name => $v)
        assertTrue(isset($app['schema'][$name]), $name.' has no type');
    // Those of the start script that writes the config.
    foreach (array_keys($app['schema']) as $name)
        assertTrue(strpos(tb_file('container/homeassistant.php'),
            "'".$name."'") !== false, $name.' is never read');
    assertTrue($app['ingress']);
    assertTrue(strpos(tb_file('Dockerfile'), "\nEXPOSE ".
        $app['ingress_port']."\n") !== false, 'ingress asks another port');
    assertTrue(array_key_exists($app['ingress_port'].'/tcp', $app['ports']));
});

test('home assistant copies the data while nothing writes to it',
function () use ($app) {
    assertSame('cold', $app['backup']);
});

test('#92 the app has a changelog to fetch', function () use ($app) {
    // The supervisor looks for this name next to the config.
    $text = tb_file('HA_addon/CHANGELOG.md');
    assertTrue(strlen(trim($text)) > 100);
    // It shows what is new since the version that is installed, and finds
    // that by these lines.
    preg_match_all('/^# (.*)$/m', $text, $m);
    assertTrue(in_array($app['version'], $m[1]));
    foreach ($m[1] as $v)
        assertSame(1, preg_match('/^\d+\.\d\d\.\d\d$/', $v), $v);
    // An update to one of these waits for a click, so people can read it.
    assertSame(array(), array_diff($app['breaking_versions'], $m[1]));
    assertSame(1, preg_match('//u', $text), 'it is not utf-8');
});

test('#25 #54 the app has an icon, a logo and one for the sidebar',
function () use ($app) {
    foreach (array('icon.png', 'logo.png') as $f)
        assertSame("\x89PNG\r\n\x1a\n", substr(tb_file('HA_addon/'.$f), 0, 8),
            $f);
    assertSame(1, preg_match('/^mdi:[a-z-]+$/', $app['panel_icon']));
});

test('#42 #93 the repository can be added to home assistant', function () {
    $yaml = tb_yaml('repository.yaml');
    assertSame(array('name', 'url', 'maintainer'), array_keys($yaml));
    assertSame(1, preg_match('#^https://github\.com/[\w-]+/[\w-]+$#',
        $yaml['url']), $yaml['url']);
});

test('#27 old images can be told apart by their labels', function () {
    $text = tb_file('Dockerfile');
    foreach (array('io.hass.name', 'io.hass.type="addon"',
            'io.hass.version=${BUILD_VERSION}',
            'io.hass.arch="${BUILD_ARCH}"') as $label)
        assertTrue(strpos($text, $label) !== false, $label);
});

// ---- the image, by name and by its variables ------------------------

$docs = array('README.md', 'docker-compose.yml',
    'examples/docker-compose.mysql.yml', 'examples/kubernetes.yaml',
    'examples/unraid.xml');

test('#63 the image has the same valid name everywhere', function () use (
    $app, $docs) {
    // Docker refuses a name with a capital letter in it.
    $name = 'danmed/tasmobackupv1';
    assertSame($name, $app['image']);
    preg_match('/^REPOS \?= (.*)$/m', tb_file('Makefile'), $m);
    assertSame($app['image'], $m[1]);
    assertTrue(strpos(tb_file('.github/workflows/build.yml'),
        ' TO='.$app['image']."\n") !== false, 'another one is published');
    foreach ($docs as $f) {
        $n = preg_match_all('#(?:image: |<Repository>|^docker run .* )'.
            '(\S*tasmobackup\S*?)(?:</Repository>)?$#mi', tb_file($f), $m);
        assertTrue($n > 0, $f.' has no image');
        foreach ($m[1] as $image)
            assertSame($name, strtok($image, ':'), $f);
    }
});

test('a tag in an example is one of the current release', function () use (
    $docs) {
    // The Makefile makes 2, 2.00 and 2.00.00 out of 2.00.00.
    preg_match('/^##v(\S+)/', tb_file('changelog.log'), $m);
    foreach ($docs as $f) {
        preg_match_all('#image: danmed/tasmobackupv1:(\S+)#', tb_file($f), $t);
        foreach ($t[1] as $tag)
            assertSame(0, strpos($m[1].'.', $tag.'.'), $f.' '.$tag);
    }
});

test('#63 the docker run lines in the readme can be pasted', function () {
    // One was missing the -e in front of a variable, and docker took the
    // variable for the image.
    preg_match_all('/^docker run (.*)$/m', tb_file('README.md'), $m);
    assertTrue(count($m[1]) >= 2, 'no docker run line');
    foreach ($m[1] as $line) {
        $words = preg_split('/\s+/', trim($line));
        $image = array_pop($words);
        assertSame('danmed/tasmobackupv1', $image, $line);
        while ($words) {
            $option = array_shift($words);
            assertTrue(in_array($option, array('-d', '-p', '-v', '-e',
                '--name'), true), '"'.$option.'" in '.$line);
            if ($option !== '-d')
                assertTrue(count($words) > 0 &&
                    strpos(array_shift($words), '-') !== 0, $line);
        }
    }
});

test('the examples use variables and a folder the image has', function ()
use ($docs) {
    // The ones the config reads, and those of the start script.
    preg_match_all("/getenv\('(\w+)'\)/", tb_file('container/config.inc.php'),
        $m);
    $known = array_merge($m[1], array('TZ', 'PUID', 'PGID', 'HTTP_PORT'));
    assertTrue(in_array('DBTYPE', $known) && count($known) === 9);
    foreach ($docs as $f) {
        $text = tb_file($f);
        // Without the mysql container of the second example.
        $text = preg_replace('/^    mysql:\n.*/ms', '', $text);
        preg_match_all('/(?:^\s*#?- |-e |- name: |Target=")([A-Z][A-Z_]+)\b/m',
            $text, $m);
        assertTrue(count($m[1]) > 0, $f);
        assertSame(array(), array_values(array_diff($m[1], $known)), $f);
        assertTrue(strpos($text, '/var/www/html/data') !== false,
            $f.' keeps the data in the container');
    }
});

test('#84 the unraid template is whole', function () {
    // Not every php has an xml parser. What can go wrong by hand is a tag
    // that is not closed or a quote that is missing.
    $text = tb_file('examples/unraid.xml');
    $open = array();
    $rest = preg_replace_callback('#<(/?)(\w+)((?:\s+\w+="[^"<&]*")*)(/?)>#',
        function ($m) use (&$open) {
            if ($m[1] !== '')
                assertSame(array_pop($open), $m[2], 'closed in this order');
            else if ($m[4] === '')
                $open[] = $m[2];
            return '';
        }, preg_replace('/<\?xml [^>]*\?>|<!--.*?-->/s', '', $text));
    assertSame(array(), $open, 'not closed');
    assertSame(0, preg_match('/[<>&]/', $rest), trim($rest));
    assertSame(1, preg_match('#Target="80" Default="8259"[^>]*>8259<#',
        $text));
});

test('every file the readme links to is there', function () {
    foreach (array('README.md', 'HA_addon/README.md', 'HA_addon/DOCS.md',
            'SECURITY.md') as $f) {
        preg_match_all('/\]\((?!https?:|#)([^)]+)\)/', tb_file($f), $m);
        foreach ($m[1] as $link)
            assertFileExists(TB_ROOT.'/'.dirname($f).'/'.$link, $f);
    }
});

test('#77 the readme names the php extensions the app needs', function () {
    // Without curl nothing is found and nothing says why.
    preg_match_all('/php\$\{PHP\}-(\w+)/',
        file_get_contents(TB_ROOT.'/Dockerfile'), $m);
    $need = array_diff($m[1], array('apache2', 'pdo_mysql', 'openssl'));
    assertTrue(in_array('curl', $need));
    $text = file_get_contents(TB_ROOT.'/README.md');
    assertSame(1, preg_match('/^# Install via Raw PHP$(.*?)^# /ms',
        $text, $m));
    $raw = $m[1];
    assertSame('', implode(' ', array_filter($need, function ($e) use ($raw) {
        return !preg_match('/\b'.preg_quote($e, '/').'\b/i', $raw);
    })));
});

// ---- php files ------------------------------------------------------

test('#47 #99 every php file is whole and has nothing around it', function () {
    // An extra closing tag showed up on a page. Text or an empty line in
    // front of a page keeps it from sending headers.
    $files = tb_php_files();
    assertTrue(count($files) > 15);
    foreach ($files as $f) {
        $out = array();
        exec(escapeshellarg(PHP_BINARY).' -d display_errors=1 -l '.
            escapeshellarg(TB_ROOT.'/'.$f).' 2>&1', $out, $rc);
        assertSame(0, $rc, $f.' '.implode(' ', $out));
        $text = tb_file($f);
        assertSame(1, preg_match('/^<\?php\s/i', $text),
            $f.' does not start with php');
        $end = strrpos($text, '?>');
        // Php drops one line end behind the closing tag, not two.
        if ($end !== false && stripos($text, '<?php', $end) === false)
            assertTrue(in_array(substr($text, $end + 2), array('', "\n"),
                true), $f.' has text behind the last php tag');
    }
});

test('the files the pages load are there', function () {
    // The icon of the settings was gone from one of the themes (#102).
    $code = '';
    foreach (tb_php_files() as $f)
        $code .= tb_file($f);
    preg_match_all('#(?:href|src)="((?:favicon|resources|images)[\w./-]*)#',
        $code, $m);
    assertTrue(count($m[1]) >= 6);
    foreach ($m[1] as $f)
        assertFileExists(TB_ROOT.'/'.$f);

    preg_match_all("/tb(?:Icon|Item)\(\s*'([\w-]+)'/", $code, $used);
    preg_match_all('/<symbol id="([\w-]+)"/', tb_file('images/icons.svg'), $m);
    assertTrue(count($used[1]) > 20);
    assertSame(array(), array_values(array_diff(array_unique($used[1]),
        $m[1])), 'icons that are not in the sheet');
});

test('#36 the picture that unraid templates point to is there', function () {
    // They load it from the master branch, so it cannot move.
    $f = TB_ROOT.'/TasmoBackup.png';
    assertFileExists($f);
    assertSame("\x89PNG", substr(file_get_contents($f), 0, 4));
});

test('#31 #102 icons take the color of the text around them', function () {
    // As pictures they were white on white in one theme or the other.
    assertSame(0, preg_match('/(fill|stroke|style)=/',
        tb_file('images/icons.svg')));
    assertSame(1, preg_match('/svg\.i \{[^}]*fill: currentColor/',
        tb_file('resources/app.css')));
});

test('#3 no style, script or picture names another host', function () {
    $n = 0;
    foreach (array_merge(glob(TB_ROOT.'/resources/*.*'),
            glob(TB_ROOT.'/images/*.svg')) as $f) {
        // A comment loads nothing, and the namespace of svg is a name.
        $text = preg_replace(array('#/\*.*?\*/|<!--.*?-->#s', '#^\s*//.*$#m',
            '#http://www\.w3\.org/\S*#'), '', file_get_contents($f));
        assertSame(0, preg_match('#(https?:)?//[\w-]+\.[a-z]#i', $text, $m),
            basename($f).(isset($m[0]) ? ' '.$m[0] : ''));
        $n++;
    }
    assertTrue($n >= 4);
});

test('the app only calls what the php of the image has', function () {
    // The php of these tests has more extensions, such as ctype and mbstring.
    preg_match_all('/^ +php\$\{PHP\}-(\w+) /m', tb_file('Dockerfile'), $m);
    $has = array_merge(array('core', 'standard', 'date', 'pcre', 'json', 'spl',
        'hash', 'filter', 'random', 'pdo'), array_map('strtolower', $m[1]));
    $called = 0;
    foreach (tb_php_files() as $f) {
        $t = array_values(array_filter(token_get_all(tb_file($f)),
            function ($t) { return !is_array($t) || !in_array($t[0],
                array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT)); }));
        foreach ($t as $i => $is) {
            if (!is_array($is) || !in_array($is[0], array(T_STRING,
                    T_NAME_FULLY_QUALIFIED)) || ($t[$i + 1] ?? '') !== '(' ||
                    is_array($t[$i - 1]) && in_array($t[$i - 1][0], array(
                        T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW)) ||
                    !function_exists($is[1]))
                continue;
            $in = (new ReflectionFunction($is[1]))->getExtensionName();
            if ($in === false)
                continue; // one of our own
            $called++;
            assertTrue(in_array(strtolower($in), $has),
                $is[1].'() in '.$f.':'.$is[2].' is from '.$in);
        }
    }
    assertTrue($called > 500, 'only '.$called.' calls found');
});

test('the example config works as it is', function () {
    // 1.03.07 The database ended up in another folder than data.
    $dir = TB_TMP.'/raw';
    mkdir($dir.'/lib', 0777, true);
    mkdir($dir.'/data');
    mkdir($dir.'/HA_addon');
    foreach (glob(TB_ROOT.'/lib/*.php') as $f)
        copy($f, $dir.'/lib/'.basename($f));
    foreach (array('HA_addon/config.yaml', 'health.php') as $f)
        copy(TB_ROOT.'/'.$f, $dir.'/'.$f);
    copy(TB_ROOT.'/config.inc.php.example', $dir.'/data/config.inc.php');
    exec('cd / && '.escapeshellarg(PHP_BINARY).' -d error_log=/dev/null '.
        escapeshellarg($dir.'/health.php').' 2>&1', $out, $rc);
    assertSame('ok', implode("\n", $out));
    assertFileExists($dir.'/data/tasmobackup.sqlite3');
});

test('the .htaccess keeps the whole data folder closed', function () {
    preg_match_all('/^RedirectMatch 403 (\S+)/m', tb_file('.htaccess'), $m);
    $closed = function ($url) use ($m) {
        foreach ($m[1] as $re)
            if (preg_match('#'.$re.'#', $url))
                return true;
        return false;
    };
    // The backup folder can have another name in the settings.
    foreach (array('/data/backups/Lamp/a.dmp', '/data/mine/Lamp/a.zip',
            '/tasmo/data/tasmobackup.sqlite3', '/data/config.inc.php') as $url)
        assertTrue($closed($url), $url);
    foreach (array('/', '/index.php', '/resources/app.css') as $url)
        assertFalse($closed($url), $url);
});

tb_test_exit();
