'use strict';

/* Drives the real UI code in a simulated browser against a fake API. */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const ASSETS = path.join(__dirname, '../../plugin/src/usr/local/emhttp/plugins/lifeboat/assets');
const PROVIDERS = path.join(ASSETS, '../providers');

function providers() {
  return fs.readdirSync(PROVIDERS).map((f) => JSON.parse(fs.readFileSync(path.join(PROVIDERS, f), 'utf8'))).sort((a, b) => a.order - b.order);
}

function bootData(overrides) {
  return Object.assign({
    version: 'test', engineReady: true, hostname: 'tower', minPasswordLength: 12, dockerError: '',
    providers: providers(),
    config: {
      setupComplete: false, password: '', hasPassword: false, destinations: [], items: {},
      schedule: { enabled: true, frequency: 'daily', time: '03:00', weekday: 0 },
      retention: { daily: 7, weekly: 4, monthly: 6 }, limits: { uploadKbps: 0, stopTimeout: 60 },
      notify: { onSuccess: false, onFailure: true, staleDays: 3 }, verify: { checkWeekly: true, testRestoreMonthly: true },
    },
    items: [
      { id: 'flash', type: 'flash', name: 'Unraid settings (flash drive)', detail: 'd', available: true, recommended: true },
      { id: 'container:plex', type: 'container', name: 'plex', detail: 'img', available: true, running: true, recommended: true,
        dataPaths: ['/mnt/user/appdata/plex'], otherPaths: ['/mnt/user/media'] },
    ],
    job: null, history: [], nextBackup: null, lastGoodBackup: null, maintenance: {},
    flashCategories: { docker_templates: { label: 'Docker templates', default: true, help: 'h' }, system: { label: 'Network and system settings', default: false, help: 'h' } },
  }, overrides);
}

function configured() {
  const boot = bootData();
  boot.config.setupComplete = true;
  boot.config.hasPassword = true;
  boot.config.destinations = [{ id: 'cloudflare-r2', name: 'Cloudflare R2', provider: 'r2', enabled: true,
    settings: { account_id: 'acc', bucket: 'b', access_key_id: 'k', secret_access_key: '', prefix: 'lifeboat' }, secretsSet: { secret_access_key: true } }];
  boot.config.items = { flash: { enabled: true, mode: 'stop', paths: [], excludes: [] } };
  return boot;
}

/** Starts the app with handlers: { action: (payload) => data }. Returns helpers. */
async function start(handlers) {
  const dom = new JSDOM('<!doctype html><body><div id="lifeboat-app" data-csrf="tok" data-api="/api"></div></body>', { runScripts: 'outside-only', pretendToBeVisual: true });
  const { window } = dom;
  const calls = [];
  window.fetch = async (url, options) => {
    const params = new URLSearchParams(options.body.toString());
    const action = params.get('action');
    const payload = JSON.parse(params.get('payload'));
    assert.equal(params.get('csrf_token'), 'tok', 'every request carries the CSRF token');
    calls.push({ action, payload });
    try {
      if (!handlers[action]) throw new Error('unexpected action ' + action);
      const data = await handlers[action](payload);
      return { json: async () => ({ ok: true, data }) };
    } catch (e) {
      return { json: async () => ({ ok: false, error: e.message }) };
    }
  };
  window.eval(fs.readFileSync(path.join(ASSETS, 'util.js'), 'utf8'));
  window.eval(fs.readFileSync(path.join(ASSETS, 'app.js'), 'utf8'));
  const settle = () => new Promise((resolve) => setTimeout(resolve, 15));
  await settle();
  const root = window.document.getElementById('lifeboat-app');
  const text = () => window.document.body.textContent;
  const click = async (label) => {
    const buttons = Array.from(window.document.querySelectorAll('button')).filter((b) => b.textContent.trim() === label);
    assert.ok(buttons.length > 0, 'button "' + label + '" exists. Page says: ' + text().slice(0, 300));
    buttons[buttons.length - 1].click();
    await settle();
  };
  const type = (selector, value) => {
    const node = root.querySelector(selector);
    assert.ok(node, 'field ' + selector + ' exists');
    node.value = value;
    node.dispatchEvent(new window.Event('input', { bubbles: true }));
  };
  return { window, root, calls, click, type, text, settle, close: () => window.close() };
}

test('first visit offers setup or restore', async () => {
  const app = await start({ bootstrap: () => bootData() });
  assert.match(app.text(), /Welcome to Lifeboat/);
  assert.match(app.text(), /Set up backups/);
  assert.match(app.text(), /Restore from a backup/);
  app.close();
});

test('a missing engine is reported', async () => {
  const app = await start({ bootstrap: () => bootData({ engineReady: false }) });
  assert.match(app.text(), /backup engine is missing/);
  app.close();
});

test('a failed load can be retried', async () => {
  let attempts = 0;
  const app = await start({ bootstrap: () => { attempts++; if (attempts === 1) throw new Error('nope'); return bootData(); } });
  assert.match(app.text(), /could not load/);
  await app.click('Try again');
  assert.match(app.text(), /Welcome to Lifeboat/);
  app.close();
});

