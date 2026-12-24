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
 *
 * Share links: ?s=ID (a snippet stored by the service: POST /api/share) or #code=... (the source itself, deflated
 * and base64url-encoded: works on the static site, without a service). A service started with --run can also run
 * console programs on the server (POST /api/run) instead of in the browser.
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

  // the compile service, and whether a visitor of a share link gets it too (implicit: from the page or config.json)
  function serverFrom(node, base) {
    var q = new URLSearchParams(location.search).get('server');
    if (q !== null) {
      try { if (q) localStorage.setItem(STORE, q); else localStorage.removeItem(STORE); } catch (e) { /* no storage */ }
      return Promise.resolve({ url: q, implicit: false });
    }
    var saved = null;
    try { saved = localStorage.getItem(STORE); } catch (e) { /* no storage */ }
    if (saved) return Promise.resolve({ url: saved, implicit: false });
    var attr = node.getAttribute('data-server');
    if (attr) return Promise.resolve({ url: new URL(attr, location.href).href, implicit: true });
    if (node.getAttribute('data-base') === '') return Promise.resolve({ url: '', implicit: true });   // no examples, no config
    return fetch(base + 'config.json', { cache: 'no-cache' })
      .then(function (r) { return r.ok ? r.json() : {}; })
      .then(function (c) { return { url: c.server || '', implicit: true }; })
      .catch(function () { return { url: '', implicit: true }; });
  }

  // ------------------------------------------------------------------ share links

  function b64url(bytes) {
    var s = '';
    for (var i = 0; i < bytes.length; i += 0x8000) s += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
    return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }
  function unb64url(s) {
    s = s.replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4) s += '=';
    var bin = atob(s), out = new Uint8Array(bin.length);
    for (var i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i);
    return out;
  }
  function through(bytes, stream) {
    return new Response(new Blob([bytes]).stream().pipeThrough(stream)).arrayBuffer()
      .then(function (b) { return new Uint8Array(b); });
  }
  // the source in a URL fragment: #code=<deflate-raw, base64url> (#src=<base64url> without CompressionStream)
  function packSource(src) {
    var bytes = new TextEncoder().encode(src);
    if (typeof CompressionStream === 'undefined') return Promise.resolve('src=' + b64url(bytes));
    return through(bytes, new CompressionStream('deflate-raw')).then(function (z) { return 'code=' + b64url(z); });
  }
  function unpackSource(hash) {
    var m = /^#(code|src)=([A-Za-z0-9_-]+)/.exec(hash || '');
    if (!m) return null;
    try {
      var bytes = unb64url(m[2]);
      if (m[1] === 'src') return Promise.resolve(new TextDecoder().decode(bytes));
      return through(bytes, new DecompressionStream('deflate-raw')).then(function (z) { return new TextDecoder().decode(z); });
    } catch (e) {
      return Promise.reject(e);
    }
  }
  function copyText(input, btn) {
    var label = btn.textContent;
    var done = function () { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = label; }, 1200); };
    input.select();
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
    } else {
      document.execCommand('copy');
      done();
    }
  }

  // small programs to start from; unlike the pre-built examples they need a compile service
  function lines() { return Array.prototype.join.call(arguments, '\n') + '\n'; }
  var SNIPPETS = [
    { id: 'classes', title: 'Classes, interfaces, readonly', source: lines('<?php', '',
      'interface Shape', '{', '    public function area(): float;', '}', '',
      'final class Circle implements Shape', '{', '    public function __construct(public readonly float $r) {}',
      '    public function area(): float { return M_PI * $this->r ** 2; }', '}', '',
      'final class Rect implements Shape', '{', '    public function __construct(public readonly float $w, public readonly float $h) {}',
      '    public function area(): float { return $this->w * $this->h; }', '}', '',
      '$shapes = [new Circle(1.5), new Rect(2, 3.5), new Circle(0.5)];',
      'usort($shapes, fn (Shape $a, Shape $b) => $a->area() <=> $b->area());',
      'foreach ($shapes as $s) {', '    printf("%-6s %8.3f\\n", $s::class, $s->area());', '}') },
    { id: 'enums', title: 'Enums and match', source: lines('<?php', '',
      'enum Suit: string', '{', "    case Hearts = 'H';", "    case Spades = 'S';", '',
      '    public function color(): string', '    {', '        return match ($this) {',
      "            Suit::Hearts => 'red',", "            Suit::Spades => 'black',", '        };', '    }', '}', '',
      'foreach (Suit::cases() as $s) {', "    echo $s->name, ' (', $s->value, ') is ', $s->color(), \"\\n\";", '}',
      "var_dump(Suit::tryFrom('X'));") },
    { id: 'generators', title: 'Generators', source: lines('<?php', '',
      'function primes(): Generator', '{', '    for ($n = 2; ; $n++) {', '        for ($d = 2; $d * $d <= $n; $d++) {',
      '            if ($n % $d === 0) {', '                continue 2;', '            }', '        }', '        yield $n;', '    }', '}', '',
      'foreach (primes() as $i => $p) {', '    if ($i === 15) {', '        break;', '    }', "    echo $p, ' ';", '}', 'echo "\\n";') },
    { id: 'arrays', title: 'Closures and arrays', source: lines('<?php', '',
      "$words = explode(' ', 'the quick brown fox jumps over the lazy dog the end');",
      '$counts = array_count_values($words);', 'arsort($counts);', '',
      '$long = array_filter($words, fn (string $w) => strlen($w) > 3);',
      "$upper = array_map('strtoupper', array_unique($long));", '',
      'print_r(array_slice($counts, 0, 3, true));', "echo implode(', ', $upper), \"\\n\";",
      "echo json_encode(['total' => count($words), 'unique' => count($counts)], JSON_PRETTY_PRINT), \"\\n\";") },
    { id: 'regex', title: 'Regular expressions', source: lines('<?php', '',
      '$log = <<<TXT', '2026-12-01 10:15:02 ERROR disk full on /dev/sda1', '2026-12-01 10:16:40 INFO  backup done',
      '2026-12-02 08:01:13 ERROR timeout talking to db-2', 'TXT;', '',
      "preg_match_all('/^(\\S+) (\\S+) ERROR (.+)$/m', $log, $m, PREG_SET_ORDER);",
      'foreach ($m as [, $date, $time, $what]) {', '    echo "$date $time: $what\\n";', '}',
      "echo preg_replace('/\\d/', '#', 'call 555-0100'), \"\\n\";") },
    { id: 'sqlite', title: 'SQLite (PDO)', source: lines('<?php', '',
      "$db = new PDO('sqlite::memory:');", "$db->exec('CREATE TABLE langs (name TEXT, year INT)');",
      "$ins = $db->prepare('INSERT INTO langs VALUES (?, ?)');",
      "foreach ([['PHP', 1995], ['C', 1972], ['Rust', 2015]] as $row) {", '    $ins->execute($row);', '}',
      "foreach ($db->query('SELECT name, year FROM langs ORDER BY year') as $r) {",
      "    printf(\"%-5s %d\\n\", $r['name'], $r['year']);", '}') },
    { id: 'stdin', title: 'Reading STDIN', source: lines('<?php', '',
      '// type a few lines into "Standard input"', '$n = 0;', 'while (($line = fgets(STDIN)) !== false) {', '    $n++;',
      "    echo $n, ': ', strrev(trim($line)), \"\\n\";", '}', 'echo "$n line(s)\\n";') },
    { id: 'loop', title: 'An endless loop (the time limit stops it)', source: lines('<?php', '', '$i = 0;', 'while (true) {', '    $i++;', '}') }
  ];

  // ------------------------------------------------------------------ the playground

  var DEFAULT_SOURCE = '<?php\n\n$name = "World";\necho "Hello, $name!\\n";\n\nfunction fib(int $n): int\n{\n    return $n < 2 ? $n : fib($n - 1) + fib($n - 2);\n}\n\nprintf("fib(25) = %d\\n", fib(25));\n';

  function playground(root) {
    var base = baseUrl(root);
    var examples = [], all = [], current = null, server = '', serverImplicit = true, run = null;
    var features = { run: false, share: false }, limits = null;

    var select = el('select', { class: 'phpn-pg__select', 'aria-label': 'Example' });
    var runBtn = el('button', { class: 'phpn-pg__btn phpn-pg__btn--primary', type: 'button', title: 'Run (Ctrl+Enter)', text: '▶ Run' });
    var stopBtn = el('button', { class: 'phpn-pg__btn', type: 'button', text: '■ Stop', disabled: '' });
    var resetBtn = el('button', { class: 'phpn-pg__btn', type: 'button', title: 'Back to the example\'s source', text: 'Reset' });
    var shareBtn = el('button', { class: 'phpn-pg__btn', type: 'button', title: 'A link to this program', text: 'Share' });
    var where = el('select', { class: 'phpn-pg__where', 'aria-label': 'Where the program runs', hidden: '' }, [
      el('option', { value: 'browser', text: 'Run in the browser' }),
      el('option', { value: 'server', text: 'Run on the server' })
    ]);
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
    var stdinBox = el('details', { class: 'phpn-pg__stdinbox' }, [el('summary', { text: 'Standard input' }), stdin]);
    var info = el('div', { class: 'phpn-pg__info' });
    var right = el('div', { class: 'phpn-pg__right' }, [app, el('div', { class: 'phpn-pg__label', text: 'Output' }), out, stdinBox]);

    // the share dialog: a short link (a snippet stored by the service) and a link that carries the source itself
    var shortInput = el('input', { class: 'phpn-pg__url', readonly: '', 'aria-label': 'Short link' });
    var longInput = el('input', { class: 'phpn-pg__url', readonly: '', 'aria-label': 'Link with the source' });
    var shortCopy = el('button', { class: 'phpn-pg__btn phpn-pg__btn--primary', type: 'button', text: 'Copy' });
    var longCopy = el('button', { class: 'phpn-pg__btn', type: 'button', text: 'Copy' });
    var shortRow = el('div', { class: 'phpn-pg__share-row' }, [el('label', { text: 'Short link (stored by the playground service)' }),
      el('div', { class: 'phpn-pg__row' }, [shortInput, shortCopy])]);
    var longNote = el('span', { class: 'phpn-pg__share-note' });
    var longRow = el('div', { class: 'phpn-pg__share-row' }, [el('label', { text: 'Link with the code inside (no server needed to open it)' }),
      el('div', { class: 'phpn-pg__row' }, [longInput, longCopy]), longNote]);
    var shareStatus = el('p', { class: 'phpn-pg__share-note', role: 'status' });
    var closeBtn = el('button', { class: 'phpn-pg__btn', type: 'button', text: 'Close' });
    var dialog = el('dialog', { class: 'phpn-pg__dialog', 'aria-label': 'Share this program' }, [
      el('h3', { class: 'phpn-pg__dialog-title', text: 'Share this program' }), shortRow, longRow, shareStatus,
      el('div', { class: 'phpn-pg__row phpn-pg__row--end' }, [closeBtn])
    ]);
    shortCopy.addEventListener('click', function () { copyText(shortInput, shortCopy); });
    longCopy.addEventListener('click', function () { copyText(longInput, longCopy); });
    closeBtn.addEventListener('click', function () { dialog.close(); });

    root.classList.add('phpn-pg');
    root.appendChild(el('div', { class: 'phpn-pg__bar' }, [select, runBtn, stopBtn, resetBtn, shareBtn, where, status, modeBtn]));
    root.appendChild(settings);
    root.appendChild(el('div', { class: 'phpn-pg__panes' }, [editor, right]));
    root.appendChild(info);
    root.appendChild(dialog);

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
      if (server && features.run) where.removeAttribute('hidden'); else { where.setAttribute('hidden', ''); where.value = 'browser'; }
    }
    function updateInfo() {
      var parts = [];
      if (current) parts.push(current.title + (current.file ? ' — ' + current.file : ''));
      else if (root.getAttribute('data-shared')) parts.push('Shared program');
      if (current && current.built && !modified()) parts.push('pre-compiled: ' + size(current.wasm_bytes) + ' of WebAssembly, compiled in CI');
      else if (modified() && !server) parts.push('edited: running it needs a compile service (see “Pre-compiled examples only” above)');
      else if (modified() || (current && !current.built)) parts.push('compiled by the service when you press Run');
      info.textContent = parts.join(' · ');
    }

    // what the service offers (GET /api/health): sharing, running on the server, its limits
    function probe(url) {
      return fetch(url + '/api/health').then(function (r) { return r.json(); }).then(function (h) {
        if (!h.ok) throw new Error('unexpected answer');
        features = { run: !!(h.features && h.features.run), share: !!(h.features && h.features.share) };
        limits = h.limits || null;
        return h;
      });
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
      probe(url).then(function (h) {
        server = url;
        serverImplicit = false;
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
      features = { run: false, share: false };
      try { localStorage.removeItem(STORE); } catch (e) { /* no storage */ }
      updateMode(); updateInfo();
    });

    select.addEventListener('change', function () {
      var ex = all.filter(function (x) { return x.id === select.value; })[0] || null;
      choose(ex, !!ex && (!!server || !!ex.built));
    });
    resetBtn.addEventListener('click', function () { if (current) setSource(current.source); });
    runBtn.addEventListener('click', start);
    stopBtn.addEventListener('click', function () { if (run) run.stop(); });
    shareBtn.addEventListener('click', share);

    function pageUrl() {
      var u = new URL(location.href);
      u.hash = '';
      ['s', 'example', 'server'].forEach(function (k) { u.searchParams.delete(k); });
      if (server && !serverImplicit) u.searchParams.set('server', server);
      return u;
    }

    function share() {
      var src = ta.value;
      shortInput.value = '';
      shareStatus.textContent = '';
      if (current && !modified() && current.built) {
        // an unmodified example: its own link is the shortest
        var ex = pageUrl();
        ex.searchParams.set('example', current.id);
        shortInput.value = ex.href;
        shortRow.removeAttribute('hidden');
      } else if (server && features.share) {
        shortRow.removeAttribute('hidden');
        shortInput.value = 'Saving…';
        fetch(server + '/api/share', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ source: src }) })
          .then(function (r) { return r.json(); })
          .then(function (j) {
            if (!j.ok) throw new Error(j.error || 'not saved');
            var u = pageUrl();
            u.searchParams.set('s', j.id);
            shortInput.value = u.href;
            shortInput.select();
          })
          .catch(function (e) { shortInput.value = ''; shareStatus.textContent = 'The short link failed: ' + e.message + '. The link below works anyway.'; });
      } else {
        shortRow.setAttribute('hidden', '');
      }
      packSource(src).then(function (frag) {
        var u = pageUrl();
        u.hash = frag;
        longInput.value = u.href;
        longNote.textContent = u.href.length > 8000 ? 'This link is long (' + u.href.length + ' characters): some chat apps cut it.' : '';
      });
      if (typeof dialog.showModal === 'function') dialog.showModal(); else dialog.setAttribute('open', '');
    }

    function choose(ex, runIt) {
      current = ex;
      root.removeAttribute('data-shared');
      setSource(ex ? ex.source : DEFAULT_SOURCE);
      var u = new URL(location.href);
      u.searchParams.delete('s');
      u.hash = '';
      if (ex) u.searchParams.set('example', ex.id); else u.searchParams.delete('example');
      history.replaceState(null, '', u);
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

    function post(path, body) {
      return fetch(server + path, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
        .then(function (r) {
          return r.json().catch(function () { throw new Error('HTTP ' + r.status); });
        });
    }

    // POST /api/run: the service compiles and runs the program itself (a console program, with its limits)
    function startOnServer() {
      var aborted = false;
      busy(true);
      status.textContent = 'Compiling and running on ' + server.replace(/^https?:\/\//, '') + '…';
      run = { stop: function () { aborted = true; busy(false); run = null; status.textContent = 'stopped (the server ends the run by itself)'; } };
      post('/api/run', { source: ta.value, stdin: stdin.value }).then(function (j) {
        if (aborted) return;
        busy(false);
        run = null;
        if (!j.ok) { var e = new Error(j.error || 'failed'); e.compile = /^main\.php|compile/i.test(j.error || ''); throw e; }
        write(j.output);
        var why = { exit: 'exit code ' + j.exit_code, timeout: 'stopped: time limit', output: 'stopped: output limit', memory: 'stopped: memory limit', cpu: 'stopped: CPU time limit', signal: 'killed (exit code ' + j.exit_code + ')' };
        if (j.reason === 'timeout') write('\n[stopped after ' + (limits && limits.run_timeout || '?') + ' s on the server: endless loop?]\n', true);
        if (j.reason === 'output') write('\n[output cut at ' + size(limits && limits.run_output || j.output.length) + ']\n', true);
        status.textContent = (why[j.reason] || j.reason) + ' · ' + j.run_ms + ' ms on the server · ' +
          (j.cached ? 'compiled earlier' : 'compiled in ' + (j.compile_ms / 1000).toFixed(1) + ' s');
      }).catch(function (e) {
        if (aborted) return;
        busy(false);
        run = null;
        status.textContent = e.compile ? 'Compile error' : 'Failed';
        write((e.compile ? '' : 'Error: ') + e.message + '\n', true);
      });
    }

    function start() {
      if (run) run.stop();
      out.textContent = '';
      app.textContent = '';
      app.setAttribute('hidden', '');
      var how;
      var get;
      if (server && features.run && where.value === 'server') {
        startOnServer();
        return;
      }
      if (current && current.built && !modified()) {
        how = 'pre-compiled';
        status.textContent = 'Loading ' + current.js.replace(/\.js$/, '') + '…';
        get = loadBuild(base, current).then(function (b) { b.ui = current.kind === 'ui'; return b; });
      } else if (server) {
        how = 'compiled by ' + server.replace(/^https?:\/\//, '');
        status.textContent = 'Compiling…';
        get = post('/api/compile', { source: ta.value }).then(function (j) {
          if (!j.ok) { var e = new Error(j.error || 'compile failed'); e.compile = !!j.compile_ms || /^main\.php/.test(j.error || ''); throw e; }
          how += j.cached ? ' (cached)' : ' in ' + (j.compile_ms / 1000).toFixed(1) + ' s';
          return { js: j.js, wasm: b64ToBuffer(j.wasm), ui: j.ui, warnings: j.warnings };
        });
      } else {
        status.textContent = '';
        write('This program was edited. The static docs site only runs the pre-compiled examples:\n' +
          'phpn compiles PHP to C and then to WebAssembly, which needs a C compiler (emscripten).\n\n' +
          'To run your own code, start a compile service and connect to it (“Pre-compiled examples only” above):\n\n' +
          '    phpn playground            # http://localhost:8090\n\n' +
          (current && current.built ? 'or press Reset to go back to the example.\n' : 'Share still works: the link carries the code.\n'), true);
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
    }

    // a shared program: ?s=ID (from the service) or #code=... (in the link itself)
    function loadShared() {
      var id = new URLSearchParams(location.search).get('s');
      var packed = unpackSource(location.hash);
      var p = null;
      if (packed) {
        p = packed;
      } else if (id && server) {
        p = fetch(server + '/api/share/' + encodeURIComponent(id)).then(function (r) { return r.json(); })
          .then(function (j) { if (!j.ok) throw new Error(j.error || 'not found'); return j.source; });
      } else if (id) {
        p = Promise.reject(new Error('this link needs the playground service that stored it'));
      }
      if (!p) return Promise.resolve(false);
      return p.then(function (src) {
        current = null;
        select.value = '';
        root.setAttribute('data-shared', '1');
        setSource(src);
        status.textContent = 'Shared program loaded: press Run';
        return true;
      }).catch(function (e) {
        status.textContent = 'Could not open the shared program (' + e.message + ')';
        return false;
      });
    }

    setSource(DEFAULT_SOURCE);
    updateInfo();
    // data-base="": a page without pre-built examples (the service's own page when docs/demos/ was not built)
    var built = root.getAttribute('data-base') === '' ? Promise.resolve(null) : manifest(base);
    Promise.all([built, serverFrom(root, base)]).then(function (r) {
      examples = (r[0] || []).filter(function (x) { return x.kind === 'console' || x.kind === 'ui'; });
      server = (r[1].url || '').replace(/\/+$/, '');
      serverImplicit = r[1].implicit;
      var snippets = SNIPPETS.map(function (x) { return { id: x.id, title: x.title, source: x.source, built: false, kind: 'console' }; });
      all = examples.concat(snippets);
      select.appendChild(el('option', { value: '', text: all.length ? 'Choose an example…' : 'Your program' }));
      [['console', 'Console programs'], ['ui', 'Apps (canvas)']].forEach(function (g) {
        var group = el('optgroup', { label: g[1] });
        examples.forEach(function (x) { if (x.kind === g[0]) group.appendChild(el('option', { value: x.id, text: x.title })); });
        if (group.children.length) select.appendChild(group);
      });
      var sg = el('optgroup', { label: examples.length ? 'Snippets (compiled by the service)' : 'Snippets' });
      snippets.forEach(function (x) { sg.appendChild(el('option', { value: x.id, text: x.title })); });
      select.appendChild(sg);
      if (r[0] === null && !server) {
        info.textContent = 'The pre-compiled examples are not in this build of the docs (tools/build-gallery.php makes them).';
      }
      return (server ? probe(server).catch(function () { return null; }) : Promise.resolve(null)).then(function () {
        updateMode();
        return loadShared();
      }).then(function (shared) {
        if (shared) return;
        var want = new URLSearchParams(location.search).get('example') || (examples[0] && examples[0].id);
        var ex = all.filter(function (x) { return x.id === want; })[0];
        if (ex) { select.value = ex.id; choose(ex, false); }
        updateInfo();
      });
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
