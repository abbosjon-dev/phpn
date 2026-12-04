<?php
// phpn kit (server tests): call(), get(), post(), put(), patch(), delete() — in-process requests to server.php

/** in-process HTTP request to the server from server.php (no network) */
function call(string $method, string $path, ?array $json = null, array $headers = []): \Phpn\Http\Response
{
    return \Phpn\Web\Site::request($method, $path, $json, $headers);
}

function get(string $path, array $headers = []): \Phpn\Http\Response
{
    return call('GET', $path, null, $headers);
}

function post(string $path, ?array $json = null, array $headers = []): \Phpn\Http\Response
{
    return call('POST', $path, $json, $headers);
}

function put(string $path, ?array $json = null, array $headers = []): \Phpn\Http\Response
{
    return call('PUT', $path, $json, $headers);
}

function patch(string $path, ?array $json = null, array $headers = []): \Phpn\Http\Response
{
    return call('PATCH', $path, $json, $headers);
}

function delete(string $path, array $headers = []): \Phpn\Http\Response
{
    return call('DELETE', $path, null, $headers);
}

