<?php
// phpn-test: server.php'ni tarmoqsiz sinash (Site::$testing)

use Phpn\Http\Request;
use Phpn\Web\Site;

Site::$testing = true;
require 'server.php';

function so(string $m, string $p, ?array $j = null): void
{
    $r = Site::request($m, $p, $j);
    echo "$m $p -> {$r->status}", $r->body !== '' ? ' ' . rtrim($r->body) : '', "\n";
}

so('POST', '/api/kitoblar', ['nom' => "O'tkan kunlar", 'muallif' => 'Abdulla Qodiriy', 'sahifa' => 1270]);
so('POST', '/api/kitoblar', ['nom' => 'Mehrobdan chayon', 'muallif' => 'Abdulla Qodiriy', 'sahifa' => '420']);
so('POST', '/api/kitoblar', ['nom' => 'Sariq devni minib', 'muallif' => 'Xudoyberdi To‘xtaboyev']);
so('POST', '/api/kitoblar', ['muallif' => 'kim?', 'sahifa' => 'ko‘p']);
so('PATCH', '/api/kitoblar/2');
so('GET', '/api/kitoblar');
so('GET', '/api/kitoblar?sahifa=2');
so('GET', '/api/kitoblar?q=chayon');
so('GET', '/api/kitoblar/9');
so('DELETE', '/api/kitoblar/3');
so('DELETE', '/api/kitoblar/3');
so('GET', '/admin/statistika');
$r = Site::$server->handle(new Request('GET', '/admin/statistika', [], ['x-kalit' => 'maxfiy']));
echo "kalit bilan -> {$r->status} ", rtrim($r->body), "\n";
$r = Site::request('GET', '/');
echo $r->status, ' ', $r->headers['Content-Type'], ' cors=', $r->headers['Access-Control-Allow-Origin'] ?? '-', "\n", $r->body, "\n";
