'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const U = require('../../plugin/src/usr/local/emhttp/plugins/lifeboat/assets/util.js');

const NOW = 1_800_000_000;

function boot(overrides) {
  return Object.assign({
    history: [],
    lastGoodBackup: null,
    maintenance: {},
    config: { notify: { staleDays: 3 } },
  }, overrides);
}

test('formatBytes uses decimal units', () => {
  assert.equal(U.formatBytes(0), '0 B');
  assert.equal(U.formatBytes(999), '999 B');
  assert.equal(U.formatBytes(1500), '1.5 KB');
  assert.equal(U.formatBytes(39_000_000_000), '39.0 GB');
  assert.equal(U.formatBytes(250_000_000_000), '250 GB');
});

test('formatAgo reads naturally', () => {
  assert.equal(U.formatAgo(null, NOW), 'never');
  assert.equal(U.formatAgo(NOW - 5, NOW), 'just now');
  assert.equal(U.formatAgo(NOW - 60, NOW), '1 minute ago');
  assert.equal(U.formatAgo(NOW - 7200, NOW), '2 hours ago');
  assert.equal(U.formatAgo(NOW - 3 * 86400, NOW), '3 days ago');
});

test('formatDuration', () => {
  assert.equal(U.formatDuration(42), '42 s');
  assert.equal(U.formatDuration(125), '2 min 5 s');
  assert.equal(U.formatDuration(3720), '1 h 2 min');
});

test('health: nothing yet is idle, not an error', () => {
  assert.equal(U.health(boot(), NOW).level, 'idle');
});

test('health: first backup failing is bad', () => {
  const h = U.health(boot({ history: [{ type: 'backup', status: 'failed', message: 'boom' }] }), NOW);
  assert.equal(h.level, 'bad');
  assert.equal(h.detail, 'boom');
});

test('health: recent success is good', () => {
  const h = U.health(boot({ lastGoodBackup: NOW - 3600, history: [{ type: 'backup', status: 'success' }] }), NOW);
  assert.equal(h.level, 'good');
  assert.match(h.detail, /1 hour ago/);
});

test('health: stale backups are bad even if the last run succeeded', () => {
  const h = U.health(boot({ lastGoodBackup: NOW - 5 * 86400, history: [{ type: 'backup', status: 'success' }] }), NOW);
  assert.equal(h.level, 'bad');
  assert.equal(h.title, 'Backups have stopped');
});

test('health: warnings and failed checks are surfaced', () => {
  assert.equal(U.health(boot({ lastGoodBackup: NOW - 60, history: [{ type: 'backup', status: 'warning', message: 'm' }] }), NOW).level, 'warn');
  assert.equal(U.health(boot({ lastGoodBackup: NOW - 60, history: [{ type: 'backup', status: 'success' }], maintenance: { lastCheckOk: false } }), NOW).level, 'bad');
});

test('health: a restore in the history does not hide the backup state', () => {
  const h = U.health(boot({ lastGoodBackup: NOW - 60, history: [{ type: 'restore', status: 'failed' }, { type: 'backup', status: 'success' }] }), NOW);
  assert.equal(h.level, 'good');
});

const inventory = [
  { id: 'flash', type: 'flash', available: true, recommended: true },
  { id: 'vms', type: 'vms', available: false, recommended: true },
  { id: 'container:plex', type: 'container', available: true, recommended: true, dataPaths: ['/mnt/user/appdata/plex'], otherPaths: ['/mnt/user/media'] },
  { id: 'container:tool', type: 'container', available: true, recommended: false, dataPaths: [], otherPaths: [] },
];

test('defaultItems ticks what is recommended and skips what is unavailable', () => {
  const items = U.defaultItems(inventory);
  assert.deepEqual(Object.keys(items), ['flash', 'container:plex', 'container:tool']);
  assert.equal(items['container:plex'].enabled, true);
  assert.deepEqual(items['container:plex'].paths, ['/mnt/user/appdata/plex']);
  assert.equal(items['container:tool'].enabled, false);
});

