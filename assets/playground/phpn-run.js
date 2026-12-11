/*
 * phpn-run.js — runs a program compiled by phpn (`phpn build x.php --target web -o x.js`: x.js + x.wasm) in the
 * browser, isolated from the page that hosts it. Used by the docs playground and the examples gallery.
 *
 *   var run = PhpnRun.start({
 *     mode: 'console' | 'ui',      // console: stdout/stderr only; ui: a <canvas> app (Phpn\App, Phpn\Ui)
 *     js: '...', wasm: ArrayBuffer, // the two build outputs
 *     container: element,           // ui: where the app's frame goes (console runs in a hidden frame)
 *     stdin: '', args: [],
 *     timeoutMs: 10000,             // console: stopped after this much wall time (0: no limit)
 *     maxOutput: 1048576,           // console: stopped after this many characters of output
 *     onOutput(text, isError), onExit(info)   // info: {code, reason: 'exit'|'timeout'|'output'|'abort'|'stopped', ms}
 *   });
 *   run.stop();
 *
 * Isolation: every run gets a fresh <iframe sandbox="allow-scripts"> (an opaque origin: no access to the page,
 * its cookies or storage) with a Content-Security-Policy that blocks all network access. A console program runs
 * in a Web Worker inside that frame, so an endless loop never freezes the page; stopping a run removes the frame,
 * which ends its worker. Files live in memory (MEMFS) and vanish with the frame.
 */
