<?php
// DateTime, DateTimeImmutable, DateTimeZone, DateInterval, DatePeriod and the date_* functions.
// Compiled into programs that use them (module "datetime"); the C part is runtime/datetime.c.
// The state of a DateTime is kept in the public properties PHP shows for it (date, timezone_type, timezone),
// so var_dump, print_r, json_encode, serialize and var_export give PHP's output.

class DateException extends Exception {}
class DateInvalidTimeZoneException extends DateException {}
class DateInvalidOperationException extends DateException {}
class DateMalformedStringException extends DateException {}
class DateMalformedIntervalStringException extends DateException {}
class DateMalformedPeriodStringException extends DateException {}
class DateError extends Error {}
class DateObjectError extends DateError {}
class DateRangeError extends DateError {}

interface DateTimeInterface
{
    const ATOM = 'Y-m-d\\TH:i:sP';
    const COOKIE = 'l, d-M-Y H:i:s T';
    const ISO8601 = 'Y-m-d\\TH:i:sO';
    const ISO8601_EXPANDED = 'X-m-d\\TH:i:sP';
    const RFC822 = 'D, d M y H:i:s O';
    const RFC850 = 'l, d-M-y H:i:s T';
    const RFC1036 = 'D, d M y H:i:s O';
    const RFC1123 = 'D, d M Y H:i:s O';
    #[\Deprecated(since: '8.5', message: 'as this format ignores the associated timezone and always uses GMT')]
    const RFC7231 = 'D, d M Y H:i:s \\G\\M\\T';
    const RFC2822 = 'D, d M Y H:i:s O';
    const RFC3339 = 'Y-m-d\\TH:i:sP';
    const RFC3339_EXTENDED = 'Y-m-d\\TH:i:s.vP';
    const RSS = 'D, d M Y H:i:s O';
    const W3C = 'Y-m-d\\TH:i:sP';

    public function format(string $format): string;
    public function getTimezone(): DateTimeZone|false;
    public function getOffset(): int;
    public function getTimestamp(): int;
    public function getMicrosecond(): int;
    public function diff(DateTimeInterface $targetObject, bool $absolute = false): DateInterval;
}

/** methods shared by DateTime and DateTimeImmutable (read-only ones) */
trait __DateTimeCommon
{
    public $date;
    public $timezone_type;
    public $timezone;

    public function __construct(string $datetime = 'now', ?DateTimeZone $timezone = null)
    {
        if (!__dt_init($this, $datetime, $timezone)) {
            throw new DateMalformedStringException(__dt_error());
        }
    }

    public function format(string $format): string
    {
        return __dt_format($this, $format);
    }

    public function getTimezone(): DateTimeZone|false
    {
        $tz = new DateTimeZone('UTC');
        $tz->timezone_type = $this->timezone_type;
        $tz->timezone = $this->timezone;
        return $tz;
    }

    public function getOffset(): int
    {
        return __dt_get($this, 2);
    }

    public function getTimestamp(): int
    {
        return __dt_get($this, 0);
    }

    public function getMicrosecond(): int
    {
        return __dt_get($this, 1);
    }

    public function diff(DateTimeInterface $targetObject, bool $absolute = false): DateInterval
    {
        $r = __dt_diff($this, $targetObject);
        $iv = new DateInterval('PT0S');
        [$iv->y, $iv->m, $iv->d, $iv->h, $iv->i, $iv->s, $iv->f, $iv->invert, $iv->days] = $r;
        if ($absolute) {
            $iv->invert = 0;
        }
        return $iv;
    }

    public function __serialize(): array
    {
        return ['date' => $this->date, 'timezone_type' => $this->timezone_type, 'timezone' => $this->timezone];
    }

    public function __unserialize(array $data): void
    {
        if (!isset($data['date'], $data['timezone_type'], $data['timezone'])) {
            throw new Error('Invalid serialization data for ' . static::class . ' object');
        }
        $this->date = $data['date'];
        $this->timezone_type = $data['timezone_type'];
        $this->timezone = $data['timezone'];
    }

    public function __wakeup(): void {}

    public static function __set_state(array $array): static
    {
        $d = __new_without_ctor(static::class); // as in PHP, a subclass constructor is not called
        $d->__unserialize($array);
        return $d;
    }

