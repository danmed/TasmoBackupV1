<?php
/*
 * The rules for who may open the pages, see lib/access.inc.php.
 */

require_once(__DIR__.'/bootstrap.php');
require_once(__DIR__.'/web.php');
tb_web_start();

/* What a proxy sends on, and the page that comes back. */
function tb_open($headers = array(), $page = 'index.php', $post = null)
{
    $list = array();
    foreach ($headers as $name => $value)
        $list[] = $value === '' ? $name.';' : $name.': '.$value; // for curl
    $html = tb_web($page, $post, $list, $code);
    return array($code, $html);
}

function tb_rules($rules)
{
    global $db_handle;
    $db_handle->exec("delete from settings where name like 'access%'");
    foreach ($rules as $name => $value)
        dbSettingsUpdate($name, $value);
}

/* The value or the selected option of a field on the settings page. */
function tb_field($html, $name)
{
    if (preg_match('/<select[^>]* name="'.$name.'">.*?<option value="([^"]*)"'.
            '[^>]* selected/s', $html, $m) ||
            preg_match('/<input[^>]* name="'.$name.'"[^>]* value="([^"]*)"/',
                $html, $m))
        return html_entity_decode($m[1]);
    return null;
}

// The headers that Home Assistant sends with a request from its sidebar.
//   src: components/hassio/ingress.py @2025.1.0 and @2026.12.0, and its blog
//        of 2026-12-09 for the version that drops X-Ingress-Path
$path = '/api/hassio_ingress/dG9rZW4';
$ha = array(
    '2025' => array('X-Hass-Source' => 'core.ingress',
        'X-Ingress-Path' => $path),
    '2026.12' => array('X-Hass-Source' => 'core.ingress',
        'X-Ingress-Path' => $path, 'X-Forwarded-Prefix' => $path),
    '2027.12' => array('X-Hass-Source' => 'core.ingress',
        'X-Forwarded-Prefix' => $path),
    'without the source' => array('X-Forwarded-Prefix' => $path));

test('nothing is refused until somebody turns a rule on', function () {
    tb_rules(array());
    assertSame(200, tb_open()[0]);
    assertSame(0, preg_match('/name="access_\w+_use" value="Y" checked/',
        tb_web('settings.php')));
    // Values without the switch are none.
    tb_rules(array('access_ip' => '192.0.2.1', 'access_header' => 'Via'));
    assertSame(200, tb_open()[0]);
});

test('addresses and networks are compared by their bits', function () {
    foreach (array(
            array('192.0.2.7', '192.0.2.7', true),
            array('192.0.2.7', '192.0.2.70', false),
            array('192.0.2.7', '198.51.100.1, 192.0.2.0/24', true),
            array('192.0.2.7', '192.0.2.0/29', true),
            array('192.0.2.8', '192.0.2.0/29', false),
            array('192.0.2.7', '0.0.0.0/0', true),
            array('2001:db8::7', '0.0.0.0/0', false),
            array('::ffff:192.0.2.7', '192.0.2.7', true),
            array('2001:db8::7', '2001:DB8:0:0::7', true),
            array('2001:db8:1::7', '2001:db8::/47', true),
            array('2001:db8:2::7', '2001:db8::/47', false),
            array('192.0.2.7', '2001:db8::/32 192.0.2.7', true),
            array('192.0.2.7', '::ffff:192.0.2.7', true),
            array('fe80::1%eth0', 'fe80::/10', true),
            array('fe80::1%eth0', 'fe80::1%eth0', true),
            array('fe80::1%eth0', 'fe80::%eth0/64', true),
            array('', '0.0.0.0/0', false)) as list($ip, $list, $in))
        assertSame($in, tbInAddressList($ip, $list), $ip.' in '.$list);
    foreach (array('192.0.2.0/33', '192.0.2', 'lamp', '192.0.2.1/',
            '192.0.2.1/-1', '192.0.2.1 x', '2001:db8::/129') as $bad)
        assertFalse(tbAddressList($bad), $bad);
});

test('only the sidebar gets in, whatever Home Assistant calls it',
function () use ($ha) {
    tb_rules(array('access_header_use' => 'Y',
        'access_header' => 'home-assistant'));
    foreach ($ha as $version => $headers)
        assertSame(200, tb_open($headers)[0], $version);
    foreach (array(array(), array('X-Forwarded-Prefix' => '/tasmobackup'),
            array('X-Hass-Source' => 'other')) as $headers)
        foreach (array('index.php', 'settings.php', 'listbackups.php?id=1',
                'scan.php', 'export.php', 'backupall.php', 'upgrade.php')
                as $page) {
            list($code, $text) = tb_open($headers, $page);
            assertSame(403, $code, $page);
            assertSame("The access rules of TasmoBackup refuse this request.\n",
                $text, $page);
        }
    // A post does nothing either.
    tb_open(array(), 'settings.php', array('debug' => 'Y',
        'access_header_use' => 'N'));
    assertSame('Y', dbLoadSettings()['access_header_use']);
    assertFalse(isset(dbLoadSettings()['debug']));
    // Docker and kubernetes ask this one, and it says nothing.
    assertSame(array(200, "ok\n"), tb_open(array(), 'health.php'));
});

