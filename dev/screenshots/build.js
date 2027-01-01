'use strict';

/*
 * Builds one self-contained page per screen: the real interface (app.css, util.js, app.js)
 * driven by sample data instead of a server. dev/screenshots/render.sh turns them into the
 * pictures in docs/images. Nothing here is real: names, sizes and dates are made up.
 *
 *   node dev/screenshots/build.js <output folder>
 */

const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.join(__dirname, '../..');
const ASSETS = path.join(ROOT, 'plugin/src/usr/local/emhttp/plugins/lifeboat/assets');
const PROVIDERS = path.join(ASSETS, '../providers');
const out = process.argv[2];
if (!out) throw new Error('Usage: node dev/screenshots/build.js <output folder>');

const NOW = Math.floor(Date.UTC(2027, 0, 12, 9, 30) / 1000);
const DAY = 86400;
const providers = fs.readdirSync(PROVIDERS).map((f) => JSON.parse(fs.readFileSync(path.join(PROVIDERS, f), 'utf8'))).sort((a, b) => a.order - b.order);

const container = (name, image, extra) => Object.assign({
  id: 'container:' + name, type: 'container', name, detail: image, available: true, running: true, recommended: true,
  dataPaths: ['/mnt/user/appdata/' + name], otherPaths: [], keepRunning: false, localImage: false, imageSize: 412000000, hasTemplate: true,
}, extra);
const inventory = [
  { id: 'flash', type: 'flash', name: 'Unraid settings (flash drive)', detail: 'Shares, users, network, plugins, Docker templates and your licence key.', available: true, recommended: true },
  { id: 'flash-zip', type: 'flash-zip', name: 'Whole flash drive (ZIP)', detail: 'Everything on the USB stick, including Unraid itself, to make a replacement stick from. About 1 GB the first time, then only what changed.', available: true, recommended: true },
  { id: 'vms', type: 'vms', name: 'Virtual machine definitions', detail: 'The settings of each virtual machine. To include a machine\'s disks, tick the machine itself.', available: true, recommended: true },
  container('dns-filter', 'example/dns-filter:latest', { keepRunning: true, imageSize: 71000000 }),
  container('media-player', 'example/media-player:latest', { otherPaths: ['/mnt/user/media'], imageSize: 893000000 }),
  container('photo-album', 'example/photo-album:latest', { imageSize: 644000000 }),
  container('garden-cam', 'garden-cam:latest', { localImage: true, imageSize: 78500000, hasTemplate: false }),
  container('recipe-book', 'example/recipe-book:latest', { imageSize: 236000000 }),
  { id: 'vm:Linux desktop', type: 'vm', name: 'Linux desktop', detail: 'Virtual machine with one virtual disk. Copied while it keeps running.', available: true, running: true, recommended: false, sizeBytes: 52000000000 },
  { id: 'vm:Test machine', type: 'vm', name: 'Test machine', detail: 'Virtual machine with 2 virtual disks.', available: true, running: false, recommended: false, sizeBytes: 128000000000 },
];
const chosen = {};
inventory.forEach((i) => {
  chosen[i.id] = { enabled: i.id !== 'vm:Test machine', mode: i.keepRunning ? 'live' : 'stop', paths: i.type === 'container' ? i.dataPaths.slice() : [], excludes: [], image: 'auto' };
});
chosen['folder:documents'] = { enabled: true, mode: 'live', name: 'documents', paths: ['/mnt/user/documents'], excludes: [] };

// id, name, size, new data per run
const weights = [
  ['vm:Linux desktop', 'Linux desktop', 52000000000, 310000000], ['container:photo-album', 'photo-album', 18200000000, 96000000],
  ['folder:documents', 'documents', 6400000000, 4100000], ['container:media-player', 'media-player', 3900000000, 21000000],
  ['container:recipe-book', 'recipe-book', 212000000, 900000], ['flash', 'Unraid settings', 96000000, 240000],
  ['container:garden-cam', 'garden-cam', 81000000, 30000], ['container:dns-filter', 'dns-filter', 64000000, 2600000], ['vms', 'Virtual machine definitions', 1400000, 2000],
];
// Six weeks of nightly backups: steady growth, one jump when a machine was added, one dip when old backups were removed.
const usage = Array.from({ length: 42 }, (_, i) => {
  const grown = 21.5e9 + i * 0.22e9 + (i >= 17 ? 33e9 : 0) - (i >= 30 ? 2.6e9 : 0) + Math.sin(i * 1.7) * 0.15e9;
  return { t: NOW - 23400 - (41 - i) * DAY, bytes: { 'cloudflare-r2': Math.round(i === 41 ? 61.3e9 : grown) } };
});

