<?php
// Less common standard functions written in PHP (module 'compat' in src/Driver.php: linked only when the program or
// a package calls one of them).

/** mb_split(): the pattern is a regular expression without delimiters (run as PCRE in UTF-8 mode) */
function mb_split(string $pattern, string $string, int $limit = -1): array|false
{
    return preg_split('/' . str_replace('/', '\\/', $pattern) . '/u', $string, $limit);
}

/**
 * filter_var(): the validate filters (int, float, bool, email, url, ip, mac, domain, regexp), FILTER_DEFAULT /
 * FILTER_UNSAFE_RAW, FILTER_CALLBACK and the common sanitize filters (email, url, number_int, number_float,
 * special_chars, full_special_chars, add_slashes, encoded), with the options and flags PHP documents for them.
 */
function filter_var(mixed $value, int $filter = FILTER_DEFAULT, array|int $options = 0): mixed
{
    $flags = is_int($options) ? $options : (int)($options['flags'] ?? 0);
    $opts = is_array($options) ? ($options['options'] ?? []) : [];
    if ($filter === FILTER_CALLBACK) {
        return is_callable($opts) ? $opts($value) : false;
    }
    $fail = $flags & FILTER_NULL_ON_FAILURE ? null : false;
    if (is_array($opts) && array_key_exists('default', $opts)) {
        $fail = $opts['default'];
    }
    if (is_array($value)) {
        if (!($flags & (FILTER_REQUIRE_ARRAY | FILTER_FORCE_ARRAY))) {
            return $fail;
        }
        // each element (nested arrays too) is filtered as a scalar
        $each = $flags & ~(FILTER_REQUIRE_ARRAY | FILTER_FORCE_ARRAY);
        $scalar = is_array($options) ? ['flags' => $each] + $options : $each;
        $nested = is_array($options) ? ['flags' => $each | FILTER_REQUIRE_ARRAY] + $options : $each | FILTER_REQUIRE_ARRAY;
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = filter_var($v, $filter, is_array($v) ? $nested : $scalar);
        }
        return $out;
    }
    if ($flags & FILTER_REQUIRE_ARRAY) {
        return $fail;
    }
    if ($flags & FILTER_FORCE_ARRAY) {
        $rest = $flags & ~FILTER_FORCE_ARRAY;
        return [filter_var($value, $filter, is_array($options) ? ['flags' => $rest] + $options : $rest)];
    }
    if ((is_object($value) && !method_exists($value, '__toString')) || is_resource($value)) {
        return $fail;
    }
    if ($filter === FILTER_VALIDATE_BOOL) {
        if (is_bool($value)) {
            return $value;
        }
        $s = strtolower(trim((string)$value));
        if (in_array($s, ['1', 'true', 'on', 'yes'], true)) {
            return true;
        }
        if (in_array($s, ['0', 'false', 'off', 'no', ''], true)) {
            return false;
        }
        return $fail;
    }
    $s = is_bool($value) ? ($value ? '1' : '') : (string)$value;
    switch ($filter) {
        case FILTER_DEFAULT:
            return $s;
        case FILTER_VALIDATE_INT:
            $t = trim($s, " \t\n\r\v");
            if (($flags & FILTER_FLAG_ALLOW_HEX) && preg_match('/^0[xX][0-9a-fA-F]+$/', $t)) {
                $n = hexdec(substr($t, 2));
            } elseif (($flags & FILTER_FLAG_ALLOW_OCTAL) && preg_match('/^0[oO]?[0-7]+$/', $t)) {
                $n = octdec(ltrim(substr($t, 1), 'oO'));
            } elseif (preg_match('/^[+-]?(0|[1-9][0-9]*)$/', $t)) {
                $n = (int)$t;
                if (ltrim((string)$n, '-') !== ltrim($t, '+-')) {
                    return $fail; // out of the int range
                }
            } else {
                return $fail;
            }
            if (!is_int($n) || (isset($opts['min_range']) && $n < $opts['min_range']) || (isset($opts['max_range']) && $n > $opts['max_range'])) {
                return $fail;
            }
            return $n;
        case FILTER_VALIDATE_FLOAT:
            $t = trim($s, " \t\n\r\v");
            $decimal = $opts['decimal'] ?? '.';
            if ($flags & FILTER_FLAG_ALLOW_THOUSAND) {
                $t = preg_replace('/(?<=[0-9])[' . preg_quote($opts['thousand'] ?? "',.", '/') . '](?=[0-9]{3})/', '', $t);
            }
            $dec = preg_quote($decimal, '/');
            if (!preg_match('/^[+-]?([0-9]+(' . $dec . '[0-9]*)?|' . $dec . '[0-9]+)([eE][+-]?[0-9]+)?$/', $t)) {
                return $fail;
            }
            $f = (float)str_replace($decimal, '.', $t);
            if ((isset($opts['min_range']) && $f < $opts['min_range']) || (isset($opts['max_range']) && $f > $opts['max_range'])) {
                return $fail;
            }
            return $f;
        case FILTER_VALIDATE_REGEXP:
            return isset($opts['regexp']) && preg_match($opts['regexp'], $s) ? $s : $fail;
        case FILTER_VALIDATE_EMAIL:
            // local part: dot-atoms or a quoted string; domain: host names or an address literal
            $atom = "[A-Za-z0-9!#$%&'*+\\/=?^_`{|}~-]+";
            $local = "($atom(\\.$atom)*|\"([^\"\\\\\\r\\n]|\\\\.)*\")";
            $label = '[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?';
            $domain = "($label(\\.$label)*\\.[A-Za-z][A-Za-z0-9-]*[A-Za-z0-9]|$label(\\.$label)+|\\[[0-9A-Fa-f:.IPv]+\\])";
            $at = strrpos($s, '@');
            return strlen($s) <= 320 && $at !== false && $at <= 64 && preg_match("/^$local@$domain\$/D", $s) ? $s : $fail;
        case FILTER_VALIDATE_URL:
            $p = parse_url($s);
            if ($p === false || !isset($p['scheme']) || !preg_match('/^[a-z][a-z0-9+.-]*$/i', $p['scheme'])
                || preg_match('/[^\x21-\x7e]/', $s)) {
                return $fail;
            }
            if (!in_array(strtolower($p['scheme']), ['mailto', 'news', 'file'], true) && (!isset($p['host']) || $p['host'] === ''
                || !preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9]([a-z0-9_-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9_-]*[a-z0-9])?)*\.?)$/i', $p['host']))) {
                return $fail;
            }
            if ((($flags & FILTER_FLAG_PATH_REQUIRED) && !isset($p['path'])) || (($flags & FILTER_FLAG_QUERY_REQUIRED) && !isset($p['query']))) {
                return $fail;
            }
            return $s;
        case FILTER_VALIDATE_IP:
            $octet = '(25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])';
            $v4 = (bool)preg_match("/^($octet\\.){3}$octet\$/D", $s);
            $v6 = !$v4 && filter_ipv6($s);
            if (!$v4 && !$v6) {
                return $fail;
            }
            $want4 = $flags & FILTER_FLAG_IPV4;
            $want6 = $flags & FILTER_FLAG_IPV6;
            if (($want4 || $want6) && !(($want4 && $v4) || ($want6 && $v6))) {
                return $fail;
            }
            if ($v4) {
                $o = array_map('intval', explode('.', $s));
                $priv = $o[0] === 10 || ($o[0] === 172 && $o[1] >= 16 && $o[1] <= 31) || ($o[0] === 192 && $o[1] === 168);
                $res = $o[0] === 0 || $o[0] === 127 || ($o[0] === 169 && $o[1] === 254) || $o[0] >= 240;
            } else {
                $l = strtolower($s);
                $priv = str_starts_with($l, 'fc') || str_starts_with($l, 'fd');
                $res = $l === '::1' || $l === '::' || preg_match('/^fe[89ab]/', $l) || str_starts_with($l, '2001:db8');
            }
            if ((($flags & (FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_GLOBAL_RANGE)) && $priv)
                || (($flags & (FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE)) && $res)) {
                return $fail;
            }
            return $s;
        case FILTER_VALIDATE_MAC:
            return preg_match('/^([0-9a-f]{2}([-:])[0-9a-f]{2}(\2[0-9a-f]{2}){4}|[0-9a-f]{4}\.[0-9a-f]{4}\.[0-9a-f]{4})$/iD', $s) ? $s : $fail;
        case FILTER_VALIDATE_DOMAIN:
            if ($s === '' || strlen($s) > 253) {
                return $fail;
            }
            if ($flags & FILTER_FLAG_HOSTNAME) {
                return preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*\.?$/iD', $s) ? $s : $fail;
            }
            foreach (explode('.', rtrim($s, '.')) as $part) {
                if ($part === '' || strlen($part) > 63) {
                    return $fail;
                }
            }
            return $s;
        case FILTER_SANITIZE_EMAIL:
            return preg_replace('/[^a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~@.\[\]-]/', '', $s);
        case FILTER_SANITIZE_URL:
            return preg_replace('/[^a-zA-Z0-9$\-_.+!*\'(),{}|\\\\^~\[\]`<>#%";\/?:@&=]/', '', $s);
        case FILTER_SANITIZE_NUMBER_INT:
            return preg_replace('/[^0-9+-]/', '', $s);
        case FILTER_SANITIZE_NUMBER_FLOAT:
            $keep = '0-9+\-' . ($flags & FILTER_FLAG_ALLOW_FRACTION ? '.' : '') . ($flags & FILTER_FLAG_ALLOW_THOUSAND ? ',' : '')
                . ($flags & FILTER_FLAG_ALLOW_SCIENTIFIC ? 'eE' : '');
            return preg_replace('/[^' . $keep . ']/', '', $s);
        case FILTER_SANITIZE_SPECIAL_CHARS:
            return preg_replace_callback('/[<>&"\'\x00-\x1f]/', fn ($m) => '&#' . ord($m[0]) . ';', $s);
        case FILTER_SANITIZE_FULL_SPECIAL_CHARS:
            return htmlspecialchars($s, ($flags & FILTER_FLAG_NO_ENCODE_QUOTES ? ENT_NOQUOTES : ENT_QUOTES) | ENT_SUBSTITUTE);
        case FILTER_SANITIZE_ADD_SLASHES:
            return addslashes($s);
        case FILTER_SANITIZE_ENCODED:
            return urlencode($s);
    }
    return $fail;
}

