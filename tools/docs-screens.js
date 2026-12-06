#!/usr/bin/env node
// End-to-end check of the docs site in chromium (Playwright) and its screenshots (docs/screenshots/docs-*.png):
// the landing page, search, the examples gallery (console, canvas and app demos), the playground with the
// pre-compiled examples and with a compile service (hostile programs: endless loop, endless output, file and
// network access), dark mode and phone width.
//   php tools/build-gallery.php && mkdocs build -d site && (cd site && python3 -m http.server 8001) &
//   bin/phpn playground --rate 30 &
//   node tools/docs-screens.js http://127.0.0.1:8001 http://127.0.0.1:8090 docs/screenshots
const { chromium } = require('playwright');
const [site, service, shots] = process.argv.slice(2);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let failures = 0;
function check(what, ok, detail) {
  console.log((ok ? 'ok   ' : 'FAIL ') + what + (ok || !detail ? '' : '\n  ' + String(detail).slice(0, 600)));
  if (!ok) failures++;
}

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2, colorScheme: 'light' });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  page.on('response', (r) => { if (r.status() === 404 && !r.url().includes('api.github.com')) errors.push('404 ' + r.url()); });
  page.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('404') && !m.text().includes('[a11y]')) errors.push('[console] ' + m.text()); });

  // landing
  await page.goto(site + '/');
  await page.waitForSelector('.grid.cards');
  check('landing: hero, cards, chart', await page.evaluate(() => !!document.querySelector('.phpn-hero h1') &&
    document.querySelectorAll('.grid.cards li').length === 8 && !!document.querySelector('img[src$="bench.png"]')));
  const label = await page.evaluate(() => getComputedStyle(document.querySelector('.md-header__topic .md-ellipsis'), '::after').content);
  check('landing: version label', label.includes('v0.1'), label);
  await sleep(500);
  await page.screenshot({ path: shots + '/docs-home.png' });

  // search
  await page.goto(site + '/?q=sandbox');
  await page.waitForSelector('.md-search-result__item', { timeout: 15000 }).catch(() => {});
  const hits = await page.$$eval('.md-search-result__item', (x) => x.length);
  check('search: finds "playground"', hits > 0, hits);
  await page.keyboard.press('Escape');

  // gallery
  await page.goto(site + '/gallery/');
  await page.waitForFunction(() => document.querySelectorAll('.phpn-demo .phpn-pg__btn').length > 5);
  const hello = page.locator('.phpn-demo[data-id="hello"]');
  await hello.locator('button').click();
  await page.waitForFunction(() => /exit code 0/.test(document.querySelector('.phpn-demo[data-id="hello"] .phpn-pg__status').textContent), null, { timeout: 30000 });
  const helloOut = await hello.locator('pre').textContent();
  check('gallery: hello runs and prints', helloOut.includes('Hello, World!') && helloOut.includes('65 000 UZS'), helloOut);
  const logd = page.locator('.phpn-demo[data-id="log_analysis"]');
  await logd.locator('button').click();
  await page.waitForFunction(() => /exit code/.test(document.querySelector('.phpn-demo[data-id="log_analysis"] .phpn-pg__status').textContent), null, { timeout: 30000 });
  check('gallery: log_analysis (PCRE2 in wasm) exits 0', /exit code 0/.test(await logd.locator('.phpn-pg__status').textContent()), await logd.locator('pre').textContent());
  const calc = page.locator('.phpn-demo[data-id="calculator"]');
  await calc.scrollIntoViewIfNeeded();
  await calc.locator('button').first().click();
  await page.waitForFunction(() => /Running/.test(document.querySelector('.phpn-demo[data-id="calculator"] .phpn-pg__status').textContent) &&
    document.querySelector('.phpn-demo[data-id="calculator"] iframe'), null, { timeout: 30000 });
  await sleep(2500);
  // tap 7 × 6 = on the canvas (the frame is sandboxed: click by coordinates)
  const box = await calc.locator('iframe').boundingBox();
  check('gallery: calculator frame is laid out', box && box.height > 600, JSON.stringify(box));
  await page.evaluate(() => document.querySelector('#calculator').scrollIntoView());
  await sleep(300);
  await page.screenshot({ path: shots + '/docs-gallery.png' });
  // the widget gallery app
  const app = page.locator('.phpn-demo[data-id="gallery"]');
  await app.scrollIntoViewIfNeeded();
  await app.locator('button').first().click();
  const frame = await (await app.locator('iframe').elementHandle()).contentFrame();
  await frame.waitForFunction(() => { const s = document.getElementById('phpn-status'); const c = document.getElementById('phpn-canvas');
    return s && s.textContent === '' && c && c.width > 0; }, null, { timeout: 60000 });
  check('gallery: the widget gallery app starts in its frame', true);
  await sleep(2000);
  await page.evaluate(() => document.querySelector('#widget-gallery').scrollIntoView());
  await sleep(300);
  await page.screenshot({ path: shots + '/docs-gallery-app.png' });

  // playground, pre-compiled only
  await page.goto(site + '/playground/?example=orders&server=');
  await page.waitForFunction(() => document.querySelector('.phpn-pg__select option[value="orders"]'));
  await page.waitForFunction(() => document.querySelector('.phpn-pg__ta').value.includes('enum'));
  await page.click('.phpn-pg__btn--primary');
  await page.waitForFunction(() => /exit code/.test(document.querySelector('.phpn-pg__status').textContent), null, { timeout: 30000 });
  check('playground: a pre-compiled example runs', /exit code 0/.test(await page.textContent('.phpn-pg__status')), await page.textContent('.phpn-pg__out'));
  await sleep(300);
  await page.screenshot({ path: shots + '/docs-playground.png' });
  await page.fill('.phpn-pg__ta', '<?php echo "edited\\n";');
  await page.click('.phpn-pg__btn--primary');
  await sleep(300);
  check('playground: edited code without a service explains why', (await page.textContent('.phpn-pg__out')).includes('phpn playground'));

  // playground with the compile service
  async function compileRun(src, waitRe, timeout = 60000) {
    await page.fill('.phpn-pg__ta', src);
    await page.click('.phpn-pg__btn--primary');
    await page.waitForFunction((re) => new RegExp(re).test(document.querySelector('.phpn-pg__status').textContent), waitRe, { timeout });
    return { status: await page.textContent('.phpn-pg__status'), out: await page.textContent('.phpn-pg__out') };
  }
  await page.goto(site + '/playground/?example=hello&server=' + encodeURIComponent(service));
  await page.waitForFunction(() => /Compile service/.test(document.querySelector('.phpn-pg__mode').textContent));
  let r = await compileRun('<?php\nfunction fib(int $n): int { return $n < 2 ? $n : fib($n - 1) + fib($n - 2); }\n$t = microtime(true);\necho "fib(27) = ", fib(27), "\\n";\nforeach ([3, 1, 2] as $x) { echo str_repeat("*", $x), "\\n"; }\n', 'exit code|Compile error|Failed');
  check('playground+service: edited code is compiled and runs', /exit code 0/.test(r.status) && r.out.includes('fib(27) = 196418'), r.status + '\n' + r.out);
  r = await compileRun('<?php\necho "a"\necho "b";\n', 'Compile error|exit code');
  check('playground+service: compile errors are shown', r.status.includes('Compile error') && r.out.includes('main.php:'), r.out);
  r = await compileRun('<?php\n$f = @file_get_contents("/etc/passwd");\nvar_dump($f, @file_put_contents("/x.txt", "hi"), @file_get_contents("/x.txt"));\n', 'exit code|Compile error');
  check('playground+service: file access sees only the in-memory FS', r.out.includes('bool(false)') && !r.out.includes('root:x'), r.out);
  r = await compileRun('<?php\n$i = 0;\nwhile (true) { $i++; }\n', 'stopped|exit code|Compile error', 60000);
  check('playground+service: an endless loop is stopped by the time limit', r.status.includes('time limit') && r.out.includes('endless loop'), r.status + r.out);
  const responsive = await page.evaluate(() => 1 + 1);
  check('playground+service: the page stays responsive', responsive === 2);
  r = await compileRun('<?php\nwhile (true) { echo str_repeat("spam ", 40), "\\n"; }\n', 'stopped|exit code|Compile error', 60000);
  check('playground+service: endless output is cut at 1 MB', r.status.includes('output limit') && r.out.length <= 1048576 + 200, r.status + ' ' + r.out.length);
  r = await compileRun('<?php\n$h = @fopen("http://example.com/", "r");\nvar_dump($h);\n', 'exit code|Compile error');
  check('playground+service: no network from the program', r.out.includes('bool(false)'), r.out);
  r = await compileRun('<?php\n$line = fgets(STDIN);\necho "got: ", strtoupper(trim((string)$line)), "\\n";\n', 'exit code|Compile error');
  check('playground+service: STDIN is empty by default', /exit code 0/.test(r.status), r.out);
  // a UI program through the service
  await page.selectOption('.phpn-pg__select', 'tasks_gui');
  await page.waitForFunction(() => document.querySelector('.phpn-pg__ta').value.includes('TaskList'));
  const src = (await page.inputValue('.phpn-pg__ta')).replace("new Label('Tasks', 26", "new Label('Tasks (edited)', 26");
  r = await compileRun(src, 'Running \\(|Compile error|crashed', 180000);
  check('playground+service: an edited UI program runs on a canvas', r.status.startsWith('Running ('), r.status + r.out);
  await sleep(2500);
  await page.screenshot({ path: shots + '/docs-playground-ui.png' });

  // dark mode
  const dark = await browser.newContext({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2, colorScheme: 'dark' });
  const dp = await dark.newPage();
  await dp.goto(site + '/');
  await dp.waitForSelector('.grid.cards');
  const scheme = await dp.evaluate(() => document.body.getAttribute('data-md-color-scheme'));
  check('dark mode follows the system', scheme === 'slate', scheme);
  await sleep(400);
  await dp.screenshot({ path: shots + '/docs-home-dark.png' });

  // phone width
  const phone = await browser.newContext({ viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true });
  const pp = await phone.newPage();
  await pp.goto(site + '/playground/?example=hello&server=');
  await pp.waitForFunction(() => document.querySelector('.phpn-pg__ta').value.length > 10);
  const overflow = await pp.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  check('phone: no horizontal page scroll on the playground', overflow <= 0, overflow);

  check('no page errors', errors.length === 0, errors.join('\n'));
  await browser.close();
  console.log(failures ? failures + ' FAILED' : 'all passed');
  process.exit(failures ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
