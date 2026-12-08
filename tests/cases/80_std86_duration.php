<?php
// Time\Duration (PHP 8.6)

use Time\Duration;
use Time\TimeException;

function show(Duration $d): string
{
    return ($d->negative ? '-' : '+') . $d->seconds . 's ' . $d->nanoseconds . 'ns';
}

$a = Duration::fromSeconds(90, 500);
var_dump($a);
echo show(Duration::fromHours(2)), ' | ', show(Duration::fromMinutes(3)), ' | ', show(Duration::fromMilliseconds(1500)), ' | ',
    show(Duration::fromMicroseconds(2000001)), ' | ', show(Duration::fromNanoseconds(3000000007)), "\n";
var_dump(Duration::fromSeconds(5) === Duration::fromSeconds(5)); // the last one is cached
echo show(Duration::fromIso8601DurationString('PT1H30M15S')), ' | ', show(Duration::fromIso8601DurationString('PT0S')), "\n";

$n = $a->negate();
echo show($n), ' | ', show($n->absolute()), ' | ', show($n->negate()), ' | zero: ', show(Duration::fromSeconds(0)->negate()), "\n";
$b = Duration::fromSeconds(100, 999999999);
echo 'add: ', show($a->add($b)), ' | ', show($n->add($b)), ' | ', show($b->negate()->add($a)), ' | ', show($n->add($a)), "\n";
echo 'sub: ', show($a->sub($b)), ' | ', show($b->sub($a)), ' | ', show($n->sub($b)), ' | ', show($a->sub($a)), "\n";
echo 'mul: ', show($a->multiplyBy(3)), ' | ', show($n->multiplyBy(2)), ' | ', show($b->multiplyBy(0)), ' | ',
    show(Duration::fromNanoseconds(999999999)->multiplyBy(1000000001)), "\n";
echo 'div: ', show($a->divideBy(4)), ' | ', show($n->divideBy(7)), ' | ', show(Duration::fromSeconds(1)->divideBy(3)), "\n";
echo 'compare: ', Duration::compare($a, $b), ' ', Duration::compare($b, $a), ' ', Duration::compare($a, $a), ' ',
    Duration::compare($n, $a), ' ', Duration::compare($n, $n->multiplyBy(2)), "\n";

$tests = [
    fn () => Duration::fromSeconds(-1),
    fn () => Duration::fromSeconds(1, 1000000000),
    fn () => Duration::fromSeconds(PHP_INT_MAX),
    fn () => Duration::fromHours(PHP_INT_MAX),
    fn () => Duration::fromIso8601DurationString('P1D'),
    fn () => Duration::fromIso8601DurationString('P1Y2M'),
    fn () => Duration::fromIso8601DurationString('nonsense'),
    fn () => Duration::fromIso8601DurationString('2020-01-01T00:00:00Z/PT1H'),
    fn () => $a->divideBy(0),
    fn () => $a->multiplyBy(-2),
    fn () => Duration::fromSeconds(9223372035)->add(Duration::fromSeconds(1)),
];
foreach ($tests as $t) {
    try {
        echo show($t()), "\n";
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
try {
    $a->seconds = 1;
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
$s = serialize($n);
echo $s, "\n";
echo show(unserialize($s)), "\n";
var_dump($a instanceof Duration, (new ReflectionClass(Duration::class))->isFinal());
