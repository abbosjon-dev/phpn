<?php
// phpn: .tpl template modifiers ({$x|upper}, {$price|money}, {$time|ago}) and HTML escaping.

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

/** {$text|truncate:40} or {$text|truncate:40:'...'} */
function __tpl_m_truncate(mixed $v, int $len = 80, string $end = '…'): string
{
    $s = __tpl_str($v);
    return mb_strlen($s) > $len ? rtrim(mb_substr($s, 0, max(0, $len - mb_strlen($end)))) . $end : $s;
}

/** {$name|default:'guest'} */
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

/** {$time|date_format:'d.m.Y H:i'} */
function __tpl_m_date_format(mixed $v, string $fmt = 'd.m.Y H:i'): string
{
    return date($fmt, __tpl_ts($v));
}

/** current locale (from i18n when the project uses it), otherwise 'en' */
function __tpl_locale(): string
{
    $f = 'Phpn\\locale';
    return function_exists($f) ? (string)$f() : 'en';
}

/** ru plural form: 1 минута, 2 минуты, 5 минут */
function __tpl_ru_plural(int $n, string $one, string $few, string $many): string
{
    if ($n % 10 === 1 && $n % 100 !== 11) {
        return $one;
    }
    return $n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 10 || $n % 100 >= 20) ? $few : $many;
}

/** {$time|ago} -> "just now", "5 minutes ago", "2 days ago" (uz/ru locales: localized) */
function __tpl_m_ago(mixed $v): string
{
    $d = time() - __tpl_ts($v);
    [$n, $unit] = match (true) {
        $d < 45 => [0, 'now'],
        $d < 3600 => [intdiv($d + 30, 60), 'minute'],
        $d < 86400 => [intdiv($d + 1800, 3600), 'hour'],
        $d < 86400 * 30 => [intdiv($d + 43200, 86400), 'day'],
        $d < 86400 * 365 => [intdiv($d, 86400 * 30), 'month'],
        default => [intdiv($d, 86400 * 365), 'year'],
    };
    $loc = __tpl_locale();
    if ($loc === 'uz') {
        $w = ['minute' => 'daqiqa', 'hour' => 'soat', 'day' => 'kun', 'month' => 'oy', 'year' => 'yil'];
        return $unit === 'now' ? 'hozirgina' : "$n {$w[$unit]} oldin";
    }
    if ($loc === 'ru') {
        $w = ['minute' => ['минуту', 'минуты', 'минут'], 'hour' => ['час', 'часа', 'часов'], 'day' => ['день', 'дня', 'дней'],
            'month' => ['месяц', 'месяца', 'месяцев'], 'year' => ['год', 'года', 'лет']];
        return $unit === 'now' ? 'только что' : "$n " . __tpl_ru_plural($n, $w[$unit][0], $w[$unit][1], $w[$unit][2]) . ' назад';
    }
    return $unit === 'now' ? 'just now' : "$n $unit" . ($n === 1 ? '' : 's') . ' ago';
}

/** {$price|money} -> "12,500"; {$price|money:'$'} -> "$12,500"; {$price|money:'EUR':2} -> "12,500.00 EUR" (uz: "12 500 so'm") */
function __tpl_m_money(mixed $v, ?string $cur = null, int $dec = 0): string
{
    $loc = __tpl_locale();
    $cur ??= $loc === 'uz' ? "so'm" : '';
    $s = in_array($loc, ['uz', 'ru'], true) ? number_format((float)$v, $dec, ',', ' ') : number_format((float)$v, $dec);
    if ($cur === '') {
        return $s;
    }
    return in_array($cur, ['$', '€', '£'], true) ? $cur . $s : "$s $cur";
}

function __tpl_m_number_format(mixed $v, int $dec = 0, string $point = '.', string $sep = ','): string
{
    return number_format((float)$v, $dec, $point, $sep);
}

/** {$n|plural:'item':'items'} -> "1 item" / "2 items"; {$n|plural:'items'} -> "3 items" (one form for any count) */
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
