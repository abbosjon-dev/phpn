<?php
// phpn-test: exercises server.php without the network (Site::$testing)

use Phpn\Http\Request;
use Phpn\Web\Site;

Site::$testing = true;
require 'server.php';

function req(string $m, string $p, ?array $j = null): void
{
    $r = Site::request($m, $p, $j);
    echo "$m $p -> {$r->status}", $r->body !== '' ? ' ' . rtrim($r->body) : '', "\n";
}

req('POST', '/api/books', ['title' => "Gulliver's Travels", 'author' => 'Jonathan Swift', 'pages' => 1270]);
req('POST', '/api/books', ['title' => 'A Tale of a Tub', 'author' => 'Jonathan Swift', 'pages' => '420']);
req('POST', '/api/books', ['title' => 'The Little Prince', 'author' => 'Antoine de Saint‑Exupéry']);
req('POST', '/api/books', ['author' => 'who?', 'pages' => 'lots…']);
req('PATCH', '/api/books/2');
req('GET', '/api/books');
req('GET', '/api/books?page=2');
req('GET', '/api/books?q=Tub');
req('GET', '/api/books/9');
req('DELETE', '/api/books/3');
req('DELETE', '/api/books/3');
req('GET', '/admin/stats');
$r = Site::$server->handle(new Request('GET', '/admin/stats', [], ['x-api-key' => 'secret']));
echo "with key -> {$r->status} ", rtrim($r->body), "\n";
$r = Site::request('GET', '/');
echo $r->status, ' ', $r->headers['Content-Type'], ' cors=', $r->headers['Access-Control-Allow-Origin'] ?? '-', "\n", $r->body, "\n";