    public static function createFromFormat(string $format, string $datetime, ?DateTimeZone $timezone = null): static|false
    {
        $d = __new_without_ctor(static::class);
        if (!__dt_from_format($d, $format, $datetime, $timezone)) {
            return false;
        }
        return $d;
    }

    public static function createFromInterface(DateTimeInterface $object): static
    {
        $d = __new_without_ctor(static::class);
        $d->date = $object->date;
        $d->timezone_type = $object->timezone_type;
        $d->timezone = $object->timezone;
        return $d;
    }

    /** PHP 8.4: a date in UTC (+00:00) from a Unix timestamp; a float keeps microseconds */
    public static function createFromTimestamp(int|float $timestamp): static
    {
        if (is_float($timestamp) && (!is_finite($timestamp) || $timestamp >= 9.2233720368547758E18 || $timestamp < -9.2233720368547758E18)) {
            throw new DateRangeError(static::class . '::createFromTimestamp(): Argument #1 ($timestamp) must be a finite number between '
                . PHP_INT_MIN . ' and ' . PHP_INT_MAX . '.999999, ' . var_export($timestamp, true) . ' given');
        }
        $sec = is_int($timestamp) ? $timestamp : (int)floor($timestamp);
        $usec = is_int($timestamp) ? 0 : (int)round(($timestamp - floor($timestamp)) * 1000000);
        if ($usec >= 1000000) {
            $sec++;
            $usec -= 1000000;
        }
        $d = __new_without_ctor(static::class);
        __dt_init($d, '@' . $sec, null);
        if ($usec !== 0) {
            __dt_set_ts($d, $sec, $usec);
        }
        return $d;
    }

    public static function getLastErrors(): array|false
    {
        return __dt_last_errors();
    }
}

class DateTime implements DateTimeInterface
{
    use __DateTimeCommon;

    public static function createFromImmutable(DateTimeImmutable $object): static
    {
        return static::createFromInterface($object);
    }

    public function modify(string $modifier): DateTime|false
    {
        if (!__dt_modify($this, $modifier)) {
            __warn_caller('DateTime::modify(): ' . __dt_error());
            return false;
        }
        return $this;
    }

    public function add(DateInterval $interval): DateTime
    {
        __dt_interval_apply($this, $interval, 1);
        return $this;
    }

    public function sub(DateInterval $interval): DateTime
    {
        __dt_interval_apply($this, $interval, -1);
        return $this;
    }

    public function setTimezone(DateTimeZone $timezone): DateTime
    {
        __dt_set_tz($this, $timezone);
        return $this;
    }

    public function setTimestamp(int $timestamp): DateTime
    {
        __dt_set_ts($this, $timestamp, 0);
        return $this;
    }

    public function setDate(int $year, int $month, int $day): DateTime
    {
        __dt_set_fields($this, 0, $year, $month, $day);
        return $this;
    }

    public function setISODate(int $year, int $week, int $dayOfWeek = 1): DateTime
    {
        __dt_set_fields($this, 2, $year, $week, $dayOfWeek);
        return $this;
    }

    public function setTime(int $hour, int $minute, int $second = 0, int $microsecond = 0): DateTime
    {
        __dt_set_fields($this, 1, $hour, $minute, $second, $microsecond);
        return $this;
    }

    public function setMicrosecond(int $microsecond): DateTime
    {
        __dt_set_ts($this, __dt_get($this, 0), $microsecond);
        return $this;
    }
}

class DateTimeImmutable implements DateTimeInterface
{
    use __DateTimeCommon;

    public static function createFromMutable(DateTime $object): static
    {
        return static::createFromInterface($object);
    }

    public function modify(string $modifier): DateTimeImmutable|false
    {
        $c = clone $this;
        if (!__dt_modify($c, $modifier)) {
            __warn_caller('DateTimeImmutable::modify(): ' . __dt_error());
            return false;
        }
        return $c;
    }

    public function add(DateInterval $interval): DateTimeImmutable
    {
        $c = clone $this;
        __dt_interval_apply($c, $interval, 1);
        return $c;
    }

    public function sub(DateInterval $interval): DateTimeImmutable
    {
        $c = clone $this;
        __dt_interval_apply($c, $interval, -1);
        return $c;
    }

    public function setTimezone(DateTimeZone $timezone): DateTimeImmutable
    {
        $c = clone $this;
        __dt_set_tz($c, $timezone);
        return $c;
    }