test('mergeItems keeps the saved choice, adds new containers unticked and keeps removed ones', () => {
  const saved = { flash: { enabled: false }, 'container:old': { enabled: true, paths: ['/mnt/user/appdata/old'] } };
  const merged = U.mergeItems(saved, inventory);
  assert.equal(merged.flash.enabled, false);
  assert.equal(merged['container:plex'].enabled, false);
  assert.equal(merged['container:old'].gone, true);
  assert.equal(merged['container:old'].enabled, true);
});

test('passwordProblem', () => {
  assert.match(U.passwordProblem('short', 'short', 12), /at least 12/);
  assert.match(U.passwordProblem('long enough pw', 'different one!', 12), /do not match/);
  assert.equal(U.passwordProblem('long enough pw', 'long enough pw', 12), '');
});

test('generatePassword is long and built from the given randomness', () => {
  const pw = U.generatePassword([0, 1, 2, 3, 4, 5]);
  assert.equal(pw, 'amber-anchor-beacon-breeze-cedar-1005');
  assert.ok(pw.length >= 12);
});

test('slug avoids ids already in use', () => {
  assert.equal(U.slug('Cloudflare R2', []), 'cloudflare-r2');
  assert.equal(U.slug('Cloudflare R2', ['cloudflare-r2']), 'cloudflare-r2-2');
  assert.equal(U.slug('***', []), 'destination');
});

test('an extra folder is never shown as gone, and gets an id of its own', () => {
  const merged = U.mergeItems({ 'folder:docs': { enabled: true, name: 'docs', paths: ['/mnt/user/docs'] }, 'vm:old': { enabled: true } }, []);
  assert.equal(merged['folder:docs'].gone, false);
  assert.equal(merged['vm:old'].gone, true);

  const first = U.folderItem('/mnt/user/My Documents/', []);
  assert.deepEqual(first, { id: 'folder:my-documents', item: { enabled: true, mode: 'live', name: 'My Documents', paths: ['/mnt/user/My Documents'], excludes: [] } });
  assert.equal(U.folderItem('/mnt/disk2/My Documents', ['folder:my-documents', 'flash']).id, 'folder:my-documents-2');
  assert.match(U.folderItem('/mnt/user/日本語', []).id, /^folder:[a-z0-9-]{1,40}$/);
});

test('a container this server uses for DNS defaults to staying up', () => {
  const items = U.defaultItems([{ id: 'container:dns-filter', type: 'container', available: true, recommended: true, keepRunning: true, dataPaths: ['/mnt/user/appdata/dns-filter'] }]);
  assert.equal(items['container:dns-filter'].mode, 'live');
});

test('usageSeries: totals every destination, carrying one forward when it was not measured', () => {
  assert.deepEqual(U.usageSeries([
    { t: 1, bytes: { a: 100, b: 50 } },
    { t: 2, bytes: { a: 120 } },
    { t: 3, bytes: { b: 80 } },
  ]), [{ t: 1, bytes: 150 }, { t: 2, bytes: 170 }, { t: 3, bytes: 200 }]);
  assert.deepEqual(U.usageSeries(undefined), []);
  const mixed = [{ t: 3, bytes: { a: 30, gone: 500 } }, { t: 1, bytes: { gone: 400 } }, { t: 2, bytes: { a: 20, gone: 450 } }];
  assert.deepEqual(U.usageSeries(mixed, ['a']), [{ t: 2, bytes: 20 }, { t: 3, bytes: 30 }], 'a removed destination is left out, and points are put in order');
});

