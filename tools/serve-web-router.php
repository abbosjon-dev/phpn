<?php
// Router for `phpn serve-web` (php -S): serves the web build from PHPN_SERVE_DIR,
// adds a live-reload script to index.html and reports the build state at /__phpn/build.

$dir = getenv('PHPN_SERVE_DIR');
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');

if ($path === '/__phpn/build') {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    readfile("$dir/.phpn-build");
    return true;
}
// a service worker would serve stale builds from its cache while developing
if ($path === '/sw.js') {
    http_response_code(404);
    return true;
}
if ($path === '/' || $path === '') {
    $path = '/index.html';
}
$file = realpath($dir . $path);
if ($file === false || !str_starts_with($file, realpath($dir) . DIRECTORY_SEPARATOR) || !is_file($file)) {
    http_response_code(404);
    echo "not found\n";
    return true;
}
$types = [
    'html' => 'text/html; charset=utf-8', 'js' => 'text/javascript', 'wasm' => 'application/wasm',
    'json' => 'application/json', 'webmanifest' => 'application/manifest+json', 'png' => 'image/png',
    'css' => 'text/css', 'svg' => 'image/svg+xml', 'data' => 'application/octet-stream',
];
header('Content-Type: ' . ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
header('Cache-Control: no-store');
if (str_ends_with($file, '.html')) {
    $live = <<<'JS'
<script>
(function () {
  if (navigator.serviceWorker) navigator.serviceWorker.getRegistrations().then(function (rs) { rs.forEach(function (r) { r.unregister(); }); });
  var seen = null, box = null;
  function show(err) {
    if (!err) { if (box) { box.remove(); box = null; } return; }
    if (!box) {
      box = document.createElement('pre');
      box.style.cssText = 'position:fixed;left:0;right:0;bottom:0;margin:0;max-height:50%;overflow:auto;padding:12px 16px;' +
        'background:#1f1f1f;color:#ff8a80;font:13px/1.4 monospace;white-space:pre-wrap;z-index:9999';
      document.body.appendChild(box);
    }
    box.textContent = 'phpn: build failed\n\n' + err;
  }
  function tick() {
    fetch('/__phpn/build', {cache: 'no-store'}).then(function (r) { return r.json(); }).then(function (b) {
      if (seen !== null && b.version !== seen && !b.error) {
        if (window.Module && Module.phpnPersist) Module.phpnPersist();
        setTimeout(function () { location.reload(); }, 150);
        return;
      }
      seen = b.version;
      show(b.error);
      setTimeout(tick, 500);
    }).catch(function () { setTimeout(tick, 1000); });
  }
  tick();
})();
</script>
JS;
    $html = (string)file_get_contents($file);
    echo str_contains($html, '</body>') ? str_replace('</body>', $live . "\n</body>", $html) : $html . $live;
    return true;
}
readfile($file);
return true;
