/* Pure helpers shared by the Lifeboat UI. No DOM access here, so they can be unit tested. */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory();
  } else {
    root.LifeboatUtil = factory();
  }
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  function formatBytes(bytes) {
    const n = Number(bytes) || 0;
    if (n < 1000) return n + ' B';
    const units = ['KB', 'MB', 'GB', 'TB'];
    let value = n;
    let unit = -1;
    do {
      value /= 1000;
      unit++;
    } while (value >= 1000 && unit < units.length - 1);
    return (value >= 100 ? value.toFixed(0) : value.toFixed(1)) + ' ' + units[unit];
  }

  function formatAgo(unixSeconds, nowSeconds) {
    if (!unixSeconds) return 'never';
    const diff = Math.max(0, Math.floor(nowSeconds - unixSeconds));
    if (diff < 60) return 'just now';
    if (diff < 3600) return plural(Math.floor(diff / 60), 'minute') + ' ago';
    if (diff < 86400) return plural(Math.floor(diff / 3600), 'hour') + ' ago';
    return plural(Math.floor(diff / 86400), 'day') + ' ago';
  }

  function formatDuration(seconds) {
    const s = Math.max(0, Math.round(seconds));
    if (s < 60) return s + ' s';
    if (s < 3600) return Math.floor(s / 60) + ' min ' + (s % 60) + ' s';
    return Math.floor(s / 3600) + ' h ' + Math.floor((s % 3600) / 60) + ' min';
  }

  function plural(n, word) {
    return n + ' ' + word + (n === 1 ? '' : 's');
  }

  /**
   * Overall health shown on the dashboard.
   * Returns { level: 'good' | 'warn' | 'bad' | 'idle', title, detail }.
   */
  function health(boot, nowSeconds) {
    const last = boot.history.find(function (run) { return run.type === 'backup'; });
    const staleDays = boot.config.notify.staleDays;
    if (!boot.lastGoodBackup) {
      if (last && last.status === 'failed') {
        return { level: 'bad', title: 'The first backup failed', detail: last.message };
      }
      return { level: 'idle', title: 'No backup yet', detail: 'Run your first backup to protect this server.' };
    }
    const age = nowSeconds - boot.lastGoodBackup;
    if (staleDays > 0 && age > staleDays * 86400) {
      return { level: 'bad', title: 'Backups have stopped', detail: 'The last good backup was ' + formatAgo(boot.lastGoodBackup, nowSeconds) + '.' };
    }
    if (last && last.status === 'failed') {
      return { level: 'bad', title: 'The last backup failed', detail: last.message };
    }
    if (last && last.status === 'warning') {
      return { level: 'warn', title: 'Backed up, with problems', detail: last.message };
    }
    if (boot.maintenance && (boot.maintenance.lastCheckOk === false || boot.maintenance.lastTestRestoreOk === false)) {
      return { level: 'bad', title: 'A backup check failed', detail: 'The last integrity check or test restore did not pass. Run a backup and check the history.' };
    }
    return { level: 'good', title: 'Protected', detail: 'Last backup ' + formatAgo(boot.lastGoodBackup, nowSeconds) + '.' };
  }

  /**
   * The default selection for a fresh setup: everything recommended, containers stopped while copied.
   */
  function defaultItems(inventory) {
    const items = {};
    inventory.forEach(function (item) {
      if (!item.available) return;
      items[item.id] = {
        enabled: !!item.recommended,
        mode: item.keepRunning ? 'live' : 'stop',
        paths: item.type === 'container' ? item.dataPaths.slice() : [],
        excludes: [],
      };
    });
    return items;
  }

  /**
   * Adds containers that appeared since the selection was saved, unticked,
   * so they show up in the list without changing what is backed up.
   */
  function mergeItems(saved, inventory) {
    const merged = {};
    const defaults = defaultItems(inventory);
    Object.keys(defaults).forEach(function (id) {
      merged[id] = saved[id] ? Object.assign({ excludes: [], paths: [], mode: 'stop' }, saved[id]) : Object.assign(defaults[id], { enabled: false });
    });
    Object.keys(saved).forEach(function (id) {
      // An extra folder exists only in the saved selection, so it is never "gone".
      if (!merged[id]) merged[id] = Object.assign({ excludes: [], paths: [], mode: 'stop', gone: id.indexOf('folder:') !== 0 }, saved[id]);
    });
    return merged;
  }

  /**
   * A new extra-folder entry for the selection, keyed by an id not yet in use.
   * Returns { id, item }.
   */
  function folderItem(path, existingIds) {
    const clean = String(path).replace(/\/+$/, '');
    const name = clean.slice(clean.lastIndexOf('/') + 1) || clean;
    const taken = existingIds.filter(function (id) { return id.indexOf('folder:') === 0; }).map(function (id) { return id.slice(7); });
    const id = slug(name, taken).replace(/^destination$/, 'folder');
    return { id: 'folder:' + (taken.indexOf(id) === -1 ? id : slug(id, taken)), item: { enabled: true, mode: 'live', name: name, paths: [clean], excludes: [] } };
  }

  function passwordProblem(password, confirm, minLength) {
    if (password.length < minLength) return 'Use at least ' + minLength + ' characters.';
    if (password !== confirm) return 'The two passwords do not match.';
    return '';
  }

  function generatePassword(randomValues) {
    const words = ['amber', 'anchor', 'beacon', 'breeze', 'cedar', 'coral', 'delta', 'ember', 'fjord', 'harbor', 'island', 'jetty',
      'kelp', 'lagoon', 'marlin', 'north', 'ocean', 'pearl', 'quay', 'reef', 'sail', 'tide', 'umber', 'voyage', 'wave', 'yacht',
      'zephyr', 'buoy', 'compass', 'drift', 'gull', 'helm'];
    const parts = [];
    for (let i = 0; i < 5; i++) parts.push(words[randomValues[i] % words.length]);
    parts.push(String(1000 + (randomValues[5] % 9000)));
    return parts.join('-');
  }

  function slug(text, taken) {
    const base = String(text).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 30) || 'destination';
    let id = base;
    let n = 2;
    while (taken.indexOf(id) !== -1) id = base + '-' + n++;
    return id;
  }

  /**
   * The storage recorded after each backup, as one total per point (oldest first).
   * A destination that was not measured at a point counts as it last was.
   */
  function usageSeries(points, ids) {
    const last = {};
    const series = [];
    // Sorted, in case the server's clock was ever set back.
    (points || []).slice().sort(function (a, b) { return a.t - b.t; }).forEach(function (point) {
      Object.keys(point.bytes || {}).forEach(function (id) {
        // A destination that has been removed from the settings no longer counts.
        if (!ids || ids.indexOf(id) !== -1) last[id] = Number(point.bytes[id]) || 0;
      });
      const seen = Object.keys(last);
      if (seen.length > 0) series.push({ t: point.t, bytes: seen.reduce(function (sum, id) { return sum + last[id]; }, 0) });
    });
    return series;
  }

  /**
   * Where the points of a line chart go. The scale starts at zero and ends on a round figure.
   */
  function chartLayout(series, width, height, pad) {
    const peak = series.reduce(function (m, p) { return Math.max(m, p.bytes); }, 0);
    // 1, 2 or 5 times a power of ten: the first that the largest value fits under.
    let top = 1;
    if (peak > 0) {
      const power = Math.pow(10, Math.floor(Math.log10(peak)));
      top = [1, 2, 5, 10].map(function (m) { return m * power; }).filter(function (v) { return v >= peak; })[0];
    }
    const first = series.length ? series[0].t : 0;
    const span = series.length > 1 ? series[series.length - 1].t - first : 0;
    const innerW = width - pad.left - pad.right;
    const innerH = height - pad.top - pad.bottom;
    return {
      top: top,
      points: series.map(function (p) {
        return { t: p.t, bytes: p.bytes,
          x: pad.left + (span > 0 ? (p.t - first) / span * innerW : innerW / 2),
          y: pad.top + innerH - p.bytes / top * innerH };
      }),
      ticks: [0, top / 2, top].map(function (v) { return { value: v, y: pad.top + innerH - v / top * innerH }; }),
    };
  }

  /**
   * What each item weighs, from the runs already in the history: its size at the newest backup
   * that saved it, and the new data it has added across the backups listed.
   */
  function itemUsage(history) {
    const backups = (history || []).filter(function (run) { return run.type === 'backup' && (run.status === 'success' || run.status === 'warning'); });
    if (backups.length === 0) return { rows: [], backups: 0 };
    // The items of the newest backup; one that failed this time keeps the size it had when it last worked.
    const wanted = {};
    (backups[0].items || []).forEach(function (item) { wanted[item.id] = true; });
    const rows = {};
    backups.forEach(function (run) {
      (run.items || []).forEach(function (item) {
        if (!wanted[item.id]) return;
        if (!rows[item.id] && item.status !== 'failed') rows[item.id] = { id: item.id, name: item.name, size: Number(item.bytesTotal) || 0, added: 0 };
      });
    });
    backups.forEach(function (run) {
      (run.items || []).forEach(function (item) { if (rows[item.id]) rows[item.id].added += Number(item.bytesAdded) || 0; });
    });
    return { backups: backups.length,
      rows: Object.keys(rows).map(function (id) { return rows[id]; }).sort(function (a, b) { return b.size - a.size || a.name.localeCompare(b.name); }) };
  }

  /** What to say about a folder's size; nothing until it has been asked for. */
  function sizeText(size) {
    if (!size) return '';
    if (size.state === 'done') return formatBytes(size.bytes);
    // An older figure stays on show while a newer one is worked out.
    if (size.state === 'waiting') return size.bytes === null || size.bytes === undefined ? 'measuring…' : formatBytes(size.bytes);
    if (size.state === 'slow') return 'too large to measure quickly';
    if (size.state === 'missing') return 'no longer exists';
    return 'size unknown';
  }

  return { formatBytes, formatAgo, formatDuration, plural, health, defaultItems, mergeItems, folderItem, passwordProblem, generatePassword, slug, sizeText,
    usageSeries, chartLayout, itemUsage };
});
