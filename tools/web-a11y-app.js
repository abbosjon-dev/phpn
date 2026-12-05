// End-to-end part of tools/web-a11y-test.js: a web build of tests/cases/71_a11y_rtl in headless Chrome.
// The accessibility mirror is built by the app itself (__ui_a11y -> runtime/web/ui_extras.js); activating mirror
// elements runs the app's handlers (checked in the mirrored tree as it updates); Tab moves the app's
// focus and the DOM focus follows; IME composition on the hidden input reaches the focused field.
'use strict';
const http = require('http');
const fs = require('fs');
const path = require('path');

const types = { '.html': 'text/html', '.js': 'text/javascript', '.wasm': 'application/wasm', '.png': 'image/png',
  '.json': 'application/json', '.webmanifest': 'application/manifest+json' };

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

module.exports = async function (dir, chromium) {
  let failed = 0;
  const check = (ok, what) => { console.log((ok ? 'ok   ' : 'FAIL ') + what); if (!ok) failed++; };
  const server = await serve(dir);
  const browser = await chromium.launch({ executablePath: process.env.PHPN_CHROME || undefined });
  const page = await browser.newPage({ viewport: { width: 360, height: 640 } });
  await page.goto(`http://127.0.0.1:${server.address().port}/`);
  await page.waitForSelector('#phpn-a11y [role=heading]', { state: 'attached', timeout: 30000 });
  const snap = await page.locator('#phpn-a11y').ariaSnapshot();
  console.log(snap.split('\n').map((l) => '     ' + l).join('\n'));
  check(/heading "Profile"/.test(snap) && /textbox "Name"/.test(snap) && /switch "Wi-Fi" \[checked\]/.test(snap), 'the app publishes its tree');

  const tree = () => page.locator('#phpn-a11y').ariaSnapshot();
  const until = async (re, ms = 3000) => {
    for (let t = 0; t < ms; t += 100) {
      if (re.test(await tree())) return true;
      await page.waitForTimeout(100);
    }
    return false;
  };
  // (the app's stdout reaches the console only when it exits: its effects are checked in the mirrored tree)
  await page.getByRole('checkbox', { name: 'Agree' }).evaluate((el) => el.click());
  check(await until(/checkbox "Agree" \[checked\]/), 'activating the checkbox element toggles it in the app');
  await page.getByRole('switch', { name: 'Wi-Fi' }).evaluate((el) => el.click());
  check(await until(/switch "Wi-Fi"(?! \[checked\])/), 'activating the switch turns it off');

  // a screen reader user types into the mirrored field: the app's value follows
  await page.getByRole('textbox', { name: 'Name' }).focus();
  await page.keyboard.type('Ada');
  check(await until(/textbox "Name": Ada/), 'typing into the mirrored field sets the app\'s value');

  // Tab on a mirror element: the app moves its focus, the DOM focus follows
  await page.keyboard.press('Tab');
  let active = '';
  for (let t = 0; t < 30 && active !== 'Agree'; t++) {
    await page.waitForTimeout(100);
    active = await page.evaluate(() => document.activeElement && document.activeElement.getAttribute('aria-label'));
  }
  check(active === 'Agree', 'Tab: the app moves its focus, the DOM focus follows (now on "' + active + '")');

  // a reorder handle: arrow keys move the row (increment / decrement)
  await page.getByRole('button', { name: 'Reorder One' }).focus();
  await page.keyboard.press('ArrowDown');
  check(await until(/button "Reorder Two"[\s\S]*button "Reorder One"/), 'ArrowDown on a reorder handle moves its row down');

  // IME on the canvas path: a tap on the field focuses the hidden input; composition reaches the field
  await page.evaluate(() => document.activeElement && document.activeElement.blur());
  await page.mouse.click(300, 163);
  await page.waitForTimeout(300);
  await page.keyboard.press('End');
  await page.evaluate(() => {
    const i = document.activeElement;
    i.dispatchEvent(new CompositionEvent('compositionstart', { data: '' }));
    i.dispatchEvent(new CompositionEvent('compositionupdate', { data: 'ü' }));
  });
  await page.waitForTimeout(300);
  const ime = await page.evaluate(() => [document.activeElement.tagName, document.activeElement.style.left, document.activeElement.style.top]);
  check(ime[0] === 'INPUT' && ime[1] !== '-1000px' && parseFloat(ime[2]) > 100, 'the hidden input sits at the caret (' + ime.join(', ') + ')');
  check(await until(/textbox "Name": Ada(?!ü)/), 'the preedit is not part of the value');
  await page.evaluate(() => document.activeElement.dispatchEvent(new CompositionEvent('compositionend', { data: 'ü' })));
  check(await until(/textbox "Name": Adaü/), 'composition commits into the focused field');

  await browser.close();
  server.close();
  console.log(failed ? `${failed} failed` : 'all passed');
  return failed;
};
