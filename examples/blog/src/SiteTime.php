<?php

declare(strict_types=1);

namespace Blog;

/**
 * The site's time zone (Admin, Settings; UTC by default). The database keeps every time in UTC ("Y-m-d H:i:s");
 * the editor, the calendar and the activity log show and take times in the site's zone, converted here — daylight
 * saving time included (phpn reads the system's zoneinfo database).
 */
final class SiteTime
{
    public const SETTING = 'timezone';

    private \DateTimeZone $zone;
    private static ?\DateTimeZone $utc = null;

    public function __construct(public readonly string $name = 'UTC')
    {
        $this->zone = new \DateTimeZone(self::valid($name) ? $name : 'UTC');
    }

    public static function fromSettings(Settings $settings): self
    {
        return new self((string)$settings->get(self::SETTING, 'UTC'));
    }

    /** whether $name is a time zone identifier ("Asia/Tashkent", "UTC") */
    public static function valid(mixed $name): bool
    {
        if (!is_string($name) || $name === '' || strlen($name) > 64) {
            return false;
        }
        try {
            new \DateTimeZone($name);
            return $name === 'UTC' || in_array($name, \DateTimeZone::listIdentifiers(), true);
        } catch (\Exception) {
            return false;
        }
    }

    /** @return list<string> every identifier, for the settings form */
    public static function identifiers(): array
    {
        return \DateTimeZone::listIdentifiers();
    }

    private static function utc(): \DateTimeZone
    {
        return self::$utc ??= new \DateTimeZone('UTC');
    }

    /** "2026-12-24 04:30:00" (UTC) -> "2026-12-24 09:30:00" in the site's zone */
    public function toLocal(string $utc): string
    {
        return (new \DateTimeImmutable($utc, self::utc()))->setTimezone($this->zone)->format('Y-m-d H:i:s');
    }

    /**
     * A time in the site's zone ("2026-12-24T09:30", "2026-12-24 09:30:00") -> UTC "Y-m-d H:i:s"; null if it is not
     * a valid date and time (Posts::time() decides the formats).
     */
    public function toUtc(mixed $local): ?string
    {
        $t = Posts::time($local);
        if ($t === null) {
            return null;
        }
        return (new \DateTimeImmutable($t, $this->zone))->setTimezone(self::utc())->format('Y-m-d H:i:s');
    }

    /** now in the site's zone, "Y-m-d H:i:s" */
    public function now(): string
    {
        return $this->toLocal(Database::now());
    }

    /** "UTC+05:00" for the zone now (labels next to times) */
    public function offsetLabel(?string $utc = null): string
    {
        $d = (new \DateTimeImmutable($utc ?? Database::now(), self::utc()))->setTimezone($this->zone);
        return $this->name === 'UTC' ? 'UTC' : $this->name . ' (UTC' . $d->format('P') . ')';
    }

    /** the short label shown after times: "UTC" or the zone's abbreviation / offset ("+05", "CET") */
    public function abbreviation(?string $utc = null): string
    {
        if ($this->name === 'UTC') {
            return 'UTC';
        }
        return (new \DateTimeImmutable($utc ?? Database::now(), self::utc()))->setTimezone($this->zone)->format('T');
    }

    /** the UTC times where a local day starts and the next one starts: [from, to) */
    public function dayRange(string $localDate): array
    {
        $start = new \DateTimeImmutable("$localDate 00:00:00", $this->zone);
        return [$start->setTimezone(self::utc())->format('Y-m-d H:i:s'), $start->modify('+1 day')->setTimezone(self::utc())->format('Y-m-d H:i:s')];
    }

    /** the UTC instant of a local date and time ("Y-m-d", "H:i") */
    public function localToUtc(string $date, string $time): ?string
    {
        return $this->toUtc("$date $time");
    }
}
