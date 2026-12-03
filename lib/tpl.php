<?php
// phpn: .tpl shablon modifikatorlari ({$x|upper}, {$narx|money}, {$vaqt|ago}) va HTML escape.

function __tpl_e(mixed $v): string
{
    if (is_bool($v)) {
        return $v ? '1' : '';
    }
    return htmlspecialchars((string)$v, ENT_QUOTES);
}

function __tpl_str(mixed $v): string
{
    if (is_array($v)) {
        return json_encode($v);
    }
    return is_bool($v) ? ($v ? '1' : '') : (string)$v;
}

function __tpl_m_escape(mixed $v, string $how = 'html'): string
{
    return match ($how) {
        'url' => rawurlencode(__tpl_str($v)),
        'json', 'js' => json_encode($v),
        default => htmlspecialchars(__tpl_str($v), ENT_QUOTES),
    };
}

function __tpl_m_raw(mixed $v): mixed
{
    return $v;
}

function __tpl_m_upper(mixed $v): string
{
    return mb_strtoupper(__tpl_str($v));
}

function __tpl_m_lower(mixed $v): string
{
    return mb_strtolower(__tpl_str($v));
}

function __tpl_m_capitalize(mixed $v): string
{
    $s = __tpl_str($v);
    return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
}

function __tpl_m_trim(mixed $v): string
{
    return trim(__tpl_str($v));
}

/** {$matn|truncate:40} yoki {$matn|truncate:40:'...'} */
function __tpl_m_truncate(mixed $v, int $len = 80, string $end = '…'): string
{
    $s = __tpl_str($v);
    return mb_strlen($s) > $len ? rtrim(mb_substr($s, 0, max(0, $len - mb_strlen($end)))) . $end : $s;
}

/** {$ism|default:'mehmon'} */
function __tpl_m_default(mixed $v, mixed $def = ''): mixed
{
    return $v === null || $v === '' || $v === [] ? $def : $v;
}

function __tpl_ts(mixed $v): int
{
    if (is_int($v) || is_float($v)) {
        return (int)$v;
    }
    if (is_numeric($v)) {
        return (int)$v;
    }
    $t = strtotime((string)$v);
    return $t === false ? 0 : $t;
}

/** {$vaqt|date_format:'d.m.Y H:i'} */
function __tpl_m_date_format(mixed $v, string $fmt = 'd.m.Y H:i'): string
{
    return date($fmt, __tpl_ts($v));
}

/** {$vaqt|ago} -> "hozirgina", "5 daqiqa oldin", "2 kun oldin" */
function __tpl_m_ago(mixed $v): string
{
    $d = time() - __tpl_ts($v);
    return match (true) {
        $d < 45 => 'hozirgina',
        $d < 3600 => intdiv($d + 30, 60) . ' daqiqa oldin',
        $d < 86400 => intdiv($d + 1800, 3600) . ' soat oldin',
        $d < 86400 * 30 => intdiv($d + 43200, 86400) . ' kun oldin',
        $d < 86400 * 365 => intdiv($d, 86400 * 30) . ' oy oldin',
        default => intdiv($d, 86400 * 365) . ' yil oldin',
    };
}

/** {$narx|money} -> "12 500 so'm"; {$narx|money:'$'} */
function __tpl_m_money(mixed $v, string $cur = "so'm", int $dec = 0): string
{
    $s = number_format((float)$v, $dec, ',', ' ');
    return in_array($cur, ['$', '€', '£'], true) ? $cur . $s : "$s $cur";
}

function __tpl_m_number_format(mixed $v, int $dec = 0, string $point = ',', string $sep = ' '): string
{
    return number_format((float)$v, $dec, $point, $sep);
}

/** {$n|plural:'ta vazifa'} -> "3 ta vazifa"; {$n|plural:'item':'items'} -> "1 item" / "2 items" */
function __tpl_m_plural(mixed $n, string $one, ?string $many = null): string
{
    $n = (int)$n;
    return $n . ' ' . ($many !== null && $n !== 1 ? $many : $one);
}

function __tpl_m_percent(mixed $v, int $dec = 0): string
{
    return number_format((float)$v * 100, $dec) . '%';
}

function __tpl_m_nl2br(mixed $v): string
{
    return nl2br(__tpl_str($v));
}

function __tpl_m_strip_tags(mixed $v): string
{
    return strip_tags(__tpl_str($v));
}

function __tpl_m_replace(mixed $v, string $from, string $to): string
{
    return str_replace($from, $to, __tpl_str($v));
}

function __tpl_m_regex_replace(mixed $v, string $re, string $to): string
{
    return (string)preg_replace($re, $to, __tpl_str($v));
}

function __tpl_m_cat(mixed $v, mixed ...$more): string
{
    $s = __tpl_str($v);
    foreach ($more as $m) {
        $s .= __tpl_str($m);
    }
    return $s;
}

function __tpl_m_string_format(mixed $v, string $fmt): string
{
    return sprintf($fmt, $v);
}

function __tpl_m_json(mixed $v): string
{
    return (string)json_encode($v, JSON_UNESCAPED_UNICODE);
}

function __tpl_m_count(mixed $v): int
{
    return is_array($v) ? count($v) : ($v === null ? 0 : 1);
}

function __tpl_m_length(mixed $v): int
{
    return is_array($v) ? count($v) : mb_strlen(__tpl_str($v));
}

function __tpl_m_count_words(mixed $v): int
{
    return count(preg_split('/\s+/', trim(__tpl_str($v)), -1, PREG_SPLIT_NO_EMPTY));
}

function __tpl_m_join(mixed $v, string $sep = ', '): string
{
    return is_array($v) ? implode($sep, array_map('__tpl_str', $v)) : __tpl_str($v);
}

function __tpl_m_first(mixed $v): mixed
{
    return is_array($v) ? ($v[array_key_first($v)] ?? null) : mb_substr(__tpl_str($v), 0, 1);
}

function __tpl_m_last(mixed $v): mixed
{
    return is_array($v) ? ($v[array_key_last($v)] ?? null) : mb_substr(__tpl_str($v), -1);
}

function __tpl_m_round(mixed $v, int $dec = 0): float
{
    return round((float)$v, $dec);
}

function __tpl_m_spacify(mixed $v, string $with = ' '): string
{
    return implode($with, mb_str_split(__tpl_str($v)));
}

function __tpl_m_wordwrap(mixed $v, int $w = 80, string $br = "\n"): string
{
    return wordwrap(__tpl_str($v), $w, $br, true);
}

function __tpl_m_indent(mixed $v, int $n = 4, string $ch = ' '): string
{
    return (string)preg_replace('/^/m', str_repeat($ch, $n), __tpl_str($v));
}