test('only some groups of Home Assistant', function () use ($ha) {
    $as = function ($groups) use ($ha) {
        return $ha['2027.12'] + ($groups === null ? array()
            : array('X-Remote-User-Groups' => $groups));
    };
    $page = function ($groups) use ($as) {
        return tb_open($as($groups), 'settings.php')[1];
    };
    // Offered to who comes with the header, off, and with the group filled in.
    tb_rules(array());
    assertSame(null, tb_field($page(null), 'access_group'));
    assertSame('system-admin', tb_field($page('system-users,system-admin'),
        'access_group'));
    assertSame('system-users, a1b2', tb_field($page('system-users,a1b2'),
        'access_group'));
    assertTrue(strpos($page('system-users,a1b2'),
        'You are in system-users, a1b2.') !== false);
    $on = array('access_header_use' => 'Y', 'access_header' => 'home-assistant',
        'access_group_use' => 'Y', 'access_group' => 'system-admin');
    // Not by who would lock himself out.
    foreach (array('system-users', null) as $groups) {
        $html = tb_open($as($groups), 'settings.php', $on)[1];
        assertTrue(strpos($html, 'The access rules were not saved') !== false);
    }
    tb_open($as('system-admin'), 'settings.php', $on);
    assertSame('Y', dbLoadSettings()['access_group_use']);
    foreach (array('system-admin' => 200, 'system-users,system-admin' => 200,
            'system-users' => 403, 'system-admins' => 403, '' => 403)
            as $groups => $code)
        assertSame($code, tb_open($as($groups))[0], $groups);
    assertSame(403, tb_open($as(null))[0], 'it does not say');
    assertSame(403, tb_open(array('X-Remote-User-Groups' => 'system-admin'))[0],
        'around the sidebar');
    // More than one, also from a script that sends nothing else.
    tb_open($as('system-admin'), 'settings.php', array(
        'access_group' => 'system-admin, a1b2, '));
    assertSame(array(200, 403, 403), array(tb_open($as('a1b2'))[0],
        tb_open($as('a1'))[0], tb_open($as(''))[0]));
    $long = 'system-admin'.str_repeat(', '.str_repeat('a', 32), 8);
    assertTrue(strpos(tb_open($as('system-admin'), 'settings.php',
        array('access_group' => $long))[1], 'were not saved') !== false);
    // Nothing is left of it with another header.
    tb_open($as('system-admin') + array('Via' => 'x'), 'settings.php',
        array('access_header' => 'Via', 'access_value' => '') + $on);
    assertSame(array('N', ''), array(dbLoadSettings()['access_group_use'],
        dbLoadSettings()['access_group']));
});

