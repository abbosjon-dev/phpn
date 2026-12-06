/*
 * The docs playground (docs/playground.md, and the page `phpn playground` serves) and the live demos of the
 * examples gallery (docs/gallery.md). Needs phpn-run.js.
 *
 *   <div id="phpn-playground" data-base="../demos/" data-server=""></div>
 *   <div class="phpn-demo" data-base="../demos/" data-id="hello"></div>
 *
 * data-base: the directory of the pre-built examples (tools/build-gallery.php: examples.json + <id>.js/.wasm).
 * Compile service (`phpn playground`): ?server=URL, the URL saved in this browser, data-server, or "server" in
 * <base>config.json — in that order. Without one only the unmodified pre-built examples run: phpn compiles PHP to
 * native code with a C compiler, which cannot run inside a static page.
 */
(function () {
  'use strict';

  var STORE = 'phpn-playground-server';
  var manifests = {};

  function el(tag, attrs, children) {
    var e = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') e.textContent = attrs[k];
      else if (k === 'class') e.className = attrs[k];
      else if (k.slice(0, 2) === 'on') e.addEventListener(k.slice(2), attrs[k]);
      else e.setAttribute(k, attrs[k]);
    });
    (children || []).forEach(function (c) { if (c) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return e;
  }

  function baseUrl(node) {
    return new URL(node.getAttribute('data-base') || './', location.href).href;
  }

  function manifest(base) {
    if (!manifests[base]) {
      manifests[base] = fetch(base + 'examples.json', { cache: 'no-cache' })
        .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
        .then(function (m) { return m.examples || []; })
        .catch(function () { return null; });   // not built (tools/build-gallery.php)
    }
    return manifests[base];
  }

  function loadBuild(base, ex) {
    return Promise.all([
      fetch(base + ex.js).then(function (r) { if (!r.ok) throw new Error(ex.js + ': HTTP ' + r.status); return r.text(); }),
      fetch(base + ex.wasm).then(function (r) { if (!r.ok) throw new Error(ex.wasm + ': HTTP ' + r.status); return r.arrayBuffer(); })
    ]).then(function (a) { return { js: a[0], wasm: a[1] }; });
  }

  function size(n) {
    return n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.round(n / 1024) + ' KB';
  }

  function b64ToBuffer(b64) {
    var bin = atob(b64), out = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out.buffer;
  }

  function exitText(info) {
    var t = info.ms + ' ms';
    switch (info.reason) {
      case 'exit': return 'exit code ' + info.code + ' · ' + t;
      case 'timeout': return 'stopped: time limit (' + t + ')';
      case 'output': return 'stopped: output limit (1 MB)';
      case 'abort': return 'crashed · ' + t;
      default: return 'stopped';
    }
  }

  // a tiny PHP highlighter for the editor (the overlay behind a transparent <textarea>)
  var KEYWORDS = ('abstract and array as break callable case catch class clone const continue declare default do echo else ' +
    'elseif empty enddeclare endfor endforeach endif endswitch endwhile enum extends final finally fn for foreach function ' +
    'global goto if implements include include_once instanceof insteadof interface isset list match namespace new or print ' +
    'private protected public readonly require require_once return static switch throw trait try unset use var while xor yield ' +
    'true false null self parent int float string bool void mixed never iterable object').split(' ');
  var KW = {};
  KEYWORDS.forEach(function (k) { KW[k] = 1; });
  var TOKEN = /(\/\/[^\n]*|#(?!\[)[^\n]*|\/\*[\s\S]*?(?:\*\/|$))|('(?:[^'\\]|\\[\s\S])*'?|"(?:[^"\\]|\\[\s\S])*"?|<<<\s*'?(\w+)'?[\s\S]*?\n\s*\3\b)|(\$[A-Za-z_]\w*)|(\b\d[\d_]*(?:\.\d+)?(?:e[+-]?\d+)?\b|\b0x[0-9a-f]+\b)|(<\?php|\?>)|([A-Za-z_]\w*)/gi;
  function escapeHtml(s) { return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); }
  function highlight(src) {
    var out = '', last = 0, m;
    TOKEN.lastIndex = 0;
    while ((m = TOKEN.exec(src))) {
      out += escapeHtml(src.slice(last, m.index));
      var cls = m[1] ? 'c' : m[2] ? 's' : m[4] ? 'v' : m[5] ? 'n' : m[6] ? 'k' : (KW[m[7].toLowerCase()] ? 'k' :
        (/^[A-Z]/.test(m[7]) ? 't' : (src.charAt(TOKEN.lastIndex) === '(' ? 'f' : '')));
      out += cls ? '<span class="phpn-hl-' + cls + '">' + escapeHtml(m[0]) + '</span>' : escapeHtml(m[0]);
      last = TOKEN.lastIndex;
    }
    return out + escapeHtml(src.slice(last)) + (src.slice(-1) === '\n' || src === '' ? ' ' : '');
  }

  function serverFrom(node, base) {
    var q = new URLSearchParams(location.search).get('server');
    if (q !== null) {
      try { if (q) localStorage.setItem(STORE, q); else localStorage.removeItem(STORE); } catch (e) { /* no storage */ }
      return Promise.resolve(q);
    }
    var saved = null;
    try { saved = localStorage.getItem(STORE); } catch (e) { /* no storage */ }
    if (saved) return Promise.resolve(saved);
    var attr = node.getAttribute('data-server');
    if (attr) return Promise.resolve(new URL(attr, location.href).href);
    return fetch(base + 'config.json', { cache: 'no-cache' })
      .then(function (r) { return r.ok ? r.json() : {}; })
      .then(function (c) { return c.server || ''; })
      .catch(function () { return ''; });
  }

  // ------------------------------------------------------------------ the playground

  var DEFAULT_SOURCE = '<?php\n\n$name = "World";\necho "Hello, $name!\\n";\n\nfunction fib(int $n): int\n{\n    return $n < 2 ? $n : fib($n - 1) + fib($n - 2);\n}\n\nprintf("fib(25) = %d\\n", fib(25));\n';

  function playground(root) {
    var base = baseUrl(root);
    var examples = [], current = null, server = '', run = null;

    var select = el('select', { class: 'phpn-pg__select', 'aria-label': 'Example' });
    var runBtn = el('button', { class: 'phpn-pg__btn phpn-pg__btn--primary', type: 'button', title: 'Run (Ctrl+Enter)', text: '▶ Run' });
    var stopBtn = el('button', { class: 'phpn-pg__btn', type: 'button', text: '■ Stop', disabled: '' });
    var resetBtn = el('button', { class: 'phpn-pg__btn', type: 'button', title: 'Back to the example\'s source', text: 'Reset' });
    var modeBtn = el('button', { class: 'phpn-pg__mode', type: 'button', 'aria-expanded': 'false' });
    var status = el('span', { class: 'phpn-pg__status', role: 'status' });
    var urlInput = el('input', { class: 'phpn-pg__url', type: 'url', placeholder: 'http://localhost:8090', 'aria-label': 'Compile service URL' });
    var saveBtn = el('button', { class: 'phpn-pg__btn', type: 'button', text: 'Connect' });
    var clearBtn = el('button', { class: 'phpn-pg__btn', type: 'button', text: 'Disconnect' });
    var settings = el('div', { class: 'phpn-pg__settings', hidden: '' }, [
      el('p', {}, ['Editing a program needs a compile service: phpn turns PHP into C and C into WebAssembly, which ',
        'cannot happen inside this static page. Start one with ', el('code', { text: 'phpn playground' }),
        ' (or its Docker image) and enter its address. The address is kept in this browser only.']),
      el('div', { class: 'phpn-pg__row' }, [urlInput, saveBtn, clearBtn])
    ]);
    var code = el('code');
    var hl = el('pre', { class: 'phpn-pg__hl', 'aria-hidden': 'true' }, [code]);
    var ta = el('textarea', { class: 'phpn-pg__ta', spellcheck: 'false', autocapitalize: 'off', autocomplete: 'off',
      'aria-label': 'PHP source', wrap: 'off' });
    var editor = el('div', { class: 'phpn-pg__editor' }, [hl, ta]);
    var app = el('div', { class: 'phpn-pg__app', hidden: '' });
    var out = el('pre', { class: 'phpn-pg__out', 'aria-live': 'polite' });
    var stdin = el('textarea', { class: 'phpn-pg__stdin', rows: '2', placeholder: 'Input for STDIN (optional)', 'aria-label': 'Standard input' });
    var info = el('div', { class: 'phpn-pg__info' });
    var right = el('div', { class: 'phpn-pg__right' }, [app, el('div', { class: 'phpn-pg__label', text: 'Output' }), out,
      el('details', { class: 'phpn-pg__stdinbox' }, [el('summary', { text: 'Standard input' }), stdin])]);

    root.classList.add('phpn-pg');
    root.appendChild(el('div', { class: 'phpn-pg__bar' }, [select, runBtn, stopBtn, resetBtn, status, modeBtn]));
    root.appendChild(settings);
    root.appendChild(el('div', { class: 'phpn-pg__panes' }, [editor, right]));
    root.appendChild(info);

    function paint() { code.innerHTML = highlight(ta.value); }
    function sync() { hl.scrollTop = ta.scrollTop; hl.scrollLeft = ta.scrollLeft; }
    ta.addEventListener('input', function () { paint(); sync(); updateInfo(); });
    ta.addEventListener('scroll', sync);
    ta.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); start(); return; }
      if (e.key === 'Tab' && !e.shiftKey && !e.ctrlKey && !e.metaKey && !e.altKey) {
        e.preventDefault();
        var s = ta.selectionStart;
        ta.setRangeText('    ', s, ta.selectionEnd, 'end');
        paint();
      }
    });

    function setSource(src) { ta.value = src; paint(); sync(); updateInfo(); }
    function modified() { return !current || ta.value !== current.source; }

    function updateMode() {
      modeBtn.textContent = server ? '● Compile service: ' + server.replace(/^https?:\/\//, '') : '○ Pre-compiled examples only';
      modeBtn.classList.toggle('phpn-pg__mode--on', !!server);
      urlInput.value = server;
    }
    function updateInfo() {
      var parts = [];
      if (current) parts.push(current.title + (current.file ? ' — ' + current.file : ''));
      if (current && current.built && !modified()) parts.push('pre-compiled: ' + size(current.wasm_bytes) + ' of WebAssembly, compiled in CI');
      else if (modified() && !server) parts.push('edited: running it needs a compile service (see “Pre-compiled examples only” above)');
      else if (modified()) parts.push('edited: compiled by the service when you press Run');
      info.textContent = parts.join(' · ');
    }

    modeBtn.addEventListener('click', function () {
      var open = settings.hasAttribute('hidden');
      if (open) settings.removeAttribute('hidden'); else settings.setAttribute('hidden', '');
      modeBtn.setAttribute('aria-expanded', String(open));
    });
    function connect(url) {
      url = url.trim().replace(/\/+$/, '');
      if (!url) return;
      status.textContent = 'Connecting…';
      fetch(url + '/api/health').then(function (r) { return r.json(); }).then(function (h) {
        if (!h.ok) throw new Error('unexpected answer');
        server = url;
        try { localStorage.setItem(STORE, url); } catch (e) { /* no storage */ }
        status.textContent = 'Connected (up to ' + h.limits.rate_per_minute + ' compiles per minute)';
        settings.setAttribute('hidden', '');
        updateMode(); updateInfo();
      }).catch(function (e) { status.textContent = 'Cannot reach ' + url + ' (' + e.message + ')'; });
    }
    saveBtn.addEventListener('click', function () { connect(urlInput.value); });
    urlInput.addEventListener('keydown', function (e) { if (e.key === 'Enter') connect(urlInput.value); });
    clearBtn.addEventListener('click', function () {
      server = '';
      try { localStorage.removeItem(STORE); } catch (e) { /* no storage */ }
      updateMode(); updateInfo();
    });

    select.addEventListener('change', function () {
      choose(examples.filter(function (x) { return x.id === select.value; })[0] || null, true);
    });
    resetBtn.addEventListener('click', function () { if (current) setSource(current.source); });
    runBtn.addEventListener('click', start);
    stopBtn.addEventListener('click', function () { if (run) run.stop(); });

    function choose(ex, runIt) {
      current = ex;
      setSource(ex ? ex.source : DEFAULT_SOURCE);
      if (ex) {
        var u = new URL(location.href);
        u.searchParams.set('example', ex.id);
        history.replaceState(null, '', u);
      }
      if (runIt) start();
    }

    function write(text, isError) {
      var span = isError ? el('span', { class: 'phpn-pg__err', text: text }) : document.createTextNode(text);
      var atBottom = out.scrollTop + out.clientHeight >= out.scrollHeight - 4;
      out.appendChild(span);
      if (atBottom) out.scrollTop = out.scrollHeight;
    }

    function busy(on) {
      if (on) { runBtn.setAttribute('disabled', ''); stopBtn.removeAttribute('disabled'); }
      else { runBtn.removeAttribute('disabled'); stopBtn.setAttribute('disabled', ''); }
    }

    function start() {
      if (run) run.stop();
      out.textContent = '';
      app.textContent = '';
      app.setAttribute('hidden', '');
      var t0 = performance.now(), how;
      var get;
      if (current && current.built && !modified()) {
        how = 'pre-compiled';
        status.textContent = 'Loading ' + current.js.replace(/\.js$/, '') + '…';
        get = loadBuild(base, current).then(function (b) { b.ui = current.kind === 'ui'; return b; });
      } else if (server) {
        how = 'compiled by ' + server.replace(/^https?:\/\//, '');
        status.textContent = 'Compiling…';
        get = fetch(server + '/api/compile', {
          method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ source: ta.value })
        }).then(function (r) {
          return r.json().catch(function () { throw new Error('HTTP ' + r.status); });
        }).then(function (j) {
          if (!j.ok) { var e = new Error(j.error || 'compile failed'); e.compile = true; throw e; }
          how += ' in ' + (j.compile_ms / 1000).toFixed(1) + ' s';
          return { js: j.js, wasm: b64ToBuffer(j.wasm), ui: j.ui, warnings: j.warnings };
        });
      } else {
        status.textContent = '';
        write('This program was edited. The static docs site only runs the pre-compiled examples:\n' +
          'phpn compiles PHP to C and then to WebAssembly, which needs a C compiler (emscripten).\n\n' +
          'To run your own code, start a compile service and connect to it (“Pre-compiled examples only” above):\n\n' +
          '    phpn playground            # http://localhost:8090\n\n' +
          'or press Reset to go back to the example.\n', true);
        return;
      }
      busy(true);
      get.then(function (b) {
        if (b.warnings) write(b.warnings + '\n', true);
        status.textContent = 'Running… (' + how + ', ' + size(b.wasm.byteLength) + ')';
        if (b.ui) app.removeAttribute('hidden');
        run = PhpnRun.start({
          mode: b.ui ? 'ui' : 'console', js: b.js, wasm: b.wasm, container: app, stdin: stdin.value,
          timeoutMs: 15000, maxOutput: 1048576,
          onOutput: write,
          onStart: function () { status.textContent = 'Running (' + how + ')'; },
          onExit: function (i) {
            busy(false);
            run = null;
            status.textContent = exitText(i) + ' · ' + how;
            if (i.reason === 'timeout') write('\n[stopped after 15 s: endless loop?]\n', true);
            if (i.reason === 'output') write('\n[stopped: more than 1 MB of output]\n', true);
          }
        });
        if (b.ui) runBtn.removeAttribute('disabled');   // an app runs until stopped: Run restarts it
      }).catch(function (e) {
        busy(false);
        status.textContent = e.compile ? 'Compile error' : 'Failed';
        write((e.compile ? '' : 'Error: ') + e.message + '\n', true);
      });
      void t0;
    }

    setSource(DEFAULT_SOURCE);
    updateInfo();
    Promise.all([manifest(base), serverFrom(root, base)]).then(function (r) {
      examples = (r[0] || []).filter(function (x) { return x.kind === 'console' || x.kind === 'ui'; });
      server = (r[1] || '').replace(/\/+$/, '');
      updateMode();
      select.appendChild(el('option', { value: '', text: examples.length ? 'Choose an example…' : 'Your program' }));
      [['console', 'Console programs'], ['ui', 'Apps (canvas)']].forEach(function (g) {
        var group = el('optgroup', { label: g[1] });
        examples.forEach(function (x) { if (x.kind === g[0]) group.appendChild(el('option', { value: x.id, text: x.title })); });
        if (group.children.length) select.appendChild(group);
      });
      if (r[0] === null) {
        info.textContent = 'The pre-compiled examples are not in this build of the docs (tools/build-gallery.php makes them).';
      }
      var want = new URLSearchParams(location.search).get('example') || (examples[0] && examples[0].id);
      var ex = examples.filter(function (x) { return x.id === want; })[0];
      if (ex) { select.value = ex.id; choose(ex, false); }
    });
  }

  // ------------------------------------------------------------------ gallery demos

  function demo(node) {
    var base = baseUrl(node), id = node.getAttribute('data-id');
    var height = node.getAttribute('data-height') || '640';
    var play = node.getAttribute('data-playground');
    var btn = el('button', { class: 'phpn-pg__btn phpn-pg__btn--primary', type: 'button', text: '▶ Run in the browser' });
    var note = el('span', { class: 'phpn-pg__status' });
    var stage = el('div', { class: 'phpn-demo__stage', hidden: '' });
    var out = el('pre', { class: 'phpn-pg__out phpn-demo__out', hidden: '' });
    var bar = el('div', { class: 'phpn-pg__bar' }, [btn, note]);
    if (play) bar.appendChild(el('a', { class: 'phpn-pg__link', href: play, text: 'Open in the playground →' }));
    node.appendChild(bar);
    node.appendChild(stage);
    node.appendChild(out);
    var running = null;
    manifest(base).then(function (list) {
      var ex = (list || []).filter(function (x) { return x.id === id; })[0];
      if (!ex || !ex.built) {
        btn.setAttribute('disabled', '');
        note.textContent = list ? 'not built (' + (ex && ex.error ? ex.error : 'missing') + ')'
          : 'The live demo is built by CI for the published site (tools/build-gallery.php).';
        return;
      }
      note.textContent = ex.kind === 'app' ? 'WebAssembly app, ' + size(ex.wasm_bytes) : size(ex.wasm_bytes) + ' of WebAssembly';
      btn.addEventListener('click', function () {
        if (running) running.stop();
        out.textContent = '';
        if (ex.kind === 'app') {
          stage.textContent = '';
          stage.style.height = height + 'px';
          stage.removeAttribute('hidden');
          stage.appendChild(el('iframe', { src: base + ex.page, title: ex.title, loading: 'lazy', class: 'phpn-demo__frame' }));
          btn.textContent = '↻ Restart';
          return;
        }
        btn.setAttribute('disabled', '');
        note.textContent = 'Loading…';
        loadBuild(base, ex).then(function (b) {
          if (ex.kind === 'ui') {
            stage.textContent = '';
            stage.style.height = height + 'px';
            stage.removeAttribute('hidden');
          } else {
            out.removeAttribute('hidden');
          }
          note.textContent = 'Running…';
          running = PhpnRun.start({
            mode: ex.kind === 'ui' ? 'ui' : 'console', js: b.js, wasm: b.wasm, container: stage, timeoutMs: 30000,
            onOutput: function (t, err) {
              out.removeAttribute('hidden');
              out.appendChild(err ? el('span', { class: 'phpn-pg__err', text: t }) : document.createTextNode(t));
            },
            onStart: function () { note.textContent = 'Running'; },
            onExit: function (i) { note.textContent = exitText(i); btn.removeAttribute('disabled'); running = null; }
          });
          btn.textContent = '↻ Run again';
          if (ex.kind === 'ui') btn.removeAttribute('disabled');
        }).catch(function (e) { note.textContent = 'Failed: ' + e.message; btn.removeAttribute('disabled'); });
      });
    });
  }

  function init() {
    var pg = document.getElementById('phpn-playground');
    if (pg && !pg.classList.contains('phpn-pg')) playground(pg);
    Array.prototype.forEach.call(document.querySelectorAll('.phpn-demo'), function (n) {
      if (!n.getAttribute('data-ready')) { n.setAttribute('data-ready', '1'); demo(n); }
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