test('the wizard walks through setup and saves a complete configuration', async () => {
  let saved = null;
  let boot = bootData();
  const app = await start({
    bootstrap: () => boot,
    testDestination: (p) => { assert.equal(p.destination.provider, 'r2'); return { ok: true, hasBackups: false, message: 'Connected. There are no backups here yet.' }; },
    saveConfig: (p) => { saved = p.config; boot = configured(); return { config: boot.config, nextBackup: null }; },
  });
  await app.click('Get started');
  await app.click('Continue');
  assert.match(app.text(), /Where should backups go/, 'cannot continue before choosing and testing a destination');

  app.root.querySelectorAll('.lb-provider')[0].click();
  await app.settle();
  assert.match(app.root.querySelector('.lb-provider-on').textContent, /Cloudflare R2/);
  const inputs = app.root.querySelectorAll('.lb-form input');
  ['acc', 'bucket', 'key', 'secret'].forEach((v, i) => { inputs[i].value = v; inputs[i].dispatchEvent(new app.window.Event('input', { bubbles: true })); });
  await app.click('Test connection');
  assert.match(app.text(), /Connected\. There are no backups here yet/);
  await app.click('Continue');

  assert.match(app.text(), /What should be backed up/);
  assert.match(app.text(), /2 items selected/);
  await app.click('Continue');
  assert.match(app.text(), /When should backups run/);
  await app.click('Continue');

  await app.click('Finish setup');
  assert.match(app.text(), /Use at least 12 characters/);
  app.type('#lb-pw', 'correct horse battery');
  app.type('#lb-pw2', 'correct horse battery');
  await app.click('Finish setup');
  assert.match(app.text(), /Confirm that you have saved the password/);
  assert.equal(saved, null, 'nothing is saved until the password is confirmed as stored');
  app.root.querySelector('.lb-form input[type=checkbox]').click();
  await app.click('Finish setup');

  assert.equal(saved.setupComplete, true);
  assert.equal(saved.password, 'correct horse battery');
  assert.deepEqual(saved.destinations[0].settings, { account_id: 'acc', bucket: 'bucket', access_key_id: 'key', secret_access_key: 'secret' });
  assert.equal(saved.destinations[0].id, 'cloudflare-r2');
  assert.deepEqual(saved.items['container:plex'].paths, ['/mnt/user/appdata/plex']);
  assert.match(app.text(), /Recovery kit/);
  app.close();
});

test('a failed connection test is shown and blocks the wizard', async () => {
  const app = await start({ bootstrap: () => bootData(), testDestination: () => { throw new Error('The storage provider rejected the access keys.'); } });
  await app.click('Get started');
  app.root.querySelectorAll('.lb-provider')[0].click();
  await app.settle();
  await app.click('Test connection');
  assert.match(app.text(), /rejected the access keys/);
  await app.click('Continue');
  assert.match(app.text(), /Where should backups go/);
  app.close();
});

test('the dashboard shows health and starts a backup', async () => {
  const boot = configured();
  boot.lastGoodBackup = Math.floor(Date.now() / 1000) - 7200;
  boot.history = [{ id: 'b1', type: 'backup', trigger: 'schedule', status: 'success', message: 'Backup finished: 1 item saved.', started: boot.lastGoodBackup - 30, finished: boot.lastGoodBackup, items: [], destinations: {}, bytesAdded: 1500 }];
  const app = await start({
    bootstrap: () => boot,
    stats: () => ({ bytes: 39e9, snapshots: 4, monthlyUsd: 0.44 }),
    runBackup: () => ({ started: true }),
    job: () => ({ job: { type: 'backup', status: 'running', step: 'Backing up plex', percent: 42, started: Math.floor(Date.now() / 1000), log: [], itemIndex: 1, itemCount: 2, bytesDone: 1, bytesTotal: 2 } }),
  });
  assert.match(app.text(), /Protected/);
  assert.match(app.text(), /2 hours ago/);
  assert.match(app.text(), /39\.0 GB/);
  assert.match(app.text(), /\$0\.44 a month/);
  await app.click('Back up now');
  assert.ok(app.calls.some((c) => c.action === 'runBackup'));
  assert.match(app.text(), /Backup in progress/);
  assert.equal(app.root.querySelector('button.lb-btn-primary').disabled, true, 'cannot start a second backup');
  app.close();
});

test('restore lists a backup and asks before replacing data', async () => {
  let request = null;
  const app = await start({
    bootstrap: () => configured(),
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    runs: (p) => { assert.equal(p.destinationId, 'cloudflare-r2'); return { runs: [{ snapshot: 'abcdef1234', time: 1800000000 }] }; },
    run: () => ({ created: '', hostname: 'tower', unraidVersion: '7.2.2', items: [
      { id: 'flash', type: 'flash', name: 'Unraid settings', paths: [], presentHere: true, hasTemplate: false },
      { id: 'container:plex', type: 'container', name: 'plex', paths: ['/mnt/user/appdata/plex'], presentHere: false, hasTemplate: true }] }),
    restore: (p) => { request = p; return { started: true }; },
    job: () => ({ job: null }),
  });
  await app.click('Restore');
  await app.settle();
  assert.match(app.text(), /Made on tower, Unraid 7\.2\.2/);
  assert.match(app.text(), /recreated from its template/);
  await app.click('Restore selected');
  assert.equal(request, null, 'nothing ticked, nothing restored');

  const boxes = app.root.querySelectorAll('.lb-items .lb-item > label.lb-check input');
  boxes[1].click();
  await app.click('Restore selected');
  assert.match(app.window.document.querySelector('.lb-dialog').textContent, /Restore 1 item\?/);
  await app.click('Cancel');
  assert.equal(request, null, 'cancelling the confirmation restores nothing');

  await app.click('Restore selected');
  const confirm = Array.from(app.window.document.querySelectorAll('.lb-dialog button')).find((b) => b.textContent === 'Restore');
  confirm.click();
  await app.settle();
  assert.deepEqual(request.items, ['container:plex']);
  assert.equal(request.snapshot, 'abcdef1234');
  assert.equal(request.keepPrevious, true);
  assert.equal(request.adoptConfig, false);
  assert.deepEqual(request.flashCategories, ['docker_templates']);
  app.close();
});