test('a header of any proxy, without its version', function () {
    $old = array('Via' => '1.1 Caddy/2.10.2', 'X-Forwarded-Proto' => 'https');
    tb_rules(array());
    // It is suggested with the value of this request.
    $html = tb_open($old, 'settings.php')[1];
    assertSame(array('Via', '1.1 Caddy/2.10.2'), array(
        tb_field($html, 'access_header'), tb_field($html, 'access_value')));
    assertSame('https', preg_match('/<option value="X-Forwarded-Proto" '.
        'data-is="([^"]*)"/', $html, $m) ? $m[1] : null);
    $is = function ($name, $value) use ($old) {
        return preg_match('/<option value="'.$name.'" data-is="([^"]*)" '.
            'data-now="([^"]*)"/', tb_open($old + array($name => $value),
            'settings.php')[1], $m) ? array($m[1], $m[2]) : null;
    };
    foreach (array('Cookie', 'User-Agent', 'Accept', 'Authorization', 'Referer',
            'Sec-Fetch-Mode', 'Upgrade-Insecure-Requests', 'If-None-Match')
            as $browser)
        assertSame(null, $is($browser, 'x=1'), $browser);
    // Only a header that is always about the proxy gets its value filled in.
    foreach (array('X-Forwarded-Server' => 'edge', 'X-Forwarded-Port' => '443',
            'X-Forwarded-Host' => '192.0.2.4') as $name => $value)
        assertSame(array($value, $value), $is($name, $value), $name);
    foreach (array('X-Forwarded-For' => '192.0.2.9', 'Remote-User' => 'alice',
            'X-Forwarded-Uri' => '/settings.php', 'X-Authentik-Uid' => 'a1b2',
            'Cf-Ray' => '9a1b', 'X-Powered' => 'nginx/1.29') as $name => $value)
        assertSame(array('', $value), $is($name, $value), $name);
    // And nothing that lets somebody in elsewhere is shown.
    foreach (array('X-Proxy-Secret' => 'hush', 'X-Api-Key' => 'hush',
            'X-Forwarded-Access-Token' => 'hush',
            'Cf-Access-Jwt-Assertion' => str_repeat('x', 900),
            'X-Long' => str_repeat('x', 129)) as $name => $value)
        assertSame(array('', ''), $is($name, $value), $name);
    // The user takes the version out.
    $html = tb_open($old, 'settings.php', array('access_header_use' => 'Y',
        'access_header' => 'Via', 'access_value' => 'caddy'))[1];
    assertTrue(strpos($html, 'Settings saved') !== false);
    assertSame(200, tb_open(array('Via' => '2.0 Caddy/3.0.0'))[0]);
    assertSame(403, tb_open(array('Via' => '1.1 squid'))[0]);
    assertSame(403, tb_open()[0]);
    assertSame('caddy', tb_field(tb_open($old, 'settings.php')[1],
        'access_value'));
    // It only has to be there when there is no value.
    tb_rules(array('access_header_use' => 'Y', 'access_header' => 'Via',
        'access_value' => ''));
    assertSame(200, tb_open(array('Via' => 'x'))[0]);
    assertSame(403, tb_open(array('Via2' => 'x'))[0]);
});