test('chartLayout: starts at zero, ends on a round figure, and survives one point or none', () => {
  const pad = { left: 10, right: 10, top: 0, bottom: 0 };
  const layout = U.chartLayout([{ t: 0, bytes: 0 }, { t: 50, bytes: 61 }, { t: 100, bytes: 30 }], 120, 100, pad);
  assert.equal(layout.top, 100);
  assert.deepEqual(layout.points.map((p) => [p.x, p.y]), [[10, 100], [60, 39], [110, 70]]);
  assert.deepEqual(layout.ticks.map((t) => [t.value, t.y]), [[0, 100], [50, 50], [100, 0]]);
  assert.equal(U.chartLayout([{ t: 1, bytes: 1900 }], 120, 100, pad).top, 2000);
  assert.equal(U.chartLayout([{ t: 1, bytes: 2000 }], 120, 100, pad).top, 2000);
  assert.equal(U.chartLayout([{ t: 1, bytes: 4.2e10 }], 120, 100, pad).top, 5e10);

  const one = U.chartLayout([{ t: 7, bytes: 5 }], 120, 100, pad);
  assert.equal(one.points[0].x, 60, 'a single point sits in the middle');
  const none = U.chartLayout([], 120, 100, pad);
  assert.deepEqual(none.points, []);
  assert.equal(none.top, 1, 'an empty or all-zero chart still has a scale');
  assert.ok(U.chartLayout([{ t: 1, bytes: 0 }, { t: 2, bytes: 0 }], 120, 100, pad).points.every((p) => Number.isFinite(p.y)));
});

test('itemUsage: size from the newest good backup, new data summed over the backups listed', () => {
  const run = (status, items, type) => ({ type: type || 'backup', status, items });
  const usage = U.itemUsage([
    run('failed', [{ id: 'a', name: 'a', status: 'failed', bytesTotal: 1, bytesAdded: 1 }]),
    run('success', [{ id: 'a', name: 'alpha', status: 'success', bytesTotal: 500, bytesAdded: 10 }, { id: 'b', name: 'beta', status: 'warning', bytesTotal: 900, bytesAdded: 5 },
      { id: 'c', name: 'gone wrong', status: 'failed', bytesTotal: 0, bytesAdded: 0 }]),
    run('success', [], 'restore'),
    run('warning', [{ id: 'a', name: 'alpha', status: 'success', bytesTotal: 400, bytesAdded: 30 }, { id: 'old', name: 'removed since', status: 'success', bytesTotal: 9999, bytesAdded: 9999 }]),
  ]);
  assert.equal(usage.backups, 2);
  assert.deepEqual(usage.rows, [{ id: 'b', name: 'beta', size: 900, added: 5 }, { id: 'a', name: 'alpha', size: 500, added: 40 }]);

  const failedNow = U.itemUsage([
    run('warning', [{ id: 'a', name: 'alpha', status: 'failed', bytesTotal: 0, bytesAdded: 0 }]),
    run('success', [{ id: 'a', name: 'alpha', status: 'success', bytesTotal: 700, bytesAdded: 9 }]),
  ]);
  assert.deepEqual(failedNow.rows, [{ id: 'a', name: 'alpha', size: 700, added: 9 }], 'an item that failed last night keeps the size it had when it last worked');
  assert.deepEqual(U.itemUsage([]), { rows: [], backups: 0 });
  assert.deepEqual(U.itemUsage(undefined), { rows: [], backups: 0 });
});

test('sizeText: says what is known about a folder', () => {
  assert.equal(U.sizeText(undefined), '');
  assert.equal(U.sizeText({ state: 'done', bytes: 2.5e9 }), '2.5 GB');
  assert.equal(U.sizeText({ state: 'done', bytes: 0 }), '0 B');
  assert.equal(U.sizeText({ state: 'waiting', bytes: null }), 'measuring…');
  assert.equal(U.sizeText({ state: 'waiting', bytes: 5e9 }), '5.0 GB', 'an older figure stays while it is measured again');
  assert.match(U.sizeText({ state: 'slow', bytes: null }), /too large/);
  assert.match(U.sizeText({ state: 'missing', bytes: null }), /no longer exists/);
  assert.equal(U.sizeText({ state: 'failed', bytes: null }), 'size unknown');
});
