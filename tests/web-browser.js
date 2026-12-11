// Runs phpn pages in headless Chromium (Playwright) for tests/web-browser.php.
//   node tests/web-browser.js <jobs.json>
// jobs.json: [{ name, url, mode: 'jspi' | 'asyncify', jsFlags, noProbe, timeout }]. With mode 'asyncify'
// WebAssembly.Suspending is removed before the page loads, so its loader starts the ASYNCIFY build. Prints one JSON
// line per job: { name, mode, build (the .js the page started), out (lines), code (exit status, or null), error }.
'use strict';
const fs = require('fs');
const { chromium } = require('playwright');

async function run(job) {
  const args = job.jsFlags ? [`--js-flags=${job.jsFlags}`] : [];
  const browser = await chromium.launch({ args });
  const res = { name: job.name, mode: job.mode, build: null, out: [], code: null, error: null };
  try {
    const page = await browser.newPage();
    page.on('request', (r) => {
      const m = /\/([^/?]+\.js)(\?|$)/.exec(r.url());
      if (m && m[1] !== 'sw.js') res.build = m[1];
    });
    page.on('pageerror', (e) => { res.error = res.error || String(e && e.message || e); });
    await page.addInitScript(({ mode, noProbe }) => {
      if (mode === 'asyncify') delete WebAssembly.Suspending;
      const st = window.__phpn = { out: [], code: null };
      // the page's `var Module = {...}`: its output and exit status come here
      let m;
      Object.defineProperty(window, 'Module', {
        configurable: true,
        get() { return m; },
        set(v) {
          m = v;
          if (!v) return;
          v.print = (t) => st.out.push(String(t));
          v.printErr = () => {};
          v.phpnDone = (c) => { if (st.code === null) st.code = c; };
          if (noProbe) v.phpnNoStackProbe = true;
        },
      });
    }, { mode: job.mode, noProbe: !!job.noProbe });
    await page.goto(job.url);
    const deadline = Date.now() + (job.timeout || 120000);
    for (;;) {
      const st = await page.evaluate(() => ({ out: window.__phpn.out.slice(), code: window.__phpn.code }));
      res.out = st.out;
      res.code = st.code;
      if (st.code !== null || res.error) break;
      if (Date.now() > deadline) {
        res.error = 'timed out';
        break;
      }
      await new Promise((r) => setTimeout(r, 100));
    }
  } finally {
    await browser.close();
  }
  return res;
}

(async () => {
  const jobs = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
  for (const job of jobs) {
    let res;
    try {
      res = await run(job);
    } catch (e) {
      res = { name: job.name, mode: job.mode, build: null, out: [], code: null, error: String(e && e.message || e) };
    }
    process.stdout.write(JSON.stringify(res) + '\n');
  }
})();