test('a script can say yes, and both rules are saved or none', function () {
    global $db_handle;
    foreach (array('yes' => 'Y', 'TRUE' => 'Y', 'no' => 'N', 'x' => 'N')
            as $said => $is) {
        tb_rules(array());
        tb_open(array(), 'settings.php', array('access_ip_use' => $said,
            'access_ip' => '127.0.0.0/8'));
        assertSame($is, dbLoadSettings()['access_ip_use'], $said);
        assertSame($is === 'Y' ? '127.0.0.0/8' : '',
            dbLoadSettings()['access_ip'], $said);
    }
    // Turning the rule off fails at the switch, after its address is empty.
    tb_rules(array('access_ip_use' => 'Y', 'access_ip' => '127.0.0.1'));
    $db_handle->exec("create trigger half before insert on settings
        when new.name = 'access_ip_use' begin
        select raise(abort, 'disk full'); end");
    tb_web('settings.php', array('access_ip_use' => 'N'), array(), $code,
        'Fatal error');
    $db_handle->exec('drop trigger half');
    assertSame(array(503, '127.0.0.1', 'Y'), array($code,
        dbLoadSettings()['access_ip'], dbLoadSettings()['access_ip_use']));
    assertSame(200, tb_open()[0]);
});

test('who is refused does not start an upgrade', function () {
    global $db_handle;
    tb_rules(array('access_ip_use' => 'Y', 'access_ip' => '192.0.2.1'));
    $db_handle->exec('alter table devices drop column hostname');
    $has = function () use ($db_handle) {
        return in_array('hostname', array_column($db_handle->query(
            'pragma table_info(devices)')->fetchAll(PDO::FETCH_ASSOC), 'name'));
    };
    assertSame(403, tb_open(array(), 'upgrade.php')[0]);
    assertFalse($has(), 'it did the work anyway');
    tb_rules(array());
    assertSame(200, tb_open(array(), 'upgrade.php')[0]);
    assertTrue($has());
});

test('both rules have to fit when both are on', function () {
    foreach (array(array('127.0.0.1', 'x', 200), array('127.0.0.1', 'y', 403),
            array('192.0.2.1', 'x', 403)) as list($ip, $value, $code)) {
        tb_rules(array('access_ip_use' => 'Y', 'access_ip' => $ip,
            'access_header_use' => 'Y', 'access_header' => 'Via',
            'access_value' => $value));
        assertSame($code, tb_open(array('Via' => 'x'))[0], $ip.' '.$value);
    }
});

test('a rule that locks out whoever saves it is not saved', function () {
    tb_rules(array());
    foreach (array(
            array('access_ip_use' => 'Y', 'access_ip' => '192.0.2.1'),
            array('access_ip_use' => 'Y', 'access_ip' => ''),
            array('access_ip_use' => 'Y', 'access_ip' => 'my proxy'),
            array('access_ip_use' => 'Y',
                'access_ip' => str_repeat('127.0.0.1 ', 30)),
            array('access_header_use' => 'Y',
                'access_header' => 'home-assistant'),
            array('access_header_use' => 'Y', 'access_header' => 'Via',
                'access_value' => 'nginx')) as $form) {
        $html = tb_open(array('Via' => 'caddy'), 'settings.php',
            $form + array('debug' => 'N'))[1];
        assertTrue(strpos($html, '<div class="note bad"') !== false);
        assertTrue(strpos($html, '<details class="adv" open') !== false);
        // What was typed is still there.
        assertSame('Y', preg_match('/name="'.key($form).'" value="Y" checked/',
            $html) ? 'Y' : 'N');
        assertFalse(isset(dbLoadSettings()['access_ip_use']));
        assertSame(200, tb_open()[0]);
    }
    assertSame('N', dbLoadSettings()['debug'], 'the rest was not saved');
});

test('the address of the proxy is suggested', function () use ($ha) {
    tb_rules(array());
    // Everything in this test comes from 127.0.0.1. It is a proxy when it says
    // for whom it asks, like the one of Home Assistant.
    foreach (array(array(array(), ''), array(array('Via' => 'x'), ''),
            array(array('X-Forwarded-For' => '192.0.2.9'), '127.0.0.1'),
            array(array('X-Forwarded-For' => '192.0.2.9') + $ha['2027.12'],
                '127.0.0.1'),
            // The web server has put the visitor in place of the proxy.
            array(array('X-Forwarded-For' => '192.0.2.9, 127.0.0.1'), ''),
            array(array('X-Forwarded-For' => 'unknown, 127.0.0.1:50122'), ''),
            array(array('X-Forwarded-For' => 'unknown'), '127.0.0.1')) as list($headers, $ip)) {
        $html = tb_open($headers, 'settings.php')[1];
        assertSame($ip, tb_field($html, 'access_ip'));
        assertSame($ip !== '', strpos($html, 'This page came from') !== false);
    }
    // That header has the visitor in it, others would be locked out.
    $html = tb_open(array('X-Forwarded-For' => '192.0.2.9'), 'settings.php')[1];
    assertSame(array('X-Forwarded-For', ''), array(
        tb_field($html, 'access_header'), tb_field($html, 'access_value')));
    foreach ($ha as $version => $headers)
        assertSame('home-assistant', tb_field(tb_open($headers,
            'settings.php')[1], 'access_header'), $version);
    // A switched off rule is forgotten, the next proxy gets its own.
    tb_open(array(), 'settings.php', array('access_ip_use' => 'N',
        'access_ip' => '127.0.0.1', 'access_header_use' => 'N',
        'access_header' => 'Host', 'access_value' => 'x'));
    assertSame('Via', tb_field(tb_open(array('Via' => 'x'),
        'settings.php')[1], 'access_header'));
});

test('the config switches the rules off for who is locked out',
function () use ($ha) {
    tb_rules(array('access_ip_use' => 'Y', 'access_ip' => '192.0.2.1'));
    assertSame(403, tb_open()[0]);
    $file = TB_TMP.'/data/config.inc.php';
    $was = file_get_contents($file);
    file_put_contents($file, $was."\$AccessOff = true;\n");
    sleep(3); // opcache looks at a file every two seconds
    list($code, $html) = tb_open(array(), 'settings.php');
    assertSame(200, $code);
    assertTrue(strpos($html, 'The access rules do nothing now') !== false);
    assertSame('192.0.2.1', tb_field($html, 'access_ip'));
    // The rule in use is still picked when this request came another way.
    dbSettingsUpdate('access_header_use', 'Y');
    dbSettingsUpdate('access_header', 'Via');
    dbSettingsUpdate('access_value', 'caddy');
    foreach (array(array(), $ha['2026.12']) as $headers) {
        $html = tb_open($headers, 'settings.php')[1];
        assertSame(array('Via', 'caddy'), array(tb_field($html,
            'access_header'), tb_field($html, 'access_value')));
    }
    file_put_contents($file, $was);
    sleep(3);
    assertSame(403, tb_open()[0]);
    // Home Assistant has an option for it.
    assertTrue(strpos(tb_file_text('container/homeassistant.php'),
        "'ACCESS_OFF'") !== false);
});

test('the scheduled run does not ask the rules', function () {
    tb_rules(array('access_ip_use' => 'Y', 'access_ip' => '192.0.2.1'));
    tbCheckAccess(); // this is the command line, it would have ended here
    assertSame('cli', PHP_SAPI);
});

function tb_file_text($name)
{
    return file_get_contents(TB_ROOT.'/'.$name);
}

tb_test_exit();
