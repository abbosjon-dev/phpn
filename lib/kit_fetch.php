<?php
// phpn: http() yordamchisi

/** HTTP klient: http('http://localhost:8080')->get('/api/vazifalar', cache: true) */
function http(string $base = ''): \Phpn\Net\Client
{
    return \Phpn\Net\Client::for($base);
}