test('the flash drive ZIP is downloaded after a warning, and never restored', async () => {
  let request = null;
  const app = await start({
    bootstrap: () => configured(),
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    runs: () => ({ runs: [{ snapshot: 'abcdef1234', time: 1800000000 }] }),
    run: () => ({ created: '', hostname: 'tower', unraidVersion: '7.2.2', items: [
      { id: 'flash', type: 'flash', name: 'Unraid settings', paths: [], presentHere: true, hasTemplate: false },
      { id: 'flash-zip', type: 'flash-zip', name: 'Whole flash drive (ZIP)', paths: [], presentHere: true, hasTemplate: false }] }),
    restore: (p) => { request = p; return { started: true }; },
    job: () => ({ job: null }),
  });
  const sent = [];
  app.window.HTMLFormElement.prototype.submit = function () {
    sent.push({ action: this.action, method: this.method, fields: Object.fromEntries(Array.from(this.elements).map((i) => [i.name, i.value])) });
  };
  const dialogButton = (label) => Array.from(app.window.document.querySelectorAll('.lb-dialog button')).find((b) => b.textContent === label);
  await app.click('Restore');
  await app.settle();

  await app.click('Download flash backup');
  const warning = app.window.document.querySelector('.lb-dialog').textContent;
  assert.match(warning, /changed any drives/);
  assert.match(warning, /parity slot will be erased/);
  assert.match(warning, /Keep the file private/);
  dialogButton('Cancel').click();
  await app.settle();
  assert.equal(sent.length, 0, 'nothing is sent until it is confirmed');

  await app.click('Download flash backup');
  dialogButton('Download').click();
  await app.settle();
  assert.equal(sent.length, 1);
  assert.equal(sent[0].method, 'post');
  assert.match(sent[0].action, /download\.php$/);
  assert.equal(sent[0].fields.csrf_token, 'tok');
  assert.deepEqual(JSON.parse(sent[0].fields.payload), { snapshot: 'abcdef1234', destinationId: 'cloudflare-r2' });
  assert.equal(app.window.document.querySelector('form'), null, 'the form does not stay on the page');

  await app.click('Select all');
  await app.click('Restore selected');
  dialogButton('Restore').click();
  await app.settle();
  assert.deepEqual(request.items, ['flash'], 'selecting everything leaves the ZIP out');
  app.close();
});

test('disaster restore connects with typed details and selects everything', async () => {
  let request = null;
  const app = await start({
    bootstrap: () => bootData(),
    runs: (p) => { assert.equal(p.password, 'the old password'); assert.equal(p.destination.provider, 'r2'); return { runs: [{ snapshot: 'abcdef1234', time: 1800000000 }] }; },
    run: () => ({ created: '', hostname: 'old-tower', unraidVersion: '7.2.2', items: [
      { id: 'flash', type: 'flash', name: 'Unraid settings', paths: [], presentHere: true, hasTemplate: false },
      { id: 'flash-zip', type: 'flash-zip', name: 'Whole flash drive (ZIP)', paths: [], presentHere: true, hasTemplate: false },
      { id: 'container:plex', type: 'container', name: 'plex', paths: [], presentHere: false, hasTemplate: true }] }),
    restore: (p) => { request = p; return { started: true }; },
    job: () => ({ job: { type: 'restore', status: 'running', step: 'Restoring plex', percent: 10, started: 1, log: [], itemIndex: 1, itemCount: 2, bytesDone: 0, bytesTotal: 0 } }),
  });
  await app.click('Restore');
  app.root.querySelectorAll('.lb-provider')[0].click();
  await app.settle();
  const pw = Array.from(app.root.querySelectorAll('input[type=password]')).pop();
  pw.value = 'the old password';
  pw.dispatchEvent(new app.window.Event('input', { bubbles: true }));
  await app.click('Find my backups');
  assert.match(app.text(), /Made on old-tower/);
  await app.click('Restore everything selected');
  Array.from(app.window.document.querySelectorAll('.lb-dialog button')).find((b) => b.textContent === 'Restore').click();
  await app.settle();
  assert.deepEqual(request.items, ['flash', 'container:plex']);
  assert.equal(request.adoptConfig, true);
  assert.equal(request.keepPrevious, false);
  assert.equal(request.password, 'the old password');
  assert.match(app.text(), /Restore in progress/);
  app.close();
});

test('settings save without sending redacted placeholders as new secrets', async () => {
  let saved = null;
  const boot = configured();
  const app = await start({
    bootstrap: () => boot,
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    saveConfig: (p) => { saved = p.config; return { config: boot.config, nextBackup: 1800000000 }; },
  });
  await app.click('Settings');
  assert.match(app.text(), /How long to keep backups/);
  assert.match(app.text(), /plex/, 'containers added since setup are listed');
  await app.click('Save changes');
  assert.equal(saved.destinations[0].settings.secret_access_key, '', 'blank means keep the stored secret');
  assert.equal(saved.destinations[0].secretsSet, undefined);
  assert.equal(saved.hasPassword, undefined);
  assert.equal(saved.items['container:plex'].enabled, false, 'new containers are not silently added to the backup');
  assert.match(app.text(), /Settings saved/);
  app.close();
});