    public function setTimestamp(int $timestamp): DateTimeImmutable
    {
        $c = clone $this;
        __dt_set_ts($c, $timestamp, 0);
        return $c;
    }

    public function setDate(int $year, int $month, int $day): DateTimeImmutable
    {
        $c = clone $this;
        __dt_set_fields($c, 0, $year, $month, $day);
        return $c;
    }

    public function setISODate(int $year, int $week, int $dayOfWeek = 1): DateTimeImmutable
    {
        $c = clone $this;
        __dt_set_fields($c, 2, $year, $week, $dayOfWeek);
        return $c;
    }

    public function setTime(int $hour, int $minute, int $second = 0, int $microsecond = 0): DateTimeImmutable
    {
        $c = clone $this;
        __dt_set_fields($c, 1, $hour, $minute, $second, $microsecond);
        return $c;
    }

    public function setMicrosecond(int $microsecond): DateTimeImmutable
    {
        $c = clone $this;
        __dt_set_ts($c, __dt_get($c, 0), $microsecond);
        return $c;
    }
}

function __dt_interval_apply($d, DateInterval $interval, int $sign): void
{
    if ($interval->from_string) {
        if ($sign < 0) {
            __warn_caller((get_class($d) === 'DateTime' ? 'DateTime' : 'DateTimeImmutable') . '::sub(): Only non-special relative time specifications are supported for subtraction');
            return;
        }
        __dt_modify($d, $interval->date_string);
        return;
    }
    __dt_add($d, $interval, $sign);
}

class DateTimeZone
{
    const AFRICA = 1;
    const AMERICA = 2;
    const ANTARCTICA = 4;
    const ARCTIC = 8;
    const ASIA = 16;
    const ATLANTIC = 32;
    const AUSTRALIA = 64;
    const EUROPE = 128;
    const INDIAN = 256;
    const PACIFIC = 512;
    const UTC = 1024;
    const ALL = 2047;
    const ALL_WITH_BC = 4095;
    const PER_COUNTRY = 4096;

    public $timezone_type;
    public $timezone;

    public function __construct(string $timezone)
    {
        if (!__dt_tz_init($this, $timezone)) {
            throw new DateInvalidTimeZoneException('DateTimeZone::__construct(): Unknown or bad timezone (' . $timezone . ')');
        }
    }

    public function getName(): string
    {
        return $this->timezone;
    }

    public function getOffset(DateTimeInterface $datetime): int
    {
        return __dt_tz_offset($this, $datetime->getTimestamp());
    }

    public function getTransitions(int $timestampBegin = PHP_INT_MIN, int $timestampEnd = PHP_INT_MAX): array|false
    {
        return __dt_tz_transitions($this, $timestampBegin, $timestampEnd);
    }

    public function getLocation(): array|false
    {
        return false;
    }

    public static function listIdentifiers(int $timezoneGroup = DateTimeZone::ALL, ?string $countryCode = null): array
    {
        return __dt_tz_list($timezoneGroup);
    }

    public function __serialize(): array
    {
        return ['timezone_type' => $this->timezone_type, 'timezone' => $this->timezone];
    }

    public function __unserialize(array $data): void
    {
        $this->timezone_type = $data['timezone_type'];
        $this->timezone = $data['timezone'];
    }

    public static function __set_state(array $array): DateTimeZone
    {
        return new DateTimeZone($array['timezone']);
    }
}

class DateInterval
{
    public $y = 0;
    public $m = 0;
    public $d = 0;
    public $h = 0;
    public $i = 0;
    public $s = 0;
    public $f = 0.0;
    public $invert = 0;
    public $days = false;
    public $from_string = false;

    public function __construct(string $duration)
    {
        $r = __dt_interval_parse($duration);
        if ($r === false) {
            throw new DateMalformedIntervalStringException('Unknown or bad format (' . $duration . ')');
        }
        [$this->y, $this->m, $this->d, $this->h, $this->i, $this->s] = $r;
    }

    public static function createFromDateString(string $datetime): DateInterval|false
    {
        $r = __dt_interval_from_string($datetime);
        if ($r === false) {
            __warn_caller('DateInterval::createFromDateString(): Unknown or bad format (' . $datetime . ') at position 0 (' . substr($datetime, 0, 1) . ')');
            return false;
        }
        // like PHP, an interval made from a string shows only from_string and date_string
        $iv = new DateInterval('PT0S');
        unset($iv->y, $iv->m, $iv->d, $iv->h, $iv->i, $iv->s, $iv->f, $iv->invert, $iv->days);
        $iv->from_string = true;
        @$iv->date_string = $datetime;
        return $iv;
    }

