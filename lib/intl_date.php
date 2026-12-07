<?php
// phpn: IntlDateFormatter, IntlTimeZone and IntlCalendar without ICU (docs/language/intl.md). The CLDR patterns and
// names come from runtime/intl/loc_<id>.h ('date'); time zone rules come from the datetime module (DateTimeZone).

/** time zones: ids, offsets, localized names */
final class __IntlZone
{
    private static array $dtz = [];
    private static ?array $index = null;

    /** the ICU id of a time zone argument (null: the default zone), or null when it is not a valid zone */
    public static function id(mixed $tz): ?string
    {
        if ($tz === null) {
            return date_default_timezone_get();
        }
        if ($tz instanceof IntlTimeZone) {
            return $tz->getID();
        }
        if ($tz instanceof DateTimeZone) {
            $n = $tz->getName();
            if (preg_match('/^[+-]\d\d:\d\d$/', $n)) {
                return 'GMT' . $n;
            }
            return $n;
        }
        return self::valid((string)$tz);
    }

    /** a time zone id as ICU knows it (case-sensitive), custom ids normalized to GMT+hh:mm */
    public static function valid(string $id): ?string
    {
        if ($id === 'GMT' || $id === 'UTC' || $id === 'Etc/Unknown') {
            return $id;
        }
        if (preg_match('/^GMT([+-])(\d{1,2})(?::?(\d\d))?$/', $id, $m)) {
            $h = (int)$m[2];
            $mi = (int)($m[3] ?? 0);
            if ($h > 23 || $mi > 59) {
                return null;
            }
            return sprintf('GMT%s%02d:%02d', $m[1], $h, $mi);
        }
        if (!preg_match('#^[A-Za-z][A-Za-z0-9_+/-]*$#', $id)) {
            return null;
        }
        try {
            $z = new DateTimeZone($id);
        } catch (Throwable) {
            return null;
        }
        if ($z->getName() !== $id && !isset(__IntlData::global()['zalias'][$id])) {
            return null;
        }
        return $id;
    }

    public static function dtz(string $id): DateTimeZone
    {
        if (isset(self::$dtz[$id])) {
            return self::$dtz[$id];
        }
        if (preg_match('/^GMT([+-]\d\d:\d\d)$/', $id, $m)) {
            $z = new DateTimeZone($m[1]);
        } elseif ($id === 'Etc/Unknown') {
            $z = new DateTimeZone('UTC');
        } else {
            try {
                $z = new DateTimeZone($id);
            } catch (Throwable) {
                $z = new DateTimeZone('UTC');
            }
        }
        return self::$dtz[$id] = $z;
    }

    /** [offset seconds, daylight saving time] of a zone at a time */
    public static function at(string $id, int $ts): array
    {
        $d = new DateTime('@' . $ts);
        $d->setTimezone(self::dtz($id));
        return [(int)$d->format('Z'), $d->format('I') === '1'];
    }

    /** the names tuple of a zone in a locale: [long std, long dst, short std, short dst, long generic, short generic] */
    public static function names(array $date, string $id): ?array
    {
        if (self::$index === null) {
            self::$index = array_flip(__IntlData::global()['zones']);
        }
        $id = __IntlData::global()['zalias'][$id] ?? $id;
        if (!isset(self::$index[$id])) {
            return null;
        }
        $k = $date['tz']['z'][self::$index[$id]] ?? -1;
        if ($k < 0) {
            return null;
        }
        $t = $date['tz']['n'][$k];
        return array_pad($t, 6, null);
    }

    /** the localized GMT format: GMT+5 (short) or GMT+05:00 (long) */
    public static function gmt(array $date, array $sym, int $off, bool $long): string
    {
        $g = $date['tz']['gmt'];
        if ($off === 0) {
            return $g[0];
        }
        $a = abs($off);
        $h = intdiv($a, 3600);
        $m = intdiv($a % 3600, 60);
        $num = $long ? sprintf('%02d', $h) . $g[5] . sprintf('%02d', $m) : $h . ($m ? $g[5] . sprintf('%02d', $m) : '');
        return ($off < 0 ? $g[4] : $g[3]) . __IntlFmt::localDigits($num, $sym) . $g[2];
    }

    /** ISO 8601 offsets (X, x, Z) */
    public static function iso(int $off, int $count, bool $z, bool $colonLong = false): string
    {
        if ($off === 0 && $z) {
            return 'Z';
        }
        $a = abs($off);
        $h = intdiv($a, 3600);
        $m = intdiv($a % 3600, 60);
        $s = $off < 0 ? '-' : '+';
        return match ($count) {
            1 => $s . sprintf('%02d', $h) . ($m ? sprintf('%02d', $m) : ''),
            2, 4 => $s . sprintf('%02d%02d', $h, $m),
            default => $s . sprintf('%02d:%02d', $h, $m),
        };
    }

    /** a display name: kind z (short specific), zzzz, v, vvvv, O, OOOO */
    public static function display(array $date, array $sym, string $id, int $off, bool $dst, string $kind): string
    {
        $t = self::names($date, $id);
        $long = $kind === 'zzzz' || $kind === 'vvvv' || $kind === 'OOOO';
        $v = null;
        if ($t !== null) {
            $res = function (int $i) use ($t): ?string {
                $x = $t[$i];
                while ($x === '=') {
                    $i = $i === 5 ? 4 : 0;
                    $x = $t[$i];
                }
                return $x;
            };
            $v = match ($kind) {
                'z' => $t[$dst ? 3 : 2],
                'zzzz' => $t[$dst ? 1 : 0],
                'vvvv' => $res(4),
                'v' => $res(5),
                default => null,
            };
        }
        return $v ?? self::gmt($date, $sym, $off, $long);
    }
}

/** date and time pattern formatting and parsing */
final class __IntlDate
{
    private static array $tok = [];