test('the recovery kit is fetched only on request and shows the password', async () => {
  const app = await start({
    bootstrap: () => configured(),
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    recoveryKit: () => ({ hostname: 'tower', created: 1800000000, version: '1', password: 'correct horse battery',
      destinations: [{ name: 'Cloudflare R2', provider: 'Cloudflare R2', fields: [{ label: 'Bucket name', value: 'b' }], notes: 'HOW TO <b>RESTORE</b>' }] }),
  });
  await app.click('Recovery kit');
  assert.ok(!app.calls.some((c) => c.action === 'recoveryKit'));
  assert.doesNotMatch(app.text(), /correct horse battery/);
  await app.click('Show recovery kit');
  assert.match(app.text(), /correct horse battery/);
  assert.match(app.text(), /How to restore everything/);
  assert.equal(app.root.querySelector('.lb-notes').textContent, 'HOW TO <b>RESTORE</b>');
  app.close();
});

test('text from the server is never treated as HTML', async () => {
  const boot = configured();
  boot.history = [{ id: 'x', type: 'backup', status: 'failed', message: '<img src=x onerror=alert(1)>', started: 1, finished: 2, items: [], destinations: {} }];
  const app = await start({ bootstrap: () => boot, stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }) });
  assert.equal(app.root.querySelector('img'), null);
  assert.match(app.text(), /<img src=x/);
  app.close();
});

test('editing a destination after testing it requires a new test', async () => {
  const app = await start({ bootstrap: () => bootData(), testDestination: () => ({ ok: true, hasBackups: false, message: 'Connected.' }) });
  await app.click('Get started');
  app.root.querySelectorAll('.lb-provider')[0].click();
  await app.settle();
  await app.click('Test connection');
  assert.match(app.text(), /Connected\./);
  const bucket = app.root.querySelectorAll('.lb-form input')[1];
  bucket.value = 'another-bucket';
  bucket.dispatchEvent(new app.window.Event('input', { bubbles: true }));
  assert.match(app.text(), /Test the connection again/);
  await app.click('Continue');
  assert.match(app.text(), /Where should backups go/, 'an untested destination cannot be carried forward');
  app.close();
});

test('a refused password at the end of setup is shown and nothing is lost', async () => {
  const app = await start({
    bootstrap: () => bootData(),
    testDestination: () => ({ ok: true, hasBackups: true, message: 'Connected. This destination already holds backups.' }),
    saveConfig: () => { throw new Error('Cloudflare R2 already holds backups made with a different password.'); },
  });
  await app.click('Get started');
  app.root.querySelectorAll('.lb-provider')[0].click();
  await app.settle();
  await app.click('Test connection');
  assert.match(app.text(), /a different one will be refused/);
  await app.click('Continue');
  await app.click('Continue');
  await app.click('Continue');
  app.type('#lb-pw', 'correct horse battery');
  app.type('#lb-pw2', 'correct horse battery');
  app.root.querySelector('.lb-form input[type=checkbox]').click();
  await app.click('Finish setup');
  assert.match(app.text(), /made with a different password/);
  assert.match(app.text(), /Choose an encryption password/, 'still on the password step');
  app.close();
});

test('damaged settings are reported instead of offering a fresh setup', async () => {
  const app = await start({ bootstrap: () => bootData({ configUnreadable: true }) });
  assert.match(app.text(), /saved settings cannot be read/);
  assert.doesNotMatch(app.text(), /Get started/);
  app.close();
});

test('a failed list of backups can be retried', async () => {
  let attempts = 0;
  const app = await start({
    bootstrap: () => configured(),
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: null }),
    runs: () => { attempts++; if (attempts === 1) throw new Error('Could not reach the storage provider.'); return { runs: [] }; },
  });
  await app.click('Restore');
  await app.settle();
  assert.match(app.text(), /Could not reach the storage provider/);
  await app.click('Try again');
  await app.settle();
  assert.match(app.text(), /no backups at this destination yet/);
  app.close();
});

test('the size of a destination is asked for once, not on every redraw', async () => {
  const app = await start({ bootstrap: () => configured(), stats: () => new Promise(() => {}) });
  await app.click('Settings');
  await app.click('Dashboard');
  await app.click('Settings');
  await app.click('Dashboard');
  assert.equal(app.calls.filter((c) => c.action === 'stats').length, 1);
  app.close();
});

test('a failed disaster restore offers another go instead of a dead end', async () => {
  let job = { type: 'restore', status: 'running', step: 'Restoring', percent: 10, started: 1, log: [], itemIndex: 1, itemCount: 1, bytesDone: 0, bytesTotal: 0 };
  const app = await start({
    bootstrap: () => bootData({ job }),
    runs: () => ({ runs: [{ snapshot: 'abcdef1234', time: 1800000000 }] }),
    run: () => ({ created: '', hostname: 'old', unraidVersion: '7', items: [{ id: 'flash', type: 'flash', name: 'Unraid settings', paths: [], presentHere: true, hasTemplate: false }] }),
    restore: () => ({ started: true }),
    job: () => ({ job }),
  });
  job = null;
  await app.click('Restore');
  app.root.querySelectorAll('.lb-provider')[0].click();
  await app.settle();
  await app.click('Find my backups');
  await app.click('Restore everything selected');
  Array.from(app.window.document.querySelectorAll('.lb-dialog button')).find((b) => b.textContent === 'Restore').click();
  await app.settle();
  job = { type: 'restore', status: 'failed', step: 'The destination did not respond in time.', percent: 100, started: 1, finished: 2, log: [], itemIndex: 0, itemCount: 1, bytesDone: 0, bytesTotal: 0 };
  await new Promise((resolve) => setTimeout(resolve, 1700));
  assert.match(app.text(), /The restore did not finish/);
  await app.click('Try again');
  assert.match(app.text(), /Connect to your backups/);
  app.close();
});