    public function format(string $format): string
    {
        $out = '';
        $n = strlen($format);
        for ($k = 0; $k < $n; $k++) {
            $c = $format[$k];
            if ($c !== '%' || $k + 1 >= $n) {
                $out .= $c;
                continue;
            }
            $c = $format[++$k];
            $out .= match ($c) {
                'Y' => sprintf('%02d', $this->y), 'y' => (string)$this->y,
                'M' => sprintf('%02d', $this->m), 'm' => (string)$this->m,
                'D' => sprintf('%02d', $this->d), 'd' => (string)$this->d,
                'H' => sprintf('%02d', $this->h), 'h' => (string)$this->h,
                'I' => sprintf('%02d', $this->i), 'i' => (string)$this->i,
                'S' => sprintf('%02d', $this->s), 's' => (string)$this->s,
                'F' => sprintf('%06d', (int)round($this->f * 1000000)), 'f' => (string)(int)round($this->f * 1000000),
                'a' => $this->days === false ? '(unknown)' : (string)$this->days,
                'R' => $this->invert ? '-' : '+', 'r' => $this->invert ? '-' : '',
                '%' => '%',
                default => '%' . $c,
            };
        }
        return $out;
    }

    public static function __set_state(array $array): DateInterval
    {
        $iv = new DateInterval('PT0S');
        foreach ($array as $k => $v) {
            $iv->$k = $v;
        }
        return $iv;
    }

    public function __serialize(): array
    {
        return get_object_vars($this);
    }

    public function __unserialize(array $data): void
    {
        foreach ($data as $k => $v) {
            $this->$k = $v;
        }
    }
}

class DatePeriod implements IteratorAggregate
{
    const EXCLUDE_START_DATE = 1;
    const INCLUDE_END_DATE = 2;

    public $start = null;
    public $current = null;
    public $end = null;
    public $interval = null;
    public $recurrences = 1;
    public $include_start_date = true;
    public $include_end_date = false;

    public function __construct($start, $interval = null, $end = null, $options = 0)
    {
        if (is_string($start)) {
            // ISO 8601: R5/2008-03-01T13:00:00Z/P1Y2M10DT2H30M
            $options = $interval ?? 0;
            $parts = explode('/', $start);
            $rec = null;
            $st = null;
            $iv = null;
            $en = null;
            foreach ($parts as $p) {
                if ($p !== '' && $p[0] === 'R') {
                    $rec = (int)substr($p, 1);
                } elseif ($p !== '' && $p[0] === 'P') {
                    $iv = new DateInterval($p);
                } elseif ($st === null) {
                    $st = new DateTime($p);
                } else {
                    $en = new DateTime($p);
                }
            }
            if ($st === null || $iv === null) {
                throw new DateMalformedPeriodStringException('DatePeriod::__construct(): ISO interval "' . $start . '" did not contain a start date');
            }
            $start = $st;
            $interval = $iv;
            $end = $en ?? $rec;
        }
        $this->start = clone $start;
        $this->interval = clone $interval;
        $this->include_start_date = !($options & self::EXCLUDE_START_DATE);
        $this->include_end_date = (bool)($options & self::INCLUDE_END_DATE);
        if (is_int($end)) {
            if ($end < 1) {
                throw new DateMalformedPeriodStringException('DatePeriod::__construct(): Recurrence count must be greater than 0');
            }
            $this->recurrences = $end + ($this->include_start_date ? 1 : 0);
        } else {
            $this->end = $start instanceof DateTimeImmutable ? DateTimeImmutable::createFromInterface($end) : DateTime::createFromInterface($end);
            $this->recurrences = $this->include_start_date ? 1 : 0;
        }
    }

    public function getStartDate(): DateTimeInterface { return clone $this->start; }
    public function getEndDate(): ?DateTimeInterface { return $this->end === null ? null : clone $this->end; }
    public function getDateInterval(): DateInterval { return clone $this->interval; }
    public function getRecurrences(): ?int
    {
        return $this->end === null ? $this->recurrences - ($this->include_start_date ? 1 : 0) : null;
    }