/** an IPv6 address (with at most one ::, and an optional dotted IPv4 tail) — filter_var() FILTER_VALIDATE_IP */
function filter_ipv6(string $s): bool
{
    if (!preg_match('/^[0-9a-fA-F:.]+$/D', $s) || substr_count($s, '::') > 1) {
        return false;
    }
    $groups = 8;
    if (preg_match('/^(.*:)((25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])(\.(25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])){3})$/D', $s, $m)) {
        $s = $m[1] . '0:0'; // the IPv4 tail counts as two groups
    } elseif (str_contains($s, '.')) {
        return false;
    }
    $parts = explode('::', $s);
    $count = 0;
    foreach ($parts as $part) {
        if ($part === '') {
            continue;
        }
        foreach (explode(':', $part) as $g) {
            if (!preg_match('/^[0-9a-fA-F]{1,4}$/D', $g)) {
                return false;
            }
            $count++;
        }
    }
    return count($parts) === 2 ? $count < $groups : $count === $groups;
}

/** filter_var_array():filter_var() on each key ($options: one filter for all, or key => filter / ['filter' => ..., 'flags' => ..., 'options' => ...]) */
function filter_var_array(array $array, array|int $options = FILTER_DEFAULT, bool $add_empty = true): array|false|null
{
    $out = [];
    if (is_int($options)) {
        foreach ($array as $k => $v) {
            $out[$k] = filter_var($v, $options);
        }
        return $out;
    }
    foreach ($options as $k => $def) {
        if (!array_key_exists($k, $array)) {
            if ($add_empty) {
                $out[$k] = null;
            }
            continue;
        }
        $out[$k] = is_int($def) ? filter_var($array[$k], $def) : filter_var($array[$k], $def['filter'] ?? FILTER_DEFAULT, $def);
    }
    return $out;
}