    /** pattern tokens: [letter, count] for fields, strings for literal text */
    public static function tokens(string $p): array
    {
        if (isset(self::$tok[$p])) {
            return self::$tok[$p];
        }
        $out = [];
        $lit = '';
        $n = strlen($p);
        for ($i = 0; $i < $n; $i++) {
            $c = $p[$i];
            if ($c === "'") {
                if ($i + 1 < $n && $p[$i + 1] === "'") {
                    $lit .= "'";
                    $i++;
                    continue;
                }
                $j = $i + 1;
                while ($j < $n) {
                    if ($p[$j] === "'") {
                        if ($j + 1 < $n && $p[$j + 1] === "'") {
                            $lit .= "'";
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $lit .= $p[$j];
                    $j++;
                }
                $i = $j;
                continue;
            }
            if (($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z')) {
                $k = 1;
                while ($i + $k < $n && $p[$i + $k] === $c) {
                    $k++;
                }
                if ($lit !== '') {
                    $out[] = $lit;
                    $lit = '';
                }
                $out[] = [$c, $k];
                $i += $k - 1;
                continue;
            }
            $lit .= $c;
        }
        if ($lit !== '') {
            $out[] = $lit;
        }
        return self::$tok[$p] = $out;
    }

    /** calendar fields of a time (seconds, may have a fraction) in a zone */
    public static function fields(float $ts, string $zone): array
    {
        $sec = (int)floor($ts);
        $ms = (int)floor(($ts - $sec) * 1000 + 1e-6);
        $d = new DateTime('@' . $sec);
        $d->setTimezone(__IntlZone::dtz($zone));
        [$y, $mo, $day, $h, $mi, $s, $w, $doy, $dst, $off, $leap] = array_map('intval', explode(' ', $d->format('Y n j G i s w z I Z L')));
        return ['y' => $y, 'M' => $mo, 'd' => $day, 'H' => $h, 'm' => $mi, 's' => $s, 'S' => $ms, 'dow' => $w + 1,
            'doy' => $doy + 1, 'dst' => $dst === 1, 'off' => $off, 'leap' => $leap === 1];
    }

    /** week rules [first day (1 = Sunday), minimal days] of a locale */
    /** week rules of the IntlCalendar being formatted (they win over the formatter locale's) */
    public static ?array $calendarWeek = null;

    public static function week(string $locale, array $date): array
    {
        if (self::$calendarWeek !== null) {
            return self::$calendarWeek;
        }
        $r = __Intl::parse($locale)['region'];
        if ($r !== '') {
            $w = __IntlData::global()['week'][$r] ?? 11;
            return [intdiv($w, 10), $w % 10];
        }
        return [$date['fd'] ?? 1, $date['md'] ?? 1];
    }

    private static function weekNumber(int $fd, int $md, int $desiredDay, int $dayOfPeriod, int $dow): int
    {
        $start = ($dow - $fd - $dayOfPeriod + 1) % 7;
        if ($start < 0) {
            $start += 7;
        }
        $w = intdiv($desiredDay + $start - 1, 7);
        if (7 - $start >= $md) {
            $w++;
        }
        return $w;
    }

    /** [week of year, year of the week] (ICU's algorithm) */
    public static function weekOfYear(array $f, int $fd, int $md): array
    {
        $doy = $f['doy'];
        $dow = $f['dow'];
        $y = $f['y'];
        $relDow = ($dow + 7 - $fd) % 7;
        $relDowJan1 = ($dow - $doy + 7001 - $fd) % 7;
        $woy = intdiv($doy - 1 + $relDowJan1, 7);
        if (7 - $relDowJan1 >= $md) {
            $woy++;
        }
        if ($woy === 0) {
            $prevLen = self::yearLength($y - 1);
            $woy = self::weekNumber($fd, $md, $doy + $prevLen, $doy + $prevLen, $dow);
            $y--;
        } else {
            $last = self::yearLength($y);
            if ($doy >= $last - 5) {
                $lastRelDow = ($relDow + $last - $doy) % 7;
                if ($lastRelDow < 0) {
                    $lastRelDow += 7;
                }
                if (6 - $lastRelDow >= $md && $doy + 7 - $relDow > $last) {
                    $woy = 1;
                    $y++;
                }
            }
        }
        return [$woy, $y];
    }

    public static function monthLength(int $y, int $m): int
    {
        return $m === 2 ? (self::yearLength($y) === 366 ? 29 : 28) : (in_array($m, [4, 6, 9, 11], true) ? 30 : 31);
    }

    /** the Julian day number of a proleptic Gregorian date */
    public static function julianDay(int $y, int $m, int $d): int
    {
        $a = intdiv(14 - $m, 12);
        $yy = $y + 4800 - $a;
        $mm = $m + 12 * $a - 3;
        return $d + intdiv(153 * $mm + 2, 5) + 365 * $yy + intdiv($yy, 4) - intdiv($yy, 100) + intdiv($yy, 400) - 32045;
    }

    public static function yearLength(int $y): int
    {
        return ($y % 4 === 0 && ($y % 100 !== 0 || $y % 400 === 0)) ? 366 : 365;
    }

    private static function num(int $v, int $count, array $sym): string
    {
        $s = (string)abs($v);
        if (strlen($s) < $count) {
            $s = str_repeat('0', $count - strlen($s)) . $s;
        }
        return ($v < 0 ? '-' : '') . __IntlFmt::localDigits($s, $sym);
    }

    /** formats a time (seconds) with a pattern */
    public static function format(string $pattern, float $ts, string $zone, string $locale, array $date, array $sym): string
    {
        $f = self::fields($ts, $zone);
        $out = '';
        foreach (self::tokens($pattern) as $t) {
            if (is_string($t)) {
                $out .= $t;
                continue;
            }
            $out .= self::field($t[0], $t[1], $f, $zone, $locale, $date, $sym);
        }
        return $out;
    }

    private static function field(string $c, int $n, array $f, string $zone, string $locale, array $date, array $sym): string
    {
        $y = $f['y'];
        $eraYear = $y > 0 ? $y : 1 - $y;
        switch ($c) {
            case 'G':
                $k = $n <= 3 ? 'G' : ($n === 4 ? 'GGGG' : 'GGGGG');
                return $date['G'][$k][$y > 0 ? 1 : 0];
            case 'y':
                return $n === 2 ? self::num($eraYear % 100, 2, $sym) : self::num($eraYear, $n, $sym);
            case 'Y':
                [$fd, $md] = self::week($locale, $date);
                [, $wy] = self::weekOfYear($f, $fd, $md);
                return $n === 2 ? self::num(($wy > 0 ? $wy : 1 - $wy) % 100, 2, $sym) : self::num($wy, $n, $sym);
            case 'u':
            case 'r':
            case 'U':
                return self::num($y, $n, $sym);
            case 'Q':
            case 'q':
                $q = intdiv($f['M'] - 1, 3);
                if ($n <= 2 || $n >= 5) {
                    return self::num($q + 1, $n >= 5 ? 1 : $n, $sym);
                }
                $k = ($c === 'Q' ? 'QQQ' : 'qqq') . ($n === 4 ? ($c === 'Q' ? 'Q' : 'q') : '');
                return $date['Q'][$k][$q];
            case 'M':
            case 'L':
                if ($n <= 2) {
                    return self::num($f['M'], $n, $sym);
                }
                return $date['M'][str_repeat($c, min($n, 5))][$f['M'] - 1];
            case 'd':
                return self::num($f['d'], $n, $sym);
            case 'D':
                return self::num($f['doy'], $n, $sym);
            case 'F':
                return self::num(intdiv($f['d'] - 1, 7) + 1, $n, $sym);
            case 'w':
                [$fd, $md] = self::week($locale, $date);
                return self::num(self::weekOfYear($f, $fd, $md)[0], $n, $sym);
            case 'W':
                [$fd, $md] = self::week($locale, $date);
                return self::num(self::weekNumber($fd, $md, $f['d'], $f['d'], $f['dow']), $n, $sym);
            case 'g':
                $jd = __IntlDate::julianDay($f["y"], $f["M"], $f["d"]);
                return self::num($jd, $n, $sym);
            case 'E':
                $k = $n <= 3 ? 'EEE' : str_repeat('E', min($n, 6));
                return $date['E'][$k][$f['dow'] - 1];
            case 'e':
            case 'c':
                if ($n <= 2) {
                    [$fd] = self::week($locale, $date);
                    return self::num(($f['dow'] - $fd + 7) % 7 + 1, $c === 'c' ? 1 : $n, $sym);
                }
                $k = $c === 'e' ? str_repeat('E', min($n, 6)) : str_repeat('c', min($n, 6));
                return $date['E'][$k][$f['dow'] - 1];
            case 'a':
            case 'b':
            case 'B':
                $k = $n <= 3 ? 'a' : ($n === 4 ? 'aaaa' : 'aaaaa');
                return $date['a'][$k][$f['H'] >= 12 ? 1 : 0];
            case 'h':
                $h = $f['H'] % 12;
                return self::num($h === 0 ? 12 : $h, $n, $sym);
            case 'H':
                return self::num($f['H'], $n, $sym);
            case 'k':
                return self::num($f['H'] === 0 ? 24 : $f['H'], $n, $sym);
            case 'K':
                return self::num($f['H'] % 12, $n, $sym);
            case 'm':
                return self::num($f['m'], $n, $sym);
            case 's':
                return self::num($f['s'], $n, $sym);
            case 'S':
                $s = sprintf('%03d', $f['S']);
                $s = $n <= 3 ? substr($s, 0, $n) : str_pad($s, $n, '0');
                return __IntlFmt::localDigits($s, $sym);
            case 'A':
                return self::num((($f['H'] * 60 + $f['m']) * 60 + $f['s']) * 1000 + $f['S'], $n, $sym);
            case 'z':
                return __IntlZone::display($date, $sym, $zone, $f['off'], $f['dst'], $n >= 4 ? 'zzzz' : 'z');
            case 'v':
                return __IntlZone::display($date, $sym, $zone, $f['off'], $f['dst'], $n >= 4 ? 'vvvv' : 'v');
            case 'O':
                return __IntlZone::gmt($date, $sym, $f['off'], $n >= 4);
            case 'Z':
                if ($n === 4) {
                    return __IntlZone::gmt($date, $sym, $f['off'], true);
                }
                return __IntlZone::iso($f['off'], $n === 5 ? 5 : 2, $n === 5);
            case 'X':
                return __IntlZone::iso($f['off'], $n, true);
            case 'x':
                return __IntlZone::iso($f['off'], $n, false);
            case 'V':
                if ($n === 2) {
                    return $zone;
                }
                if ($n === 1) {
                    return 'unk';
                }
                return __IntlZone::display($date, $sym, $zone, $f['off'], false, 'vvvv');
        }
        return '';
    }

    /** the pattern of date/time styles */
    public static function stylePattern(array $date, int $ds, int $tsy): string
    {
        if ($ds === IntlDateFormatter::NONE && $tsy === IntlDateFormatter::NONE) {
            return $date['none'];
        }
        if ($tsy === IntlDateFormatter::NONE) {
            return $date['dp'][$ds];
        }
        if ($ds === IntlDateFormatter::NONE) {
            return $date['tp'][$tsy];
        }
        return self::glue($date['glue'][$ds], $date['dp'][$ds], $date['tp'][$tsy]);
    }

    public static function glue(string $glue, string $d, string $t): string
    {
        // {1} = the date, {0} = the time; the glue's own text is a pattern already ('at')
        return strtr($glue, ['{1}' => $d, '{0}' => $t]);
    }

    // ---- parsing -------------------------------------------------------------------------------------------------

    /** parses $s from $pos: [timestamp, end] or [null, error position] */
    public static function parse(string $pattern, string $s, int $pos, string $zone, string $locale, array $date, array $sym, bool $lenient): array
    {
        $toks = self::tokens($pattern);
        $v = ['y' => 1970, 'M' => 1, 'd' => 1, 'H' => 0, 'h' => null, 'pm' => null, 'm' => 0, 's' => 0, 'S' => 0, 'era' => 1,
            'off' => null, 'zone' => null, 'dst' => null, 'doy' => null];
        $digits = self::digitMap($sym);
        $n = count($toks);
        for ($ti = 0; $ti < $n; $ti++) {
            $t = $toks[$ti];
            if (is_string($t)) {
                $p = self::literal($t, $s, $pos, $lenient);
                if ($p === null) {
                    return [null, $pos];
                }
                $pos = $p;
                continue;
            }
            [$c, $cnt] = $t;
            $next = $toks[$ti + 1] ?? null;
            $abut = is_array($next) && self::isNumeric($next[0], $next[1]);
            if (self::isNumeric($c, $cnt)) {
                $start = $pos;
                if ($lenient) {
                    while ($start < strlen($s) && ($s[$start] === ' ')) {
                        $start++;
                    }
                }
                $neg = false;
                if (($c === 'u' || $c === 'y') && $start < strlen($s) && $s[$start] === '-') {
                    $neg = true;
                    $start++;
                }
                [$num, $len, $end] = self::readDigits($s, $start, $abut ? max($cnt, 1) : 10, $digits);
                if ($len === 0) {
                    return [null, $pos];
                }
                if ($neg) {
                    $num = -$num;
                }
                $pos = $end;
                switch ($c) {
                    case 'y':
                    case 'Y':
                        if ($cnt <= 2 && $len === 2 && !$neg) {
                            $num = self::twoDigitYear($num);
                        }
                        $v['y'] = $num;
                        break;
                    case 'u':
                        $v['y'] = $num;
                        $v['era'] = 1;
                        break;
                    case 'M':
                    case 'L':
                        $v['M'] = $num;
                        break;
                    case 'd':
                        $v['d'] = $num;
                        break;
                    case 'D':
                        $v['doy'] = $num;
                        break;
                    case 'H':
                        $v['H'] = $num;
                        break;
                    case 'k':
                        $v['H'] = $num === 24 ? 0 : $num;
                        break;
                    case 'h':
                        $v['h'] = $num === 12 ? 0 : $num;
                        break;
                    case 'K':
                        $v['h'] = $num;
                        break;
                    case 'm':
                        $v['m'] = $num;
                        break;
                    case 's':
                        $v['s'] = $num;
                        break;
                    case 'S':
                        $v['S'] = (int)round($num * 10 ** (3 - $len));
                        break;
                }
                continue;
            }
            $p = self::parseText($c, $cnt, $s, $pos, $date, $sym, $v);
            if ($p === null) {
                return [null, $pos];
            }
            $pos = $p;
        }
        if ($v['h'] !== null) {
            $v['H'] = $v['h'] + ($v['pm'] ? 12 : 0);
        } elseif ($v['pm'] !== null && $v['H'] < 12 && $v['pm']) {
            $v['H'] += 12;
        }
        $y = $v['era'] === 0 ? 1 - $v['y'] : $v['y'];
        $zid = $v['zone'] ?? $zone;
        $d = new DateTime('@0');
        if ($v['off'] !== null) {
            $d->setTimezone(new DateTimeZone('UTC'));
        } else {
            $d->setTimezone(__IntlZone::dtz($zid));
        }
        if ($v['doy'] !== null) {
            $d->setDate($y, 1, $v['doy']);
        } else {
            $d->setDate($y, $v['M'], $v['d']);
        }
        $d->setTime($v['H'], $v['m'], $v['s']);
        $ts = $d->getTimestamp();
        if ($v['off'] !== null) {
            $ts -= $v['off'];
        }
        return [$ts + $v['S'] / 1000, $pos];
    }

    private static function isNumeric(string $c, int $cnt): bool
    {
        return match ($c) {
            'y', 'Y', 'u', 'd', 'D', 'H', 'h', 'k', 'K', 'm', 's', 'S', 'F', 'w', 'W', 'g', 'A' => true,
            'M', 'L', 'e', 'c', 'Q', 'q' => $cnt <= 2,
            default => false,
        };
    }

    private static function twoDigitYear(int $yy): int
    {
        $start = (int)date('Y') - 80;
        $y = $start - $start % 100 + $yy;
        return $y < $start ? $y + 100 : $y;
    }

    private static function digitMap(array $sym): array
    {
        $map = [];
        for ($i = 0; $i <= 9; $i++) {
            $map[(string)$i] = $i;
        }
        if ($sym[4] !== '0') {
            $map[$sym[4]] = 0;
            for ($i = 1; $i <= 9; $i++) {
                $map[$sym[17 + $i]] = $i;
            }
        }
        return $map;
    }

    /** [value, digit count, end] */
    private static function readDigits(string $s, int $pos, int $max, array $map): array
    {
        $v = 0;
        $k = 0;
        $len = strlen($s);
        while ($k < $max && $pos < $len) {
            $c = $s[$pos];
            if ($c >= '0' && $c <= '9') {
                $v = $v * 10 + (ord($c) - 48);
                $pos++;
                $k++;
                continue;
            }
            $found = false;
            if (ord($c) >= 0x80) {
                foreach ($map as $ch => $d) {
                    $ch = (string)$ch;
                    if (strlen($ch) > 1 && substr_compare($s, $ch, $pos, strlen($ch)) === 0) {
                        $v = $v * 10 + $d;
                        $pos += strlen($ch);
                        $k++;
                        $found = true;
                        break;
                    }
                }
            }
            if (!$found) {
                break;
            }
        }
        return [$v, $k, $pos];
    }

    /** matches literal pattern text; lenient: spaces match any run of white space, date separators match each other */
    private static function literal(string $lit, string $s, int $pos, bool $lenient): ?int
    {
        $n = strlen($lit);
        $len = strlen($s);
        if (!$lenient) {
            return $pos + $n <= $len && substr($s, $pos, $n) === $lit ? $pos + $n : null;
        }
        for ($i = 0; $i < $n; $i++) {
            $c = $lit[$i];
            if ($pos < $len && str_contains('-./', $c) && str_contains('-./', $s[$pos])) {
                $pos++;
                continue;
            }
            if ($c === ' ' ||($c === "\xC2" && ($lit[$i + 1] ?? '') === "\xA0") || ($c === "\xE2" && substr($lit, $i, 3) === "\u{202F}")) {
                $i += $c === ' ' ? 0 : ($c === "\xC2" ? 1 : 2);
                while ($pos < $len && ($s[$pos] === ' ' || $s[$pos] === "\t" || substr($s, $pos, 2) === "\xC2\xA0" || substr($s, $pos, 3) === "\u{202F}")) {
                    $pos += $s[$pos] === ' ' || $s[$pos] === "\t" ? 1 : ($s[$pos] === "\xC2" ? 2 : 3);
                }
                continue;
            }
            if ($pos < $len && strtolower($s[$pos]) === strtolower($c)) {
                $pos++;
                continue;
            }
            if ($lenient) {
                // lenient: white space in the input before a literal, and a missing period or comma are accepted
                while ($pos < $len && $s[$pos] === ' ') {
                    $pos++;
                }
                if ($pos < $len && strtolower($s[$pos]) === strtolower($c)) {
                    $pos++;
                    continue;
                }
                if ($c === '.' || $c === ',') {
                    continue;
                }
            }
            return null;
        }
        return $pos;
    }

    /** the longest of $names matching at $pos (case-insensitive): [index, end] */
    private static function match(array $names, string $s, int $pos): ?array
    {
        $best = null;
        $bestLen = 0;
        $rest = strtolower(substr($s, $pos, 64));
        foreach ($names as $i => $name) {
            if ($name === null || $name === '') {
                continue;
            }
            $l = strlen($name);
            if ($l > $bestLen && strncmp($rest, strtolower($name), $l) === 0) {
                $best = $i;
                $bestLen = $l;
            }
        }
        return $best === null ? null : [$best, $pos + $bestLen];
    }

    private static function parseText(string $c, int $cnt, string $s, int $pos, array $date, array $sym, array &$v): ?int
    {
        $len = strlen($s);
        while ($pos < $len && $s[$pos] === ' ') {
            $pos++;
        }
        switch ($c) {
            case 'M':
            case 'L':
                $names = [];
                foreach (['MMMM', 'LLLL', 'MMM', 'LLL'] as $k) {
                    foreach ($date['M'][$k] as $i => $nm) {
                        $names["$k/$i"] = $nm;
                    }
                }
                $m = self::match($names, $s, $pos);
                if ($m === null) {
                    return null;
                }
                $v['M'] = (int)explode('/', (string)$m[0])[1] + 1;
                return $m[1];
            case 'E':
            case 'e':
            case 'c':
                $names = [];
                foreach (['EEEE', 'cccc', 'EEE', 'ccc', 'EEEEEE', 'cccccc'] as $k) {
                    foreach ($date['E'][$k] as $i => $nm) {
                        $names["$k/$i"] = $nm;
                    }
                }
                $m = self::match($names, $s, $pos);
                return $m === null ? null : $m[1];
            case 'a':
            case 'b':
            case 'B':
                $names = [];
                foreach (['a', 'aaaa', 'aaaaa'] as $k) {
                    $names["$k/0"] = $date['a'][$k][0];
                    $names["$k/1"] = $date['a'][$k][1];
                }
                $names['x/0'] = 'am';
                $names['x/1'] = 'pm';
                $m = self::match($names, $s, $pos);
                if ($m === null) {
                    return null;
                }
                $v['pm'] = str_ends_with((string)$m[0], '/1');
                return $m[1];
            case 'G':
                $names = [];
                foreach ($date['G'] as $k => $pair) {
                    $names["$k/0"] = $pair[0];
                    $names["$k/1"] = $pair[1];
                }
                $m = self::match($names, $s, $pos);
                if ($m === null) {
                    return null;
                }
                $v['era'] = str_ends_with((string)$m[0], '/1') ? 1 : 0;
                return $m[1];
            case 'Q':
            case 'q':
                $names = [];
                foreach ($date['Q'] as $k => $row) {
                    foreach ($row as $i => $nm) {
                        $names["$k/$i"] = $nm;
                    }
                }
                $m = self::match($names, $s, $pos);
                return $m === null ? null : $m[1];
            case 'z':
            case 'Z':
            case 'O':
            case 'v':
            case 'V':
            case 'X':
            case 'x':
                return self::parseZone($s, $pos, $date, $sym, $v);
        }
        return null;
    }

    private static function parseZone(string $s, int $pos, array $date, array $sym, array &$v): ?int
    {
        $len = strlen($s);
        if ($pos < $len && $s[$pos] === 'Z') {
            $v['off'] = 0;
            return $pos + 1;
        }
        $g = $date['tz']['gmt'];
        foreach ([[$g[3], 1], [$g[4], -1], ['GMT+', 1], ['GMT-', -1], ['UTC+', 1], ['UTC-', -1], ['+', 1], ['-', -1], ["\u{2212}", -1]] as [$pre, $sign]) {
            if ($pre !== '' && $pos < $len && substr_compare($s, $pre, $pos, strlen($pre), true) === 0) {
                $p = $pos + strlen($pre);
                $digits = self::digitMap($sym);
                [$h, $k, $p] = self::readDigits($s, $p, 2, $digits);
                if ($k === 0) {
                    continue;
                }
                $m = 0;
                if ($p < $len && $s[$p] === ':') {
                    [$m, $k2, $p2] = self::readDigits($s, $p + 1, 2, $digits);
                    if ($k2 === 2) {
                        $p = $p2;
                    } else {
                        $m = 0;
                    }
                } elseif ($k === 2) {
                    [$m2, $k2, $p2] = self::readDigits($s, $p, 2, $digits);
                    if ($k2 === 2) {
                        $m = $m2;
                        $p = $p2;
                    }
                }
                $v['off'] = $sign * ($h * 3600 + $m * 60);
                return $p;
            }
        }
        // zone names
        $names = [];
        $zones = __IntlData::global()['zones'];
        foreach ($date['tz']['z'] as $zi => $k) {
            if ($k < 0) {
                continue;
            }
            foreach ($date['tz']['n'][$k] as $j => $nm) {
                if ($nm !== null && $nm !== '=' && $j < 4) {
                    $names["$zi/$j"] = $nm;
                }
            }
        }
        $m = self::match($names, $s, $pos);
        if ($m !== null) {
            [$zi, $j] = explode('/', (string)$m[0]);
            $v['zone'] = $zones[(int)$zi];
            return $m[1];
        }
        foreach ([$g[0], 'GMT', 'UTC', 'UT'] as $z) {
            if ($pos < $len && substr_compare($s, $z, $pos, strlen($z), true) === 0) {
                $v['off'] = 0;
                return $pos + strlen($z);
            }
        }
        return null;
    }
}

class IntlDateFormatter
{
    public const FULL = 0;
    public const LONG = 1;
    public const MEDIUM = 2;
    public const SHORT = 3;
    public const NONE = -1;
    public const RELATIVE_FULL = 128;
    public const RELATIVE_LONG = 129;
    public const RELATIVE_MEDIUM = 130;
    public const RELATIVE_SHORT = 131;
    public const GREGORIAN = 1;
    public const TRADITIONAL = 0;

    private string $locale = '';
    private string $dataId = '';
    private int $dateType = 0;
    private int $timeType = 0;
    private string $zone = 'UTC';
    private int $calendar = 1;
    private string $pattern = '';
    private bool $customPattern = false;
    private bool $lenient = true;
    private int $errCode = 0;
    private string $errMsg = 'U_ZERO_ERROR';

    public function __construct(?string $locale, int $dateType = self::FULL, int $timeType = self::FULL, $timezone = null, $calendar = null, ?string $pattern = null)
    {
        $err = $this->init($locale, $dateType, $timeType, $timezone, $calendar, $pattern, 'datefmt_create');
        if ($err !== null) {
            __Intl::error(1, $err);
            throw new IntlException(__Intl::$msg);
        }
        __Intl::ok();
    }

    public static function create(?string $locale, int $dateType = self::FULL, int $timeType = self::FULL, $timezone = null, $calendar = null, ?string $pattern = null): ?IntlDateFormatter
    {
        try {
            return new IntlDateFormatter($locale, $dateType, $timeType, $timezone, $calendar, $pattern);
        } catch (IntlException) {
            return null;
        }
    }

    private function init(?string $locale, int $ds, int $tsy, $tz, $cal, ?string $pattern, string $fn): ?string
    {
        $valid = [self::FULL, self::LONG, self::MEDIUM, self::SHORT, self::NONE, self::RELATIVE_FULL, self::RELATIVE_LONG, self::RELATIVE_MEDIUM, self::RELATIVE_SHORT];
        if (!in_array($ds, $valid, true)) {
            return "$fn: invalid date format style";
        }
        if (!in_array($tsy, $valid, true) || $tsy >= 128) {
            return "$fn: invalid time format style";
        }
        $this->locale = ($locale === null || $locale === '') ? __Intl::defaultLocale() : $locale;
        $id = __IntlData::resolve($this->locale);
        $this->dataId = $id;
        $this->dateType = $ds;
        $this->timeType = $tsy;
        if ($cal instanceof IntlCalendar) {
            if ($tz === null) {
                $tz = $cal->getTimeZone()->getID();
            }
            $this->calendar = self::GREGORIAN;
        } elseif ($cal !== null) {
            $this->calendar = (int)$cal;
            if ($this->calendar !== self::GREGORIAN && $this->calendar !== self::TRADITIONAL) {
                return "$fn: Invalid value for calendar type; it must be one of IntlDateFormatter::TRADITIONAL (locale's default calendar) or IntlDateFormatter::GREGORIAN. Alternatively, it can be an IntlCalendar object";
            }
        }
        $z = __IntlZone::id($tz);
        if ($z === null) {
            return "$fn: No such time zone: '" . (string)$tz . "'";
        }
        $this->zone = $z;
        if ($pattern !== null && $pattern !== '') {
            $this->pattern = $pattern;
            $this->customPattern = true;
        } else {
            $this->pattern = __IntlDate::stylePattern($this->dateData(), $ds >= 128 ? $ds - 128 : $ds, $tsy);
        }
        return null;
    }

    private function dateData(): array
    {
        return __IntlData::get($this->dataId)['date'];
    }

    private function sym(): array
    {
        return __IntlData::get($this->dataId)['num']['sym'];
    }

    private function setError(int $code, string $msg): void
    {
        $this->errCode = $code;
        $this->errMsg = $code === 0 ? 'U_ZERO_ERROR' : "$msg: " . intl_error_name($code);
        __Intl::$code = $code;
        __Intl::$msg = $this->errMsg;
    }

    private function clearError(): void
    {
        $this->errCode = 0;
        $this->errMsg = 'U_ZERO_ERROR';
        __Intl::ok();
    }

    /** seconds of a format() argument, null when it is not usable; sets $zone for objects with their own zone */
    private static function seconds(mixed $v, ?string &$zone, bool $useObjectZone): ?float
    {
        if ($v instanceof DateTimeInterface) {
            if ($useObjectZone) {
                $zone = __IntlZone::id($v->getTimezone()) ?? 'UTC';
            }
            return (float)$v->getTimestamp() + (int)$v->format('u') / 1e6;
        }
        if ($v instanceof IntlCalendar) {
            if ($useObjectZone) {
                $zone = $v->getTimeZone()->getID();
            }
            return $v->getTime() / 1000;
        }
        if (is_int($v) || is_float($v)) {
            return (float)$v;
        }
        if (is_array($v)) {
            $d = new DateTime('@0');
            $d->setTimezone(__IntlZone::dtz($zone ?? 'UTC'));
            $d->setDate(($v['tm_year'] ?? 0) + 1900, ($v['tm_mon'] ?? 0) + 1, $v['tm_mday'] ?? 1);
            $d->setTime($v['tm_hour'] ?? 0, $v['tm_min'] ?? 0, $v['tm_sec'] ?? 0);
            return (float)$d->getTimestamp();
        }
        if (is_string($v) && is_numeric($v)) {
            return (float)$v;
        }
        return null;
    }

    public function format($datetime): string|false
    {
        $this->clearError();
        $zone = $this->zone;
        $ts = self::seconds($datetime, $zone, false);
        if ($ts === null) {
            $this->setError(1, 'datefmt_format: takes either an array or an integer timestamp value or a DateTime object');
            return false;
        }
        return $this->formatAt($ts, $this->zone, $datetime instanceof IntlCalendar ? $datetime : null);
    }

    private function formatAt(float $ts, string $zone, ?IntlCalendar $cal = null): string
    {
        $date = $this->dateData();
        $sym = $this->sym();
        if ($this->dateType >= 128 && !$this->customPattern) {
            $style = $this->dateType - 128;
            $rel = $this->relativeWord($ts, $zone, $style, $date);
            if ($rel !== null) {
                if ($this->timeType === self::NONE) {
                    return $rel;
                }
                $time = __IntlDate::format($date['tp'][$this->timeType], $ts, $zone, $this->locale, $date, $sym);
                return strtr($date['rglue'][$style], ['{1}' => $rel, '{0}' => $time]);
            }
        }
        __IntlDate::$calendarWeek = $cal !== null ? [$cal->getFirstDayOfWeek(), $cal->getMinimalDaysInFirstWeek()] : null;
        $out = __IntlDate::format($this->pattern, $ts, $zone, $this->locale, $date, $sym);
        __IntlDate::$calendarWeek = null;
        return $out;
    }

    private function relativeWord(float $ts, string $zone, int $style, array $date): ?string
    {
        if (empty($date['rel'])) {
            return null;
        }
        $f = __IntlDate::fields($ts, $zone);
        $now = __IntlDate::fields((float)time(), $zone);
        $days = (int)round((gmmktime(12, 0, 0, $f['M'], $f['d'], $f['y']) - gmmktime(12, 0, 0, $now['M'], $now['d'], $now['y'])) / 86400);
        $k = (string)$days;
        if ($style <= self::LONG && isset($date['relf'][$k])) {
            return $date['relf'][$k];
        }
        return $date['rel'][$k] ?? null;
    }

    public static function formatObject($datetime, $format = null, ?string $locale = null): string|false
    {
        __Intl::ok();
        $zone = 'UTC';
        $ts = self::seconds($datetime, $zone, true);
        if ($ts === null) {
            __Intl::error(1, 'datefmt_format_object: the passed object must be an instance of either IntlCalendar or DateTimeInterface');
            return false;
        }
        $ds = $tsy = self::MEDIUM;
        $pattern = null;
        if (is_array($format)) {
            $ds = $format[0] ?? self::MEDIUM;
            $tsy = $format[1] ?? self::MEDIUM;
        } elseif (is_int($format)) {
            $ds = $tsy = $format;
        } elseif (is_string($format)) {
            $pattern = $format;
        }
        try {
            $f = new IntlDateFormatter($locale, $ds, $tsy, $zone, null, $pattern);
        } catch (IntlException) {
            return false;
        }
        return $f->formatAt($ts, $zone, $datetime instanceof IntlCalendar ? $datetime : null);
    }

    public function parse(string $string, &$offset = null): int|float|false
    {
        $this->clearError();
        $start = $offset === null ? 0 : (int)$offset;
        [$ts, $end] = __IntlDate::parse($this->pattern, $string, $start, $this->zone, $this->locale, $this->dateData(), $this->sym(), $this->lenient);
        if (func_num_args() >= 2) {
            $offset = $end;
        }
        if ($ts === null) {
            $this->setError(9, 'Date parsing failed');
            return false;
        }
        $r = $ts;
        if ($r > PHP_INT_MAX || $r < -PHP_INT_MAX) {
            return $r;
        }
        return (int)$r;
    }

    public function localtime(string $string, &$offset = null): array|false
    {
        $this->clearError();
        $start = $offset === null ? 0 : (int)$offset;
        [$ts, $end] = __IntlDate::parse($this->pattern, $string, $start, $this->zone, $this->locale, $this->dateData(), $this->sym(), $this->lenient);
        if (func_num_args() >= 2) {
            $offset = $end;
        }
        if ($ts === null) {
            $this->setError(9, 'Date parsing failed');
            return false;
        }
        $f = __IntlDate::fields($ts, $this->zone);
        return ['tm_sec' => $f['s'], 'tm_min' => $f['m'], 'tm_hour' => $f['H'], 'tm_year' => $f['y'] - 1900, 'tm_mday' => $f['d'],
            'tm_wday' => $f['dow'] - 1, 'tm_yday' => $f['doy'] - 1, 'tm_mon' => $f['M'] - 1, 'tm_isdst' => $f['dst'] ? 1 : 0];
    }

    public function getDateType(): int|false
    {
        $this->clearError();
        return $this->dateType;
    }

    public function getTimeType(): int|false
    {
        $this->clearError();
        return $this->timeType;
    }

    public function getCalendar(): int|false
    {
        $this->clearError();
        return $this->calendar;
    }

    public function setCalendar($calendar): bool
    {
        $this->clearError();
        if ($calendar instanceof IntlCalendar) {
            $this->zone = $calendar->getTimeZone()->getID();
            $this->calendar = self::GREGORIAN;
            return true;
        }
        if ($calendar === null) {
            $this->calendar = self::GREGORIAN;
            return true;
        }
        if ($calendar !== self::GREGORIAN && $calendar !== self::TRADITIONAL) {
            $this->setError(1, 'datefmt_set_calendar: Invalid value for calendar type; it must be one of IntlDateFormatter::TRADITIONAL (locale\'s default calendar) or IntlDateFormatter::GREGORIAN. Alternatively, it can be an IntlCalendar object');
            return false;
        }
        $this->calendar = $calendar;
        return true;
    }

    public function getCalendarObject(): IntlCalendar|false|null
    {
        $c = IntlCalendar::createInstance($this->zone, $this->locale);
        return $c;
    }

    public function getTimeZoneId(): string|false
    {
        $this->clearError();
        return $this->zone;
    }

    public function getTimeZone(): IntlTimeZone|false
    {
        $this->clearError();
        return IntlTimeZone::createTimeZone($this->zone);
    }

    public function setTimeZone($timezone): ?bool
    {
        $this->clearError();
        $z = __IntlZone::id($timezone);
        if ($z === null) {
            $this->setError(1, "datefmt_set_timezone: No such time zone: '" . (string)$timezone . "'");
            return false;
        }
        $this->zone = $z;
        return true;
    }

    public function getLocale(int $type = Locale::ACTUAL_LOCALE): string|false
    {
        $this->clearError();
        if ($type === Locale::VALID_LOCALE) {
            return __IntlData::actual($this->locale);
        }
        return __IntlData::owner(__IntlData::actual($this->locale), 'date');
    }

    public function getPattern(): string|false
    {
        $this->clearError();
        return $this->pattern;
    }

    public function setPattern(string $pattern): bool
    {
        $this->clearError();
        $this->pattern = $pattern;
        $this->customPattern = true;
        return true;
    }

    public function isLenient(): bool
    {
        $this->clearError();
        return $this->lenient;
    }

    public function setLenient(bool $lenient): void
    {
        $this->clearError();
        $this->lenient = $lenient;
    }

    public function getErrorCode(): int|false
    {
        __Intl::ok();
        return $this->errCode;
    }

    public function getErrorMessage(): string|false
    {
        __Intl::ok();
        return $this->errMsg;
    }
}

function datefmt_create(?string $locale, int $dateType = IntlDateFormatter::FULL, int $timeType = IntlDateFormatter::FULL, $timezone = null, $calendar = null, ?string $pattern = null): ?IntlDateFormatter
{
    return IntlDateFormatter::create($locale, $dateType, $timeType, $timezone, $calendar, $pattern);
}

function datefmt_format(IntlDateFormatter $formatter, $datetime): string|false
{
    return $formatter->format($datetime);
}

function datefmt_format_object($datetime, $format = null, ?string $locale = null): string|false
{
    return IntlDateFormatter::formatObject($datetime, $format, $locale);
}

function datefmt_parse(IntlDateFormatter $formatter, string $string, &$offset = null): int|float|false
{
    if (func_num_args() >= 3) {
        return $formatter->parse($string, $offset);
    }
    return $formatter->parse($string);
}

function datefmt_localtime(IntlDateFormatter $formatter, string $string, &$offset = null): array|false
{
    if (func_num_args() >= 3) {
        return $formatter->localtime($string, $offset);
    }
    return $formatter->localtime($string);
}

function datefmt_get_datetype(IntlDateFormatter $formatter): int|false
{
    return $formatter->getDateType();
}

function datefmt_get_timetype(IntlDateFormatter $formatter): int|false
{
    return $formatter->getTimeType();
}

function datefmt_get_calendar(IntlDateFormatter $formatter): int|false
{
    return $formatter->getCalendar();
}

function datefmt_set_calendar(IntlDateFormatter $formatter, $calendar): bool
{
    return $formatter->setCalendar($calendar);
}

function datefmt_get_calendar_object(IntlDateFormatter $formatter): IntlCalendar|false|null
{
    return $formatter->getCalendarObject();
}

function datefmt_get_timezone_id(IntlDateFormatter $formatter): string|false
{
    return $formatter->getTimeZoneId();
}

function datefmt_get_timezone(IntlDateFormatter $formatter): IntlTimeZone|false
{
    return $formatter->getTimeZone();
}

function datefmt_set_timezone(IntlDateFormatter $formatter, $timezone): ?bool
{
    return $formatter->setTimeZone($timezone);
}

function datefmt_get_locale(IntlDateFormatter $formatter, int $type = Locale::ACTUAL_LOCALE): string|false
{
    return $formatter->getLocale($type);
}

function datefmt_get_pattern(IntlDateFormatter $formatter): string|false
{
    return $formatter->getPattern();
}

function datefmt_set_pattern(IntlDateFormatter $formatter, string $pattern): bool
{
    return $formatter->setPattern($pattern);
}

function datefmt_is_lenient(IntlDateFormatter $formatter): bool
{
    return $formatter->isLenient();
}

function datefmt_set_lenient(IntlDateFormatter $formatter, bool $lenient): void
{
    $formatter->setLenient($lenient);
}

function datefmt_get_error_code(IntlDateFormatter $formatter): int
{
    return $formatter->getErrorCode();
}

function datefmt_get_error_message(IntlDateFormatter $formatter): string
{
    return $formatter->getErrorMessage();
}

class IntlTimeZone
{
    public const DISPLAY_SHORT = 1;
    public const DISPLAY_LONG = 2;
    public const DISPLAY_SHORT_GENERIC = 3;
    public const DISPLAY_LONG_GENERIC = 4;
    public const DISPLAY_SHORT_GMT = 5;
    public const DISPLAY_LONG_GMT = 6;
    public const DISPLAY_SHORT_COMMONLY_USED = 7;
    public const DISPLAY_GENERIC_LOCATION = 8;
    public const TYPE_ANY = 0;
    public const TYPE_CANONICAL = 1;
    public const TYPE_CANONICAL_LOCATION = 2;

    private string $id = 'Etc/Unknown';

    private function __construct()
    {
    }

    private static function make(string $id): IntlTimeZone
    {
        $z = new IntlTimeZone();
        $z->id = $id;
        return $z;
    }

    public static function createTimeZone(string $timezoneId): ?IntlTimeZone
    {
        __Intl::ok();
        return self::make(__IntlZone::valid($timezoneId) ?? 'Etc/Unknown');
    }

    public static function createDefault(): IntlTimeZone
    {
        return self::make(date_default_timezone_get());
    }

    public static function getGMT(): IntlTimeZone
    {
        return self::make('GMT');
    }

    public static function getUnknown(): IntlTimeZone
    {
        return self::make('Etc/Unknown');
    }

    public static function fromDateTimeZone(DateTimeZone $timezone): ?IntlTimeZone
    {
        return self::make(__IntlZone::id($timezone) ?? 'Etc/Unknown');
    }

    public static function getCanonicalID(string $timezoneId, &$isSystemId = null): string|false
    {
        $id = __IntlZone::valid($timezoneId);
        if ($id === null) {
            $isSystemId = false;
            __Intl::error(1, 'intltz_get_canonical_id: error obtaining canonical ID');
            return false;
        }
        $isSystemId = !str_starts_with($id, 'GMT+') && !str_starts_with($id, 'GMT-');
        return __IntlData::global()['zalias'][$id] ?? $id;
    }

    public function getID(): string|false
    {
        return $this->id;
    }

    public function getRawOffset(): int
    {
        [$off, $dst] = __IntlZone::at($this->id, gmmktime(12, 0, 0, 1, 15, (int)date('Y')));
        [$off2, $dst2] = __IntlZone::at($this->id, gmmktime(12, 0, 0, 7, 15, (int)date('Y')));
        return ($dst ? $off2 : $off) * 1000;
    }

    public function getOffset(float $timestamp, bool $local, &$rawOffset, &$dstOffset): bool
    {
        [$off, $dst] = __IntlZone::at($this->id, (int)floor($timestamp / 1000));
        $rawOffset = $this->getRawOffset();
        $dstOffset = $off * 1000 - $rawOffset;
        return true;
    }

    public function useDaylightTime(): bool
    {
        [, $a] = __IntlZone::at($this->id, gmmktime(12, 0, 0, 1, 15, (int)date('Y')));
        [, $b] = __IntlZone::at($this->id, gmmktime(12, 0, 0, 7, 15, (int)date('Y')));
        return $a || $b;
    }

    public function getDSTSavings(): int
    {
        return $this->useDaylightTime() ? 3600000 : 0;
    }

    public function inDaylightTime(float $timestamp = 0): bool
    {
        return __IntlZone::at($this->id, (int)floor($timestamp / 1000))[1];
    }

    public function hasSameRules(IntlTimeZone $other): bool
    {
        return (__IntlData::global()['zalias'][$this->id] ?? $this->id) === (__IntlData::global()['zalias'][$other->id] ?? $other->id);
    }

    public function getDisplayName(bool $dst = false, int $style = self::DISPLAY_LONG, ?string $locale = null): string|false
    {
        $d = __IntlData::of($locale ?? __Intl::defaultLocale());
        $raw = intdiv($this->getRawOffset(), 1000);
        $off = $raw + ($dst ? intdiv($this->getDSTSavings(), 1000) : 0);
        return match ($style) {
            self::DISPLAY_SHORT, self::DISPLAY_SHORT_COMMONLY_USED => __IntlZone::display($d['date'], $d['num']['sym'], $this->id, $off, $dst, 'z'),
            self::DISPLAY_SHORT_GENERIC => __IntlZone::display($d['date'], $d['num']['sym'], $this->id, $off, $dst, 'v'),
            self::DISPLAY_LONG_GENERIC, self::DISPLAY_GENERIC_LOCATION => __IntlZone::display($d['date'], $d['num']['sym'], $this->id, $off, $dst, 'vvvv'),
            self::DISPLAY_SHORT_GMT => __IntlZone::iso($off, 2, false),
            self::DISPLAY_LONG_GMT => __IntlZone::gmt($d['date'], $d['num']['sym'], $off, true),
            default => __IntlZone::display($d['date'], $d['num']['sym'], $this->id, $off, $dst, 'zzzz'),
        };
    }

    public function toDateTimeZone(): DateTimeZone|false
    {
        if (preg_match('/^GMT([+-]\d\d:\d\d)$/', $this->id, $m)) {
            return new DateTimeZone($m[1]);
        }
        return new DateTimeZone($this->id === 'Etc/Unknown' ? 'UTC' : $this->id);
    }

    public function getErrorCode(): int|false
    {
        return 0;
    }

    public function getErrorMessage(): string|false
    {
        return 'U_ZERO_ERROR';
    }
}

function intltz_create_time_zone(string $timezoneId): ?IntlTimeZone
{
    return IntlTimeZone::createTimeZone($timezoneId);
}

function intltz_get_id(IntlTimeZone $timezone): string|false
{
    return $timezone->getID();
}

function intltz_get_display_name(IntlTimeZone $timezone, bool $dst = false, int $style = IntlTimeZone::DISPLAY_LONG, ?string $locale = null): string|false
{
    return $timezone->getDisplayName($dst, $style, $locale);
}

function intltz_get_raw_offset(IntlTimeZone $timezone): int
{
    return $timezone->getRawOffset();
}

/** a Gregorian calendar over DateTime: a time in milliseconds and a zone */
class IntlCalendar
{
    public const FIELD_ERA = 0;
    public const FIELD_YEAR = 1;
    public const FIELD_MONTH = 2;
    public const FIELD_WEEK_OF_YEAR = 3;
    public const FIELD_WEEK_OF_MONTH = 4;
    public const FIELD_DATE = 5;
    public const FIELD_DAY_OF_YEAR = 6;
    public const FIELD_DAY_OF_WEEK = 7;
    public const FIELD_DAY_OF_WEEK_IN_MONTH = 8;
    public const FIELD_AM_PM = 9;
    public const FIELD_HOUR = 10;
    public const FIELD_HOUR_OF_DAY = 11;
    public const FIELD_MINUTE = 12;
    public const FIELD_SECOND = 13;
    public const FIELD_MILLISECOND = 14;
    public const FIELD_ZONE_OFFSET = 15;
    public const FIELD_DST_OFFSET = 16;
    public const FIELD_YEAR_WOY = 17;
    public const FIELD_DOW_LOCAL = 18;
    public const FIELD_EXTENDED_YEAR = 19;
    public const FIELD_JULIAN_DAY = 20;
    public const FIELD_MILLISECONDS_IN_DAY = 21;
    public const FIELD_IS_LEAP_MONTH = 22;
    public const FIELD_FIELD_COUNT = 23;
    public const FIELD_DAY_OF_MONTH = 5;
    public const DOW_SUNDAY = 1;
    public const DOW_MONDAY = 2;
    public const DOW_TUESDAY = 3;
    public const DOW_WEDNESDAY = 4;
    public const DOW_THURSDAY = 5;
    public const DOW_FRIDAY = 6;
    public const DOW_SATURDAY = 7;
    public const DOW_TYPE_WEEKDAY = 0;
    public const DOW_TYPE_WEEKEND = 1;
    public const DOW_TYPE_WEEKEND_OFFSET = 2;
    public const DOW_TYPE_WEEKEND_CEASE = 3;
    public const WALLTIME_FIRST = 1;
    public const WALLTIME_LAST = 0;
    public const WALLTIME_NEXT_VALID = 2;

    protected float $ms = 0.0;
    protected string $zone = 'UTC';
    protected string $locale = '';
    protected int $firstDay = 1;
    protected int $minDays = 1;
    protected bool $lenient = true;

    private function __construct()
    {
    }

    public static function createInstance($timezone = null, ?string $locale = null): ?IntlCalendar
    {
        $c = new IntlGregorianCalendar();
        $c->setup($timezone, $locale);
        return $c;
    }

    protected function setup($timezone, ?string $locale): void
    {
        $this->zone = __IntlZone::id($timezone) ?? 'Etc/Unknown';
        $this->locale = $locale ?? __Intl::defaultLocale();
        $date = __IntlData::of($this->locale)['date'];
        [$this->firstDay, $this->minDays] = __IntlDate::week($this->locale, $date);
        $this->ms = floor(microtime(true) * 1000);
    }

    public static function getNow(): float
    {
        return floor(microtime(true) * 1000);
    }

    public static function fromDateTime(DateTime|string $datetime, ?string $locale = null): ?IntlCalendar
    {
        if (is_string($datetime)) {
            $datetime = new DateTime($datetime);
        }
        $c = self::createInstance($datetime->getTimezone(), $locale);
        $c->ms = $datetime->getTimestamp() * 1000.0 + intdiv((int)$datetime->format('u'), 1000);
        return $c;
    }

    public function toDateTime(): DateTime|false
    {
        $d = new DateTime('@' . (int)floor($this->ms / 1000));
        $d->setTimezone($this->getTimeZone()->toDateTimeZone());
        return $d;
    }

    public function getTime(): float|false
    {
        return $this->ms;
    }

    public function setTime(float $timestamp): bool
    {
        $this->ms = $timestamp;
        return true;
    }

    public function getTimeZone(): IntlTimeZone|false
    {
        return IntlTimeZone::createTimeZone($this->zone);
    }

    public function setTimeZone($timezone): bool
    {
        $z = __IntlZone::id($timezone);
        if ($z === null) {
            return false;
        }
        $this->zone = $z;
        return true;
    }

    public function getType(): string
    {
        return 'gregorian';
    }

    public function getLocale(int $type): string|false
    {
        return __IntlData::actual($this->locale);
    }

    public function getFirstDayOfWeek(): int|false
    {
        return $this->firstDay;
    }

    public function setFirstDayOfWeek(int $dayOfWeek): bool
    {
        $this->firstDay = $dayOfWeek;
        return true;
    }

    public function getMinimalDaysInFirstWeek(): int|false
    {
        return $this->minDays;
    }

    public function setMinimalDaysInFirstWeek(int $days): bool
    {
        $this->minDays = $days;
        return true;
    }

    public function isLenient(): bool
    {
        return $this->lenient;
    }

    public function setLenient(bool $lenient): bool
    {
        $this->lenient = $lenient;
        return true;
    }

    protected function f(): array
    {
        return __IntlDate::fields($this->ms / 1000, $this->zone);
    }

    public function get(int $field): int|false
    {
        $f = $this->f();
        $ms = (int)(fmod(fmod($this->ms, 1000) + 1000, 1000));
        switch ($field) {
            case self::FIELD_ERA:
                return $f['y'] > 0 ? 1 : 0;
            case self::FIELD_YEAR:
                return $f['y'] > 0 ? $f['y'] : 1 - $f['y'];
            case self::FIELD_EXTENDED_YEAR:
                return $f['y'];
            case self::FIELD_MONTH:
                return $f['M'] - 1;
            case self::FIELD_DATE:
                return $f['d'];
            case self::FIELD_DAY_OF_YEAR:
                return $f['doy'];
            case self::FIELD_DAY_OF_WEEK:
                return $f['dow'];
            case self::FIELD_DOW_LOCAL:
                return ($f['dow'] - $this->firstDay + 7) % 7 + 1;
            case self::FIELD_DAY_OF_WEEK_IN_MONTH:
                return intdiv($f['d'] - 1, 7) + 1;
            case self::FIELD_WEEK_OF_YEAR:
                return __IntlDate::weekOfYear($f, $this->firstDay, $this->minDays)[0];
            case self::FIELD_YEAR_WOY:
                return __IntlDate::weekOfYear($f, $this->firstDay, $this->minDays)[1];
            case self::FIELD_WEEK_OF_MONTH:
                $start = ($f['dow'] - $this->firstDay - $f['d'] + 1) % 7;
                $start = $start < 0 ? $start + 7 : $start;
                $w = intdiv($f['d'] + $start - 1, 7);
                return 7 - $start >= $this->minDays ? $w + 1 : $w;
            case self::FIELD_AM_PM:
                return $f['H'] >= 12 ? 1 : 0;
            case self::FIELD_HOUR:
                return $f['H'] % 12;
            case self::FIELD_HOUR_OF_DAY:
                return $f['H'];
            case self::FIELD_MINUTE:
                return $f['m'];
            case self::FIELD_SECOND:
                return $f['s'];
            case self::FIELD_MILLISECOND:
                return $ms;
            case self::FIELD_ZONE_OFFSET:
                return $this->getTimeZone()->getRawOffset();
            case self::FIELD_DST_OFFSET:
                return $f['off'] * 1000 - $this->getTimeZone()->getRawOffset();
            case self::FIELD_JULIAN_DAY:
                return __IntlDate::julianDay($f["y"], $f["M"], $f["d"]);
            case self::FIELD_MILLISECONDS_IN_DAY:
                return (($f['H'] * 60 + $f['m']) * 60 + $f['s']) * 1000 + $ms;
            case self::FIELD_IS_LEAP_MONTH:
                return 0;
        }
        return false;
    }

    /** rebuilds the time from calendar fields (month 1-based; out of range values roll over) */
    protected function build(int $y, int $mo, int $d, int $h, int $mi, int $s, int $ms): void
    {
        $dt = new DateTime('@0');
        $dt->setTimezone(__IntlZone::dtz($this->zone));
        $dt->setDate($y, $mo, $d);
        $dt->setTime($h, $mi, $s);
        $this->ms = $dt->getTimestamp() * 1000.0 + $ms;
    }

    public function set(int $year, int $month, int $dayOfMonth = -1, int $hour = -1, int $minute = -1, int $second = -1): bool
    {
        $f = $this->f();
        $ms = $this->get(self::FIELD_MILLISECOND);
        $n = func_num_args();
        if ($n === 2) {
            $field = $year;
            $value = $month;
            $y = $f['y'];
            $mo = $f['M'];
            $d = $f['d'];
            $h = $f['H'];
            $mi = $f['m'];
            $s = $f['s'];
            switch ($field) {
                case self::FIELD_YEAR:
                case self::FIELD_EXTENDED_YEAR:
                    $y = $value;
                    break;
                case self::FIELD_MONTH:
                    $mo = $value + 1;
                    break;
                case self::FIELD_DATE:
                    $d = $value;
                    break;
                case self::FIELD_DAY_OF_YEAR:
                    $mo = 1;
                    $d = $value;
                    break;
                case self::FIELD_DAY_OF_WEEK:
                    $d += $value - $f['dow'];
                    break;
                case self::FIELD_HOUR_OF_DAY:
                    $h = $value;
                    break;
                case self::FIELD_HOUR:
                    $h = ($h >= 12 ? 12 : 0) + $value;
                    break;
                case self::FIELD_AM_PM:
                    $h = $h % 12 + ($value ? 12 : 0);
                    break;
                case self::FIELD_MINUTE:
                    $mi = $value;
                    break;
                case self::FIELD_SECOND:
                    $s = $value;
                    break;
                case self::FIELD_MILLISECOND:
                    $ms = $value;
                    break;
                default:
                    return false;
            }
            $this->build($y, $mo, $d, $h, $mi, $s, $ms);
            return true;
        }
        $this->build($year, $month + 1, $dayOfMonth >= 0 ? $dayOfMonth : $f['d'], $hour >= 0 ? $hour : $f['H'], $minute >= 0 ? $minute : $f['m'], $second >= 0 ? $second : $f['s'], $ms);
        return true;
    }

    public function setDate(int $year, int $month, int $dayOfMonth): void
    {
        $this->set($year, $month, $dayOfMonth);
    }

    public function setDateTime(int $year, int $month, int $dayOfMonth, int $hour, int $minute, ?int $second = null): void
    {
        $this->set($year, $month, $dayOfMonth, $hour, $minute, $second ?? $this->get(self::FIELD_SECOND));
    }

    public function add(int $field, int $value): bool
    {
        $f = $this->f();
        $ms = $this->get(self::FIELD_MILLISECOND);
        switch ($field) {
            case self::FIELD_YEAR:
            case self::FIELD_EXTENDED_YEAR:
            case self::FIELD_MONTH:
                $total = $f['y'] * 12 + $f['M'] - 1 + ($field === self::FIELD_MONTH ? $value : 12 * $value);
                $y = intdiv($total, 12);
                $mo = $total % 12;
                if ($mo < 0) {
                    $mo += 12;
                    $y--;
                }
                $mo++;
                $dim = __IntlDate::monthLength($y, $mo);
                $this->build($y, $mo, min($f['d'], $dim), $f['H'], $f['m'], $f['s'], $ms);
                return true;
            case self::FIELD_DATE:
            case self::FIELD_DAY_OF_YEAR:
            case self::FIELD_DAY_OF_WEEK:
            case self::FIELD_DOW_LOCAL:
                $this->build($f['y'], $f['M'], $f['d'] + $value, $f['H'], $f['m'], $f['s'], $ms);
                return true;
            case self::FIELD_WEEK_OF_YEAR:
            case self::FIELD_WEEK_OF_MONTH:
                $this->build($f['y'], $f['M'], $f['d'] + 7 * $value, $f['H'], $f['m'], $f['s'], $ms);
                return true;
            case self::FIELD_HOUR:
            case self::FIELD_HOUR_OF_DAY:
                $this->ms += $value * 3600000.0;
                return true;
            case self::FIELD_MINUTE:
                $this->ms += $value * 60000.0;
                return true;
            case self::FIELD_SECOND:
                $this->ms += $value * 1000.0;
                return true;
            case self::FIELD_MILLISECOND:
                $this->ms += $value;
                return true;
        }
        return false;
    }

    public function clear(?int $field = null): bool
    {
        if ($field === null) {
            $this->build(1970, 1, 1, 0, 0, 0, 0);
            return true;
        }
        return $this->set($field, $field === self::FIELD_DATE ? 1 : 0);
    }

    public function getActualMaximum(int $field): int|false
    {
        $f = $this->f();
        return match ($field) {
            self::FIELD_DATE => __IntlDate::monthLength($f["y"], $f["M"]),
            self::FIELD_DAY_OF_YEAR => __IntlDate::yearLength($f['y']),
            default => $this->getMaximum($field),
        };
    }

    public function getActualMinimum(int $field): int|false
    {
        return $this->getMinimum($field);
    }

    public function getMaximum(int $field): int|false
    {
        return [1, 5828963, 11, 53, 6, 31, 366, 7, 5, 1, 11, 23, 59, 59, 999, 50400000, 7200000, 5828963, 7, 5838270, 7377649, 86399999, 1][$field] ?? false;
    }

    public function getMinimum(int $field): int|false
    {
        return [0, 1, 0, 1, 0, 1, 1, 1, -1, 0, 0, 0, 0, 0, 0, -50400000, 0, -5838270, 1, -5838270, -7377649, 0, 0][$field] ?? false;
    }

    public function isSet(int $field): bool
    {
        return true;
    }

    public function inDaylightTime(): bool
    {
        return $this->f()['dst'];
    }

    public function equals(IntlCalendar $other): bool
    {
        return $this->ms == $other->ms;
    }

    public function before(IntlCalendar $other): bool
    {
        return $this->ms < $other->ms;
    }

    public function after(IntlCalendar $other): bool
    {
        return $this->ms > $other->ms;
    }

    public function isWeekend(?float $timestamp = null): bool
    {
        $f = $timestamp === null ? $this->f() : __IntlDate::fields($timestamp / 1000, $this->zone);
        return $f['dow'] === 1 || $f['dow'] === 7;
    }

    public function getErrorCode(): int|false
    {
        return 0;
    }

    public function getErrorMessage(): string|false
    {
        return 'U_ZERO_ERROR';
    }
}

class IntlGregorianCalendar extends IntlCalendar
{
    public function __construct($timezoneOrYear = null, $localeOrMonth = null, $day = null, $hour = null, $minute = null, $second = null)
    {
        if (is_int($timezoneOrYear) && is_int($localeOrMonth)) {
            $this->setup(null, null);
            $this->build($timezoneOrYear, $localeOrMonth + 1, $day ?? 1, $hour ?? 0, $minute ?? 0, $second ?? 0, 0);
            return;
        }
        $this->setup($timezoneOrYear, $localeOrMonth);
    }

    public function isLeapYear(int $year): bool
    {
        return __IntlDate::yearLength($year) === 366;
    }

    public function getGregorianChange(): float
    {
        return -12219292800000.0;
    }

    public function setGregorianChange(float $timestamp): bool
    {
        return true;
    }
}

function intlcal_create_instance($timezone = null, ?string $locale = null): ?IntlCalendar
{
    return IntlCalendar::createInstance($timezone, $locale);
}

function intlcal_get(IntlCalendar $calendar, int $field): int|false
{
    return $calendar->get($field);
}

function intlcal_get_time(IntlCalendar $calendar): float|false
{
    return $calendar->getTime();
}

function intlcal_set_time(IntlCalendar $calendar, float $timestamp): bool
{
    return $calendar->setTime($timestamp);
}

function intlcal_add(IntlCalendar $calendar, int $field, int $value): bool
{
    return $calendar->add($field, $value);
}
