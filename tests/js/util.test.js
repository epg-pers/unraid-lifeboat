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
  const items = U.defaultItems([{ id: 'container:adguard', type: 'container', available: true, recommended: true, keepRunning: true, dataPaths: ['/mnt/user/appdata/adguard'] }]);
  assert.equal(items['container:adguard'].mode, 'live');
});
