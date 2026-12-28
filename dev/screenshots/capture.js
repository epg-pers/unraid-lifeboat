'use strict';

/*
 * Takes a picture of each sample page through a browser's debugging port.
 *
 *   node dev/screenshots/capture.js <debugger address, e.g. http://192.168.1.10:9222> <folder the browser sees the pages in> <output folder> <name>...
 */

const fs = require('node:fs');
const path = require('node:path');

const [address, pages, out, ...names] = process.argv.slice(2);
const WIDTH = 1040;

async function main() {
  const target = await (await fetch(address + '/json/new?about:blank', { method: 'PUT' })).json();
  // The browser reports its own idea of its address; the one we reached it on is the one that works.
  const socket = new WebSocket(target.webSocketDebuggerUrl.replace(/^ws:\/\/[^/]+/, address.replace(/^http/, 'ws')));
  await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = () => reject(new Error('could not reach the browser')); });
  let next = 0;
  const waiting = new Map();
  socket.onmessage = (event) => {
    const message = JSON.parse(event.data);
    if (waiting.has(message.id)) {
      const { resolve, reject } = waiting.get(message.id);
      waiting.delete(message.id);
      if (message.error) reject(new Error(message.error.message)); else resolve(message.result);
    }
  };
  const send = (method, params) => new Promise((resolve, reject) => {
    const id = ++next;
    waiting.set(id, { resolve, reject });
    socket.send(JSON.stringify({ id, method, params: params || {} }));
  });
  const evaluate = async (expression) => (await send('Runtime.evaluate', { expression, returnByValue: true })).result.value;
  const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

  await send('Page.enable');
  for (const name of names) {
    await send('Emulation.setDeviceMetricsOverride', { width: WIDTH, height: 200, deviceScaleFactor: 2, mobile: false });
    await send('Page.navigate', { url: 'file://' + pages + '/' + name + '.html' });
    let title = '';
    for (let i = 0; i < 60 && title !== 'READY' && title.indexOf('MISSING') !== 0; i++) {
      await sleep(250);
      title = await evaluate('document.title');
    }
    if (title !== 'READY') throw new Error(name + ': the page did not get ready (' + title + ')');
    await sleep(400);
    const height = Math.ceil(await evaluate('document.documentElement.scrollHeight'));
    await send('Emulation.setDeviceMetricsOverride', { width: WIDTH, height, deviceScaleFactor: 2, mobile: false });
    await sleep(200);
    const shot = await send('Page.captureScreenshot', { format: 'png' });
    fs.writeFileSync(path.join(out, name + '.png'), Buffer.from(shot.data, 'base64'));
    console.log(name + '.png  ' + WIDTH + 'x' + height);
  }
  socket.close();
}

main().catch((error) => { console.error(error.message); process.exit(1); });
