#!/usr/bin/env node
// Screenshots of the web builds of examples/gallery and examples/tasks (CI: .github/workflows/screenshots.yml).
// Usage: node tools/web-screens.js <gallery-dir> <tasks-dir> <out-dir>
//   the dirs hold `phpn build ... --target web -o DIR/index.html`; needs the playwright package with chromium.
// Phone-sized viewport (390x844, 2x: at 3x the software renderer is too slow in headless chromium without a GPU): the app fills the page (runtime/ui_web.c), so the taps are in CSS pixels =
// the app's logical pixels, with the same layout rules as tools/ios-gallery-demo.txt and tools/ios-tasks-demo.txt:
// bottom tabs at y = H-32, the dark mode switch at (W-30, 30); the Tasks sheet is anchored to the bottom.
// Writes gallery-<tab>-<light|dark>.png and tasks.png; exits 1 if a page failed to start or a shot is missing.
'use strict';
const http = require('http');
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const [galleryDir, tasksDir, outDir] = process.argv.slice(2);
if (!galleryDir || !tasksDir || !outDir) {
  console.error('usage: node tools/web-screens.js <gallery-dir> <tasks-dir> <out-dir>');
  process.exit(2);
}
fs.mkdirSync(outDir, { recursive: true });

const W = 390, H = 844;
const types = { '.html': 'text/html', '.js': 'text/javascript', '.wasm': 'application/wasm', '.png': 'image/png',
  '.json': 'application/json', '.webmanifest': 'application/manifest+json', '.data': 'application/octet-stream' };

// a static server for one directory (wasm needs http, not file://)
function serve(dir) {
  const server = http.createServer((req, res) => {
    let p = decodeURIComponent(new URL(req.url, 'http://x').pathname);
    if (p.endsWith('/')) p += 'index.html';
    const file = path.join(dir, path.normalize(p).replace(/^(\.\.[/\\])+/, ''));
    fs.readFile(file, (err, data) => {
      if (err) { res.writeHead(404); res.end('not found'); return; }
      res.writeHead(200, { 'Content-Type': types[path.extname(file)] || 'application/octet-stream' });
      res.end(data);
    });
  });
  return new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve(server)));
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function open(browser, dir) {
  const server = await serve(dir);
  const context = await browser.newContext({
    viewport: { width: W, height: H }, deviceScaleFactor: 2, isMobile: true, hasTouch: true,
    serviceWorkers: 'block',
  });
  const page = await context.newPage();
  page.on('console', (m) => { if (m.type() === 'error') console.log(`  [console] ${m.text()}`); });
  page.on('pageerror', (e) => console.log(`  [pageerror] ${e.message}`));
  await page.goto(`http://127.0.0.1:${server.address().port}/`);
  // started: the loader's status line is cleared and the canvas has its size
  await page.waitForFunction(() => {
    const s = document.getElementById('phpn-status');
    const c = document.getElementById('phpn-canvas');
    return s && s.textContent === '' && c && c.width > 0;
  }, null, { timeout: 60000 });
  await sleep(1500);
  // click, then the mouse to the app bar's corner (no hover highlight left on the tapped widget)
  const tap = async (x, y, ms = 900) => { await page.mouse.click(x, y); await page.mouse.move(1, 1); await sleep(ms); };
  const shot = async (name) => {
    await page.screenshot({ path: path.join(outDir, name) });
    console.log(`screenshot: ${name}`);
  };
  return { page, tap, shot, close: async () => { await context.close(); server.close(); } };
}

async function gallery(browser) {
  const g = await open(browser, galleryDir);
  const tabs = { basics: 0, inputs: 1, overlays: 2, lists: 3 };
  const tab = (name) => g.tap(W * (2 * tabs[name] + 1) / 8, H - 32);
  await g.shot('gallery-basics-light.png');
  for (const t of ['inputs', 'overlays', 'lists']) { await tab(t); await g.shot(`gallery-${t}-light.png`); }
  await g.tap(W - 30, 30); // dark mode
  await g.shot('gallery-lists-dark.png');
  for (const t of ['overlays', 'inputs', 'basics']) { await tab(t); await g.shot(`gallery-${t}-dark.png`); }
  await g.close();
}

async function tasks(browser) {
  const t = await open(browser, tasksDir);
  // as tools/ios-tasks-demo.txt: add three tasks (+, the Task field, type, Add), tick one
  for (const text of ['Buy milk', 'Try phpn on the web', 'Call the dentist']) {
    await t.tap(W - 48, H - 51, 700);
    await t.tap(W / 2, H - 188, 300);
    await t.page.keyboard.type(text);
    await sleep(200);
    await t.tap(W / 2, H - 54, 900);
  }
  await t.tap(38, 360, 3500); // and the "Added: ..." toast (2.4 s) is gone
  await t.shot('tasks.png');
  await t.close();
}

(async () => {
  const browser = await chromium.launch();
  let failed = 0;
  for (const [name, run] of [['gallery', gallery], ['tasks', tasks]]) {
    try { await run(browser); } catch (e) { console.error(`${name}: ${e.message}`); failed++; }
  }
  await browser.close();
  process.exit(failed ? 1 : 0);
})();
