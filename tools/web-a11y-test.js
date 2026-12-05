#!/usr/bin/env node
// Browser test of the web accessibility mirror and input extras (runtime/web/ui_extras.js), without emcc:
// the semantic trees come from a headless run of an app (the script command "dump a11y-json", one tree per line),
// and the page stands in for the wasm side (a canvas, the hidden input and the event queue the C side reads).
// Usage: node tools/web-a11y-test.js TREES.jsonl   (needs the playwright package; PHPN_CHROME=path to a browser)
//        node tools/web-a11y-test.js --app DIR      a web build of tests/cases/71_a11y_rtl (phpn build --target web
//                                                   -o DIR/index.html): the real mirror, actions and IME end to end
// Checks: ARIA roles, names, values and states in the browser's accessibility tree; activating a button, typing
// into a text field and moving a slider queue the right "a11y" actions; focus follows the app; the element identity
// survives updates; IME composition, right click, touch and dropped files produce their events.
'use strict';
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const [treesFile, appDir] = process.argv.slice(2);
if (treesFile === '--app') {
  require('./web-a11y-app.js')(appDir, chromium).then((f) => process.exit(f ? 1 : 0), (e) => { console.error(e); process.exit(1); });
  return;
}
if (!treesFile) {
  console.error('usage: node tools/web-a11y-test.js TREES.jsonl');
  process.exit(2);
}
const trees = fs.readFileSync(treesFile, 'utf8').split('\n').filter((l) => l.trim().startsWith('{'));
const extras = fs.readFileSync(path.join(__dirname, '..', 'runtime', 'web', 'ui_extras.js'), 'utf8');

const page0 = `<!doctype html><html><body style="margin:0">
<canvas id="phpn-canvas" style="width:360px;height:640px"></canvas>
<script>
var Module = {phpnDpr: 1, phpnEvents: []};
Module['canvas'] = document.getElementById('phpn-canvas');
var input = document.createElement('input');
input.style.cssText = 'position:fixed;left:-1000px;top:0;opacity:0;width:1px;height:1px';
document.body.appendChild(input);
Module.phpnInput = input;
input.addEventListener('input', function () { if (input.value !== '') { Module.phpnEvents.push([6, input.value]); input.value = ''; } });
var files = {};
Module['FS'] = {mkdir: function () {}, writeFile: function (p, d) { files[p] = d.length; }};
</script>
<script>${extras}</script>
<script>Module['phpnInputExtras'](Module['canvas'], input, Module.phpnEvents);</script>
</body></html>`;

let failed = 0;
function check(ok, what) {
  console.log((ok ? 'ok   ' : 'FAIL ') + what);
  if (!ok) failed++;
}