const run = (daysAgo, status, message, extra) => Object.assign({
  id: 'r' + daysAgo, type: 'backup', trigger: 'schedule', status, message, started: NOW - daysAgo * DAY - 23400, finished: NOW - daysAgo * DAY - 23400 + 412,
  bytesAdded: 184000000 + daysAgo * 9100000, items: weights.map((w, n) => ({ id: w[0], name: w[1], status: 'success', message: '', paths: w[0] === 'container:media-player' ? ['/mnt/user/appdata/media-player', '/mnt/user/media'] : [], bytesTotal: w[2], bytesAdded: Math.round(w[3] * (1 + ((daysAgo + n) % 3) / 4)) })), destinations: {},
}, extra);

function boot(overrides) {
  return Object.assign({
    version: '2027.01.10', engineReady: true, hostname: 'tower', minPasswordLength: 12, dockerError: '', providers,
    config: {
      setupComplete: true, password: '', hasPassword: true,
      destinations: [{ id: 'cloudflare-r2', name: 'Cloudflare R2', provider: 'r2', enabled: true,
        settings: { account_id: '', bucket: 'tower-backups', access_key_id: '', secret_access_key: '', prefix: 'lifeboat' }, secretsSet: { secret_access_key: true } }],
      items: chosen,
      schedule: { enabled: true, frequency: 'daily', time: '03:00', weekday: 0 },
      retention: { daily: 7, weekly: 4, monthly: 6 }, limits: { uploadKbps: 0, stopTimeout: 60 },
      notify: { onSuccess: false, onFailure: true, staleDays: 3 }, verify: { checkWeekly: true, testRestoreMonthly: true },
    },
    usage, items: inventory, job: null, nextBackup: NOW + 63000, lastGoodBackup: NOW - 23400,
    history: [
      run(0, 'success', 'Backup finished: 9 items saved.'),
      run(1, 'success', 'Backup finished: 9 items saved.'),
      run(2, 'warning', 'Backup finished with problems: 8 of 9 items saved.', { items: [{ id: 'container:photo-album', name: 'photo-album', status: 'warning', message: 'Some files could not be read: appdata/photo-album/data/photo-album.log: permission denied' }] }),
      run(3, 'success', 'Backup finished: 9 items saved.'),
      run(4, 'success', 'Restore finished: 1 item restored.', { type: 'restore', trigger: 'manual', bytesAdded: 0 }),
    ],
    maintenance: { lastCheck: NOW - 2 * DAY, lastCheckOk: true, lastTestRestore: NOW - 9 * DAY, lastTestRestoreOk: true },
    flashCategories: {
      docker_templates: { label: 'Docker templates', default: true, help: 'Needed to recreate containers.' },
      shares: { label: 'Shares and users', default: true, help: 'Share settings, users and their passwords.' },
      plugins: { label: 'Plugins', default: true, help: 'Installed plugins and their settings.' },
      system: { label: 'Network and system settings', default: false, help: 'Leave off when the new server has different hardware.' },
    },
    update: { current: '2027.01.10', latest: '2027.01.10', available: false, checked: NOW - 5400, ok: true },
  }, overrides);
}

const restoreItems = [
  { id: 'flash', type: 'flash', name: 'Unraid settings', paths: [], presentHere: true, hasTemplate: false },
  { id: 'flash-zip', type: 'flash-zip', name: 'Whole flash drive (ZIP)', paths: [], presentHere: true, hasTemplate: false },
  { id: 'container:media-player', type: 'container', name: 'media-player', paths: ['/mnt/user/appdata/media-player'], presentHere: true, hasTemplate: true },
  { id: 'container:photo-album', type: 'container', name: 'photo-album', paths: ['/mnt/user/appdata/photo-album'], presentHere: false, hasTemplate: true },
  { id: 'container:garden-cam', type: 'container', name: 'garden-cam', paths: ['/mnt/user/appdata/garden-cam'], presentHere: false, hasTemplate: false, hasSettings: true, hasImage: true },
  { id: 'folder:documents', type: 'folder', name: 'documents', paths: ['/mnt/user/documents'], presentHere: true, hasTemplate: false },
  { id: 'vm:Linux desktop', type: 'vm', name: 'Linux desktop', paths: [], presentHere: true, hasTemplate: true },
];

const answers = {
  stats: { bytes: 61300000000, snapshots: 142, monthlyUsd: 0.77 },
  checkUpdate: { update: { current: '2027.01.10', latest: '2027.01.10', available: false, checked: NOW - 5400, ok: true } },
  folderSizes: { sizes: {
    '/mnt/user/appdata/media-player': { state: 'done', bytes: 3900000000 }, '/mnt/user/media': { state: 'done', bytes: 1840000000000 },
    '/mnt/user/appdata/garden-cam': { state: 'done', bytes: 2500000 }, '/mnt/user/documents': { state: 'done', bytes: 6400000000 },
  } },
  runs: { runs: [0, 1, 2, 3, 5, 6, 13].map((d) => ({ snapshot: 'abcdef12' + d, time: NOW - d * DAY - 23400 })) },
  run: { created: '', hostname: 'tower', unraidVersion: '7.2.2', items: restoreItems },
  job: { job: null },
};

