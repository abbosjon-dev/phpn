<?php
// Router for `phpn dev --target android` (php -S). The dev app (runtime/android/dev_loader.c) polls /__phpn/build
// and downloads new builds of the app library from /__phpn/app-<build>.so. The start page shows the build state and
// links the dev APK (/app.apk) — for installing it from the phone's browser when adb is not used (--lan).

$dir = (string)getenv('PHPN_SERVE_DIR');
$apk = (string)getenv('PHPN_DEV_APK');
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
header('Cache-Control: no-store');

function sendFile(string $file, string $type, ?string $name = null): void
{
    header("Content-Type: $type");
    header('Content-Length: ' . filesize($file));
    if ($name !== null) {
        header('Content-Disposition: attachment; filename="' . $name . '"');
    }
    readfile($file);
}

if ($path === '/__phpn/build') {
    header('Content-Type: application/json');
    readfile("$dir/.phpn-build");
    return true;
}
if (preg_match('#^/__phpn/app-([A-Za-z0-9]+-[A-Za-z0-9]+)\.so$#', $path, $m) && is_file("$dir/app-$m[1].so")) {
    sendFile("$dir/app-$m[1].so", 'application/octet-stream');
    return true;
}
if ($path === '/app.apk' && $apk !== '' && is_file($apk)) {
    sendFile($apk, 'application/vnd.android.package-archive', basename($apk));
    return true;
}
if ($path === '/') {
    $b = json_decode((string)@file_get_contents("$dir/.phpn-build"), true) ?: [];
    $h = fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>phpn dev</title>',
        '<body style="font:16px/1.5 sans-serif;margin:24px">',
        '<h1 style="font-size:20px">phpn dev — Android</h1>',
        '<p>Build: <b>', $h($b['build'] ?? '—'), '</b></p>',
        !empty($b['error']) ? '<pre style="color:#b00020;white-space:pre-wrap">' . $h($b['error']) . '</pre>' : '',
        is_file($apk) ? '<p><a href="/app.apk">Download the dev APK</a> — once installed, the app reloads itself when the code changes.</p>' : '';
    return true;
}
http_response_code(404);
echo "not found\n";
return true;