    public function getIterator(): Iterator
    {
        $cur = DateTimeImmutable::createFromInterface($this->start);
        $immutable = $this->start instanceof DateTimeImmutable;
        $key = 0;
        $count = 0;
        $first = true;
        while (true) {
            if (!$first || $this->include_start_date) {
                if ($this->end !== null) {
                    if ($this->include_end_date ? $cur > $this->end : $cur >= $this->end) {
                        break;
                    }
                } elseif ($count >= $this->recurrences) {
                    break;
                }
                yield $key++ => $immutable ? $cur : DateTime::createFromImmutable($cur);
                $count++;
            }
            $first = false;
            $cur = $cur->add($this->interval);
        }
    }
}

function date_create(string $datetime = 'now', ?DateTimeZone $timezone = null): DateTime|false
{
    $d = new DateTime('@0');
    return __dt_init($d, $datetime, $timezone) ? $d : false;
}

function date_create_immutable(string $datetime = 'now', ?DateTimeZone $timezone = null): DateTimeImmutable|false
{
    $d = new DateTimeImmutable('@0');
    return __dt_init($d, $datetime, $timezone) ? $d : false;
}

function date_create_from_format(string $format, string $datetime, ?DateTimeZone $timezone = null): DateTime|false
{
    return DateTime::createFromFormat($format, $datetime, $timezone);
}

function date_create_immutable_from_format(string $format, string $datetime, ?DateTimeZone $timezone = null): DateTimeImmutable|false
{
    return DateTimeImmutable::createFromFormat($format, $datetime, $timezone);
}

function date_format(DateTimeInterface $object, string $format): string { return $object->format($format); }
function date_modify(DateTime $object, string $modifier): DateTime|false { return $object->modify($modifier); }
function date_add(DateTime $object, DateInterval $interval): DateTime { return $object->add($interval); }
function date_sub(DateTime $object, DateInterval $interval): DateTime { return $object->sub($interval); }
function date_diff(DateTimeInterface $baseObject, DateTimeInterface $targetObject, bool $absolute = false): DateInterval
{
    return $baseObject->diff($targetObject, $absolute);
}
function date_timestamp_get(DateTimeInterface $object): int { return $object->getTimestamp(); }
function date_timestamp_set(DateTime $object, int $timestamp): DateTime { return $object->setTimestamp($timestamp); }
function date_timezone_get(DateTimeInterface $object): DateTimeZone|false { return $object->getTimezone(); }
function date_timezone_set(DateTime $object, DateTimeZone $timezone): DateTime { return $object->setTimezone($timezone); }
function date_offset_get(DateTimeInterface $object): int { return $object->getOffset(); }
function date_date_set(DateTime $object, int $year, int $month, int $day): DateTime { return $object->setDate($year, $month, $day); }
function date_time_set(DateTime $object, int $hour, int $minute, int $second = 0, int $microsecond = 0): DateTime
{
    return $object->setTime($hour, $minute, $second, $microsecond);
}
function date_isodate_set(DateTime $object, int $year, int $week, int $dayOfWeek = 1): DateTime
{
    return $object->setISODate($year, $week, $dayOfWeek);
}
function date_get_last_errors(): array|false { return DateTime::getLastErrors(); }
function date_interval_format(DateInterval $object, string $format): string { return $object->format($format); }
function date_interval_create_from_date_string(string $datetime): DateInterval|false { return DateInterval::createFromDateString($datetime); }
function timezone_open(string $timezone): DateTimeZone|false
{
    try {
        return new DateTimeZone($timezone);
    } catch (DateInvalidTimeZoneException $e) {
        __warn_caller('timezone_open(): Unknown or bad timezone (' . $timezone . ')');
        return false;
    }
}
function timezone_name_get(DateTimeZone $object): string { return $object->getName(); }
function timezone_offset_get(DateTimeZone $object, DateTimeInterface $datetime): int { return $object->getOffset($datetime); }
function timezone_transitions_get(DateTimeZone $object, int $timestampBegin = PHP_INT_MIN, int $timestampEnd = PHP_INT_MAX): array|false
{
    return $object->getTransitions($timestampBegin, $timestampEnd);
}
function timezone_identifiers_list(int $timezoneGroup = DateTimeZone::ALL, ?string $countryCode = null): array
{
    return DateTimeZone::listIdentifiers($timezoneGroup, $countryCode);
}
