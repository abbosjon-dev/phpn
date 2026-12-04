<?php
// phpn: internationalization — t('hello', name: $name), {$n|t:'task'}, {$date|date:'long'}, {$x|number:2}
// Translations from the project's lang/<locale>.json files are embedded into the program at compile time.

namespace Phpn {

final class I18n
{
    /** @var array<string, array<string, string>> locale => key => text */
    public static array $data = [];
    public static string $locale = 'en';
    public static string $fallback = 'en';

    /** @var array<string, array{0: list<string>, 1: list<string>, 2: string, 3: string, 4: string}> months, short months, decimal point, thousands separator, currency */
    private const FMT = [
        'uz' => [['yanvar', 'fevral', 'mart', 'aprel', 'may', 'iyun', 'iyul', 'avgust', 'sentabr', 'oktabr', 'noyabr', 'dekabr'],
            ['yan', 'fev', 'mar', 'apr', 'may', 'iyn', 'iyl', 'avg', 'sen', 'okt', 'noy', 'dek'], ',', ' ', "so'm"],
        'en' => [['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
            ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'], '.', ',', '$'],
        'ru' => [['января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'],
            ['янв', 'фев', 'мар', 'апр', 'мая', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'], ',', ' ', '₽'],
    ];

    /** calendar: month names (standalone), weekday names Monday..Sunday, [today, clear] labels */
    private const CAL = [
        'uz' => [['Yanvar', 'Fevral', 'Mart', 'Aprel', 'May', 'Iyun', 'Iyul', 'Avgust', 'Sentabr', 'Oktabr', 'Noyabr', 'Dekabr'],
            ['Du', 'Se', 'Ch', 'Pa', 'Ju', 'Sh', 'Ya'], ['Bugun', 'Tozalash']],
        'en' => [['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
            ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'], ['Today', 'Clear']],
        'ru' => [['Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'],
            ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс'], ['Сегодня', 'Очистить']],
    ];

    /** calendar texts for the current locale: [months, weekdays (Mon first), [today, clear]] */
    public static function calendar(): array
    {
        return self::CAL[self::$locale] ?? self::CAL['en'];
    }

    public static function load(array $data, ?string $fallback = null): void
    {
        self::$data = $data;
        if ($fallback !== null) {
            self::$fallback = $fallback;
        } elseif (!isset($data[self::$fallback]) && $data) {
            self::$fallback = (string)array_key_first($data);
        }
    }

    /** available locales */
    public static function locales(): array
    {
        return array_keys(self::$data);
    }

    public static function has(string $key): bool
    {
        return isset(self::$data[self::$locale][$key]) || isset(self::$data[self::$fallback][$key]);
    }

    public static function get(string $key, array $args = []): string
    {
        $s = self::$data[self::$locale][$key] ?? self::$data[self::$fallback][$key] ?? $key;
        if (str_contains($s, '|') && isset($args['n'])) {
            $forms = explode('|', $s);
            $s = $forms[min(count($forms) - 1, self::pluralIndex((int)$args['n'], count($forms)))];
        }
        if ($args && str_contains($s, '{')) {
            foreach ($args as $k => $v) {
                $s = str_replace('{' . $k . '}', is_float($v) ? self::number($v) : (string)$v, $s);
            }
        }
        return $s;
    }

    /** plural form: en — 2 forms (1 | other), ru — 3 forms (1, 2-4, 5+) */
    public static function pluralIndex(int $n, int $forms): int
    {
        $n = abs($n);
        if ($forms >= 3) {
            if ($n % 10 === 1 && $n % 100 !== 11) {
                return 0;
            }
            return $n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 10 || $n % 100 >= 20) ? 1 : 2;
        }
        return $n === 1 ? 0 : 1;
    }

    private static function fmt(): array
    {
        return self::FMT[self::$locale] ?? self::FMT['en'];
    }

    public static function number(float|int $v, int $dec = 0): string
    {
        $f = self::fmt();
        return number_format((float)$v, $dec, $f[2], $f[3]);
    }

    public static function money(float|int $v, ?string $cur = null, int $dec = 0): string
    {
        $f = self::fmt();
        $cur ??= $f[4];
        $s = self::number($v, $dec);
        return in_array($cur, ['$', '€', '£'], true) ? $cur . $s : "$s $cur";
    }

    /** en — short: 12/03/2026; medium: Dec 3, 2026; long: December 3, 2026 (uz: 03.12.2026, 3 dek 2026, 3 dekabr 2026) */
    public static function date(int $ts, string $style = 'medium'): string
    {
        $f = self::fmt();
        $d = (int)date('j', $ts);
        $m = (int)date('n', $ts) - 1;
        $y = date('Y', $ts);
        $time = str_ends_with($style, '_time') ? ' ' . date('H:i', $ts) : '';
        $style = str_replace('_time', '', $style);
        if ($style === 'short') {
            return (self::$locale === 'en' ? date('m/d/Y', $ts) : date('d.m.Y', $ts)) . $time;
        }
        $mon = $style === 'long' ? $f[0][$m] : $f[1][$m];
        return (self::$locale === 'en' ? "$mon $d, $y" : "$d $mon $y") . $time;
    }
}

/** translate: t('hello', name: 'Ali') — "Hello, {name}!" -> "Hello, Ali!"; n: — selects the plural form */
function t(string $key, mixed ...$args): string
{
    return I18n::get($key, $args);
}

/** current locale, or switch it: locale('en') */
function locale(?string $set = null): string
{
    if ($set !== null) {
        I18n::$locale = $set;
    }
    return I18n::$locale;
}

}

namespace {

function __tpl_m_t(mixed $v, ?string $key = null): string
{
    // {'hello'|t} — a key; {$n|t:'task_count'} — a number and a key (n: $n)
    return $key === null ? \Phpn\I18n::get((string)$v) : \Phpn\I18n::get($key, ['n' => $v]);
}

function __tpl_m_date(mixed $v, string $style = 'medium'): string
{
    if (is_int($v) || is_float($v) || is_numeric($v)) {
        $ts = (int)$v;
    } else {
        $ts = strtotime((string)$v);
        $ts = $ts === false ? 0 : $ts;
    }
    return \Phpn\I18n::date($ts, $style);
}

function __tpl_m_number(mixed $v, int $dec = 0): string
{
    return \Phpn\I18n::number((float)$v, $dec);
}

/** global t() and locale() — usable in templates and project code without a namespace */
function t(string $key, mixed ...$args): string
{
    return \Phpn\I18n::get($key, $args);
}

function locale(?string $set = null): string
{
    return \Phpn\locale($set);
}

}