/* Each scene: the data the page starts from, then what is clicked or opened before the picture is taken. */
const scenes = {
  // "height" is no longer used: each picture is sized to its page.
  welcome: { height: 520, boot: boot({ config: Object.assign({}, boot().config, { setupComplete: false, hasPassword: false, destinations: [], items: {} }), history: [], lastGoodBackup: null, nextBackup: null }) },
  wizard: { height: 760, boot: boot({ config: Object.assign({}, boot().config, { setupComplete: false, hasPassword: false, destinations: [], items: {} }), history: [], lastGoodBackup: null, nextBackup: null }),
    steps: [['click', 'Get started']] },
  dashboard: { height: 900, boot: boot({ update: { current: '2027.01.10', latest: '2027.01.12', available: true, checked: NOW, ok: true } }),
    answers: { checkUpdate: { update: { current: '2027.01.10', latest: '2027.01.12', available: true, checked: NOW, ok: true } } } },
  running: { height: 640, boot: boot({ job: { type: 'backup', status: 'running', step: 'Backing up Linux desktop', percent: 37, started: NOW - 754, itemIndex: 8, itemCount: 9,
    bytesDone: 19240000000, bytesTotal: 52000000000, log: ['Stopping media-player', 'Starting media-player', 'Saving the image of garden-cam', 'Linux desktop: taking a snapshot so the machine keeps running'] } }),
    answers: { job: null }, steps: [['click', 'Show details']] },
  choose: { height: 1180, boot: boot(), steps: [['click', 'Settings'], ['open', 'garden-cam'], ['open', 'media-player']] },
  restore: { height: 900, boot: boot(), steps: [['click', 'Restore']] },
};

const css = fs.readFileSync(path.join(ASSETS, 'app.css'), 'utf8');
const util = fs.readFileSync(path.join(ASSETS, 'util.js'), 'utf8');
const app = fs.readFileSync(path.join(ASSETS, 'app.js'), 'utf8');
const safe = (code) => code.replace(/<\/script/g, '<\\/script');

fs.mkdirSync(out, { recursive: true });
Object.keys(scenes).forEach((name) => {
  const scene = scenes[name];
  const data = Object.assign({}, answers, scene.answers, { bootstrap: scene.boot });
  if (name === 'running') data.job = { job: scene.boot.job };
  const page = `<!doctype html><html><head><meta charset="utf-8"><title>${name}</title>
<style>
  /* A plain dark page standing in for the Unraid web UI around the plugin. */
  html { background: #1c1b1b; scrollbar-width: none; }
  html::-webkit-scrollbar { display: none; }
  body { margin: 0; padding: 26px 34px; background: #1c1b1b; color: #f2f2f2; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
  .frame-title { font-size: 13px; letter-spacing: .08em; text-transform: uppercase; opacity: .55; margin: 0 0 18px; padding-bottom: 10px; border-bottom: 1px solid rgba(128,128,128,.28); }
${css}
</style></head><body>
<p class="frame-title">Settings &nbsp;›&nbsp; Lifeboat</p>
<div id="lifeboat-app" data-csrf="sample" data-api="/sample"></div>
<script>
  const DATA = ${safe(JSON.stringify(data))};
  const STEPS = ${JSON.stringify(scene.steps || [])};
  // The page believes it is this moment, so "3 hours ago" and "next backup" read sensibly whenever it is drawn.
  const realNow = Date.now.bind(Date); const OFFSET = ${NOW} * 1000 - realNow();
  Date.now = () => realNow() + OFFSET;
  window.fetch = async (url, options) => {
    const action = new URLSearchParams(options.body.toString()).get('action');
    return { json: async () => (action in DATA ? { ok: true, data: DATA[action] } : { ok: false, error: 'Not part of this sample.' }) };
  };
</script>
<script>${safe(util)}</script>
<script>${safe(app)}</script>
<script>
  const wait = (ms) => new Promise((r) => setTimeout(r, ms));
  (async () => {
    await wait(300);
    for (const [what, label] of STEPS) {
      if (what === 'click') {
        const hits = Array.from(document.querySelectorAll('button')).filter((b) => b.textContent.trim() === label);
        if (hits.length === 0) { document.title = 'MISSING ' + label; return; }
        hits[hits.length - 1].click();
      } else {
        const row = Array.from(document.querySelectorAll('.lb-item')).find((r) => r.querySelector('strong') && r.querySelector('strong').firstChild.textContent === label);
        const details = row && row.querySelector('details');
        if (!details) { document.title = 'MISSING ' + label; return; }
        details.open = true;
      }
      await wait(300);
    }
    document.title = 'READY';
  })();
</script></body></html>`;
  fs.writeFileSync(path.join(out, name + '.html'), page);
  fs.writeFileSync(path.join(out, name + '.height'), String(scene.height));
});
console.log('Built ' + Object.keys(scenes).length + ' pages in ' + out);
