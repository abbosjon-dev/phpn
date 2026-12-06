// phpn (web): files persist in IndexedDB. The working directory is /data (IDBFS):
// it is loaded before main() and written back while the app is idle and when the page is hidden.
// Module['…'] for the properties emscripten reads: Closure Compiler (release builds) renames dotted ones.
Module['preRun'] = Module['preRun'] || [];
Module['preRun'].push(function () {
  // node, a Web Worker, or a page that asks for it (the docs playground: sandboxed, no storage): plain MEMFS
  if (Module['phpnMemfs'] || typeof document === 'undefined' || typeof indexedDB === 'undefined' || typeof IDBFS === 'undefined') return;
  FS.mkdir('/data');
  FS.mount(IDBFS, { autoPersist: false }, '/data');
  FS.chdir('/data');
  addRunDependency('phpn-idbfs');
  FS.syncfs(true, function (err) {
    if (err) console.error('phpn: IndexedDB load failed', err);
    removeRunDependency('phpn-idbfs');
  });
  var busy = false;
  Module.phpnPersist = function () {
    if (busy) return;
    busy = true;
    FS.syncfs(false, function (err) {
      busy = false;
      if (err) console.error('phpn: IndexedDB save failed', err);
    });
  };
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'hidden') Module.phpnPersist();
  });
  window.addEventListener('pagehide', Module.phpnPersist);
});
