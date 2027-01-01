/* Lifeboat web UI. Plain JavaScript, no build step. All text is inserted with textContent. */
(function () {
  'use strict';

  const U = LifeboatUtil;
  const root = document.getElementById('lifeboat-app');
  if (!root) return;

  const CSRF = root.dataset.csrf || '';
  const API = root.dataset.api || '/plugins/lifeboat/api.php';
  const DOWNLOAD = root.dataset.download || '/plugins/lifeboat/download.php';
  const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  const S = { boot: null, tab: 'dashboard', mode: 'main', wizard: null, restore: null, settings: null, stats: {}, statsPending: {}, statsRound: 0, sizes: {}, sizeWanted: {}, sizeLoop: false, sizeRounds: 0, updateAsked: false, updating: '', screen: '', kit: null, showLog: false, polling: null, loadError: '' };

  // ---------- plumbing ----------

  async function api(action, payload) {
    const body = new URLSearchParams({ csrf_token: CSRF, action: action, payload: JSON.stringify(payload || {}) });
    let json;
    try {
      const res = await fetch(API, { method: 'POST', body: body, credentials: 'same-origin' });
      json = await res.json();
    } catch (e) {
      throw new Error('The server did not answer properly. Reload the page and try again.', { cause: e });
    }
    if (!json.ok) throw new Error(json.error || 'Something went wrong.');
    return json.data;
  }

  /** Has the browser save a file the server sends. A form, because the file is too big to hold in the page. */
  function download(payload) {
    const form = el('form', { method: 'post', action: DOWNLOAD, target: '_blank', style: 'display:none' },
      el('input', { type: 'hidden', name: 'csrf_token', value: CSRF }),
      el('input', { type: 'hidden', name: 'payload', value: JSON.stringify(payload) }));
    document.body.appendChild(form);
    form.submit();
    form.remove();
  }

  function el(tag, props) {
    const node = document.createElement(tag);
    Object.keys(props || {}).forEach(function (key) {
      const value = props[key];
      if (key === 'class') node.className = value;
      else if (key === 'text') node.textContent = value;
      else if (key.slice(0, 2) === 'on') node.addEventListener(key.slice(2), value);
      else if (key === 'value') node.value = value;
      else if (key === 'checked' || key === 'disabled' || key === 'selected') node[key] = !!value;
      else if (value !== false && value !== null && value !== undefined) node.setAttribute(key, value === true ? '' : value);
    });
    for (let i = 2; i < arguments.length; i++) append(node, arguments[i]);
    return node;
  }

  function append(node, child) {
    if (child === null || child === undefined || child === false) return;
    if (Array.isArray(child)) child.forEach(function (c) { append(node, c); });
    else node.appendChild(child.nodeType ? child : document.createTextNode(String(child)));
  }

  function now() {
    return Math.floor(Date.now() / 1000);
  }

  /** Like el(), for the parts of a drawing. */
  function svg(tag, attrs) {
    const node = document.createElementNS('http://www.w3.org/2000/svg', tag);
    Object.keys(attrs || {}).forEach(function (key) {
      if (key === 'text') node.textContent = attrs[key]; else node.setAttribute(key, attrs[key]);
    });
    for (let i = 2; i < arguments.length; i++) append(node, arguments[i]);
    return node;
  }

  // ---------- folder sizes ----------

  /** A place where a folder's size appears once it is known. */
  function sizeTag(path) {
    const text = U.sizeText(S.sizes[path]);
    return el('span', { class: 'lb-size', 'data-lb-size': path, text: text ? ' · ' + text : '' });
  }

  function showSizes() {
    Array.prototype.forEach.call(root.querySelectorAll('[data-lb-size]'), function (node) {
      const text = U.sizeText(S.sizes[node.getAttribute('data-lb-size')]);
      node.textContent = text ? ' · ' + text : '';
    });
  }

  /**
   * Asks how big some folders are. The server measures in the background, so this asks
   * again every few seconds until none is still being measured. Never an error to the
   * person: a size is a convenience.
   */
  function askSizes(paths) {
    paths.forEach(function (p) {
      // A folder whose size could not be had is tried again when it is next shown.
      if (!S.sizes[p] || (S.sizes[p].state === 'failed' && !S.sizeWanted[p])) {
        S.sizes[p] = { state: 'waiting', bytes: null };
        S.sizeWanted[p] = true;
        S.sizeRounds = 0;
      }
    });
    showSizes();
    // One loop at a time, including while a request is on its way.
    if (S.sizeLoop || Object.keys(S.sizeWanted).length === 0) return;
    S.sizeLoop = true;
    const giveUp = function (list) { list.forEach(function (p) { S.sizes[p] = { state: 'failed', bytes: null }; delete S.sizeWanted[p]; }); };
    const round = async function () {
      const wanted = Object.keys(S.sizeWanted);
      try {
        const sizes = (await api('folderSizes', { paths: wanted })).sizes || {};
        wanted.forEach(function (p) {
          S.sizes[p] = sizes[p] || { state: 'failed', bytes: null };
          if (S.sizes[p].state !== 'waiting') delete S.sizeWanted[p];
        });
      } catch {
        giveUp(wanted);
      }
      S.sizeRounds++;
      // After twenty minutes, stop rather than leave "measuring" on the page for good.
      if (S.sizeRounds >= 400) giveUp(Object.keys(S.sizeWanted));
      showSizes();
      if (Object.keys(S.sizeWanted).length > 0) setTimeout(round, 3000); else S.sizeLoop = false;
    };
    setTimeout(round, 0);
  }

  /** What a job is called: [as a title, while it runs, its progress bar]. */
  function jobWords(type) {
    if (type === 'restore') return ['Restore', 'Restoring', 'Restore progress'];
    if (type === 'purge') return ['Removal from backups', 'Removing from backups', 'Removal progress'];
    return ['Backup', 'Backing up', 'Backup progress'];
  }

  /**
   * Offered for a folder that is no longer backed up but is still in backups made earlier.
   */
  function purgeLink(itemId, name, path) {
    const saved = (S.boot.config.items || {})[itemId];
    const stored = (S.boot.history || []).some(function (run) {
      return run.type === 'backup' && (run.items || []).some(function (i) { return i.id === itemId && (i.paths || []).indexOf(path) !== -1; });
    });
    if (!S.boot.config.setupComplete || !saved || saved.paths.indexOf(path) !== -1 || !stored) return null;
    const busy = S.boot.job && S.boot.job.status === 'running';
    return el('p', { class: 'lb-purge' },
      el('span', { class: 'lb-help', text: 'Still in backups made earlier. ' }),
      button('Remove from existing backups', async function () {
        const ok = await confirmDialog('Remove this folder from existing backups?', [
          el('p', {}, el('strong', { text: path })),
          el('p', { text: 'Every backup made so far loses its copy of this folder, and the space it takes is freed. This cannot be undone.' }),
          el('p', { class: 'lb-help', text: 'The other folders of ' + name + ' and everything else in your backups stay as they are.' })],
        'Remove from backups', true);
        if (!ok) return;
        await api('purgeFolder', { itemId: itemId, path: path });
        S.boot.job = { type: 'purge', status: 'running', step: 'Starting', percent: 0, started: now(), log: [], itemIndex: 0, itemCount: 0, bytesDone: 0, bytesTotal: 0 };
        S.tab = 'dashboard';
        startPolling();
        render();
      }, 'secondary', { disabled: busy }));
  }

  function day(unix) {
    return new Date(unix * 1000).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
  }

  function when(unix) {
    return new Date(unix * 1000).toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
  }

  function toast(message, kind) {
    let host = document.getElementById('lb-toasts');
    if (!host) {
      host = el('div', { id: 'lb-toasts', class: 'lb-toasts', role: 'status', 'aria-live': 'polite' });
      document.body.appendChild(host);
    }
    const node = el('div', { class: 'lb-toast lb-toast-' + (kind || 'info'), text: message });
    host.appendChild(node);
    setTimeout(function () { node.remove(); }, kind === 'error' ? 9000 : 4500);
  }

  function button(label, onClick, kind, extra) {
    const props = Object.assign({ type: 'button', class: 'lb-btn lb-btn-' + (kind || 'secondary') }, extra || {});
    const node = el('button', props, label);
    node.addEventListener('click', async function () {
      if (node.disabled) return;
      node.disabled = true;
      node.classList.add('lb-busy');
      try {
        await onClick(node);
      } catch (e) {
        toast(e.message, 'error');
      } finally {
        node.disabled = false;
        node.classList.remove('lb-busy');
      }
    });
    return node;
  }

  function confirmDialog(title, body, confirmLabel, danger) {
    return new Promise(function (resolve) {
      const opener = document.activeElement;
      const close = function (answer) {
        overlay.remove();
        if (opener && document.contains(opener)) opener.focus();
        resolve(answer);
      };
      const overlay = el('div', { class: 'lb-overlay', role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
        el('div', { class: 'lb-dialog' },
          el('h3', { text: title }),
          el('div', { class: 'lb-dialog-body' }, body),
          el('div', { class: 'lb-actions' },
            el('button', { type: 'button', class: 'lb-btn lb-btn-secondary', onclick: function () { close(false); } }, 'Cancel'),
            el('button', { type: 'button', class: 'lb-btn ' + (danger ? 'lb-btn-danger' : 'lb-btn-primary'), onclick: function () { close(true); } }, confirmLabel))));
      trapKeys(overlay, function () { close(false); });
      document.body.appendChild(overlay);
      overlay.querySelector('.lb-btn-secondary').focus();
    });
  }

  /** Escape closes the dialog, and Tab stays inside it while it is open. */
  function trapKeys(overlay, onEscape) {
    overlay.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') onEscape();
      if (e.key !== 'Tab') return;
      const stops = Array.prototype.filter.call(overlay.querySelectorAll('button'), function (b) { return !b.disabled; });
      const first = stops[0];
      const last = stops[stops.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
  }

  /**
   * Lets the user walk the server's shares and pick one folder.
   * Resolves to the chosen path, or null when cancelled.
   */
  function folderDialog() {
    return new Promise(function (resolve) {
      const opener = document.activeElement;
      const close = function (answer) {
        overlay.remove();
        if (opener && document.contains(opener)) opener.focus();
        resolve(answer);
      };
      const where = el('p', { class: 'lb-browse-path', 'aria-live': 'polite' });
      const list = el('div', { class: 'lb-browse' });
      const status = el('p', { class: 'lb-help', role: 'status' });
      const cancel = el('button', { type: 'button', class: 'lb-btn lb-btn-secondary', onclick: function () { close(null); } }, 'Cancel');
      const choose = el('button', { type: 'button', class: 'lb-btn lb-btn-primary', disabled: true }, 'Back up this folder');
      let current = null;
      let asked = 0;
      choose.addEventListener('click', function () { if (current && current.selectable && !choose.disabled) close(current.path); });
      const row = function (label, path) {
        return el('button', { type: 'button', class: 'lb-browse-row', onclick: function () { open(path); } }, label);
      };
      const open = async function (path) {
        // Only the newest request counts, and nothing can be chosen while it is on its way.
        const mine = ++asked;
        status.textContent = 'Opening…';
        choose.disabled = true;
        let answer;
        try {
          answer = await api('browse', { path: path });
        } catch (e) {
          if (mine !== asked) return;
          status.textContent = e.message;
          choose.disabled = !(current && current.selectable);
          return;
        }
        if (mine !== asked) return;
        current = answer;
        where.textContent = current.path;
        choose.disabled = !current.selectable;
        status.textContent = current.selectable ? (current.folders.length === 0 ? 'No folders inside this one.' : '') : 'Open a share or pool, then choose a folder inside it.';
        list.replaceChildren();
        if (current.parent) list.appendChild(row('↑ Up one level', current.parent));
        current.folders.forEach(function (name) { list.appendChild(row(name, current.path + '/' + name)); });
        const first = list.querySelector('button');
        (first || cancel).focus();
      };
      const overlay = el('div', { class: 'lb-overlay', role: 'dialog', 'aria-modal': 'true', 'aria-label': 'Choose a folder to back up' },
        el('div', { class: 'lb-dialog' },
          el('h3', { text: 'Choose a folder to back up' }), where, list, status,
          el('div', { class: 'lb-actions' }, cancel, choose)));
      trapKeys(overlay, function () { close(null); });
      document.body.appendChild(overlay);
      cancel.focus();
      open('');
    });
  }

  function field(label, control, help) {
    return el('label', { class: 'lb-field' }, el('span', { class: 'lb-label', text: label }), control, help ? el('span', { class: 'lb-help', text: help }) : null);
  }

  function input(obj, key, props) {
    return el('input', Object.assign({ class: 'lb-input', type: 'text', value: obj[key] === undefined ? '' : obj[key],
      oninput: function (e) { obj[key] = e.target.type === 'number' ? Number(e.target.value) : e.target.value; } }, props || {}));
  }

  function check(obj, key, label, help, onChange) {
    return el('label', { class: 'lb-check' },
      el('input', { type: 'checkbox', checked: !!obj[key], onchange: function (e) { obj[key] = e.target.checked; if (onChange) onChange(); } }),
      el('span', {}, el('span', { text: label }), help ? el('span', { class: 'lb-help', text: help }) : null));
  }

  function select(obj, key, options, onChange) {
    return el('select', { class: 'lb-input', onchange: function (e) { obj[key] = e.target.value; if (onChange) onChange(); } },
      options.map(function (o) { return el('option', { value: o[0], selected: String(obj[key]) === String(o[0]) }, o[1]); }));
  }

  function card(title, children, extraClass) {
    return el('section', { class: 'lb-card ' + (extraClass || '') }, title ? el('h3', { text: title }) : null, children);
  }

  function pill(status) {
    const labels = { success: 'OK', warning: 'Problems', failed: 'Failed', cancelled: 'Cancelled', running: 'Running' };
    return el('span', { class: 'lb-pill lb-pill-' + status, text: labels[status] || status });
  }

  // ---------- loading and polling ----------

  async function load() {
    try {
      S.boot = await api('bootstrap');
      S.loadError = '';
      const finishingRestore = S.mode === 'disaster' && S.restore && S.restore.started;
      if (!finishingRestore) S.mode = S.boot.config.setupComplete ? 'main' : (S.mode === 'main' ? 'welcome' : S.mode);
      if (S.boot.job && S.boot.job.status === 'running') startPolling();
      if (!S.updateAsked) {
        // Once per visit, in the background: the page never waits for the internet.
        S.updateAsked = true;
        api('checkUpdate').then(function (data) {
          const changed = S.boot && data.update.available !== (S.boot.update || {}).available;
          if (S.boot) S.boot.update = data.update;
          if (changed && !S.updating) render();
        }, function () { /* offline: nothing to show */ });
      }
    } catch (e) {
      S.loadError = e.message;
    }
    render();
  }

  function startPolling() {
    if (S.polling) return;
    S.polling = setInterval(async function () {
      try {
        const data = await api('job');
        const wasRunning = S.boot.job && S.boot.job.status === 'running';
        S.boot.job = data.job;
        if (!data.job || data.job.status !== 'running') {
          clearInterval(S.polling);
          S.polling = null;
          if (wasRunning) {
            S.stats = {};
            S.statsPending = {};
            S.statsRound++;
            if (S.restore && !S.restore.disaster) S.restore = null;
            await load();
            return;
          }
        }
        updateJobViews();
      } catch {
        /* A missed poll is harmless; the next one will catch up. */
      }
    }, 1500);
  }

  function updateJobViews() {
    const slot = document.getElementById('lb-job-slot');
    if (slot) slot.replaceChildren(jobCard() || '');
    const chip = document.getElementById('lb-job-chip');
    if (chip) chip.replaceWith(jobChip());
  }

  // ---------- shell ----------

  const FOCUSABLE = 'button, input, select, textarea, summary';

  function render() {
    // The page is rebuilt on every change, so remember which control had the keyboard.
    // Only when the same screen is being redrawn: on a new screen the same position is an unrelated control.
    const screen = [S.mode, S.tab, S.wizard ? S.wizard.step : '', S.settings ? S.settings.destinations.length : ''].join('/');
    const before = screen === S.screen ? Array.prototype.indexOf.call(root.querySelectorAll(FOCUSABLE), document.activeElement) : -1;
    const tag = before === -1 ? '' : document.activeElement.tagName;
    S.screen = screen;
    draw();
    if (before !== -1) {
      const again = root.querySelectorAll(FOCUSABLE)[before];
      if (again && again.tagName === tag) again.focus();
    }
  }

  function draw() {
    root.replaceChildren();
    if (S.loadError) {
      root.appendChild(card('Lifeboat could not load', [el('p', { text: S.loadError }), button('Try again', load, 'primary')]));
      return;
    }
    if (!S.boot) {
      root.appendChild(el('div', { class: 'lb-loading', text: 'Loading…' }));
      return;
    }
    if (S.boot.configUnreadable) {
      root.appendChild(card('Lifeboat\'s saved settings cannot be read', [
        el('p', { text: 'The settings file on the flash drive is damaged. Nothing has been changed. Your backups are safe in your storage.' }),
        el('p', { text: 'Restore /boot/config/plugins/lifeboat/config.json from a flash backup. If you have none, delete that file and choose "Restore from a backup" with your recovery kit.' }),
        button('Try again', load, 'primary')]));
      return;
    }
    if (!S.boot.engineReady) {
      root.appendChild(el('div', { class: 'lb-banner lb-banner-bad', text: 'The backup engine is missing. Remove and reinstall the Lifeboat plugin to fix this.' }));
    }
    const banner = updateBanner();
    if (banner) root.appendChild(banner);
    if (S.mode === 'welcome') root.appendChild(viewWelcome());
    else if (S.mode === 'wizard') root.appendChild(viewWizard());
    else if (S.mode === 'disaster') root.appendChild(viewDisaster());
    else root.appendChild(viewMain());
  }

  function updateBanner() {
    const u = S.boot.update;
    if (S.updating) {
      return el('div', { class: 'lb-banner lb-banner-info', role: 'status', text: S.updating });
    }
    if (!u || !u.available) return null;
    const busy = S.boot.job && S.boot.job.status === 'running';
    return el('div', { class: 'lb-banner lb-banner-info lb-row' },
      el('span', { text: 'Lifeboat ' + u.latest + ' is available. You have ' + u.current + '.' + (busy ? ' Update once the current job has finished.' : '') }),
      el('span', { class: 'lb-spacer' }),
      button('Update now', async function () {
        await api('update');
        S.updating = 'Updating Lifeboat… this takes about a minute. Your settings and backups are not touched.';
        render();
        waitForUpdate(u.current, 60);
      }, 'primary', { disabled: busy }));
  }

  /** Polls until the server answers with a different version, then starts afresh. */
  function waitForUpdate(from, triesLeft) {
    setTimeout(async function () {
      let version = from;
      try {
        version = (await api('bootstrap')).version;
      } catch {
        /* The plugin is being replaced: no answer is expected for a moment. */
      }
      if (version !== from) {
        window.location.reload();
      } else if (triesLeft > 0) {
        waitForUpdate(from, triesLeft - 1);
      } else {
        S.updating = '';
        toast('The update did not finish. Try again from the Plugins page.', 'error');
        render();
      }
    }, 3000);
  }

  function jobChip() {
    const job = S.boot.job;
    if (!job || job.status !== 'running') return el('span', { id: 'lb-job-chip' });
    return el('span', { id: 'lb-job-chip', class: 'lb-chip' }, jobWords(job.type)[1] + '… ' + Math.round(job.percent) + '%');
  }

  function viewMain() {
    const tabs = [['dashboard', 'Dashboard'], ['restore', 'Restore'], ['settings', 'Settings'], ['kit', 'Recovery kit']];
    const nav = el('nav', { class: 'lb-tabs', role: 'tablist' }, tabs.map(function (t) {
      return el('button', { type: 'button', role: 'tab', 'aria-selected': S.tab === t[0] ? 'true' : 'false',
        class: 'lb-tab' + (S.tab === t[0] ? ' lb-tab-on' : ''), onclick: function () {
          // Always list backups afresh: one may have finished since the last look.
          if (t[0] === 'restore' && S.tab !== 'restore') S.restore = null;
          S.tab = t[0];
          render();
        } }, t[1]);
    }), jobChip());
    const view = { dashboard: viewDashboard, restore: viewRestoreTab, settings: viewSettings, kit: viewKit }[S.tab]();
    return el('div', { class: 'lb-wrap' }, nav, view);
  }

  // ---------- welcome ----------

  function viewWelcome() {
    const choice = function (title, text, label, onClick, kind) {
      return el('div', { class: 'lb-choice' }, el('h3', { text: title }), el('p', { text: text }), button(label, onClick, kind));
    };
    return el('div', { class: 'lb-wrap lb-narrow' },
      el('div', { class: 'lb-hero' }, el('h2', { text: 'Welcome to Lifeboat' }),
        el('p', { text: 'Back up what matters on this server to cloud storage, and get it all back with one button if the worst happens.' })),
      el('div', { class: 'lb-choices' },
        choice('Set up backups', 'Choose where to back up to and what to protect. It takes about two minutes.', 'Get started', function () {
          S.wizard = { step: 0, dest: { provider: '', name: '', settings: {} }, test: null, items: U.defaultItems(S.boot.items),
            schedule: Object.assign({}, S.boot.config.schedule), password: '', confirm: '', stored: false };
          S.mode = 'wizard';
          render();
        }, 'primary'),
        choice('Restore from a backup', 'Rebuilding a server? Connect to your existing backups and bring everything back.', 'Restore', function () {
          S.restore = newRestore({ destination: { id: 'restore', provider: '', name: '', settings: {} }, password: '' }, true);
          S.mode = 'disaster';
          render();
        }, 'secondary')));
  }

  // ---------- destination form ----------

  function providerDef(id) {
    return S.boot.providers.find(function (p) { return p.id === id; });
  }

  function providerPicker(dest, onPick) {
    return el('div', { class: 'lb-providers' }, S.boot.providers.map(function (p) {
      return el('button', { type: 'button', class: 'lb-provider' + (dest.provider === p.id ? ' lb-provider-on' : ''), 'aria-pressed': dest.provider === p.id ? 'true' : 'false',
        onclick: function () { dest.provider = p.id; dest.settings = {}; if (!dest.name) dest.name = ''; onPick(); } },
      el('strong', { text: p.name }),
      el('span', { class: 'lb-help', text: p.pricing ? 'About $' + p.pricing.storagePerGbMonthUsd + ' per GB a month' + (p.pricing.freeGb ? ', first ' + p.pricing.freeGb + ' GB free' : '') + ' (list price, checked ' + p.pricing.checked + ')' : (p.engine === 'local' ? 'No running cost' : 'See the provider for pricing') }));
    }));
  }

  function destinationFields(dest) {
    const def = providerDef(dest.provider);
    if (!def) return null;
    return el('div', { class: 'lb-form' },
      def.help ? el('p', { class: 'lb-help', text: def.help }) : null,
      def.fields.map(function (f) {
        const saved = dest.secretsSet && dest.secretsSet[f.key];
        return field(f.label + (f.required ? '' : ' (optional)'), input(dest.settings, f.key, {
          type: f.type === 'secret' ? 'password' : 'text', autocomplete: 'off', spellcheck: 'false',
          placeholder: saved ? 'Saved. Leave blank to keep it.' : (f.placeholder || (f.default ? f.default : '')),
        }), f.help);
      }));
  }

  // ---------- selection list ----------

  function selectionList(items, onChange) {
    const inventory = {};
    S.boot.items.forEach(function (i) { inventory[i.id] = i; });
    const folderPaths = [];
    const rows = Object.keys(items).map(function (id) {
      const item = items[id];
      const info = inventory[id] || missingItem(id, item);
      const isContainer = info.type === 'container';
      const isFolder = info.type === 'folder';
      const detail = info.type === 'vm' && info.sizeBytes
        ? info.detail + ' ' + U.formatBytes(info.sizeBytes) + ' on disk: the first backup uploads all of it, later ones only what changed.'
        : (info.detail || '') + (info.keepRunning ? ' · This server looks up names through it, so it is always copied while running.' : '');
      const allPaths = isContainer ? (info.dataPaths || []).concat(info.otherPaths || [], item.paths).filter(function (p, i, a) { return a.indexOf(p) === i; }) : [];
      const image = { on: item.image === 'always' || (item.image !== 'never' && !!info.localImage) };
      const summary = function () { return U.plural(item.paths.length, 'folder') + ' selected' + (image.on && !item.gone ? ', and its image' : ''); };
      const size = info.imageSize ? ' (' + U.formatBytes(info.imageSize) + ')' : '';
      const details = isContainer ? el('details', { class: 'lb-folders' },
        el('summary', { text: summary() }),
        item.gone ? null : check(image, 'on', 'Save its image too' + size, info.localImage
          ? 'This image exists only on this server, so it cannot be downloaded again. Leave this ticked.'
          : 'Not needed: a restore downloads the image again. Tick it to keep your own copy in case it is ever withdrawn.', function () {
          // Back at what Lifeboat would choose itself, the choice is left to it again.
          item.image = image.on === !!info.localImage ? 'auto' : (image.on ? 'always' : 'never');
          details.querySelector('summary').textContent = summary();
          onChange();
        }),
        allPaths.length === 0 ? el('p', { class: 'lb-help', text: 'This container stores nothing outside itself. Only its image can be saved.' }) : null,
        allPaths.map(function (path) {
          const state = { on: item.paths.indexOf(path) !== -1 };
          const row = check(state, 'on', path, (info.otherPaths || []).indexOf(path) !== -1 ? 'Shared or media folder. Usually large; leave off unless you need it.' : '', function () {
            item.paths = state.on ? item.paths.concat([path]) : item.paths.filter(function (p) { return p !== path; });
            details.querySelector('summary').textContent = summary();
            onChange();
          });
          row.querySelector('span > span').appendChild(sizeTag(path));
          return [row, purgeLink(id, info.name, path)];
        })) : null;
      // Measured when the list is opened, not for every container on the page.
      if (details && allPaths.length > 0) {
        details.addEventListener('toggle', function () { if (details.open) askSizes(allPaths); });
      }
      if (isFolder && item.paths[0]) folderPaths.push(item.paths[0]);
      return el('div', { class: 'lb-item' + (item.gone ? ' lb-item-gone' : '') },
        el('label', { class: 'lb-item-main' },
          el('input', { type: 'checkbox', checked: item.enabled, 'aria-label': 'Back up ' + info.name, onchange: function (e) { item.enabled = e.target.checked; onChange(); } }),
          el('span', { class: 'lb-item-text' },
            el('strong', {}, info.name, info.running ? el('span', { class: 'lb-running', text: 'running' }) : null),
            el('span', { class: 'lb-help' }, detail, isFolder && item.paths[0] ? sizeTag(item.paths[0]) : null))),
        isContainer ? el('div', { class: 'lb-item-side' },
          select(item, 'mode', [['stop', 'Stop while copying (safest)'], ['live', 'Keep running']], onChange)) : null,
        isFolder ? el('div', { class: 'lb-item-side' },
          el('button', { type: 'button', class: 'lb-link lb-bad', 'aria-label': 'Remove ' + info.name + ' from the list', onclick: function () {
            delete items[id];
            render();
          } }, 'Remove')) : null,
        details);
    });
    if (folderPaths.length > 0) setTimeout(function () { askSizes(folderPaths); }, 0);
    const counter = el('p', { class: 'lb-help' });
    const update = function () {
      const n = Object.keys(items).filter(function (id) { return items[id].enabled; }).length;
      counter.textContent = U.plural(n, 'item') + ' selected.';
    };
    update();
    const all = function (value) {
      return function () {
        Object.keys(items).forEach(function (id) {
          // "Select all" means everything that can be backed up: not removed containers, not ones with no folders.
          items[id].enabled = value && (!!inventory[id] || id.indexOf('folder:') === 0) && (items[id].paths.length > 0 || id.indexOf('container:') !== 0);
        });
        render();
      };
    };
    const wrapped = onChange;
    onChange = function () { update(); if (wrapped) wrapped(); };
    return el('div', {},
      S.boot.dockerError ? el('div', { class: 'lb-banner lb-banner-warn', text: 'Containers could not be listed: ' + S.boot.dockerError }) : null,
      el('div', { class: 'lb-row' }, counter, el('span', { class: 'lb-spacer' }),
        el('button', { type: 'button', class: 'lb-link', onclick: all(true) }, 'Select all'),
        el('button', { type: 'button', class: 'lb-link', onclick: all(false) }, 'Select none')),
      el('div', { class: 'lb-items' }, rows),
      // A plain button: it must stay enabled while the dialog is open, so focus can return to it.
      el('div', { class: 'lb-row' }, el('button', { type: 'button', class: 'lb-btn lb-btn-secondary', onclick: async function () {
        const path = await folderDialog();
        if (!path) return;
        const taken = Object.keys(items).filter(function (id) { return id.indexOf('folder:') === 0 && items[id].paths[0] === path; });
        if (taken.length > 0) {
          toast('That folder is already in the list.', 'error');
          return;
        }
        const added = U.folderItem(path, Object.keys(items));
        items[added.id] = added.item;
        render();
      } }, '+ Add a folder'),
      el('span', { class: 'lb-help', text: 'Back up any other folder on this server, such as documents or the backups another program writes.' })));
  }

  /** How to show a saved item that this server does not list. */
  function missingItem(id, item) {
    if (id.indexOf('folder:') === 0) return { id: id, type: 'folder', name: item.name || item.paths[0], detail: 'Folder ' + item.paths[0] };
    if (id.indexOf('container:') === 0) {
      return { id: id, type: 'container', name: id.replace('container:', ''), detail: 'This container no longer exists.', dataPaths: item.paths, otherPaths: [] };
    }
    if (id.indexOf('vm:') === 0) return { id: id, type: 'vm', name: id.replace('vm:', ''), detail: 'This virtual machine no longer exists.' };
    const names = { flash: 'Unraid settings (flash drive)', 'flash-zip': 'Whole flash drive (ZIP)' };
    return { id: id, type: id, name: names[id] || 'Virtual machine definitions', detail: 'Not available on this server right now.' };
  }

  function scheduleForm(schedule) {
    const weekday = field('Day', select(schedule, 'weekday', WEEKDAYS.map(function (d, i) { return [i, d]; })));
    const sync = function () { weekday.style.display = schedule.frequency === 'weekly' ? '' : 'none'; };
    sync();
    return el('div', { class: 'lb-form' },
      check(schedule, 'enabled', 'Back up automatically'),
      el('div', { class: 'lb-grid' },
        field('How often', select(schedule, 'frequency', [['daily', 'Every day'], ['weekly', 'Once a week']], sync)),
        weekday,
        field('Time', input(schedule, 'time', { type: 'time' }), 'Pick a quiet hour: containers are stopped briefly while they are copied. Virtual machines keep running.')));
  }

  // ---------- setup wizard ----------

  function viewWizard() {
    const w = S.wizard;
    const steps = ['Destination', 'What to back up', 'Schedule', 'Password'];
    const progress = el('ol', { class: 'lb-steps' }, steps.map(function (name, i) {
      return el('li', { class: i === w.step ? 'lb-step-on' : (i < w.step ? 'lb-step-done' : ''), 'aria-current': i === w.step ? 'step' : false }, name);
    }));
    let body;
    if (w.step === 0) {
      body = [el('h3', { text: 'Where should backups go?' }), providerPicker(w.dest, function () { w.test = null; render(); }),
        // Editing any detail means the earlier test no longer says anything about what will be saved.
        el('div', { oninput: function () {
          w.edits = (w.edits || 0) + 1; // a test still in flight no longer counts either
          if (!w.test) return;
          w.test = null;
          const status = root.querySelector('.lb-test-status');
          if (status) status.textContent = 'Changed. Test the connection again.';
        } }, destinationFields(w.dest)),
        w.dest.provider ? el('div', { class: 'lb-row' },
          button('Test connection', async function () {
            w.test = null;
            const edits = w.edits || 0;
            const result = await api('testDestination', { destination: w.dest }).catch(function (e) { return { ok: false, message: e.message }; });
            w.test = (w.edits || 0) === edits ? result : null;
            render();
            if (!w.test) root.querySelector('.lb-test-status').textContent = 'Changed. Test the connection again.';
          }, 'secondary'),
          el('span', { class: 'lb-test-status ' + (w.test ? (w.test.ok ? 'lb-good' : 'lb-bad') : 'lb-help'), role: 'status', text: w.test ? w.test.message : '' })) : null,
        w.test && w.test.hasBackups ? el('div', { class: 'lb-banner lb-banner-warn',
          text: 'This destination already holds Lifeboat backups. To keep using them you must enter the same encryption password as before; a different one will be refused. To rebuild a server from them, go back and choose Restore.' }) : null];
    } else if (w.step === 1) {
      body = [el('h3', { text: 'What should be backed up?' }),
        el('p', { class: 'lb-help', text: 'Everything that holds your own data is ticked. Media libraries and other large shared folders are left out; you can add them per container. Virtual machine disks are large, so each machine is off until you tick it.' }),
        selectionList(w.items)];
    } else if (w.step === 2) {
      body = [el('h3', { text: 'When should backups run?' }), scheduleForm(w.schedule)];
    } else {
      const problem = el('span', { class: 'lb-bad', role: 'alert' });
      body = [el('h3', { text: 'Choose an encryption password' }),
        el('p', { text: 'Your backups are encrypted on this server before they are uploaded. Nobody can read them without this password, including you. It cannot be reset.' }),
        el('div', { class: 'lb-form' },
          field('Password', input(w, 'password', { type: 'text', autocomplete: 'off', spellcheck: 'false', id: 'lb-pw' })),
          field('Type it again', input(w, 'confirm', { type: 'text', autocomplete: 'off', spellcheck: 'false', id: 'lb-pw2' })),
          el('div', { class: 'lb-row' }, el('button', { type: 'button', class: 'lb-link', onclick: function () {
            const random = new Uint32Array(6);
            crypto.getRandomValues(random);
            w.password = w.confirm = U.generatePassword(Array.from(random));
            render();
          } }, 'Suggest a strong password')),
          check(w, 'stored', 'I have saved this password somewhere outside this server', 'A password manager on another device, or on paper. Not on this server.'),
          problem)];
      body.problem = problem;
    }
    const next = button(w.step === 3 ? 'Finish setup' : 'Continue', async function () {
      if (w.step === 0 && !(w.test && w.test.ok)) throw new Error('Test the connection first.');
      if (w.step === 3) {
        const issue = U.passwordProblem(w.password, w.confirm, S.boot.minPasswordLength) || (w.stored ? '' : 'Confirm that you have saved the password.');
        if (issue) {
          body.problem.textContent = issue;
          return;
        }
        const def = providerDef(w.dest.provider);
        await api('saveConfig', { config: {
          setupComplete: true, password: w.password, items: w.items, schedule: w.schedule,
          destinations: [{ id: U.slug(def.name, []), name: def.name, provider: w.dest.provider, enabled: true, settings: w.dest.settings }],
        } });
        S.mode = 'main';
        S.tab = 'kit';
        S.wizard = null;
        toast('Lifeboat is set up. Save your recovery kit, then run the first backup.', 'good');
        await load();
        return;
      }
      w.step++;
      render();
    }, 'primary');
    return el('div', { class: 'lb-wrap lb-narrow' }, progress, card('', body),
      el('div', { class: 'lb-actions' },
        el('button', { type: 'button', class: 'lb-btn lb-btn-secondary', onclick: function () {
          if (w.step === 0) S.mode = 'welcome'; else w.step--;
          render();
        } }, 'Back'), next));
  }

  // ---------- dashboard ----------

  function jobCard() {
    const job = S.boot.job;
    if (!job) return null;
    const running = job.status === 'running';
    if (!running && now() - (job.finished || 0) > 600) return null;
    const title = jobWords(job.type)[0] + (running ? ' in progress' : ' ' + ({ success: 'finished', warning: 'finished with problems', failed: 'failed', cancelled: 'cancelled' }[job.status] || job.status));
    const bytes = job.bytesTotal > 0 ? U.formatBytes(job.bytesDone) + ' of ' + U.formatBytes(job.bytesTotal) : '';
    return card(title, [
      el('p', { class: 'lb-job-step', text: job.step }),
      running ? el('div', { class: 'lb-bar', role: 'progressbar', 'aria-label': jobWords(job.type)[2], 'aria-valuemin': '0', 'aria-valuemax': '100', 'aria-valuenow': String(Math.round(job.percent)) },
        el('div', { class: 'lb-bar-fill', style: 'width:' + Math.max(2, Math.min(100, job.percent)) + '%' })) : null,
      el('div', { class: 'lb-row' },
        el('span', { class: 'lb-help', text: [job.itemCount ? 'Item ' + job.itemIndex + ' of ' + job.itemCount : '', bytes, 'Running for ' + U.formatDuration((job.finished || now()) - job.started)].filter(Boolean).join(' · ') }),
        el('span', { class: 'lb-spacer' }),
        el('button', { type: 'button', class: 'lb-link', onclick: function () { S.showLog = !S.showLog; updateJobViews(); } }, S.showLog ? 'Hide details' : 'Show details'),
        running ? button('Cancel', async function () {
          if (await confirmDialog('Cancel this ' + job.type + '?', el('p', { text: 'It stops after the current step. Containers that were stopped are started again, and virtual machine snapshots are merged back.' }), 'Cancel it', true)) {
            await api('cancel');
            toast('Cancelling…');
          }
        }, 'secondary') : null),
      S.showLog ? el('pre', { class: 'lb-log', tabindex: '0', text: (job.log || []).join('\n') }) : null,
    ], 'lb-job lb-job-' + job.status);
  }

  function viewDashboard() {
    const boot = S.boot;
    const h = U.health(boot, now());
    const running = boot.job && boot.job.status === 'running';
    const hero = el('section', { class: 'lb-card lb-health lb-health-' + h.level },
      el('div', { class: 'lb-health-icon', 'aria-hidden': 'true' }),
      el('div', { class: 'lb-health-text' }, el('h2', { text: h.title }), el('p', { text: h.detail }),
        el('p', { class: 'lb-help', text: boot.nextBackup ? 'Next backup: ' + when(boot.nextBackup) + '.' : 'Automatic backups are off.' })),
      button('Back up now', async function () {
        await api('runBackup');
        boot.job = { type: 'backup', status: 'running', step: 'Starting', percent: 0, started: now(), log: [], itemIndex: 0, itemCount: 0, bytesDone: 0, bytesTotal: 0 };
        startPolling();
        render();
      }, 'primary', { disabled: running || !boot.engineReady }));

    const destinations = boot.config.destinations.map(function (d) {
      const stats = S.stats[d.id];
      const line = el('p', { class: 'lb-stat', text: stats ? (stats.error ? 'Could not read size' : U.formatBytes(stats.bytes)) : 'Measuring…' });
      const cost = el('p', { class: 'lb-help', text: stats && !stats.error
        ? (stats.monthlyUsd === null ? '' : 'About $' + stats.monthlyUsd.toFixed(2) + ' a month at list price. Check your provider for the current rate.') : '' });
      if (!stats && !S.statsPending[d.id]) {
        const asked = S.statsRound;
        S.statsPending[d.id] = true;
        api('stats', { destinationId: d.id }).then(function (data) { return data; }, function (e) { return { error: e.message }; })
          .then(function (answer) {
            if (S.statsRound !== asked) return; // a job finished meanwhile: this size is out of date
            S.stats[d.id] = answer;
            delete S.statsPending[d.id];
            if (S.tab === 'dashboard' && S.mode === 'main' && !(S.boot.job && S.boot.job.status === 'running')) render(); });
      }
      return el('div', { class: 'lb-dest' + (d.enabled ? '' : ' lb-dest-off') },
        el('strong', { text: d.name }), el('span', { class: 'lb-help', text: (providerDef(d.provider) || {}).name + (d.enabled ? '' : ' · paused') }), line, cost);
    });

    const m = boot.maintenance || {};
    const checks = el('p', { class: 'lb-help', text:
      'Integrity check: ' + (m.lastCheck ? (m.lastCheckOk ? 'passed ' : 'FAILED ') + U.formatAgo(m.lastCheck, now()) : 'not run yet') +
      ' · Test restore: ' + (m.lastTestRestore ? (m.lastTestRestoreOk ? 'passed ' : 'FAILED ') + U.formatAgo(m.lastTestRestore, now()) : 'not run yet') + '.' });

    const history = boot.history.length === 0 ? el('p', { class: 'lb-help', text: 'Nothing has run yet.' }) :
      el('div', { class: 'lb-history' }, boot.history.map(function (run) {
        const problems = (run.items || []).filter(function (i) { return i.status !== 'success' || i.message; });
        return el('details', { class: 'lb-run' },
          el('summary', {}, pill(run.status), el('span', { class: 'lb-run-what', text: jobWords(run.type)[0] + (run.trigger === 'schedule' ? ' (scheduled)' : '') }),
            el('span', { class: 'lb-run-when', text: when(run.started) }), el('span', { class: 'lb-run-msg', text: run.message || '' })),
          el('div', { class: 'lb-run-body' },
            el('p', { class: 'lb-help', text: 'Took ' + U.formatDuration((run.finished || run.started) - run.started) + (run.bytesAdded ? ' · ' + U.formatBytes(run.bytesAdded) + ' uploaded' : '') + ' · ' + U.plural((run.items || []).length, 'item') }),
            problems.map(function (i) { return el('p', {}, pill(i.status), ' ', el('strong', { text: i.name }), i.message ? ': ' + i.message : ''); }),
            Object.keys(run.destinations || {}).filter(function (id) { return run.destinations[id].message; }).map(function (id) {
              return el('p', {}, pill(run.destinations[id].status), ' ', el('strong', { text: run.destinations[id].name }), ': ' + run.destinations[id].message);
            }),
            (run.maintenance || []).map(function (line) { return el('p', { class: 'lb-help', text: line }); })));
      }));

    return el('div', {}, hero, el('div', { id: 'lb-job-slot' }, jobCard()),
      card('Where your backups are', [el('div', { class: 'lb-dests' }, destinations), checks]),
      storageCard(),
      card('History', history));
  }

  // ---------- storage ----------

  /** The stored total after each backup, as a line. Hovering reads off one day. */
  function usageChart(series) {
    const W = 720;
    const H = 190;
    const layout = U.chartLayout(series, W, H, { left: 62, right: 14, top: 12, bottom: 26 });
    const pts = layout.points;
    const base = layout.ticks[0].y;
    const line = pts.map(function (p, i) { return (i ? 'L' : 'M') + p.x.toFixed(1) + ' ' + p.y.toFixed(1); }).join(' ');
    const hair = svg('line', { class: 'lb-chart-hair', y1: 12, y2: base, visibility: 'hidden' });
    const dot = svg('circle', { class: 'lb-chart-dot', r: 4.5, visibility: 'hidden' });
    const tip = el('div', { class: 'lb-chart-tip', hidden: true });
    const picture = svg('svg', { class: 'lb-chart', viewBox: '0 0 ' + W + ' ' + H, role: 'img',
      'aria-label': 'Storage used after each backup, from ' + day(pts[0].t) + ' to ' + day(pts[pts.length - 1].t) + '. Now ' + U.formatBytes(pts[pts.length - 1].bytes) + '.' },
      layout.ticks.map(function (tick) {
        return [svg('line', { class: 'lb-chart-grid', x1: 62, x2: W - 14, y1: tick.y, y2: tick.y }),
          svg('text', { class: 'lb-chart-label', x: 54, y: tick.y + 4, 'text-anchor': 'end', text: U.formatBytes(tick.value) })];
      }),
      svg('text', { class: 'lb-chart-label', x: 62, y: H - 6, text: day(pts[0].t) }),
      pts.length > 1 ? svg('text', { class: 'lb-chart-label', x: W - 14, y: H - 6, 'text-anchor': 'end', text: day(pts[pts.length - 1].t) }) : null,
      pts.length > 1 ? svg('path', { class: 'lb-chart-area', d: line + ' L' + pts[pts.length - 1].x.toFixed(1) + ' ' + base + ' L' + pts[0].x.toFixed(1) + ' ' + base + ' Z' }) : null,
      pts.length > 1 ? svg('path', { class: 'lb-chart-line', d: line }) : svg('circle', { class: 'lb-chart-dot', cx: pts[0].x, cy: pts[0].y, r: 4.5 }),
      hair, dot);
    const show = function (event) {
      const box = picture.getBoundingClientRect();
      const x = (event.clientX - box.left) / (box.width || 1) * W;
      const near = pts.reduce(function (best, p) { return Math.abs(p.x - x) < Math.abs(best.x - x) ? p : best; }, pts[0]);
      hair.setAttribute('x1', near.x); hair.setAttribute('x2', near.x); hair.setAttribute('visibility', 'visible');
      dot.setAttribute('cx', near.x); dot.setAttribute('cy', near.y); dot.setAttribute('visibility', 'visible');
      tip.textContent = day(near.t) + ' · ' + U.formatBytes(near.bytes);
      tip.hidden = false;
      // Kept clear of the edges, where a centred label would hang over the side of the card.
      tip.style.left = Math.max(14, Math.min(86, near.x / W * 100)) + '%';
    };
    const hide = function () { hair.setAttribute('visibility', 'hidden'); dot.setAttribute('visibility', 'hidden'); tip.hidden = true; };
    return el('div', { class: 'lb-chart-wrap', onmousemove: show, onmouseleave: hide }, picture, tip);
  }

  function storageCard() {
    const series = U.usageSeries(S.boot.usage, ((S.boot.config || {}).destinations || []).map(function (d) { return d.id; }));
    const usage = U.itemUsage(S.boot.history);
    if (series.length === 0 && usage.rows.length === 0) return null;
    const biggest = usage.rows.reduce(function (m, r) { return Math.max(m, r.size); }, 0);
    const recent = series.slice(-14).reverse();
    return card('Storage', [
      series.length > 0 ? [
        el('p', { class: 'lb-help', text: 'What your backups take up in storage, measured after each backup.'
          + (series.length === 1 ? ' The line appears once there is more than one backup to compare.' : '') }),
        usageChart(series),
        el('details', { class: 'lb-folders' }, el('summary', { text: series.length > recent.length ? 'Show the figures for the last ' + recent.length + ' backups' : 'Show the figures' }),
          el('table', { class: 'lb-table' }, el('thead', {}, el('tr', {}, el('th', { scope: 'col', text: 'After the backup on' }), el('th', { scope: 'col', class: 'lb-num', text: 'Stored' }))),
            el('tbody', {}, recent.map(function (p) { return el('tr', {}, el('td', { text: day(p.t) }), el('td', { class: 'lb-num', text: U.formatBytes(p.bytes) })); }))))]
        : el('p', { class: 'lb-help', text: 'A chart of storage over time starts with the next backup.' }),
      usage.rows.length > 0 ? [
        el('h3', { class: 'lb-sub-title', text: 'What takes the space' }),
        el('p', { class: 'lb-help', text: 'Full size is what a restore would bring back, not counting container images. Sent to storage is the total from the last '
          + U.plural(usage.backups, 'backup') + ', after compression. Data that has not changed is kept once, so your storage holds less than the full sizes add up to.' }),
        el('table', { class: 'lb-table lb-usage' },
          el('thead', {}, el('tr', {}, el('th', { scope: 'col', text: 'Item' }), el('th', { scope: 'col', 'aria-hidden': 'true' }),
            el('th', { scope: 'col', class: 'lb-num', text: 'Full size' }), el('th', { scope: 'col', class: 'lb-num', text: 'Sent to storage' }))),
          el('tbody', {}, usage.rows.map(function (r) {
            return el('tr', {}, el('th', { scope: 'row', text: r.name }),
              el('td', { class: 'lb-usage-bar', 'aria-hidden': 'true' }, r.size > 0 ? el('span', { style: 'width:' + Math.max(1, r.size / biggest * 100).toFixed(1) + '%' }) : null),
              el('td', { class: 'lb-num', text: r.size > 0 ? U.formatBytes(r.size) : '–' }),
              el('td', { class: 'lb-num', text: U.formatBytes(r.added) }));
          })))] : null,
    ]);
  }

  // ---------- restore ----------

  function newRestore(source, disaster) {
    return { source: source, disaster: disaster, runs: null, snapshot: '', detail: null, selected: {}, categories: {}, keepPrevious: !disaster, error: '', connected: !disaster };
  }

  async function loadRuns(r) {
    r.error = '';
    r.runs = null;
    r.detail = null;
    try {
      r.runs = (await api('runs', r.source)).runs;
      r.connected = true;
      if (r.runs.length > 0) await loadRun(r, r.runs[0].snapshot);
    } catch (e) {
      r.error = e.message;
      r.runs = [];
    }
  }

  async function loadRun(r, snapshot) {
    r.snapshot = snapshot;
    r.detail = null;
    r.detail = await api('run', Object.assign({ snapshot: snapshot }, r.source));
    r.selected = {};
    r.categories = {};
    r.detail.items.forEach(function (i) { r.selected[i.id] = r.disaster && restorable(i); });
    Object.keys(S.boot.flashCategories).forEach(function (c) { r.categories[c] = S.boot.flashCategories[c].default; });
  }

  /** The ZIP is for making a new USB stick. It is downloaded, never put back onto the running server. */
  function restorable(item) {
    return item.type !== 'flash-zip';
  }

  function flashZipRow(r, item) {
    const time = when(r.runs.find(function (x) { return x.snapshot === r.snapshot; }).time);
    return el('div', { class: 'lb-item' },
      el('div', { class: 'lb-item-text' }, el('strong', { text: item.name }),
        el('span', { class: 'lb-help', text: 'For making a new Unraid USB stick. Restoring does not touch it.' })),
      el('div', { class: 'lb-item-side' }, button('Download flash backup', async function () {
        const ok = await confirmDialog('Download the flash backup?', [
          el('p', { text: 'Backup from ' + time + '. This is the whole USB stick as a ZIP, about 1 GB. Write it to a new stick with Unraid\'s USB tool.' }),
          el('p', {}, el('strong', { text: 'Have you changed any drives since this backup? ' }), 'The ZIP remembers the old drive layout. After starting from it, do not start the array until every drive is in the right slot: a data drive in a parity slot will be erased.'),
          el('p', {}, el('strong', { text: 'Keep the file private. ' }), 'It holds your Unraid licence and logins, the keys to your storage and the encryption password of your backups.')],
        'Download');
        if (ok) download(Object.assign({ snapshot: r.snapshot }, r.source));
      }, 'secondary')));
  }

  function restorePanel(r) {
    if (r.error) {
      return el('div', {}, el('div', { class: 'lb-banner lb-banner-bad', role: 'alert', text: r.error }),
        r.disaster ? null : button('Try again', async function () {
          r.error = '';
          r.runs = null;
          render();
          await loadRuns(r);
          render();
        }, 'secondary'));
    }
    if (r.runs === null) return el('p', { class: 'lb-loading', text: 'Looking for backups…' });
    if (r.runs.length === 0) return el('p', { text: 'There are no backups at this destination yet.' });
    const picker = field('Backup from', el('select', { class: 'lb-input', onchange: async function (e) {
      await loadRun(r, e.target.value).catch(function (err) { r.error = err.message; });
      render();
    } }, r.runs.map(function (run) { return el('option', { value: run.snapshot, selected: run.snapshot === r.snapshot }, when(run.time)); })));
    if (!r.detail) return el('div', {}, picker, el('p', { class: 'lb-loading', text: 'Reading that backup…' }));

    const flashOptions = el('div', { class: 'lb-sub' }, Object.keys(S.boot.flashCategories).map(function (c) {
      return check(r.categories, c, S.boot.flashCategories[c].label, S.boot.flashCategories[c].help);
    }));
    const syncFlash = function () { flashOptions.style.display = r.selected.flash ? '' : 'none'; };
    syncFlash();
    const items = r.detail.items.map(function (item) {
      if (!restorable(item)) return flashZipRow(r, item);
      const note = restoreNote(item);
      return el('div', { class: 'lb-item' }, check(r.selected, item.id, item.name, note, syncFlash), item.id === 'flash' ? flashOptions : null);
    });
    const all = function (value) {
      return function () { r.detail.items.forEach(function (i) { r.selected[i.id] = value && restorable(i); }); render(); };
    };
    const go = button(r.disaster ? 'Restore everything selected' : 'Restore selected', async function () {
      const chosen = r.detail.items.filter(function (i) { return r.selected[i.id]; });
      if (chosen.length === 0) throw new Error('Tick at least one item to restore.');
      const list = el('ul', {}, chosen.map(function (i) { return el('li', { text: i.name }); }));
      const ok = await confirmDialog('Restore ' + U.plural(chosen.length, 'item') + '?', [
        el('p', { text: 'Backup from ' + when(r.runs.find(function (x) { return x.snapshot === r.snapshot; }).time) + '. Running containers and virtual machines in this list are stopped, their data is replaced, and they are started again.' }),
        list,
        el('p', { class: 'lb-help', text: r.keepPrevious ? 'The current data is kept next to the restored copy.' : 'The current data of these items is deleted.' })],
      'Restore', true);
      if (!ok) return;
      await api('restore', Object.assign({
        snapshot: r.snapshot, items: chosen.map(function (i) { return i.id; }), keepPrevious: r.keepPrevious, adoptConfig: r.disaster,
        flashCategories: Object.keys(r.categories).filter(function (c) { return r.categories[c]; }),
      }, r.source));
      S.boot.job = { type: 'restore', status: 'running', step: 'Starting', percent: 0, started: now(), log: [], itemIndex: 0, itemCount: 0, bytesDone: 0, bytesTotal: 0 };
      startPolling();
      if (r.disaster) r.started = true; else S.tab = 'dashboard';
      render();
    }, 'danger');
    return el('div', {}, picker,
      el('p', { class: 'lb-help', text: 'Made on ' + (r.detail.hostname || 'unknown server') + (r.detail.unraidVersion ? ', Unraid ' + r.detail.unraidVersion : '') + '.' }),
      el('div', { class: 'lb-row' }, el('span', { class: 'lb-spacer' }),
        el('button', { type: 'button', class: 'lb-link', onclick: all(true) }, 'Select all'),
        el('button', { type: 'button', class: 'lb-link', onclick: all(false) }, 'Select none')),
      el('div', { class: 'lb-items' }, items),
      check(r, 'keepPrevious', 'Keep the current data as well', 'Each replaced folder is kept beside the restored one with ".lifeboat-previous" in its name. Uses extra disk space until you delete it.'),
      el('div', { class: 'lb-actions' }, go));
  }

  /** What restoring one item will do, in a sentence. */
  function restoreNote(item) {
    if (item.type === 'container') {
      if (item.presentHere) return 'Its data is replaced with the backed-up copy.';
      const image = item.hasImage ? ' Its saved image is used if this server no longer has it.' : '';
      if (item.hasTemplate) return 'Not on this server: it will be recreated from its template.' + image;
      if (item.hasSettings) return 'Not on this server: it will be created again from its saved settings.' + image;
      return 'Not on this server and no template was saved: only its data is restored.';
    }
    if (item.type === 'vm') {
      if (item.presentHere) return 'The machine is shut down, its disks are replaced with the backed-up copy, and it is started again.';
      return item.hasTemplate ? 'Not on this server: its disks are restored and the machine is registered again.' : 'Not on this server: only its disks are restored.';
    }
    if (item.type === 'folder') return (item.presentHere ? 'The folder is replaced with the backed-up copy: ' : 'The folder is created again: ') + (item.paths[0] || '');
    if (item.type === 'flash') return 'Choose which settings to bring back.';
    return 'Machines that already exist are left untouched.';
  }

  function viewRestoreTab() {
    const dests = S.boot.config.destinations;
    if (!S.restore || S.restore.disaster) {
      S.restore = newRestore({ destinationId: dests[0].id }, false);
      loadRuns(S.restore).then(render);
    }
    const r = S.restore;
    const which = dests.length > 1 ? field('Restore from', el('select', { class: 'lb-input', onchange: function (e) {
      S.restore = newRestore({ destinationId: e.target.value }, false);
      loadRuns(S.restore).then(render);
      render();
    } }, dests.map(function (d) { return el('option', { value: d.id, selected: d.id === r.source.destinationId }, d.name); }))) : null;
    return card('Restore from a backup', [
      el('p', { text: 'Bring back one container, a virtual machine, a folder, your Unraid settings, or everything, from any backup that is still kept.' }), which, restorePanel(r)]);
  }

  function viewDisaster() {
    const r = S.restore;
    if (r.started) {
      const job = S.boot.job;
      const done = job && job.status !== 'running';
      const worked = done && (job.status === 'success' || job.status === 'warning');
      const leave = function () {
        S.restore = null;
        S.mode = 'welcome';
        return load();
      };
      return el('div', { class: 'lb-wrap lb-narrow' }, el('div', { id: 'lb-job-slot' }, jobCard()),
        worked ? card('What to do next', [
          el('p', { text: 'If any settings were restored, restart the array or reboot for them to take effect.' }),
          el('p', { text: 'Lifeboat has taken over the settings stored in the backup, so scheduled backups carry on as before.' }),
          button('Continue', leave, 'primary')]) : null,
        done && !worked ? card('The restore did not finish', [
          el('p', { text: 'Nothing is lost: your backups are unchanged. Check the messages above, then try again.' }),
          el('div', { class: 'lb-actions' },
            button('Try again', function () { r.started = false; render(); }, 'primary'),
            button('Leave', leave, 'secondary'))]) : null);
    }
    const connect = card('Connect to your backups', [
      el('p', { text: 'Enter the details from your recovery kit.' }),
      providerPicker(r.source.destination, render),
      destinationFields(r.source.destination),
      r.source.destination.provider ? field('Encryption password', input(r.source, 'password', { type: 'password', autocomplete: 'off' })) : null,
      r.source.destination.provider ? el('div', { class: 'lb-actions' }, button('Find my backups', async function () {
        await loadRuns(r);
        render();
      }, 'primary')) : null]);
    return el('div', { class: 'lb-wrap lb-narrow' },
      el('div', { class: 'lb-hero' }, el('h2', { text: 'Restore from a backup' })),
      connect,
      r.connected || r.error ? card('Choose what to restore', restorePanel(r)) : null,
      el('div', { class: 'lb-actions' }, el('button', { type: 'button', class: 'lb-btn lb-btn-secondary', onclick: function () { S.mode = 'welcome'; S.restore = null; render(); } }, 'Back')));
  }

  // ---------- settings ----------

  function viewSettings() {
    if (!S.settings) {
      S.settings = JSON.parse(JSON.stringify(S.boot.config));
      S.settings.items = U.mergeItems(S.settings.items, S.boot.items);
    }
    const c = S.settings;
    const destList = el('div', { class: 'lb-items' }, c.destinations.map(function (d, index) {
      return el('details', { class: 'lb-item', open: d.isNew || d.open, ontoggle: function (e) { d.open = e.target.open; } },
        el('summary', {}, el('strong', { text: d.name || 'New destination' }), ' ', el('span', { class: 'lb-help', text: (providerDef(d.provider) || { name: 'Choose a provider' }).name + (d.enabled ? '' : ' · paused') })),
        el('div', { class: 'lb-sub' },
          d.isNew ? providerPicker(d, render) : null,
          d.provider ? field('Name', input(d, 'name')) : null,
          destinationFields(d),
          d.provider ? check(d, 'enabled', 'Back up to this destination') : null,
          el('div', { class: 'lb-row' },
            d.provider ? button('Test connection', async function () {
              const result = await api('testDestination', { destination: d });
              toast(result.message, 'good');
            }, 'secondary') : null,
            el('span', { class: 'lb-spacer' }),
            c.destinations.length > 1 ? el('button', { type: 'button', class: 'lb-link lb-bad', onclick: async function () {
              if (await confirmDialog('Remove ' + (d.name || 'this destination') + '?', el('p', { text: 'Lifeboat stops backing up to it. The backups already stored there are not deleted.' }), 'Remove', true)) {
                c.destinations.splice(index, 1);
                render();
              }
            } }, 'Remove') : null)));
    }));
    const save = button('Save changes', async function () {
      const payload = JSON.parse(JSON.stringify(c));
      payload.destinations.forEach(function (d) {
        if (d.isNew) d.id = U.slug(d.name || (providerDef(d.provider) || {}).name || 'destination', payload.destinations.filter(function (x) { return x !== d; }).map(function (x) { return x.id; }));
        delete d.isNew;
        delete d.open;
        delete d.unknownProvider;
        delete d.secretsSet;
      });
      Object.keys(payload.items).forEach(function (id) { delete payload.items[id].gone; });
      delete payload.hasPassword;
      const result = await api('saveConfig', { config: payload });
      S.boot.config = result.config;
      S.boot.nextBackup = result.nextBackup;
      S.settings = null;
      S.stats = {};
      S.statsPending = {};
      S.statsRound++;
      toast('Settings saved.', 'good');
      render();
    }, 'primary');
    return el('div', {},
      card('Destinations', [destList, el('div', { class: 'lb-row' }, el('button', { type: 'button', class: 'lb-link', onclick: function () {
        c.destinations.push({ id: 'new-' + c.destinations.length, name: '', provider: '', enabled: true, settings: {}, isNew: true });
        render();
      } }, '+ Add another destination'))]),
      card('What to back up', selectionList(c.items)),
      card('Schedule', scheduleForm(c.schedule)),
      card('How long to keep backups', el('div', { class: 'lb-grid' },
        field('Daily backups', input(c.retention, 'daily', { type: 'number', min: '1', max: '365' }), 'One per day is kept for this many days.'),
        field('Weekly backups', input(c.retention, 'weekly', { type: 'number', min: '0', max: '520' }), 'Then one per week for this many weeks.'),
        field('Monthly backups', input(c.retention, 'monthly', { type: 'number', min: '0', max: '240' }), 'Then one per month for this many months.'))),
      card('Alerts and checks', el('div', { class: 'lb-form' },
        check(c.notify, 'onFailure', 'Tell me when a backup fails or has problems'),
        check(c.notify, 'onSuccess', 'Tell me after every successful backup'),
        field('Warn me if there has been no good backup for (days)', input(c.notify, 'staleDays', { type: 'number', min: '0', max: '365' }), '0 turns this off.'),
        check(c.verify, 'checkWeekly', 'Check backup integrity every week'),
        check(c.verify, 'testRestoreMonthly', 'Test-restore one item every month', 'Restores it to a temporary folder, verifies every file, then deletes the copy.'))),
      card('Performance', el('div', { class: 'lb-grid' },
        field('Upload speed limit (KB per second)', input(c.limits, 'uploadKbps', { type: 'number', min: '0' }), '0 means no limit.'),
        field('Seconds to wait for a container to stop', input(c.limits, 'stopTimeout', { type: 'number', min: '5', max: '600' })))),
      aboutCard(),
      el('div', { class: 'lb-actions lb-sticky' },
        el('button', { type: 'button', class: 'lb-btn lb-btn-secondary', onclick: function () { S.settings = null; render(); } }, 'Discard changes'), save));
  }

  function aboutCard() {
    const u = S.boot.update || {};
    let status = 'Updates have not been checked for yet.';
    if (u.available) status = 'Version ' + u.latest + ' is available. Use the Update now button at the top of the page.';
    else if (u.checked && u.ok) status = 'This is the latest version. Checked ' + U.formatAgo(u.checked, now()) + '.';
    else if (u.checked) status = 'The last check for updates did not get an answer (' + U.formatAgo(u.checked, now()) + '). Is the server online?';
    return card('About', [
      el('p', {}, 'Lifeboat ', el('strong', { text: S.boot.version })),
      el('p', { class: 'lb-help', role: 'status', text: status }),
      el('div', { class: 'lb-row' },
        button('Check for updates', async function () {
          S.boot.update = (await api('checkUpdate', { force: true })).update;
          const fresh = S.boot.update;
          toast(fresh.available ? 'Version ' + fresh.latest + ' is available.' : (fresh.ok ? 'You have the latest version.' : 'Could not check for updates. Is the server online?'),
            fresh.available || fresh.ok ? 'good' : 'error');
          render();
          // The banner that may have appeared would otherwise shift the keyboard to another button.
          const again = document.getElementById('lb-check-update');
          if (again) again.focus();
        }, 'secondary', { id: 'lb-check-update' }),
        el('a', { class: 'lb-link', href: 'https://github.com/epg-pers/unraid-lifeboat/releases', target: '_blank', rel: 'noopener noreferrer', text: 'What changed in each version' }))]);
  }

  // ---------- recovery kit ----------

  function viewKit() {
    const intro = card('Recovery kit', [
      el('p', { text: 'The recovery kit is everything needed to get your data back if this server is lost: where the backups are, the keys to reach them, and the encryption password.' }),
      el('p', { text: 'Print it or save it somewhere that is not this server. Without the encryption password, the backups cannot be read by anyone.' }),
      el('div', { class: 'lb-actions' },
        S.kit ? button('Print', function () { window.print(); }, 'primary') : null,
        button(S.kit ? 'Hide' : 'Show recovery kit', async function () {
          S.kit = S.kit ? null : await api('recoveryKit');
          render();
        }, S.kit ? 'secondary' : 'primary'))]);
    if (!S.kit) return intro;
    const k = S.kit;
    const row = function (label, value) { return el('tr', {}, el('th', { scope: 'row', text: label }), el('td', {}, el('code', { text: value }))); };
    const kit = el('section', { class: 'lb-card lb-kit', id: 'lb-kit' },
      el('h2', { text: 'Lifeboat recovery kit' }),
      el('p', { class: 'lb-help', text: 'Server: ' + k.hostname + ' · Created ' + new Date(k.created * 1000).toLocaleDateString() + ' · Lifeboat ' + k.version }),
      el('h3', { text: 'Encryption password' }), el('table', { class: 'lb-kit-table' }, row('Password', k.password)),
      k.destinations.map(function (d) {
        return [el('h3', { text: d.name + ' (' + d.provider + ')' }),
          el('table', { class: 'lb-kit-table' }, d.fields.map(function (f) { return row(f.label, f.value); }))];
      }),
      el('h3', { text: 'How to restore everything' }),
      el('ol', {}, ['Install Unraid on a new USB stick, assign your drives and start the array.',
        'Install the Lifeboat plugin and open Settings, then Lifeboat.',
        'Choose "Restore from a backup" and enter the details above.',
        'Press "Find my backups", then "Restore everything selected".'].map(function (t) { return el('li', { text: t }); })),
      k.destinations.filter(function (d) { return d.notes; }).map(function (d) {
        return [el('h3', { text: 'Without Lifeboat: ' + d.name }),
          el('p', { class: 'lb-help', text: 'After each backup, Lifeboat also saves these beside the backups as HOW-TO-RESTORE.txt.' }),
          el('pre', { class: 'lb-notes', text: d.notes })];
      }));
    return el('div', {}, intro, kit);
  }

  load();
})();
