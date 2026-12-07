<?php
// intl without ICU (docs/language/intl.md): IntlDateFormatter, IntlCalendar, IntlTimeZone, compared with PHP + ICU 74.2
$ts = 1700000000; // 2023-11-14 22:13:20 UTC
$ts2 = 1688212800 + 3723; // 2023-07-01 13:02:03 UTC
$styles = [IntlDateFormatter::FULL, IntlDateFormatter::LONG, IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, IntlDateFormatter::NONE];
foreach (['en', 'en_US', 'en_GB', 'uz', 'uz_Cyrl', 'ru', 'de', 'fr', 'es', 'tr', 'ar', 'ja', 'zh', 'en_US_POSIX'] as $l) {
    foreach ($styles as $ds) {
        $o = [];
        foreach ($styles as $tsy) {
            $f = new IntlDateFormatter($l, $ds, $tsy, 'Asia/Tashkent');
            $o[] = $f->format($ts);
        }
        echo "$l/$ds: ", implode(' | ', $o), "\n";
    }
    $o = [];
    foreach (['America/New_York', 'Europe/London', 'Europe/Moscow', 'UTC', 'Asia/Tokyo', 'Australia/Sydney', 'Europe/Berlin', 'Asia/Kolkata', 'America/Los_Angeles'] as $z) {
        $f = new IntlDateFormatter($l, IntlDateFormatter::FULL, IntlDateFormatter::FULL, $z);
        $o[] = $f->format($ts2);
        $f = new IntlDateFormatter($l, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $z, null, 'z zzzz Z ZZZZ ZZZZZ O OOOO v vvvv VV xxx XXX');
        $o[] = $f->format($ts);
    }
    echo "$l tz: ", implode(' | ', $o), "\n";
    $f = new IntlDateFormatter($l, IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', null, "G GGGG y yy yyyy Y M MM MMM MMMM MMMMM L LLL LLLL d dd D DDD E EEE EEEE EEEEE EEEEEE e ee eee c ccc cccc a h hh H HH k K m mm s ss S SSS w ww W F Q QQ QQQ QQQQ q qqq u 'lit''x' ''");
    echo "$l pat: ", $f->format($ts2), " / ", $f->format(-5000000000), "\n";
}
$f = new IntlDateFormatter('en_US', IntlDateFormatter::LONG, IntlDateFormatter::SHORT, 'Europe/Paris');
echo $f->getPattern(), ' | ', $f->getLocale(), ' | ', $f->getTimeZoneId(), ' | ', $f->getDateType(), ' | ', $f->getTimeType(), ' | ', $f->getCalendar(), ' | ', var_export($f->isLenient(), true), "\n";
echo get_class($f->getTimeZone()), ' ', $f->getTimeZone()->getID(), ' ', get_class($f->getCalendarObject()), "\n";
$f->setPattern('yyyy-MM-dd HH:mm:ss zzz');
echo $f->format($ts), ' ', $f->getPattern(), "\n";
$f->setTimeZone('Asia/Tashkent');
echo $f->format($ts), "\n";
var_dump($f->parse('2023-11-15 03:13:20 GMT+5'));
$p = new IntlDateFormatter('en_US', IntlDateFormatter::SHORT, IntlDateFormatter::SHORT, 'UTC');
var_dump($p->parse('11/14/23, 10:13 PM'), $p->parse('garbage'), $p->getErrorCode(), $p->getErrorMessage(), intl_get_error_message());
$pos = 0;
var_dump($p->parse('x 11/14/23, 10:13 PM', $pos), $pos);
$p = new IntlDateFormatter('de_DE', IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE, 'UTC');
var_dump($p->parse('14.11.2023'));
$dt = new DateTime('2024-02-29 08:05:09', new DateTimeZone('America/New_York'));
echo (new IntlDateFormatter('en_US', IntlDateFormatter::FULL, IntlDateFormatter::FULL))->format($dt), "\n";
echo IntlDateFormatter::formatObject($dt), "\n";
echo IntlDateFormatter::formatObject($dt, IntlDateFormatter::LONG, 'fr'), "\n";
echo IntlDateFormatter::formatObject($dt, 'yyyy.MM.dd G \'at\' HH:mm:ss zzz', 'ja'), "\n";
echo IntlDateFormatter::formatObject($dt, [IntlDateFormatter::SHORT, IntlDateFormatter::NONE], 'ru'), "\n";
echo datefmt_format(datefmt_create('es', IntlDateFormatter::LONG, IntlDateFormatter::NONE, 'UTC'), $ts), "\n";
$r = new IntlDateFormatter('en_US', IntlDateFormatter::RELATIVE_MEDIUM, IntlDateFormatter::SHORT, 'UTC');
echo $r->format(time() - 86400) === $r->format(time() - 86400) ? "ok" : "no", "\n";
echo preg_replace("/\\d+:\\d+\\s[AP]M/u", "T", $r->format(time() - 86400)), "|", preg_replace("/\\d+:\\d+\\s[AP]M/u", "T", $r->format(time() + 86400 * 5)) === $r->format(time() + 86400 * 5) ? "same" : "diff", "\n";
echo (new IntlDateFormatter('en_US', IntlDateFormatter::RELATIVE_FULL, IntlDateFormatter::NONE, 'UTC'))->format(time() + 86400), "\n";
echo (new IntlDateFormatter('ru', IntlDateFormatter::RELATIVE_LONG, IntlDateFormatter::NONE, 'UTC'))->format(time() - 86400), "\n";
echo (new IntlDateFormatter('en_US', IntlDateFormatter::RELATIVE_SHORT, IntlDateFormatter::NONE, 'UTC'))->format(1000000000), "\n";
try {
    new IntlDateFormatter('en', 99, 99);
} catch (Throwable $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
var_dump(datefmt_create('en', 99, 99), intl_get_error_message());
$f = new IntlDateFormatter('en_US', IntlDateFormatter::FULL, IntlDateFormatter::FULL, 'UTC', IntlDateFormatter::GREGORIAN);
echo $f->format(new DateTimeImmutable('@86399')), "\n";
echo $f->format(1.5e9), ' ', $f->format(-1), "\n";
$f = new IntlDateFormatter(null, IntlDateFormatter::SHORT, IntlDateFormatter::SHORT, 'UTC');
echo $f->getLocale(), ' ', $f->format(0), "\n";

$cases = [
    ['en_US', 3, 3, 'UTC', null, ['11/14/23, 10:13 PM', '11/14/2023, 10:13 pm', '1/2/03, 1:05 AM', '11/14/23 10:13 PM', '11/14/23, 22:13']],
    ['en_US', 2, -1, 'America/New_York', null, ['Nov 14, 2023', 'November 14, 2023', 'nov 14 2023', 'Jul 4, 1999']],
    ['en_US', 0, 0, 'UTC', null, ['Tuesday, November 14, 2023 at 10:13:20 PM Coordinated Universal Time', 'Tuesday, November 14, 2023 at 10:13:20 PM GMT+03:00']],
    ['de_DE', 1, 2, 'Europe/Berlin', null, ['14. November 2023 um 22:13:20', '1. März 2020 um 00:00:00']],
    ['fr_FR', 3, -1, 'Europe/Paris', null, ['14/11/2023', '01/03/2020']],
    ['ja_JP', 1, -1, 'Asia/Tokyo', null, ['2023年11月14日']],
    ['en', -1, -1, 'UTC', 'yyyy-MM-dd\'T\'HH:mm:ss.SSSXXX', ['2023-11-14T22:13:20.250+05:00', '2023-11-14T22:13:20.000Z']],
    ['en', -1, -1, 'UTC', 'dd/MM/yyyy', ['14/11/2023', '1/1/2020', '14-11-2023']],
    ['en', -1, -1, 'Asia/Tashkent', 'EEEE d MMMM y', ['Tuesday 14 November 2023', 'tue 14 nov 2023']],
    ['uz', 2, 3, 'Asia/Tashkent', null, ['14-noy, 2023, 22:13']],
    ['ar', 3, -1, 'UTC', null, ['١٤‏/١١‏/٢٠٢٣']],
];
foreach ($cases as [$l, $d, $t, $z, $p, $inputs]) {
    $f = new IntlDateFormatter($l, $d, $t, $z, null, $p);
    echo $l, ' [', $f->getPattern(), ']: ';
    foreach ($inputs as $s) {
        $r = $f->parse($s);
        echo var_export($r, true), ' ';
    }
    echo $f->format(1700000000), "\n";
}
$f = new IntlDateFormatter('en_US', 3, 3, 'UTC');
$f->setLenient(false);
var_dump($f->isLenient(), $f->parse('11/14/23, 10:13 PM'));
$pos = 3;
$f = new IntlDateFormatter('en', -1, -1, 'UTC', null, 'yyyy-MM-dd');
var_dump($f->parse('at 2020-02-03 rest', $pos), $pos);
var_dump(datefmt_parse($f, 'nope'), datefmt_get_error_code($f), datefmt_get_error_message($f));

// IntlTimeZone
$tz = IntlTimeZone::createTimeZone('America/New_York');
echo $tz->getID(), ' ', $tz->getRawOffset(), ' ', var_export($tz->useDaylightTime(), true), ' ', $tz->getDSTSavings(), "\n";
foreach (['en', 'ru', 'de', 'ja'] as $l) {
    echo $l, ': ', $tz->getDisplayName(false, IntlTimeZone::DISPLAY_LONG, $l), ' | ', $tz->getDisplayName(true, IntlTimeZone::DISPLAY_LONG, $l), ' | ', $tz->getDisplayName(false, IntlTimeZone::DISPLAY_SHORT, $l), ' | ', $tz->getDisplayName(false, IntlTimeZone::DISPLAY_LONG_GENERIC, $l), "\n";
}
echo IntlTimeZone::createTimeZone('Asia/Tashkent')->getDisplayName(false, IntlTimeZone::DISPLAY_LONG, 'uz'), "\n";
echo IntlTimeZone::createTimeZone('Nope/Zone')->getID(), ' ', IntlTimeZone::getGMT()->getID(), ' ', IntlTimeZone::createTimeZone('Europe/Berlin')->toDateTimeZone()->getName(), "\n";
echo IntlTimeZone::fromDateTimeZone(new DateTimeZone('Asia/Tokyo'))->getID(), "\n";

// IntlCalendar
$c = IntlCalendar::createInstance('Asia/Tashkent', 'en_US');
$c->setTime(1700000000000.0);
foreach ([IntlCalendar::FIELD_YEAR, IntlCalendar::FIELD_MONTH, IntlCalendar::FIELD_DATE, IntlCalendar::FIELD_HOUR_OF_DAY, IntlCalendar::FIELD_MINUTE, IntlCalendar::FIELD_DAY_OF_WEEK, IntlCalendar::FIELD_DAY_OF_YEAR, IntlCalendar::FIELD_WEEK_OF_YEAR, IntlCalendar::FIELD_AM_PM, IntlCalendar::FIELD_ERA, IntlCalendar::FIELD_ZONE_OFFSET, IntlCalendar::FIELD_DOW_LOCAL, IntlCalendar::FIELD_WEEK_OF_MONTH] as $fld) {
    echo $c->get($fld), ' ';
}
echo "\n", get_class($c), ' ', $c->getType(), ' ', $c->getFirstDayOfWeek(), ' ', $c->getMinimalDaysInFirstWeek(), ' ', $c->getTimeZone()->getID(), "\n";
$c->add(IntlCalendar::FIELD_MONTH, 3);
echo $c->getTime(), ' ';
$c->set(IntlCalendar::FIELD_DATE, 31);
echo $c->getTime(), ' ';
$c->set(2024, 1, 29, 10, 0, 0);
echo $c->getTime(), ' ', $c->getActualMaximum(IntlCalendar::FIELD_DATE), "\n";
$c->add(IntlCalendar::FIELD_YEAR, 1);
echo $c->toDateTime()->format('Y-m-d H:i:s e'), "\n";
$g = IntlCalendar::createInstance('UTC', 'de_DE');
echo $g->getFirstDayOfWeek(), ' ', $g->getMinimalDaysInFirstWeek(), "\n";
$g->setTime(1704067200000.0); // 2024-01-01
echo $g->get(IntlCalendar::FIELD_WEEK_OF_YEAR), ' ', $g->get(IntlCalendar::FIELD_YEAR_WOY), "\n";
$cal = IntlCalendar::fromDateTime(new DateTime('2021-03-04 05:06:07', new DateTimeZone('Europe/London')));
echo $cal->getTime(), ' ', $cal->getTimeZone()->getID(), "\n";
echo (new IntlDateFormatter('en_US', 1, 1))->format($cal), "\n";
echo IntlDateFormatter::formatObject($cal, 'EEEE, w', 'de_DE'), "\n";
$gc = new IntlGregorianCalendar(2020, 1, 29);
echo var_export($gc->isLeapYear(2020), true), ' ', var_export($gc->isLeapYear(1900), true), ' ', $gc->get(IntlCalendar::FIELD_DATE), "\n";
foreach (['2023-01-01', '2023-12-31', '2024-12-30', '2021-01-03', '2027-01-01'] as $day) {
    $o = [];
    foreach (['en_US', 'de_DE', 'en_GB', 'ar_EG', 'fr'] as $l) {
        $o[] = (new IntlDateFormatter($l, -1, -1, 'UTC', null, "w Y W e c F"))->format(new DateTime($day . ' 12:00', new DateTimeZone('UTC')));
    }
    echo $day, ': ', implode(' | ', $o), "\n";
}
