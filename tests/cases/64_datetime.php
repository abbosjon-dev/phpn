<?php
// DateTime family, date()/strtotime()/strftime(): fixed time zones and timestamps (tz rules that are stable since 2016)
date_default_timezone_set("UTC");
$b = strtotime("2021-06-09 13:45:10");
foreach (["next week","this week","monday next week","sunday this week","next monday","last monday","monday","wednesday","first day of next month","last day of next month","tomorrow noon","+1 week 2 days","first monday of january 2022","last friday of next month","noon","yesterday 14:00","2021-01-31 +1 month","+1 month","next month","last year","3 days ago","-1 week ago","saturday this week","2 weeks ago monday","@1600000000.5","2021-06-09T10:00:00Z","2021-06-09T10:00:00+02:00","2021-06-09 10:00 EST","June 5","5 June 2020","Jun 5, 2020 3pm","10/03/2021","10-03-2021","10.03.2021","20210309","midnight","+2 weekdays","next sat","third friday of may", "-3 weekdays", "+5 weekdays", "Sat, 30 Apr 2016 17:52:13 GMT", "Monday, 15-Aug-2005 15:52:01 UTC", "2021-06-09 10:00 Europe/Berlin", "1 hour ago", "+1 day +2 hours", "last day of february", "first day of this month midnight", "foo", "", "12/25", "2021-02", "10am", "10:30pm tomorrow", "next year", "8 days", "this friday", "previous month", "tomorrow 9:15:30.5"] as $s) {
    $t = strtotime($s, $b);
    echo str_pad($s, 34), $t === false ? "false" : date("D Y-m-d H:i:s", $t), "\n";
}
date_default_timezone_set("America/New_York");
echo date("Y-m-d H:i:s T e I O P Z c r U", 1700000000), "\n";
echo date("Y-m-d H:i:s T", 1690000000), " ", date_default_timezone_get(), "\n";
echo mktime(12, 0, 0, 7, 4, 2021), " ", mktime(2, 30, 0, 3, 14, 2021), " ", mktime(1, 30, 0, 11, 7, 2021), "\n";
date_default_timezone_set("europe/berlin");
echo date_default_timezone_get(), " ", date("D, d M Y H:i:s O", 1616893200), " ", date("N jS z W t L o y a A B g G h H i s v e T", 1616893200), "\n";
print_r(getdate(1616893200)); print_r(localtime(1616893200, true));
echo strftime("%A %d %B %Y %H:%M:%S %Z %z %j %e %p", 1616893200), "\n";
echo gmstrftime("%Y-%m-%d %T", 1616893200), "\n";
date_default_timezone_set("Asia/Kolkata"); echo date("c T", 1616893200), "\n";
date_default_timezone_set("Australia/Lord_Howe"); echo date("c T", 1616893200), "\n";
var_dump(date_default_timezone_set("Mars/Base"));
date_default_timezone_set("UTC");
foreach (["2021-06-12 10:00", "2021-06-13 10:00", "2021-06-11 10:00", "2021-06-14 10:00"] as $base) {
    $b = strtotime($base);
    foreach (["+1 weekday", "+2 weekdays", "-1 weekday", "-2 weekdays", "+6 weekdays", "-6 weekdays", "0 weekdays", "next weekday", "last weekday", "sunday", "next sunday", "last sunday", "this sunday", "sunday next week", "monday this week", "sunday last week", "+1 monday", "-1 friday", "first sunday of next month", "last sunday of this month", "last day of"] as $s) {
        $t = strtotime($s, $b);
        echo "$base | ", str_pad($s, 28), $t === false ? "false" : date("D Y-m-d H:i:s", $t), "\n";
    }
}
foreach (["2021-02-29", "2021-13-01", "24:00", "2021-06-09 25:00", "00:00:60", "1 Jan 1970", "1970-01-01 00:00:00 UTC", "2038-01-19 03:14:08", "1900-01-01", "0000-01-01", "2021-06-09T10:00:00.123456+05:30", "2021-06-09 10:00:00 +0530", "2021-06-09 10:00:00 GMT+2", "2021-06-09 10:00 America/Los_Angeles", "Tue, 08 Jun 2021 10:00:00 -0700", "June 2021", "Jun 2021", "  2021-06-09  ", "2021-6-9", "9 jun", "jun 9th", "9th june 2021", "noon tomorrow", "midnight +1 day", "+1 year -2 months", "1 week ago 2 days", "now", "NOW", "Today", "TOMORROW 10AM", "10 a.m.", "next mon 10:00", "6pm", "12am", "12pm", "0am"] as $s) {
    $t = strtotime($s, 1623246310);
    echo str_pad($s, 40), $t === false ? "false" : date("D Y-m-d H:i:s", $t), "\n";
}
date_default_timezone_set('UTC');
$d = new DateTime('2021-06-09 13:45:10.123456');
var_dump($d);
echo $d->format('Y-m-d H:i:s.u v e T P'), "\n";
echo $d->format(DateTimeInterface::ATOM), ' ', $d->format(DATE_ATOM), ' ', $d->format(DateTime::RFC2822), ' ', $d->format(DateTimeInterface::COOKIE), "\n";
$b = new DateTime('2021-06-09 10:00', new DateTimeZone('Europe/Berlin'));
print_r($b); echo json_encode($b), "\n"; echo serialize($b), "\n";
var_export($b); echo "\n";
echo $b->getTimestamp(), ' ', $b->getOffset(), ' ', $b->getTimezone()->getName(), "\n";
$b->setTimezone(new DateTimeZone('America/New_York'));
echo $b->format('c T'), "\n";
$b->modify('+1 month last day of');
echo $b->format('c'), "\n";
$i = new DateTimeImmutable('2021-01-31 08:00', new DateTimeZone('Asia/Tokyo'));
$j = $i->add(new DateInterval('P1M'));
echo $i->format('c'), ' ', $j->format('c'), "\n";
echo $i->sub(new DateInterval('P1Y2M3DT4H5M6S'))->format('c'), "\n";
var_dump($i < $j, $i == $j, $i > $j, $i <=> $j, $i == clone $i);
$u = new DateTime('2021-01-31 00:00:00', new DateTimeZone('Asia/Tokyo'));
var_dump($u == $i->setTime(0, 0));
print_r(new DateTimeZone('Europe/Paris')); print_r(new DateTimeZone('+05:30')); print_r(new DateTimeZone('EST'));
$a = new DateTime('2021-01-31'); $c = new DateTime('2021-03-01 12:30:15');
$df = $a->diff($c);
print_r($df);
echo $df->format('%R %y %m %d %h %i %s %a %Y-%M-%D %H:%I:%S %%'), "\n";
echo $c->diff($a)->format('%R%a days, %r%d'), "\n";
foreach ([['2020-02-29', '2021-02-28'], ['2021-12-31 23:00', '2022-01-01 01:00'], ['2000-01-01', '2021-06-09 13:45'], ['2021-05-31', '2021-06-30'], ['2021-01-31', '2021-02-28'], ['2021-03-31', '2021-02-28']] as [$x, $y]) {
    echo "$x -> $y: ", (new DateTime($x))->diff(new DateTime($y))->format('%R %yy %mm %dd %hh %im %ss days=%a'), "\n";
}
$f = DateTime::createFromFormat('Y-m-d H:i:s', '2021-06-09 13:45:10', new DateTimeZone('Europe/London'));
echo $f->format('c'), "\n";
$f = DateTime::createFromFormat('!d/m/Y', '15/08/2021');
echo $f->format('c'), "\n";
$f = DateTimeImmutable::createFromFormat('D, d M Y H:i:s O', 'Mon, 15 Aug 2005 15:52:01 +0000');
print_r($f);
var_dump(DateTime::createFromFormat('Y-m-d', 'nope'));
$f = DateTime::createFromFormat('U.u', '1623246310.250000');
echo $f->format('Y-m-d H:i:s.u e'), "\n";
$f = DateTime::createFromFormat('!Y-m-d g:i A', '2021-06-09 3:05 PM');
echo $f->format('c'), "\n";
$p = new DatePeriod(new DateTime('2021-01-01'), new DateInterval('P1W'), new DateTime('2021-02-01'));
foreach ($p as $k => $day) echo $k, ' ', $day->format('D Y-m-d'), "\n";
foreach (new DatePeriod(new DateTimeImmutable('2021-01-30'), new DateInterval('P1M'), 3, DatePeriod::EXCLUDE_START_DATE) as $day) echo $day->format('Y-m-d'), ' ';
echo "\n";
$x = date_create('2021-06-09 12:00');
date_add($x, date_interval_create_from_date_string('10 days'));
echo date_format($x, 'Y-m-d'), "\n";
var_dump(date_create('garbage'));
try { new DateTime('garbage'); } catch (Exception $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { new DateTimeZone('Mars/Base'); } catch (Exception $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { new DateInterval('P1X'); } catch (Exception $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
$t = new DateTime('2021-03-28 01:30', new DateTimeZone('Europe/Berlin'));
$t->add(new DateInterval('PT1H')); echo $t->format('c T'), "\n";
$t = new DateTime('2021-10-31 01:30', new DateTimeZone('Europe/Berlin'));
$t->add(new DateInterval('PT1H')); echo $t->format('c T'), "\n";
$t->add(new DateInterval('PT1H')); echo $t->format('c T'), "\n";
$t->modify('-1 hour'); echo $t->format('c T'), "\n";
$t = new DateTime('@1623246310');
print_r($t); $t->setTimezone(new DateTimeZone('Australia/Sydney')); echo $t->format('r'), "\n";
$t->setDate(2022, 2, 30)->setTime(25, 0); echo $t->format('c'), "\n";
$t->setISODate(2021, 1); echo $t->format('c l'), "\n";
$t->setTimestamp(1600000000); echo $t->format('c'), "\n";
echo (new DateTime('2021-06-09'))->format('W o N jS z t L'), "\n";
print_r(date_parse('2021-06-09 13:45:10.5'));
print_r(date_parse('next monday'));
$tz = new DateTimeZone('Europe/Berlin');
$tr = $tz->getTransitions(1609459200, 1640995200);
print_r($tr);
var_dump(in_array('Europe/Berlin', DateTimeZone::listIdentifiers(DateTimeZone::EUROPE)), in_array('Asia/Tokyo', DateTimeZone::listIdentifiers(DateTimeZone::EUROPE)));
echo implode(',', array_slice(timezone_identifiers_list(DateTimeZone::UTC), 0, 3)), "\n";
print_r(DateInterval::createFromDateString('1 day'));
$s = serialize(new DateTimeImmutable('2021-06-09 10:00:00', new DateTimeZone('+02:00')));
echo $s, "\n";
print_r(unserialize($s));
$e = new DateTime('2021-06-09 10:00:00 EST');
echo $e->format('c T e I'), "\n";
$e = new DateTime('2021-06-09T10:00:00Z');
echo $e->format('c T e p'), "\n";