(async () => {
  const browser = await chromium.launch({ executablePath: process.env.PHPN_CHROME || undefined });
  const page = await browser.newPage({ viewport: { width: 400, height: 700 } });
  await page.setContent(page0);
  const events = () => page.evaluate(() => Module.phpnEvents.splice(0));
  const tree0 = JSON.parse(trees[0]);
  await page.evaluate((j) => Module['phpnA11y'](j), trees[0]);

  // the browser's view: roles and names (what a screen reader gets)
  const snap = await page.locator('#phpn-a11y').ariaSnapshot();
  console.log(snap.split('\n').map((l) => '     ' + l).join('\n'));
  check(/toolbar "Settings"/.test(snap), 'toolbar named by the app bar title');
  check(/heading "Profile" \[level=2\]/.test(snap), 'heading');
  check(/textbox "Name"/.test(snap), 'text field with its label');
  check(/checkbox "Agree"/.test(snap) && !/checkbox "Agree" \[checked\]/.test(snap), 'unchecked checkbox');
  check(/switch "Wi-Fi" \[checked\]/.test(snap), 'checked switch');
  check(/button "Save"/.test(snap) && /button "Delete"/.test(snap), 'buttons named by their text and label=');
  check(/progressbar/.test(snap), 'progress bar');
  check(/img "Company logo"/.test(snap), 'image named by alt');
  check(/list "Order"/.test(snap) && /button "Reorder One"/.test(snap), 'reorderable list and its handles');

  // bounds: the mirror elements sit over the widgets (logical px = CSS px)
  const box = await page.getByRole('button', { name: 'Save' }).boundingBox();
  const save = (function find(n) { if (n.label === 'Save') return n; for (const k of n.c || []) { const f = find(k); if (f) return f; } return null; })(tree0);
  check(box && Math.abs(box.x - save.b[0]) < 1 && Math.abs(box.y - save.b[1]) < 1 && Math.abs(box.width - save.b[2]) < 1, 'element bounds follow the widget');

  // activation: a screen reader "click" queues an a11y tap with the node id
  await page.getByRole('button', { name: 'Save' }).evaluate((el) => el.click());
  let ev = await events();
  check(ev.length === 1 && ev[0][0] === 13 && ev[0][1] === 'tap\n' && ev[0][2] === save.id, 'button activation -> a11y tap #id');

  // typing into the mirrored text field: focus, then set with the whole value
  await page.getByRole('textbox', { name: 'Name' }).focus();
  await page.keyboard.type('Ada');
  ev = await events();
  check(ev.some((e) => e[0] === 13 && e[1] === 'focus\n'), 'text field focus -> a11y focus');
  check(ev.length > 0 && ev[ev.length - 1][0] === 13 && ev[ev.length - 1][1] === 'set\nAda', 'typing -> a11y set=Ada');

  // Tab on a mirror element goes to the app (it moves its own focus; the mirror follows)
  await page.keyboard.press('Tab');
  ev = await events();
  check(ev.length === 1 && ev[0][0] === 5 && ev[0][1] === 'Tab', 'Tab is handed to the app');

  // an update keeps the elements (and so the focus); the app's focused node takes the DOM focus
  const agreeId = (function find(n) { if (n.label === 'Agree') return n.id; for (const k of n.c || []) { const f = find(k); if (f) return f; } return null; })(tree0);
  const t2 = JSON.parse(trees[0]);
  (function walk(n) { n.states = (n.states || []).filter((s) => s !== 'focused'); if (n.id === agreeId) n.states.push('focused'); (n.c || []).forEach(walk); })(t2);
  await page.evaluate((j) => Module['phpnA11y'](j), JSON.stringify(t2));
  const active = await page.evaluate(() => document.activeElement && document.activeElement.getAttribute('aria-label'));
  check(active === 'Agree', 'focus follows the app\'s focused node');

  // the context menu tree (second dump): menu and items replace the page, the removed elements are gone
  if (trees[1]) {
    await page.evaluate((j) => Module['phpnA11y'](j), trees[1]);
    const snap2 = await page.locator('#phpn-a11y').ariaSnapshot();
    check(/menu/.test(snap2) && /menuitem "Copy"/.test(snap2) && /menuitem "Select all"/.test(snap2), 'context menu with its items');
    check(!/button "Save"/.test(snap2), 'nodes no longer in the tree are removed');
  }

  // IME composition on the hidden input: compose events, then the committed text, no stray "input" text
  await events();
  await page.evaluate(() => {
    const i = Module.phpnInput;
    i.dispatchEvent(new CompositionEvent('compositionstart', { data: '' }));
    i.value = 'に';
    i.dispatchEvent(new CompositionEvent('compositionupdate', { data: 'に' }));
    i.dispatchEvent(new InputEvent('input', { data: 'に', isComposing: true }));
    i.value = 'にほ';
    i.dispatchEvent(new CompositionEvent('compositionupdate', { data: 'にほ' }));
    i.dispatchEvent(new InputEvent('input', { data: 'にほ', isComposing: true }));
    i.value = '日本';
    i.dispatchEvent(new CompositionEvent('compositionend', { data: '日本' }));
    i.dispatchEvent(new InputEvent('input', { data: '日本', isComposing: false }));
  });
  ev = await events();
  check(JSON.stringify(ev) === JSON.stringify([[9, '', -1], [9, 'に', 1], [9, 'にほ', 2], [9, '', -1], [6, '日本']]),
    'composition -> compose events, then the text once: ' + JSON.stringify(ev));

  // the caret rect moves the hidden input (the candidate window opens there)
  await page.evaluate(() => Module['phpnImeRect'](40, 150, 2, 22));
  const ib = await page.evaluate(() => [Module.phpnInput.style.left, Module.phpnInput.style.top]);
  check(ib[0] === '40px' && ib[1] === '150px', 'IME caret rect positions the hidden input');

  // right click: a button-3 pointer event, and no browser context menu
  await page.mouse.click(100, 200, { button: 'right' });
  ev = await events();
  check(ev.some((e) => e[0] === 14 && e[1] === 'down' && e[4] === 3) && ev.some((e) => e[0] === 14 && e[1] === 'up'), 'right click -> pointer events with button 3');
  const prevented = await page.evaluate(() => {
    const e = new MouseEvent('contextmenu', { bubbles: true, cancelable: true });
    Module['canvas'].dispatchEvent(e);
    return e.defaultPrevented;
  });
  check(prevented, 'the browser\'s context menu is suppressed on the canvas');

  // a dropped file: stored under /drop/, then one drop event with its path
  await page.evaluate(() => {
    const dt = new DataTransfer();
    dt.items.add(new File(['hello'], 'notes.txt', { type: 'text/plain' }));
    Module['canvas'].dispatchEvent(new DragEvent('dragover', { dataTransfer: dt, clientX: 50, clientY: 60, bubbles: true, cancelable: true }));
    Module['canvas'].dispatchEvent(new DragEvent('drop', { dataTransfer: dt, clientX: 50, clientY: 60, bubbles: true, cancelable: true }));
  });
  await page.waitForTimeout(100);
  ev = await events();
  const stored = await page.evaluate(() => files['/drop/notes.txt']);
  check(ev.some((e) => e[0] === 10) && ev.some((e) => e[0] === 12 && e[1] === '/drop/notes.txt' && e[2] === 50 && e[3] === 60) && stored === 5,
    'file drop -> dragover, file written to /drop/, drop event');

  await browser.close();
  console.log(failed ? `${failed} failed` : 'all passed');
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