(function () {
  'use strict';

  // runs inside the worker: the emscripten module of a console program
  var WORKER = function () {
    self.onmessage = function (e) {
      var d = e.data, buf = [], size = 0, last = Date.now();
      function flush() {
        if (buf.length) { postMessage({ t: 'out', s: buf.join('') }); buf = []; size = 0; }
        last = Date.now();
      }
      var input = new TextEncoder().encode(d.stdin || ''), pos = 0;
      self.Module = {
        // the .wasm arrives as bytes: no fetch (the frame's CSP allows none)
        instantiateWasm: function (imports, done) {
          WebAssembly.instantiate(d.wasm, imports).then(function (r) { done(r.instance, r.module); },
            function (err) { postMessage({ t: 'abort', s: 'WebAssembly: ' + err }); });
          return {};
        },
        arguments: d.args || [],
        phpnMemfs: true,
        thisProgram: 'main',
        print: function (t) {
          buf.push(t + '\n');
          size += t.length + 1;
          if (size > 16384 || Date.now() - last > 40) flush();   // also inside a busy loop: it never yields
        },
        printErr: function (t) { flush(); postMessage({ t: 'err', s: t + '\n' }); },
        stdin: function () { return pos < input.length ? input[pos++] : null; },
        onExit: function (code) { flush(); postMessage({ t: 'exit', code: code }); },
        phpnDone: function (code) { flush(); postMessage({ t: 'exit', code: code }); },   // runtime/phpn.c
        onAbort: function (what) { flush(); postMessage({ t: 'abort', s: String(what) }); }
      };
      self.onerror = function (msg) { flush(); postMessage({ t: 'abort', s: String(msg) }); };
      var url = URL.createObjectURL(new Blob([d.js], { type: 'text/javascript' }));
      try {
        importScripts(url);
      } catch (err) {
        flush();
        postMessage({ t: 'abort', s: String(err && err.message || err) });
      }
      setInterval(flush, 100);
    };
  };

  // runs inside the sandboxed frame: starts the worker (console) or the module on a canvas (ui) and relays
  // everything to the parent page
  var FRAME = function () {
    var started = false, total = 0, max = 0;
    function up(m) { parent.postMessage(m, '*'); }
    function counted(s) {
      if (max && (total += s.length) > max) return false;
      return true;
    }
    window.addEventListener('message', function (e) {
      if (started || e.source !== parent || !e.data || e.data.type !== 'phpn-run') return;
      started = true;
      var d = e.data;
      max = d.maxOutput || 0;
      if (d.mode === 'console') {
        var w = new Worker(URL.createObjectURL(new Blob(['(' + d.worker + ')()'], { type: 'text/javascript' })));
        w.onmessage = function (m) {
          var x = m.data;
          if ((x.t === 'out' || x.t === 'err') && !counted(x.s)) {
            w.terminate();
            up({ t: x.t, s: x.s.slice(0, Math.max(0, x.s.length - (total - max))) });
            up({ t: 'limit' });
            return;
          }
          up(x);
          if (x.t === 'exit' || x.t === 'abort') w.terminate();
        };
        w.onerror = function (err) { up({ t: 'abort', s: err.message || 'worker error' }); };
        w.postMessage({ js: d.js, wasm: d.wasm, stdin: d.stdin, args: d.args }, [d.wasm]);
        return;
      }
      var input = new TextEncoder().encode(d.stdin || ''), pos = 0;
      window.Module = {
        canvas: document.getElementById('phpn-canvas'),
        instantiateWasm: function (imports, done) {
          WebAssembly.instantiate(d.wasm, imports).then(function (r) { done(r.instance, r.module); },
            function (err) { up({ t: 'abort', s: 'WebAssembly: ' + err }); });
          return {};
        },
        arguments: d.args || [],
        phpnMemfs: true,
        thisProgram: 'main',
        print: function (t) { if (counted(t)) up({ t: 'out', s: t + '\n' }); },
        printErr: function (t) { if (counted(t)) up({ t: 'err', s: t + '\n' }); },
        stdin: function () { return pos < input.length ? input[pos++] : null; },
        onExit: function (code) { up({ t: 'exit', code: code }); },
        phpnDone: function (code) { up({ t: 'exit', code: code }); },
        onAbort: function (what) { up({ t: 'abort', s: String(what) }); },
        onRuntimeInitialized: function () { up({ t: 'started' }); }
      };
      window.onerror = function (msg) { up({ t: 'abort', s: String(msg) }); };
      var s = document.createElement('script');
      s.src = URL.createObjectURL(new Blob([d.js], { type: 'text/javascript' }));
      document.body.appendChild(s);
    });
    up({ t: 'ready' });
  };

  var CSP = "default-src 'none'; script-src 'unsafe-inline' blob: 'wasm-unsafe-eval'; worker-src blob:; " +
    "style-src 'unsafe-inline'; img-src data: blob:; font-src data: blob:; connect-src 'none'";
  var PAGE = '<!doctype html><html><head><meta charset="utf-8">' +
    '<meta http-equiv="Content-Security-Policy" content="' + CSP + '">' +
    '<style>html,body{margin:0;height:100%;background:transparent}body{display:flex;align-items:center;' +
    'justify-content:center;overflow:hidden}canvas{display:block;outline:none}</style></head>' +
    '<body><canvas id="phpn-canvas" tabindex="-1"></canvas><script>(' + FRAME + ')();<\/script></body></html>';

  function start(o) {
    var t0 = 0, done = false, timer = null;
    var frame = document.createElement('iframe');
    frame.setAttribute('sandbox', 'allow-scripts');
    frame.setAttribute('title', o.mode === 'ui' ? 'phpn app' : 'phpn program');
    frame.setAttribute('allow', '');
    frame.className = 'phpn-run-frame';
    frame.style.cssText = o.mode === 'ui' ? 'display:block;width:100%;height:100%;border:0'
      : 'position:absolute;width:0;height:0;border:0;visibility:hidden';
    function finish(info) {
      if (done) return;
      done = true;
      clearTimeout(timer);
      window.removeEventListener('message', onMessage);
      info.ms = t0 ? Math.round(performance.now() - t0) : 0;
      if (o.mode !== 'ui' || info.reason !== 'exit') frame.remove();
      if (o.onExit) o.onExit(info);
    }
    function onMessage(e) {
      if (e.source !== frame.contentWindow || !e.data) return;
      var m = e.data;
      if (m.t === 'ready') {
        t0 = performance.now();
        if (o.mode !== 'ui' && o.timeoutMs !== 0) {
          timer = setTimeout(function () { finish({ reason: 'timeout' }); }, o.timeoutMs || 10000);
        }
        var wasm = o.wasm.slice(0);
        frame.contentWindow.postMessage({
          type: 'phpn-run', mode: o.mode, js: o.js, wasm: wasm, stdin: o.stdin || '', args: o.args || [],
          maxOutput: o.maxOutput === undefined ? 1048576 : o.maxOutput, worker: String(WORKER)
        }, '*', [wasm]);
      } else if (m.t === 'out' || m.t === 'err') {
        if (o.onOutput && typeof m.s === 'string') o.onOutput(m.s, m.t === 'err');
      } else if (m.t === 'started') {
        if (o.onStart) o.onStart();
      } else if (m.t === 'exit') {
        finish({ reason: 'exit', code: m.code | 0 });
      } else if (m.t === 'abort') {
        if (o.onOutput) o.onOutput(String(m.s) + '\n', true);
        finish({ reason: 'abort' });
      } else if (m.t === 'limit') {
        finish({ reason: 'output' });
      }
    }
    window.addEventListener('message', onMessage);
    frame.srcdoc = PAGE;
    (o.mode === 'ui' && o.container ? o.container : document.body).appendChild(frame);
    return {
      frame: frame,
      stop: function () { finish({ reason: 'stopped' }); frame.remove(); },
      get running() { return !done; }
    };
  }

  window.PhpnRun = { start: start };
})();
