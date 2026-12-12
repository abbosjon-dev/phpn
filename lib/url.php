<?php
// phpn: URL functions (written in PHP). Only linked into the program when used.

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
        // the name is not binary safe (main/php_variables.c): it ends at a NUL byte
        $key = urldecode($kv[0]);
        if (($z = strpos($key, "\0")) !== false) {
            $key = substr($key, 0, $z);
        }
        __parse_str_register($result, $key, urldecode($kv[1] ?? ''));
    }
}

/** php_register_variable_ex(): "a.b c" becomes a_b_c, "a[x][]" nests arrays, an unterminated "[" becomes "_" */
function __parse_str_register(array &$arr, string $name, string $val): void
{
    $name = ltrim($name, ' ');
    $n = strlen($name);
    $var = '';
    $i = 0;
    $isArray = false;
    for (; $i < $n; $i++) {
        $c = $name[$i];
        if ($c === ' ' || $c === '.') {
            $var .= '_';
        } elseif ($c === '[') {
            $isArray = true;
            break;
        } else {
            $var .= $c;
        }
    }
    if ($var === '') {
        return;
    }
    $index = $var;
    $target = &$arr;
    if ($isArray) {
        $ip = $i; // at '['
        while (true) {
            $ip++;
            $start = $ip;
            if ($ip < $n && $name[$ip] === ' ') {
                $ip++;
            }
            if ($ip < $n && $name[$ip] === ']') {
                $idx = null;
            } else {
                $close = strpos($name, ']', $ip);
                if ($close === false) {
                    // not an index: at the first level the '[' and the rest become part of the name (a_b), deeper
                    // the rest is dropped (the C code un-terminates the name only there)
                    if ($start === $i + 1) {
                        $index .= '_' . strtr(substr($name, $start), ' .[', '___');
                    }
                    break;
                }
                $idx = substr($name, $start, $close - $start);
                $ip = $close;
            }
            if ($index === null) {
                $target[] = [];
                $k = array_key_last($target);
            } else {
                $k = $index;
                if (!isset($target[$k]) || !is_array($target[$k])) {
                    $target[$k] = [];
                }
            }
            $target = &$target[$k];
            $index = $idx;
            $ip++;
            if ($ip < $n && $name[$ip] === '[') {
                continue;
            }
            break;
        }
    }
    if ($index === null) {
        $target[] = $val;
    } else {
        $target[$index] = $val;
    }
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
