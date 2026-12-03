<?php
// phpn: URL funksiyalari (PHP'da yozilgan). Faqat ishlatilganda dasturga qo'shiladi.

function rawurldecode(string $string): string
{
    return urldecode(str_replace('+', '%2B', $string));
}

function parse_str(string $string, &$result): void
{
    $result = [];
    foreach (explode('&', $string) as $pair) {
        if ($pair === '') {
            continue;
        }
        $kv = explode('=', $pair, 2);
        $key = urldecode($kv[0]);
        $val = urldecode($kv[1] ?? '');
        if ($key === '') {
            continue;
        }
        // a[b][]=1 ko'rinishidagi kalitlar
        $p = strpos($key, '[');
        if ($p === false || $p === 0 || !str_ends_with($key, ']')) {
            $result[str_replace(['.', ' '], '_', $key)] = $val;
            continue;
        }
        $path = [substr($key, 0, $p)];
        preg_match_all('/\[([^\]]*)\]/', substr($key, $p), $m);
        foreach ($m[1] as $part) {
            $path[] = $part;
        }
        $result = __parse_str_set($result, $path, $val);
    }
}

function __parse_str_set(array $arr, array $path, string $val): array
{
    $k = array_shift($path);
    if ($path === []) {
        if ($k === '') {
            $arr[] = $val;
        } else {
            $arr[$k] = $val;
        }
        return $arr;
    }
    if ($k === '') {
        $arr[] = __parse_str_set([], $path, $val);
    } else {
        $arr[$k] = __parse_str_set(is_array($arr[$k] ?? null) ? $arr[$k] : [], $path, $val);
    }
    return $arr;
}


function parse_url(string $url, int $component = -1): mixed
{
    $re = '~^(?:([a-zA-Z][a-zA-Z0-9+.-]*):)?(?://(?:([^:@/]*)(?::([^@/]*))?@)?(\[[^\]]+\]|[^:/?#]*)(?::(\d*))?)?([^?#]*)(?:\?([^#]*))?(?:#(.*))?$~';
    if (!preg_match($re, $url, $m)) {
        return false;
    }
    $r = [];
    $hasAuthority = str_contains($url, '//');
    if (($m[1] ?? '') !== '') {
        $r['scheme'] = $m[1];
    }
    if ($hasAuthority && ($m[4] ?? '') !== '') {
        $r['host'] = $m[4];
    }
    if (($m[5] ?? '') !== '') {
        $r['port'] = (int)$m[5];
    }
    if ($hasAuthority && ($m[2] ?? '') !== '') {
        $r['user'] = $m[2];
    }
    if (($m[3] ?? '') !== '') {
        $r['pass'] = $m[3];
    }
    if (($m[6] ?? '') !== '') {
        $r['path'] = $m[6];
    }
    if (isset($m[7]) && ($m[7] !== '' || str_contains($url, '?'))) {
        $r['query'] = $m[7];
    }
    if (isset($m[8]) && ($m[8] !== '' || str_contains($url, '#'))) {
        $r['fragment'] = $m[8];
    }
    if ($component === -1) {
        return $r;
    }
    $names = ['scheme', 'host', 'port', 'user', 'pass', 'path', 'query', 'fragment'];
    return $r[$names[$component]] ?? null;
}
