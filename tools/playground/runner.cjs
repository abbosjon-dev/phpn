'use strict';
/*
 * Runs one console program of the playground service on the server (`phpn playground --run`, POST /api/run).
 * Started by src/Tools/Playground.php as
 *
 *   node --permission --allow-fs-read=<job>/ --allow-fs-read=<this file> runner.cjs <job> <memory MB>
 *
 * inside prlimit, a user + network namespace (no network interface) and timeout. <job> holds main.js + main.wasm
 * (`phpn build --target web`) and stdin.txt. The program gets emscripten's in-memory file system (MEMFS: no host
 * files), STDIN from stdin.txt and at most <memory MB> of WebAssembly memory; the service reads its output from
 * the pipe, cuts it at the output limit and kills the process group.
 */
const fs = require('fs');
const path = require('path');

const dir = path.resolve(process.argv[2] || '.');
const maxMb = Math.max(16, parseInt(process.argv[3], 10) || 256);
const maxPages = maxMb * 16;   // WebAssembly pages are 64 KiB

// the memory limit: emscripten grows the heap through Memory.prototype.grow (emscripten_resize_heap); a refused
// grow makes malloc fail, which the phpn runtime reports as "out of memory"
const grow = WebAssembly.Memory.prototype.grow;
let reported = false;
WebAssembly.Memory.prototype.grow = function (delta) {
  if (this.buffer.byteLength / 65536 + delta > maxPages) {
    if (!reported) {
      reported = true;
      process.stderr.write('[playground] memory limit reached (' + maxMb + ' MB)\n');
    }
    throw new RangeError('memory limit');
  }
  return grow.call(this, delta);
};

let input = Buffer.alloc(0);
try { input = fs.readFileSync(path.join(dir, 'stdin.txt')); } catch (e) { /* no input */ }
let pos = 0;

function done(code) {
  process.exitCode = code | 0;
  // let the synchronous pipe writes finish, then leave even if the program left timers behind
  setImmediate(function () { process.exit(code | 0); });
}

globalThis.Module = {
  thisProgram: 'main',
  arguments: [],
  phpnMemfs: true,
  print: function (t) { process.stdout.write(t + '\n'); },
  printErr: function (t) { process.stderr.write(t + '\n'); },
  stdin: function () { return pos < input.length ? input[pos++] : null; },
  phpnDone: done,
  onExit: done,
  onAbort: function (what) { process.stderr.write('aborted: ' + what + '\n'); done(134); }
};

Module.wasmBinary = fs.readFileSync(path.join(dir, 'main.wasm'));

// main.js runs as a classic script (as in the browser), so its `var Module` is the object above; a require()d
// module would get a local, empty one
const file = path.join(dir, 'main.js');
globalThis.require = require;
globalThis.__filename = file;
globalThis.__dirname = dir;
require('vm').runInThisContext(fs.readFileSync(file, 'utf8'), { filename: file });
