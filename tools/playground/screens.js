#!/usr/bin/env node
// End-to-end check of the playground service's own page in chromium (Playwright), with screenshots
// (docs/screenshots/playground-*.png): a snippet compiled by the service and run in the browser, the share dialog,
// opening a short link (?s=ID) and a link that carries the code (#code=...), running on the server (--run) with
// its time and output limits, and the static mode of the docs site (no service: only #code= links).
//
//   bin/phpn playground --port 8090 --run --rate 0 &
//   node tools/playground/screens.js http://127.0.0.1:8090 http://127.0.0.1:8091 docs/screenshots
//
// The second URL serves a static copy of the page without a service (tests/playground.php --ui starts both).
const { chromium } = require('playwright');
const [service, staticSite, shots] = process.argv.slice(2);
if (!service || !staticSite || !shots) {
  console.error('usage: node tools/playground/screens.js <service URL> <static page URL> <screenshot dir>');
  process.exit(2);
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let failures = 0;
function check(what, ok, detail) {
  console.log((ok ? 'ok   ' : 'FAIL ') + what + (ok || !detail ? '' : '\n  ' + String(detail).slice(0, 600)));
  if (!ok) failures++;
}

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 820 }, deviceScaleFactor: 2, colorScheme: 'light' });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  page.on('console', (m) => { if (m.type() === 'error') errors.push('[console] ' + m.text()); });
  const status = () => page.textContent('.phpn-pg__status');
  const output = () => page.textContent('.phpn-pg__out');
  async function waitStatus(re, timeout = 120000) {
    await page.waitForFunction((r) => new RegExp(r).test(document.querySelector('.phpn-pg__status').textContent), re, { timeout });
    return { status: await status(), out: await output() };
  }

  // 1. the service's page: a snippet, compiled by the service, run in the browser
  await page.goto(service + '/');
  await page.waitForFunction(() => /Compile service/.test(document.querySelector('.phpn-pg__mode').textContent));
  check('page: server mode picked from data-server', true);
  const where = await page.isVisible('.phpn-pg__where');
  check('page: "Run on the server" offered (the service runs with --run)', where);
  await page.selectOption('.phpn-pg__select', 'classes');
  let r = await waitStatus('exit code|Compile error|Failed');
  check('snippet: compiled by the service, runs in the browser', /exit code 0/.test(r.status) && r.out.includes('Circle') && r.out.includes('Rect'), r.status + '\n' + r.out);
  await sleep(300);
  await page.screenshot({ path: shots + '/playground-run.png' });

  // the same source again: the service answers from its cache
  await page.click('.phpn-pg__btn--primary');
  r = await waitStatus('exit code|Compile error|Failed');
  check('compile cache: a second run of the same source is a cache hit', r.status.includes('(cached)'), r.status);

  // 2. share: a short link stored by the service, and a link with the code inside
  const edited = (await page.inputValue('.phpn-pg__ta')).replace('new Circle(0.5)', 'new Circle(0.5), new Rect(1, 1)');
  await page.fill('.phpn-pg__ta', edited);
  await page.click('text=Share');
  await page.waitForFunction(() => /[?&]s=[A-Za-z0-9_-]{10}/.test(document.querySelector('.phpn-pg__dialog input').value));
  await page.waitForFunction(() => /#code=/.test(document.querySelectorAll('.phpn-pg__dialog input')[1].value));
  const shortLink = await page.inputValue('.phpn-pg__dialog input >> nth=0');
  const longLink = await page.inputValue('.phpn-pg__dialog input >> nth=1');
  check('share: short link ?s=ID', /\?s=[A-Za-z0-9_-]{10}$/.test(shortLink), shortLink);
  check('share: link with the code (#code=, deflate + base64url)', /#code=[A-Za-z0-9_-]+$/.test(longLink), longLink);
  await sleep(300);
  await page.screenshot({ path: shots + '/playground-share.png' });
  await page.click('.phpn-pg__dialog >> text=Close');

  // opening both links in a fresh page restores the edited source
  const p2 = await ctx.newPage();
  await p2.goto(shortLink);
  await p2.waitForFunction(() => /Shared program loaded|Could not/.test(document.querySelector('.phpn-pg__status').textContent));
  check('share: the short link opens the edited source', (await p2.inputValue('.phpn-pg__ta')) === edited, await p2.textContent('.phpn-pg__status'));
  await p2.goto(longLink);
  await p2.waitForFunction(() => /Shared program loaded|Could not/.test(document.querySelector('.phpn-pg__status').textContent));
  check('share: the #code= link opens the edited source', (await p2.inputValue('.phpn-pg__ta')) === edited, await p2.textContent('.phpn-pg__status'));
  await p2.goto(service + '/?s=AAAAAAAAAA');
  await p2.waitForFunction(() => /Could not|loaded/.test(document.querySelector('.phpn-pg__status').textContent));
  check('share: an unknown id is reported', (await p2.textContent('.phpn-pg__status')).includes('no such snippet'), await p2.textContent('.phpn-pg__status'));
  await p2.close();

  // 3. running on the server: output, STDIN, the time limit, the output limit
  await page.selectOption('.phpn-pg__where', 'server');
  await page.selectOption('.phpn-pg__select', 'stdin');
  await page.click('.phpn-pg__stdinbox summary');
  await page.fill('.phpn-pg__stdin', 'hello\nphpn\n');
  await page.click('.phpn-pg__btn--primary');
  r = await waitStatus('on the server|Failed|Compile error');
  check('server run: STDIN and output', r.status.includes('exit code 0') && r.out.includes('1: olleh') && r.out.includes('2 line(s)'), r.status + '\n' + r.out);
  await page.selectOption('.phpn-pg__select', 'loop');
  r = await waitStatus('on the server|Failed|Compile error', 60000);
  check('server run: an endless loop is killed by the time limit', r.status.includes('time limit') && r.out.includes('endless loop'), r.status + '\n' + r.out);
  await sleep(300);
  await page.screenshot({ path: shots + '/playground-server-limits.png' });
  await page.fill('.phpn-pg__ta', '<?php\nwhile (true) { echo str_repeat("spam ", 40), "\\n"; }\n');
  await page.click('.phpn-pg__btn--primary');
  r = await waitStatus('on the server|Failed|Compile error', 60000);
  check('server run: endless output is cut at the output limit', r.status.includes('output limit') && r.out.length < 70000, r.status + ' ' + r.out.length);
  await page.selectOption('.phpn-pg__where', 'browser');

  // 4. the static docs site (no service): a #code= link still opens; running explains what is missing
  const s = await ctx.newPage();
  s.on('pageerror', (e) => errors.push('[static] ' + e.message));
  await s.goto(staticSite + '/index.html?server=' + longLink.slice(longLink.indexOf('#')));
  await s.waitForFunction(() => /Shared program loaded|Could not/.test(document.querySelector('.phpn-pg__status').textContent));
  check('static mode: no service, the #code= link opens', (await s.inputValue('.phpn-pg__ta')) === edited
    && (await s.textContent('.phpn-pg__mode')).includes('Pre-compiled examples only'), await s.textContent('.phpn-pg__status'));
  await s.click('.phpn-pg__btn--primary');
  check('static mode: Run explains that a compile service is needed', (await s.textContent('.phpn-pg__out')).includes('phpn playground'));
  await s.click('text=Share');
  await s.waitForFunction(() => /#code=/.test(document.querySelectorAll('.phpn-pg__dialog input')[1].value));
  check('static mode: share offers only the link with the code', await s.isHidden('.phpn-pg__share-row >> nth=0'));
  await sleep(300);
  await s.screenshot({ path: shots + '/playground-static-share.png' });
  await s.close();

  // 5. phone width: no horizontal scroll
  const phone = await browser.newContext({ viewport: { width: 390, height: 800 }, deviceScaleFactor: 2 });
  const pp = await phone.newPage();
  await pp.goto(service + '/');
  await pp.waitForSelector('.phpn-pg__ta');
  const overflow = await pp.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  check('phone: no horizontal page scroll', overflow <= 0, overflow);
  await phone.close();

  check('no page errors', errors.length === 0, errors.join('\n'));
  await browser.close();
  console.log(failures ? failures + ' FAILED' : 'all passed');
  process.exit(failures ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