test('the confirmation dialog keeps the keyboard inside and gives focus back', async () => {
  const app = await start({
    bootstrap: () => configured(),
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: null }),
    runs: () => ({ runs: [{ snapshot: 'abcdef1234', time: 1800000000 }] }),
    run: () => ({ created: '', hostname: 't', unraidVersion: '7', items: [{ id: 'flash', type: 'flash', name: 'Unraid settings', paths: [], presentHere: true, hasTemplate: false }] }),
  });
  await app.click('Restore');
  await app.settle();
  app.root.querySelector('.lb-items .lb-item > label.lb-check input').click();
  const trigger = Array.from(app.root.querySelectorAll('button')).find((b) => b.textContent === 'Restore selected');
  trigger.focus();
  trigger.click();
  await app.settle();
  const doc = app.window.document;
  const buttons = doc.querySelectorAll('.lb-dialog button');
  assert.equal(doc.activeElement, buttons[0], 'focus starts on Cancel, the safe choice');
  buttons[buttons.length - 1].focus();
  doc.querySelector('.lb-overlay').dispatchEvent(new app.window.KeyboardEvent('keydown', { key: 'Tab', bubbles: true }));
  assert.equal(doc.activeElement, buttons[0], 'Tab wraps round inside the dialog');
  doc.querySelector('.lb-overlay').dispatchEvent(new app.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
  await app.settle();
  assert.equal(doc.querySelector('.lb-dialog'), null);
  app.close();
});

test('a virtual machine shows its size, and a folder can be added and removed', async () => {
  const boot = configured();
  boot.items.push({ id: 'vm:linux-vm', type: 'vm', name: 'linux-vm', detail: 'Virtual machine with one virtual disk. Copied while it keeps running.', available: true, running: true, recommended: false, sizeBytes: 44600000000 });
  let saved = null;
  const tree = {
    '': { path: '/mnt', parent: null, selectable: false, folders: ['user'] },
    '/mnt/user': { path: '/mnt/user', parent: '/mnt', selectable: false, folders: ['<b>docs'] },
    '/mnt/user/<b>docs': { path: '/mnt/user/<b>docs', parent: '/mnt/user', selectable: true, folders: [] },
  };
  const app = await start({
    bootstrap: () => boot,
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    browse: (p) => { if (!tree[p.path]) throw new Error('That folder cannot be opened.'); return tree[p.path]; },
    saveConfig: (p) => { saved = p.config; return { config: Object.assign({}, boot.config, { items: p.config.items }), nextBackup: null }; },
  });
  await app.click('Settings');
  assert.match(app.text(), /linux-vm.*running.*44\.6 GB on disk/);

  await app.click('+ Add a folder');
  const dialog = () => app.window.document.querySelector('.lb-dialog');
  const choose = () => Array.from(dialog().querySelectorAll('button')).find((b) => b.textContent === 'Back up this folder');
  assert.equal(choose().disabled, true, 'the top of the shares cannot be chosen');
  await app.click('user');
  assert.equal(choose().disabled, true, 'a whole pool cannot be chosen');
  await app.click('<b>docs');
  assert.equal(dialog().querySelector('b'), null, 'folder names are shown as text');
  assert.equal(choose().disabled, false);
  choose().click();
  await app.settle();
  assert.equal(dialog(), null);
  assert.match(app.text(), /Folder \/mnt\/user\/<b>docs/);

  await app.click('Save changes');
  const folderIds = Object.keys(saved.items).filter((id) => id.indexOf('folder:') === 0);
  assert.equal(folderIds.length, 1);
  assert.deepEqual(saved.items[folderIds[0]], { enabled: true, mode: 'live', name: '<b>docs', paths: ['/mnt/user/<b>docs'], excludes: [] });
  assert.equal(saved.items['vm:linux-vm'].enabled, false, 'a machine is only backed up once it is ticked');

  await app.click('Settings');
  await app.click('Remove');
  await app.click('Save changes');
  assert.deepEqual(Object.keys(saved.items).filter((id) => id.indexOf('folder:') === 0), []);
  app.close();
});

test('the folder chooser can be cancelled and reports a folder it cannot open', async () => {
  const app = await start({
    bootstrap: () => configured(),
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    browse: (p) => { if (p.path) throw new Error('That folder cannot be opened.'); return { path: '/mnt', parent: null, selectable: false, folders: ['gone'] }; },
  });
  await app.click('Settings');
  Array.from(app.window.document.querySelectorAll('button')).find((b) => b.textContent === '+ Add a folder').focus();
  await app.click('+ Add a folder');
  await app.click('gone');
  assert.match(app.window.document.querySelector('.lb-dialog').textContent, /cannot be opened/);
  await app.click('Cancel');
  assert.equal(app.window.document.querySelector('.lb-dialog'), null);
  assert.doesNotMatch(app.text(), /Folder \/mnt/);
  assert.equal(app.window.document.activeElement.textContent, '+ Add a folder', 'the keyboard goes back to where it was');
  app.close();
});

test('restore explains what happens to a machine and a folder', async () => {
  const app = await start({
    bootstrap: () => configured(),
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    runs: () => ({ runs: [{ snapshot: 'abcdef1234', time: 1800000000 }] }),
    run: () => ({ created: '', hostname: 'tower', unraidVersion: '7.2.2', items: [
      { id: 'vm:linux-vm', type: 'vm', name: 'linux-vm', paths: ['/mnt/disk1/domains/linux/d.qcow2'], presentHere: true, hasTemplate: true },
      { id: 'vm:lost', type: 'vm', name: 'lost', paths: [], presentHere: false, hasTemplate: true },
      { id: 'folder:docs', type: 'folder', name: 'docs', paths: ['/mnt/user/docs'], presentHere: false, hasTemplate: false }] }),
  });
  await app.click('Restore');
  await app.settle();
  assert.match(app.text(), /shut down, its disks are replaced/);
  assert.match(app.text(), /its disks are restored and the machine is registered again/);
  assert.match(app.text(), /The folder is created again: \/mnt\/user\/docs/);
  app.close();
});

