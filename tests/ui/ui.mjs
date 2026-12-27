// The interface in a real browser, started by tests/ui/run.sh. Talks to
// Chrome over its debugging port, nothing to install besides node.
import { spawn } from 'node:child_process';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const [BASE, DEVICES, BROKER, LANGUAGES, PICTURES] = process.argv.slice(2);
const SECOND = DEVICES.replace(/-.*/, '').replace(/\d+$/, n => +n + 1);

// ---- the browser ----

const chrome = spawn(process.env.CHROME || 'google-chrome', [
  '--headless=new', '--no-first-run', '--hide-scrollbars',
  '--user-data-dir=' + mkdtempSync(join(tmpdir(), 'tbui-')),
  '--remote-debugging-port=0', 'about:blank'], { stdio: ['ignore', 'ignore', 'pipe'] });
const url = await new Promise(resolve => {
  let text = '';
  chrome.stderr.on('data', d => {
    text += d;
    const m = text.match(/ws:\/\/\S+/);
    if (m) resolve(m[0]);
  });
});
const ws = new WebSocket(url);
await new Promise(resolve => ws.onopen = resolve);

let id = 0, loaded = () => {}, session;
const waiting = new Map(), complaints = new Set();

function send(method, params = {}) {
  return new Promise(resolve => {
    waiting.set(++id, resolve);
    ws.send(JSON.stringify({ id, method, params, sessionId: session }));
  });
}
ws.onmessage = e => {
  const m = JSON.parse(e.data);
  if (m.id) return waiting.get(m.id)(m.result ?? m.error);
  if (m.method === 'Page.loadEventFired') loaded();
  if (m.method === 'Runtime.exceptionThrown')
    complaints.add(m.params.exceptionDetails.exception?.description?.slice(0, 300));
  if (m.method === 'Log.entryAdded' && ['error', 'warning'].includes(m.params.entry.level))
    complaints.add(m.params.entry.text.slice(0, 300));
};
const tab = await send('Target.createTarget', { url: 'about:blank' });
session = (await send('Target.attachToTarget', { targetId: tab.targetId, flatten: true })).sessionId;
for (const d of ['Page', 'Runtime', 'Log']) await send(d + '.enable');
await send('Emulation.setEmulatedMedia',
  { features: [{ name: 'prefers-color-scheme', value: 'light' }] });

