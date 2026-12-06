<?php
// phpn-test: routes/web.php + routes/api.php by convention (groups, prefixes, names, route(), resources), config/*.php +
// config(), .env + env(), middleware (global, alias with arguments, group, per route) and the route table

use Phpn\Env;
use Phpn\Route;
use Phpn\Web\Site;

Site::$testing = true;
require 'server.php';

function req(string $m, string $p, array $headers = [], ?array $json = null): void
{
    $r = Site::request($m, $p, $json, $headers);
    $extra = '';
    foreach (['X-App', 'X-Stamp', 'Location', 'X-RateLimit-Remaining'] as $h) {
        if (isset($r->headers[$h])) {
            $extra .= " $h=" . $r->headers[$h];
        }
    }
    echo "$m $p -> {$r->status}$extra", $r->body !== '' ? ' ' . rtrim($r->body) : '', "\n";
}

echo "== env\n";
var_dump(env('APP_NAME'), env('APP_DEBUG'), env('GREETING'), env('RAW'), env('PLAIN'), env('NOTHING', 'x'), env('BLANK'), env('MISSING', 'fallback'));
echo 'getenv: ', getenv('APP_URL'), "\n";
echo 'file: ', basename(Env::$file), ' (', count(Env::$loaded), " variables)\n";
Env::load(__DIR__ . '/extra.env');
echo 'after extra.env: APP_NAME=', env('APP_NAME'), ' EXTRA_ONE=', var_export(env('EXTRA_ONE'), true), "\n";

echo "== config\n";
var_dump(config('app.name'), config('app.debug'), config('app.mail.from'), config('app.missing', 'default'), config('features.limits'));
var_dump(config('features.limits.tasks'), config('nope.key', 42), \Phpn\Config::has('features.signup'), \Phpn\Config::has('features.x'));
config(['features.limits.tasks' => 10, 'app.extra.deep' => 'yes']);
echo 'after set: ', config('features.limits.tasks'), ' ', config('app.extra.deep'), ' ', json_encode(config('features')), "\n";
echo 'files: ', implode(', ', array_keys(config())), "\n";

echo "== route()\n";
echo route('home'), "\n";
echo route('about'), "\n";
echo route('legacy'), "\n";
echo route('admin.users.show', ['user' => 7]), "\n";
echo route('admin.users.show', 7), "\n";
echo route('admin.reports.monthly', [2026, 12, 'format' => 'csv']), "\n";
echo route('admin.reports.monthly', ['month' => 1, 'year' => 2027, 'tags' => ['a', 'b']]), "\n";
echo route('notes.show', ['note' => 'a b/c']), "\n";
echo route('ping', [], absolute: true), "\n";
var_dump(Route::has('notes.update'), Route::has('notes.create'));
try {
    route('nope');
} catch (InvalidArgumentException $e) {
    echo $e->getMessage(), "\n";
}
try {
    route('admin.users.show');
} catch (InvalidArgumentException $e) {
    echo $e->getMessage(), "\n";
}

echo "== requests\n";
req('GET', '/');
req('GET', '/about');
req('GET', '/old-about');
req('GET', '/contact');
req('POST', '/contact');
req('GET', '/legacy');
req('GET', '/admin/users/3');
req('GET', '/admin/users/3', ['X-Role' => 'owner']);
req('GET', '/admin/reports/2026/5', ['X-Role' => 'admin']);
req('GET', '/api/ping');
req('GET', '/api/config');
req('GET', '/api/notes');
req('GET', '/api/notes/1');
req('POST', '/api/notes', [], ['text' => 'second']);
req('GET', '/api/notes/2');   // the 'api' group: throttle:5,1 — the sixth request is refused
req('GET', '/up');

echo "== route table\n";
foreach (Route::$list as $r) {
    printf("%-7s %-30s %-22s %-40s %s\n", $r['method'], $r['uri'], $r['name'] ?? '', $r['action'], implode(',', $r['middleware']));
}