test('a newer version is offered with one button, and the page reloads once it is installed', async () => {
  const boot = configured();
  boot.version = '2026.12.28c';
  let version = '2026.12.28c';
  let updates = 0;
  const app = await start({
    bootstrap: () => Object.assign({}, boot, { version }),
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    checkUpdate: () => ({ update: { current: '2026.12.28c', latest: '2027.01.05', available: true, checked: 1 } }),
    update: () => { updates++; version = '2027.01.05'; return { started: true }; },
  });
  await app.settle();
  assert.match(app.text(), /Lifeboat 2027\.01\.05 is available\. You have 2026\.12\.28c\./);
  await app.click('Update now');
  assert.equal(updates, 1);
  assert.match(app.text(), /Updating Lifeboat/);
  assert.doesNotMatch(app.text(), /Update now/, 'it cannot be pressed twice');
  app.close();
});

test('no banner when up to date or when the check fails', async () => {
  const app = await start({
    bootstrap: () => configured(),
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    checkUpdate: () => { throw new Error('offline'); },
  });
  await app.settle();
  assert.doesNotMatch(app.text(), /is available/);
  assert.doesNotMatch(app.text(), /offline/);
  app.close();
});

test('an image that exists only here is saved by default, and a public one can be ticked', async () => {
  const boot = configured();
  boot.items.push({ id: 'container:cam', type: 'container', name: 'cam', detail: 'cam:latest', available: true, running: true, recommended: true,
    dataPaths: ['/mnt/user/appdata/cam'], otherPaths: [], localImage: true, imageSize: 78500000 });
  boot.config.items['container:cam'] = { enabled: true, mode: 'stop', paths: ['/mnt/user/appdata/cam'], excludes: [], image: 'auto' };
  boot.config.items['container:plex'] = { enabled: true, mode: 'stop', paths: ['/mnt/user/appdata/plex'], excludes: [], image: 'auto' };
  let saved = null;
  const app = await start({
    bootstrap: () => boot,
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    saveConfig: (p) => { saved = p.config; return { config: Object.assign({}, boot.config, { items: p.config.items }), nextBackup: null }; },
  });
  await app.click('Settings');
  const boxes = () => Array.from(app.window.document.querySelectorAll('label')).filter((l) => /Save its image too/.test(l.textContent)).map((l) => l.querySelector('input'));
  const summaries = () => Array.from(app.window.document.querySelectorAll('.lb-folders summary')).map((s) => s.textContent);
  assert.equal(boxes().length, 2);
  const cam = boxes().find((b) => /78\.5 MB/.test(b.closest('label').textContent));
  const plex = boxes().find((b) => b !== cam);
  assert.equal(cam.checked, true, 'an image found nowhere else is saved without asking');
  assert.equal(plex.checked, false, 'an image that can be downloaded again is not');
  assert.match(app.text(), /exists only on this server/);
  assert.ok(summaries().includes('1 folder selected, and its image'));

  plex.click();
  await app.settle();
  await app.click('Save changes');
  assert.equal(saved.items['container:plex'].image, 'always');
  assert.equal(saved.items['container:cam'].image, 'auto', 'left alone, it follows whether the image is local');

  await app.click('Settings');
  boxes().find((b) => !/78\.5 MB/.test(b.closest('label').textContent)).click();
  await app.settle();
  await app.click('Save changes');
  assert.equal(saved.items['container:plex'].image, 'auto', 'unticked again, the choice goes back to Lifeboat rather than being pinned to never');
  app.close();
});

test('the dashboard charts storage over time and lists what takes the space', async () => {
  const boot = configured();
  boot.usage = [{ t: 1799000000, bytes: { 'cloudflare-r2': 40e9, 'removed-since': 900e9 } }, { t: 1799086400, bytes: { 'cloudflare-r2': 42e9 } }, { t: 1799172800, bytes: { 'cloudflare-r2': 61.3e9 } }];
  boot.history = [{ id: 'r1', type: 'backup', trigger: 'schedule', status: 'success', message: 'ok', started: 1799172000, finished: 1799172800, bytesAdded: 5,
    items: [{ id: 'container:plex', name: 'plex', status: 'success', message: '', bytesTotal: 2.5e9, bytesAdded: 3e6 },
      { id: 'vm:<b>VM', name: '<b>VM', status: 'success', message: '', bytesTotal: 52e9, bytesAdded: 1.2e9 }] }];
  const app = await start({ bootstrap: () => boot, stats: () => ({ bytes: 61.3e9, snapshots: 3, monthlyUsd: 0.95 }), checkUpdate: () => ({ update: {} }) });
  const doc = app.window.document;
  const chart = doc.querySelector('svg.lb-chart');
  assert.ok(chart, 'there is a chart');
  assert.match(chart.getAttribute('aria-label'), /Now 61\.3 GB/);
  assert.ok(doc.querySelector('.lb-chart-line').getAttribute('d').split('L').length === 3, 'one line through the three points');
  assert.match(app.text(), /100 GB/, 'the scale ends on a round figure');
  const rows = Array.from(doc.querySelectorAll('.lb-usage tbody tr')).map((r) => Array.from(r.children).map((c) => c.textContent));
  assert.deepEqual(rows, [['<b>VM', '', '52.0 GB', '1.2 GB'], ['plex', '', '2.5 GB', '3.0 MB']]);
  assert.equal(doc.querySelector('.lb-usage b'), null, 'names are shown as text');
  assert.deepEqual(Array.from(doc.querySelectorAll('.lb-usage thead th')).map((h) => h.textContent), ['Item', '', 'Full size', 'Sent to storage']);
  const help = doc.querySelector('.lb-usage').previousElementSibling;
  assert.match(help.textContent, /Full size is what a restore would bring back.*the total from the last 1 backup, after compression/, 'the columns are explained before the table');
  assert.equal(doc.querySelectorAll('.lb-folders table tbody tr').length, 3, 'the same figures can be read as a table');

  chart.parentNode.dispatchEvent(new app.window.MouseEvent('mousemove', { clientX: 0 }));
  assert.equal(doc.querySelector('.lb-chart-tip').hidden, false);
  assert.match(doc.querySelector('.lb-chart-tip').textContent, /40\.0 GB/);
  chart.parentNode.dispatchEvent(new app.window.MouseEvent('mouseleave'));
  assert.equal(doc.querySelector('.lb-chart-tip').hidden, true);
  app.close();
});