const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const size = (width, height, scale = 1, mobile = false) => send(
  'Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: scale, mobile });
await size(1920, 1080);

// Runs in the page, with $ and $$ to find elements, row(text) for a table
// row and button(text) for something visible to click.
async function page(code) {
  const r = await send('Runtime.evaluate', {
    awaitPromise: true, returnByValue: true, expression: `(() => {
      const $ = (q, e = document) => e.querySelector(q);
      const $$ = (q, e = document) => [...e.querySelectorAll(q)];
      const row = text => $$('tbody tr').find(r => r.textContent.includes(text));
      const button = (text, e = document) => $$('button, a', e)
        .find(b => b.offsetParent !== null && b.innerText.trim() === text);
      const visible = q => $(q)?.checkVisibility() === true;
      return (${code});
    })()` });
  if (r.exceptionDetails)
    throw new Error(code.slice(0, 120) + ' -> ' + r.exceptionDetails.exception?.description?.split('\n')[0]);
  return r.result.value;
}
async function next(action) {
  const done = new Promise(resolve => loaded = resolve);
  await action();
  await Promise.race([done, sleep(30000).then(() => { throw new Error('the page did not load'); })]);
  await sleep(120);
}
const open = path => next(() => send('Page.navigate', { url: BASE + path }));
const click = text => page(`button(${JSON.stringify(text)}).click()`);
const type = (q, text) => page(`(() => { const i = $(${JSON.stringify(q)}); i.value = ${JSON.stringify(text)};
  i.dispatchEvent(new Event('input', { bubbles: true })); })()`);
async function key(name, code) {
  for (const kind of ['keyDown', 'keyUp'])
    await send('Input.dispatchKeyEvent', { type: kind, key: name, code: name, windowsVirtualKeyCode: code,
      ...(name === 'Enter' && kind === 'keyDown' ? { text: '\r' } : {}) });
  await sleep(60);
}
async function picture(name) {
  if (PICTURES)
    writeFileSync(join(PICTURES, name + '.png'),
      Buffer.from((await send('Page.captureScreenshot', { format: 'png' })).data, 'base64'));
}

// got is a function when the page may need a moment, a slow machine gets up to
// ten seconds.
let failed = 0;
async function check(what, got, want = true) {
  const same = value => JSON.stringify(value) === JSON.stringify(want);
  if (typeof got === 'function') {
    const ask = got;
    for (let i = 0; !same(got = await ask()) && i < 100; i++)
      await sleep(100);
  }
  const ok = same(got);
  if (!ok) failed++;
  console.log((ok ? 'ok   ' : 'FAIL ') + what +
    (ok ? '' : ': ' + JSON.stringify(got) + (want === true ? '' : ' instead of ' + JSON.stringify(want))));
}
const rows = () => page(`$$('tbody tr').filter(r => !r.hidden).length`);
const column = n => page(`$$('tbody tr').filter(r => !r.hidden).map(r => r.cells[${n}].innerText.split('\\n')[0].trim())`);
const note = () => page(`$('.note')?.innerText ?? ''`);
const sortBy = name => page(`$$('.sort').find(b => b.textContent === ${JSON.stringify(name)}).click()`);
const answer = yes => page(`$('#tb_confirm [value=${yes ? 'yes' : 'no'}]').click()`);

// ---- the tests ----

async function list() {
  await open('index.php');
  await check('the list shows every device', () => rows(), 11);
  await check('a hostile name is text', () => page(`typeof window.pwned === 'undefined' && !!row('<img src=x onerror')`));
  await check('the filters count', () => page(`$$('.pick button').map(b => b.textContent)`),
    ['All 11', 'Overdue 2', 'Never backed up 1']);
  await check('no backups is red', () => page(`$('.low .st.bad', row('Porch')).innerText`), '0');
  await picture('list');

  await sortBy('Firmware'); // issue 67
  const versions = async () => [...new Set((await column(3)).filter(v => v.startsWith('Tasmota') && !v.includes('<')))];
  await check('versions sort by number', versions, ['Tasmota 6.7.1 sonoff', 'Tasmota 13.4.0',
    'Tasmota 14.4.1', 'Tasmota 15.1.0', 'Tasmota 15.1.0 tasmota32']);
  await sortBy('IP address'); // issues 50 and 91
  const last = async () => (await column(2)).filter(a => a.startsWith('192')).map(a => +a.split('.')[3]);
  const byNumber = [17, 18, 21, 29, 33, 41, 51, 62, 64, 70];
  await check('addresses sort by number', () => last(), byNumber);
  await sortBy('IP address');
  await check('a second click turns it around', () => last(), byNumber.toReversed());
  await open('index.php');
  const sorted = () => page(`$('th[aria-sort$=ending]').textContent + ' ' + $('th[aria-sort$=ending]').ariaSort`);
  await check('the sorting is remembered', sorted, 'IP address descending');
  // A new visit has no session. The search of the last one would hide devices.
  await type('#tb_find', 'wled');
  await page(`(sessionStorage.clear(), 1)`);
  await open('index.php');
  await check('on the next visit too', async () => [await sorted(), await rows()], ['IP address descending', 11]);
  const setting = (name, value) => page(`fetch('settings.php', { method: 'POST', body: new URLSearchParams({ ${name}: '${value}',
    csrf: $('[name=csrf]').value }) }).then(r => r.status)`);
  await sortBy('Firmware');
  await check('a column that comes or goes', () => setting('hide_mac_column', 'N'), 200);
  await open('index.php');
  await check('does not change it', sorted, 'Firmware ascending');
  await setting('hide_mac_column', 'Y');
  await setting('sortoption', 4);
  await open('index.php');
  await check('a changed sort setting starts over', sorted, 'Last backup ascending');
  await setting('sortoption', 0);
  await open('index.php');
  await check('a setting that is back brings no old order', sorted, 'Name ascending');
  await setting('sortoption', 4);
  await open('index.php');
  await sortBy('IP address');
  await setting('hide_mac_column', 'N'); // moves the column of the setting
  await open('index.php');
  await check('and the other column does not start over', sorted, 'IP address ascending');
  await setting('hide_mac_column', 'Y');
  await setting('sortoption', 0);
  await open('index.php');
  await sortBy('Firmware');
  const garage = () => next(() => page(`row('Garage').querySelector('a.dev').click()`));
  await open('index.php');
  await garage();
  await sortBy('Version');
  await open('index.php');
  await check('the list of backups has an order of its own', sorted, 'Firmware ascending');
  await garage();
  await check('which it keeps', sorted, 'Version ascending');
  await page(`(localStorage.clear(), 1)`);
  await open('index.php');
  await sortBy('Last backup');
  await check('the last backup sorts by time', async () => (await column(4)).slice(0, 2), ['Never', '23 days ago']);
  await sortBy('Name');
  await check('names sort', async () => (await column(1)).slice(1, 4), ['Attic fan', 'Back door light', 'Bookshelf strip']);

  await click('Overdue 2');
  await check('the overdue filter', () => rows(), 2);
  await click('All 11');
  await type('#tb_find', 'wled');
  await check('the search finds a firmware', () => rows(), 2);
  await type('#tb_find', 'zzz');
  await check('it says when nothing matches', () => page(`visible('[data-nomatch]')`));
  await type('#tb_find', '');
}

async function picking() {
  await page(`row('Attic fan').querySelector('input').click()`);
  await page(`row('Freezer').querySelector('input').click()`);
  await check('picking swaps the toolbar', () => page(`['#tb_bulk', '#tb_tools']
    .map(q => $(q).checkVisibility({ visibilityProperty: true }))`), [true, false]);
  await page(`$('[data-open=tb_command]').click()`);
  await page(`$('#tb_command [name=command]').value = 'Restart 1'`);
  await key('Escape', 27);
  await check('a cancelled command is forgotten', () => page(`[$('#tb_command').open, $('#tb_command [name=command]').value]`),
    [false, '']);
  await type('#tb_find', 'attic');
  await check('a pick survives a search', async () => [await page(`$('#tb_bulk b').textContent`), await rows()], ['2 selected', 1]);
  await page(`$('#tb_bulk [value=deleteselected]').click()`);
  await check('delete names what goes', () => page(`$('#tb_confirm p').textContent.startsWith('Attic fan, Freezer.')`));
  await answer(false);
  await check('cancel deletes nothing and keeps the focus', async () => [await rows(), await page(`document.activeElement.value`)],
    [1, 'deleteselected']);
  await page(`$('#tb_bulk [value=deleteselected]').click()`);
  await next(() => answer(true));
  await check('the search is remembered', () => page(`$('#tb_find').value`), 'attic');
  await type('#tb_find', '');
  await check('both are deleted, also the one out of sight', () => rows(), 9);
}

async function menus() {
  await page(`row('Garage').querySelector('[popovertarget]').click()`);
  const off = () => page(`(() => {
    const m = $('.menu:popover-open').getBoundingClientRect();
    const b = $('[popovertarget]', row('Garage')).getBoundingClientRect();
    return [Math.round(m.right - b.right), Math.round(Math.min(Math.abs(m.top - b.bottom), Math.abs(b.top - m.bottom)))];
  })()`);
  await check('a menu opens at its button', off, [0, 4]);
  await check('with these entries', async () => await page(`$('.menu:popover-open').innerText.split('\\n').filter(Boolean)`),
    ['Back up now', 'Edit', 'Open device page', 'Open console', 'Firmware upgrade', 'Delete']);
  await key('ArrowDown', 40);
  await key('ArrowDown', 40);
  await check('the arrow keys walk it', () => page(`document.activeElement.textContent`), 'Edit');
  await picture('menu');
  await check('wled has no console', () => page(`!$('.menu', row('Porch')).textContent.includes('console') &&
    !!$('a[href$="/update"]', row('Porch'))`));
  // Without the submit the page stays as it is while the device answers.
  await page(`($('#tb_act').submit = () => {}, $('.menu:popover-open [data-task=singlebackup]').click())`);
  await check('the row shows a backup that runs', () => page(`[visible('.menu:popover-open'),
    $('.last', row('Garage')).innerText, $('[popovertarget]', row('Garage')).matches('.busy:disabled')]`),
    [false, 'Backing up...', true]);
  await picture('busy');
  await open('index.php');
}

async function adding() {
  await click('Add devices');
  await check('without a broker there is no choice', () => page(`$('#tb_add').open && !$('#tb_add .seg')`));
  await picture('add');
  await type('#tb_add [name=range]', DEVICES);
  await next(() => page(`$('#tb_add .main').click()`));
  await check('a scan finds old and new firmware', async () => await page(`[$('.done h1').textContent,
    ...$$('tbody tr').map(r => r.cells[3].textContent).sort()]`),
    ['3 new devices found', 'Tasmota 15.5.0', 'Tasmota 5.0.0', 'Tasmota 6.3.0']);
  await check('the waiting text is gone', () => page(`visible('.wait')`), false);
  await page(`$('tbody input').click()`);
  await check('the button counts', () => page(`!!button('Add 2 selected')`));
  await page(`$('tbody input').click()`);
  await next(() => click('Add 3 selected'));
  await check('they are added', () => rows(), 12);
  await click('Add devices');
  await type('#tb_add [name=range]', DEVICES);
  await next(() => page(`$('#tb_add .main').click()`));
  await check('a second scan knows them', () => page(`[$('.done h1').textContent,
    $$('tbody tr').filter(r => r.innerText.includes('Already in the list') && !$('input', r).checked).length]`),
    ['No new devices found', 3]);
}

async function device() {
  await open('index.php');
  await next(() => page(`row('${SECOND}').querySelector('a.dev').click()`));
  await check('a new device has no backups', () => page(`$('main').innerText.includes('No backups yet')`));
  await next(() => click('Back up now'));
  await check('back up', async () => [await note(), await rows()], ['Kitchen Light: backed up', 1]);
  await click('Edit');
  await type('#tb_edit [name=name]', 'Hall <b>lamp</b>');
  await next(() => page(`$('#tb_edit .main').click()`));
  await check('rename', () => page(`$('h1').textContent`), 'Hall <b>lamp</b>');
  await picture('device');
  await next(() => page(`$('tbody [data-task=lockbackup]').click()`));
  await check('a locked backup cannot be deleted', () => page(`$('tbody').innerText.includes('Locked') && $('tbody .bad').disabled`));
  await click('Restore'); // issue 107
  await check('restore asks first', () => page(`$('#tb_confirm p').textContent.includes('current settings are lost')`));
  await next(() => answer(true));
  await check('restore', async () => (await note()).includes('the device reboots to apply it'));
  await check('download', async () => await page(`(async () => {
    const f = new FormData($('#tb_act'));
    f.set('task', 'download');
    f.set('backupid', $('tbody input').value);
    const r = await fetch('index.php', { method: 'POST', body: f });
    return [r.headers.get('content-disposition').includes('.dmp'), (await r.arrayBuffer()).byteLength];
  })()`), [true, 4096]);

  await open('index.php');
  await page(`row('Hall <b>').querySelector('input').click()`);
  await click('Command');
  await type('#tb_command input', 'Power1 ON');
  await check('the command box has the focus', () => page(`document.activeElement.name`), 'command');
  await next(() => key('Enter', 13));
  await check('enter sends the command', () => note(), 'Hall <b>lamp</b>: command sent');
}

async function settings() {
  await open('settings.php');
  await check('mqtt waits for its switch', () => page(`visible('[name=mqtt_host]')`), false);
  await check('rare settings are folded away', () => page(`visible('[name=backup_folder]')`), false);
  await page(`$('.sw[name=mqtt_enabled]').click()`);
  await check('the switch shows them', () => page(`visible('[name=mqtt_host]')`));
  const broker = async (host, user, password) => {
    await type('[name=mqtt_host]', host);
    await type('[name=mqtt_user]', user);
    await type('[name=mqtt_password]', password);
    await page(`$('[data-mqtt-test]').click()`);
    for (let i = 0; i < 100 && await page(`$('[data-mqtt-test]').disabled`); i++)
      await sleep(100);
    return page(`$('#tb_mqtt_said').textContent`);
  };
  await check('a wrong login', await broker(BROKER, 'tb', 'wrong'), 'The broker refused the username or password.');
  await check('a wrong address', (await broker('no-such-host', '', '')).startsWith('Cannot reach no-such-host:1883'));
  await check('the right login', await broker(BROKER, 'tb', 'right'), 'Connected.');
  await page(`$('.adv summary').click()`);
  await check('advanced opens', () => page(`visible('[name=backup_folder]')`));
  await picture('settings');
  await page(`$('[name=theme][value=dark]').click()`);
  await page(`$('.sw[name=hide_mac_column]').click()`);
  await next(() => click('Save'));
  await check('saved, and dark at once', async () => [await note(), await page(`document.documentElement.dataset.mode`)], ['Settings saved', 'dark']);
  const saved = `$('[name=mqtt_password]')`;
  await check('the password stays out of the page', await page(`${saved}.value`), 'tb:saved');
  await page(`$('[data-mqtt-test]').click()`);
  for (let i = 0; i < 100 && await page(`$('[data-mqtt-test]').disabled`); i++)
    await sleep(100);
  await check('the test uses the saved one', () => page(`$('#tb_mqtt_said').textContent`), 'Connected.');
  await page(`${saved}.focus()`);
  await key('Backspace', 8);
  await check('one Backspace removes it', () => page(`${saved}.value`), '');
  await page(`${saved}.value = ${saved}.defaultValue`);
  await send('Input.insertText', { text: 'n' });
  await send('Input.insertText', { text: 'ew' });
  await check('typing starts a new one', () => page(`${saved}.value`), 'new');
  await open('index.php');
  await check('the mac column is on', () => page(`$$('th').some(h => h.textContent === 'MAC address')`));
  await click('Add devices');
  await page(`$('#tb_add [value=mqtt]').click()`);
  await check('mqtt is offered now', () => page(`[visible('#tb_add [name=mqtt_topic]'), $('#tb_add [name=range]').disabled]`), [true, true]);
  await open('index.php');
  await next(() => click('Back up all'));
  await check('back up all names the failures', async () => (await note()).includes('Porch lights'));
  await picture('dark');
}

// The order can be changed, and it says who cannot use a method.
async function methods() {
  await open('settings.php');
  const ways = () => page(`$$('.way').map(w => [w.dataset.way, $('.sw', w).checked, getComputedStyle($('[data-up]', w)).visibility])`);
  await check('http first, mqtt off', ways, [['http', true, 'hidden'], ['mqtt', false, 'visible']]);
  await check('who cannot use mqtt', () => page(`$('[data-way=mqtt]').innerText.includes('devices cannot use it: ') &&
    $('[data-way=mqtt]').innerText.includes('Porch lights')`));
  await page(`$('[data-way=mqtt] [data-up]').click()`);
  await check('the arrow moves it up', ways, [['mqtt', false, 'hidden'], ['http', true, 'visible']]);
  await page(`$('.sw[name=method_mqtt]').click()`);
  await page(`$('.sw[name=method_http]').click()`);
  await next(() => click('Save'));
  await check('the order is saved', () => note(), 'Settings saved');
  await check('and what is on', ways, [['mqtt', true, 'hidden'], ['http', false, 'visible']]);
  await check('it names who gets no backup now', () => page(`/^No method for .*Bookshelf strip.*, they get no backups\\.$/.test($('.ways .bad').innerText)`));
  await page(`$('.ways').scrollIntoView({ block: 'center' })`);
  await picture('methods');
  await page(`$('[data-way=http] [data-up]').click()`);
  await page(`$('.sw[name=method_mqtt]').click()`);
  await page(`$('.sw[name=method_http]').click()`);
  await next(() => click('Save'));
  await check('and back', ways, [['http', true, 'hidden'], ['mqtt', false, 'visible']]);
}

// Both rules are off, show what this request says, and refuse to lock us out.
async function access() {
  await open('settings.php');
  await page(`$('.adv summary').click()`);
  const seen = () => page(`['access_ip', 'access_header', 'access_value'].map(n => visible('[name=' + n + ']'))`);
  await check('the access rules are off', await seen(), [false, false, false]);
  await page(`$('.sw[name=access_ip_use]').click()`);
  await page(`$('.sw[name=access_header_use]').click()`);
  await check('their switches show them', await seen(), [true, true, true]);
  const filled = () => page(`['access_ip', 'access_header', 'access_value'].map(n => $('[name=' + n + ']').value)`);
  await check('there is no proxy to suggest', filled, ['', 'Host', new URL(BASE).host]);
  // The same page through one, it says for whom it asks.
  await send('Network.enable');
  await send('Network.setExtraHTTPHeaders', { headers: { 'X-Forwarded-For': '192.0.2.77', Via: '1.1 Caddy/2.10.2' } });
  await open('settings.php');
  await page(`$('.adv summary').click()`);
  await page(`$('.sw[name=access_ip_use]').click()`);
  await page(`$('.sw[name=access_header_use]').click()`);
  await check('the proxy is filled in', filled, [await page(`$('.by-ip .sub').textContent.match(/from ([\\d.]+)\\. /)[1]`), 'Via', '1.1 Caddy/2.10.2']);
  await page(`$('[name=access_ip]').scrollIntoView({ block: 'center' })`);
  await picture('access');
  await type('[name=access_value]', 'elsewhere');
  await next(() => click('Save'));
  await check('a rule that locks us out is refused', async () => (await note()).startsWith('The access rules were not saved'));
  await check('and stays in the form', () => page(`[visible('[name=access_value]'), $('[name=access_value]').value]`), [true, 'elsewhere']);
  await type('[name=access_value]', 'caddy');
  await next(() => click('Save'));
  await check('one that lets us in is saved', () => note(), 'Settings saved');
  await page(`$('.adv summary').click()`);
  await page(`$('.sw[name=access_ip_use]').click()`);
  await page(`$('.sw[name=access_header_use]').click()`);
  await next(() => click('Save'));
  await open('settings.php');
  await check('and off again', () => page(`[$('.sw[name=access_ip_use]').checked, $('.sw[name=access_header_use]').checked]`), [false, false]);
  // The groups are only there for a user of Home Assistant.
  await check('no groups without home assistant', () => page(`$('[name=access_group]')`), null);
  await send('Network.setExtraHTTPHeaders', { headers: { 'X-Forwarded-For': '192.0.2.77',
    'X-Forwarded-Prefix': '/api/hassio_ingress/x', 'X-Remote-User-Groups': 'system-admin' } });
  await open('settings.php');
  await page(`$('.adv summary').click()`);
  const groups = () => page(`['access_value', 'access_group_use', 'access_group'].map(n => visible('[name=' + n + ']:not([type=hidden])'))`);
  await check('they wait for the header rule', groups, [false, false, false]);
  await page(`$('.sw[name=access_header_use]').click()`);
  await check('with it they can be turned on', groups, [false, true, false]);
  await page(`$('.sw[name=access_group_use]').click()`);
  await check('and show who we are', () => page(`[visible('[name=access_group]'), $('[name=access_group]').value, $('.by-group .sub').textContent]`),
    [true, 'system-admin', 'You are in system-admin.']);
  await page(`$('.sw[name=access_ip_use]').click()`);
  await page(`$('[name=access_group]').scrollIntoView({ block: 'end' })`);
  await sleep(300);
  await picture('access-ha');
  await page(`(s => { s.value = 'X-Forwarded-For'; s.dispatchEvent(new Event('change', { bubbles: true })); })($('[name=access_header]'))`);
  await check('another header has none', groups, [true, false, false]);
  await send('Network.setExtraHTTPHeaders', { headers: {} });
}

// A page of the same server around ours that has the colors of Home Assistant.
// Nothing else tells us that we are in there.
async function homeAssistant() {
  const inside = color => page(`(async () => {
    document.documentElement.style.setProperty('--primary-background-color', '${color}');
    const f = document.createElement('iframe');
    f.src = 'settings.php';
    document.body.replaceChildren(f);
    await new Promise(r => f.onload = r);
    const r = f.contentDocument.documentElement;
    return [r.className, getComputedStyle(r).getPropertyValue('--tb-bg').trim(), r.dataset.mode];
  })()`);
  await page(`(async () => {
    const f = new FormData($('#tb_act'));
    f.set('theme', 'auto');
    await fetch('settings.php', { method: 'POST', body: f });
  })()`);
  await open('health.php');
  await check('home assistant around it is followed', () => inside('#102030'), ['in-ha', '#102030', 'dark']);
  await check('any other page is not', async () => (await inside(''))[0], '');
  await open('index.php');
}

// Nothing may jump because of a click, a word typed or a mark shown.
async function still() {
  const remember = () => page(`(() => {
    window.boxes = new Map($$('.bar a, .bar b, .tools > *, thead th, tbody tr, tbody td, .foot, h1, h2, .row1, .head > *')
      .filter(e => e.checkVisibility({ visibilityProperty: true })).map(e => [e, e.getBoundingClientRect()]));
    return window.boxes.size > 0;
  })()`);
  const moved = () => page(`[...window.boxes].filter(([e, was]) => {
      const is = e.getBoundingClientRect();
      return e.checkVisibility({ visibilityProperty: true }) &&
        [is.left - was.left, is.top - was.top, is.width - was.width].some(d => Math.abs(d) > 0.6);
    }).map(([e]) => e.tagName + ' ' + e.textContent.trim().slice(0, 20)).slice(0, 5)`);
  for (const [name, ...s] of [['desktop', 1280, 800], ['phone', 360, 780, 2, true]]) {
    await size(...s);
    await open('index.php');
    await page(`(sessionStorage.clear(), 1)`);
    await open('index.php');
    await check(name + ': numbers line up with and without a dot', () => page(`new Set($$('tbody td:nth-last-child(2) .st')
      .filter(e => e.checkVisibility()).map(e => {
        const r = document.createRange();
        r.selectNodeContents([...e.querySelectorAll('span'), e].find(x => x.checkVisibility()));
        return Math.round(r.getBoundingClientRect().left);
      })).size <= 1`));
    await remember();
    await page(`$('tbody input').click()`);
    await check(name + ': picking a device moves nothing', await moved(), []);
    await page(`$('tbody input').click()`);
    await check(name + ': nor does letting go', await moved(), []);
    await page(`$$('.pick button')[1].click()`);
    await page(`$$('.pick button')[0].click()`);
    await check(name + ': nor does a filter', await moved(), []);
    await page(`$('[data-task=backupall]').classList.add('busy')`);
    await check(name + ': nor does a button at work', await moved(), []);
    await page(`$('.busy').classList.remove('busy')`);
    await page(`($('#tb_act').submit = () => {}, $('tbody [data-task=singlebackup]').click())`);
    await check(name + ': nor does a row at work', await moved(), []);
    if (name === 'desktop') {
      const head = () => page(`$$('thead th').map(t => Math.round(t.getBoundingClientRect().left))`);
      const before = await head();
      await sortBy('Firmware');
      await sortBy('Name');
      await type('#tb_find', 'hall');
      await check('columns stay put while sorting and searching', await head(), before);
      await type('#tb_find', '');
      const tabs = () => page(`$$('.bar a').map(a => Math.round(a.getBoundingClientRect().left))`);
      const here = await tabs();
      await open('settings.php');
      await check('the tabs are in the same place on every page', await tabs(), here);
    }
  }
  await size(1920, 1080);
}

// Nothing may push a page wider than the screen, whatever the font and the
// words. Every machine has other fonts, so the letters get some space between
// them, that is wider than all of the usual ones.
async function languages() {
  const wider = await send('Page.addScriptToEvaluateOnNewDocument', { source: `
    const s = new CSSStyleSheet();
    s.replaceSync('* { letter-spacing: .08em !important; }');
    document.adoptedStyleSheets = [s];` });
  const device = await page(`$('a.dev').getAttribute('href')`);
  const wide = [], english = {};
  for (const lang of ['en', ...LANGUAGES.split(' ')]) {
    await page(`(async () => {
      const f = new FormData($('#tb_act'));
      f.set('language', '${lang.toLowerCase()}');
      f.set('theme', 'auto');
      await fetch('settings.php', { method: 'POST', body: f });
    })()`);
    for (const path of ['index.php', device, 'settings.php'])
      for (const [name, ...s] of [['desktop', 1280, 800], ['tablet', 768, 1024], ['small window', 880, 700], ['phone', 360, 780, 2, true], ['small phone', 320, 640, 2, true]]) {
        await size(...s);
        if (name !== 'small phone')
          await open(path);
        // The toolbar for a selection is there all the time, only not visible.
        const cut = await page(`$$('button.b').filter(b => b.scrollWidth > b.clientWidth + 1).map(b => b.innerText.trim())`);
        if (cut.length) wide.push(`${lang} ${path} ${name} button ${cut}`);
        // innerWidth grows with the page on a phone
        const over = await page(`Math.max(document.documentElement.scrollWidth - ${s[0]},
          ...$$('.box').map(b => b.scrollWidth - b.clientWidth))`);
        if (over > 0) wide.push(`${lang} ${path} ${name} by ${over}`);
        if (name === 'phone') await picture(`${lang}-${path.replace(/\W.*/, '')}`);
      }
    const said = await page(`[document.documentElement.lang, document.dir, $('.head h1').textContent]`);
    if (lang === 'en') english.title = said[2];
    else if (said[0].toLowerCase() !== lang.toLowerCase() || (said[1] === 'rtl') !== (lang === 'he') || said[2] === english.title)
      wide.push(`${lang} is not on: ${said}`);
  }
  await size(1920, 1080);
  await send('Page.removeScriptToEvaluateOnNewDocument', wider);
  await check('every language is on and fits', wide, []);
}

try {
  for (const part of [list, picking, menus, adding, device, settings, methods, access, homeAssistant, still, languages])
    await part();
} catch (e) {
  await check('the test ran to its end: ' + e.message, false);
}
await check('no script error and nothing against the content policy', [...complaints], []);
console.log(failed ? failed + ' failed' : 'all good');
ws.close();
chrome.kill();
process.exit(failed ? 1 : 0);