test('no storage card before the first backup, and a note instead of a line after only one', async () => {
  const empty = await start({ bootstrap: () => configured(), stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }), checkUpdate: () => ({ update: {} }) });
  assert.doesNotMatch(empty.text(), /What takes the space|What your backups take up/);
  assert.equal(empty.window.document.querySelector('svg.lb-chart'), null);
  empty.close();

  const boot = configured();
  boot.usage = [{ t: 1799000000, bytes: { 'cloudflare-r2': 5e9 } }];
  const one = await start({ bootstrap: () => boot, stats: () => ({ bytes: 5e9, snapshots: 1, monthlyUsd: 0 }), checkUpdate: () => ({ update: {} }) });
  assert.match(one.text(), /appears once there is more than one backup/);
  assert.equal(one.window.document.querySelector('.lb-chart-line'), null);
  assert.ok(one.window.document.querySelector('circle.lb-chart-dot'));
  one.close();
});

test('settings show the version and can check for updates by hand', async () => {
  const boot = configured();
  boot.version = '2026.12.28e';
  boot.update = { current: '2026.12.28e', latest: '2026.12.28e', available: false, checked: Math.floor(Date.now() / 1000) - 7200, ok: true };
  let answer = { current: '2026.12.28e', latest: '2026.12.28e', available: false, checked: Math.floor(Date.now() / 1000), ok: true };
  const forced = [];
  const app = await start({
    bootstrap: () => boot,
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    checkUpdate: (p) => { forced.push(!!p.force); return { update: answer }; },
  });
  await app.click('Settings');
  assert.match(app.text(), /Lifeboat 2026\.12\.28e/);
  assert.match(app.text(), /This is the latest version\. Checked/);
  await app.click('Check for updates');
  assert.equal(forced[forced.length - 1], true, 'a check by hand does not use the remembered answer');
  assert.equal(app.window.document.activeElement.textContent, 'Check for updates');
  assert.match(app.text(), /You have the latest version\./);

  answer = Object.assign({}, answer, { ok: false });
  await app.click('Check for updates');
  assert.match(app.text(), /did not get an answer/);

  answer = { current: '2026.12.28e', latest: '2027.01.05', available: true, checked: 1, ok: true };
  await app.click('Check for updates');
  assert.match(app.text(), /Lifeboat 2027\.01\.05 is available\. You have 2026\.12\.28e\./, 'the banner appears');
  assert.match(app.text(), /Use the Update now button at the top/);
  assert.equal(app.window.document.activeElement.textContent, 'Check for updates', 'the keyboard stays on the button although a banner appeared above it');
  app.close();
});

test('folder sizes are asked for when a container is opened, and fill in when measured', async () => {
  const boot = configured();
  const plex = boot.items.find((i) => i.id === 'container:plex');
  plex.dataPaths = ['/mnt/user/appdata/plex'];
  plex.otherPaths = ['/mnt/user/<i>media'];
  boot.config.items['container:plex'] = { enabled: true, mode: 'stop', paths: ['/mnt/user/appdata/plex'], excludes: [], image: 'auto' };
  boot.config.items['folder:docs'] = { enabled: true, mode: 'live', name: 'docs', paths: ['/mnt/user/docs'], excludes: [] };
  let round = 0;
  const app = await start({
    bootstrap: () => boot,
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    checkUpdate: () => ({ update: {} }),
    folderSizes: (p) => {
      round++;
      const sizes = {};
      p.paths.forEach((path) => {
        if (path === '/mnt/user/docs') sizes[path] = { state: 'done', bytes: 6.4e9 };
        else if (path === '/mnt/user/<i>media') sizes[path] = round < 3 ? { state: 'waiting', bytes: null } : { state: 'done', bytes: 812e9 };
        else sizes[path] = { state: 'done', bytes: 3.9e9 };
      });
      return { sizes };
    },
  });
  await app.click('Settings');
  await app.settle();
  const asked = () => app.calls.filter((c) => c.action === 'folderSizes');
  assert.deepEqual(asked().map((c) => c.payload.paths), [['/mnt/user/docs']], 'only the extra folder is measured up front, not every container');
  assert.match(app.text(), /Folder \/mnt\/user\/docs · 6\.4 GB/);

  const details = Array.from(app.window.document.querySelectorAll('details.lb-folders')).find((d) => /appdata\/plex/.test(d.textContent));
  details.open = true;
  details.dispatchEvent(new app.window.Event('toggle'));
  assert.match(details.textContent, /appdata\/plex · measuring…/, 'something is shown at once');
  await app.settle();
  assert.match(details.textContent, /\/mnt\/user\/appdata\/plex · 3\.9 GB/);
  assert.match(details.textContent, /media · measuring…/);
  assert.equal(details.querySelector('i'), null, 'folder names are shown as text');
  assert.deepEqual(asked()[1].payload.paths, ['/mnt/user/appdata/plex', '/mnt/user/<i>media']);

  await new Promise((resolve) => setTimeout(resolve, 3200));
  assert.match(details.textContent, /media · 812 GB/, 'asked again until the slow folder is measured');
  assert.deepEqual(asked()[2].payload.paths, ['/mnt/user/<i>media'], 'only what is still being measured is asked for again');
  const count = asked().length;
  await new Promise((resolve) => setTimeout(resolve, 3200));
  assert.equal(asked().length, count, 'and then it stops asking');
  app.close();
});

test('folder sizes that cannot be fetched say so quietly', async () => {
  const boot = configured();
  boot.config.items['folder:docs'] = { enabled: true, mode: 'live', name: 'docs', paths: ['/mnt/user/docs'], excludes: [] };
  const app = await start({ bootstrap: () => boot, stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }), checkUpdate: () => ({ update: {} }) });
  await app.click('Settings');
  assert.match(app.text(), /Folder \/mnt\/user\/docs · size unknown/);
  assert.equal(app.window.document.querySelector('.lb-toast-error, .lb-toast.lb-bad'), null, 'no error is raised for a missing size');
  app.close();
});

test('redrawing the list while sizes are being fetched does not start a second round of asking', async () => {
  const boot = configured();
  boot.config.items['folder:docs'] = { enabled: true, mode: 'live', name: 'docs', paths: ['/mnt/user/docs'], excludes: [] };
  let release;
  let answers = 0;
  const app = await start({
    bootstrap: () => boot,
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    checkUpdate: () => ({ update: {} }),
    folderSizes: () => new Promise((resolve) => { release = () => { answers++; resolve({ sizes: answers === 1 ? {} : { '/mnt/user/docs': { state: 'done', bytes: 1e9 } } }); }; }),
  });
  await app.click('Settings');
  await app.settle();
  const asked = () => app.calls.filter((c) => c.action === 'folderSizes').length;
  assert.equal(asked(), 1);
  // Redrawn twice while the answer is still on its way.
  await app.click('Dashboard');
  await app.click('Settings');
  await app.settle();
  assert.equal(asked(), 1, 'still one request');
  release();
  await app.settle();
  assert.match(app.text(), /docs · size unknown/, 'a folder the server says nothing about');

  // Shown again: tried again, since the first failure may have been passing.
  await app.click('Dashboard');
  await app.click('Settings');
  await app.settle();
  assert.equal(asked(), 2);
  release();
  await app.settle();
  assert.match(app.text(), /docs · 1\.0 GB/);
  app.close();
});

test('a folder that is no longer backed up can be removed from existing backups, after a warning', async () => {
  const boot = configured();
  const plex = boot.items.find((i) => i.id === 'container:plex');
  plex.dataPaths = ['/mnt/user/appdata/plex', '/mnt/user/appdata/plex-media'];
  plex.otherPaths = ['/mnt/user/media'];
  boot.config.items['container:plex'] = { enabled: true, mode: 'stop', paths: ['/mnt/user/appdata/plex'], excludes: [], image: 'auto' };
  boot.history = [{ id: 'r1', type: 'backup', trigger: 'schedule', status: 'success', message: 'ok', started: 1, finished: 2,
    items: [{ id: 'container:plex', name: 'plex', status: 'success', message: '', paths: ['/mnt/user/appdata/plex', '/mnt/user/appdata/plex-media'] }] }];
  const sent = [];
  const app = await start({
    bootstrap: () => boot,
    stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }),
    checkUpdate: () => ({ update: {} }),
    folderSizes: () => ({ sizes: {} }),
    job: () => ({ job: { type: 'purge', status: 'running', step: 'Removing it from backup 1 of 1 in Cloudflare R2', percent: 0, started: 1, log: [], itemIndex: 1, itemCount: 1, bytesDone: 0, bytesTotal: 0 } }),
    purgeFolder: (p) => { sent.push(p); return { started: true }; },
  });
  await app.click('Settings');
  const offers = () => Array.from(app.window.document.querySelectorAll('.lb-purge'));
  assert.equal(offers().length, 1, 'offered only for the folder that is unticked and was backed up: not the ticked one, not one never backed up');
  assert.match(offers()[0].previousSibling.textContent, /plex-media/);

  await app.click('Remove from existing backups');
  const dialog = app.window.document.querySelector('.lb-dialog');
  assert.match(dialog.textContent, /\/mnt\/user\/appdata\/plex-media/);
  assert.match(dialog.textContent, /cannot be undone/);
  await app.click('Cancel');
  assert.deepEqual(sent, [], 'cancelling removes nothing');

  await app.click('Remove from existing backups');
  await app.click('Remove from backups');
  assert.deepEqual(sent, [{ itemId: 'container:plex', path: '/mnt/user/appdata/plex-media' }]);
  assert.match(app.text(), /Removal from backups in progress/, 'the dashboard shows the job');
  assert.match(app.text(), /Removing from backups…/);
  app.close();
});

test('history names a removal for what it was', async () => {
  const boot = configured();
  boot.history = [{ id: 'p1', type: 'purge', trigger: 'manual', status: 'success', message: '/mnt/user/appdata/plex-media was removed from 3 backups.', started: 1799000000, finished: 1799000100, items: [] }];
  const app = await start({ bootstrap: () => boot, stats: () => ({ bytes: 0, snapshots: 0, monthlyUsd: 0 }), checkUpdate: () => ({ update: {} }) });
  assert.match(app.text(), /Removal from backups/);
  assert.match(app.text(), /was removed from 3 backups/);
  app.close();
});
