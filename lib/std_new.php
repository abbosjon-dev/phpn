<?php
// Standard enums and functions of PHP 8.3-8.6 written in PHP (module 'std_new' in src/Driver.php: linked only when
// the program uses one of them). The C ones (array_first(), clamp(), fpow(), ...) are in runtime/stdlib.c.

/** PHP 8.4: the mode of round() */
enum RoundingMode
{
    case HalfAwayFromZero;
    case HalfTowardsZero;
    case HalfEven;
    case HalfOdd;
    case TowardsZero;
    case AwayFromZero;
    case NegativeInfinity;
    case PositiveInfinity;
}

/** PHP 8.6 */
enum SortDirection
{
    case Ascending;
    case Descending;
}

function __str_incdec_check(string $fn, string $string): void
{
    if ($string === '') {
        throw new ValueError("$fn(): Argument #1 (\$string) must not be empty");
    }
    if (strspn($string, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789') !== strlen($string)) {
        throw new ValueError("$fn(): Argument #1 (\$string) must be composed only of alphanumeric ASCII characters");
    }
}

/** PHP 8.3: "a" -> "b", "Az" -> "Ba", "zz" -> "aaa", "9" -> "10" (Perl-style string increment) */
function str_increment(string $string): string
{
    __str_incdec_check('str_increment', $string);
    $s = $string;
    $i = strlen($s) - 1;
    do {
        $c = $s[$i];
        if ($c !== 'z' && $c !== 'Z' && $c !== '9') {
            $s[$i] = chr(ord($c) + 1);
            return $s;
        }
        $s[$i] = $c === '9' ? '0' : chr(ord($c) - 25);
    } while ($i-- > 0);
    return ($s[0] === '0' ? '1' : $s[0]) . $s;
}

/** PHP 8.3: the reverse of str_increment(): "b" -> "a", "Ba" -> "Az", "aaa" -> "zz", "10" -> "9" */
function str_decrement(string $string): string
{
    __str_incdec_check('str_decrement', $string);
    if ($string[0] === '0') {
        throw new ValueError("str_decrement(): Argument #1 (\$string) \"$string\" is out of decrement range");
    }
    $s = $string;
    $i = strlen($s) - 1;
    $carry = false;
    do {
        $c = $s[$i];
        if ($c !== 'a' && $c !== 'A' && $c !== '0') {
            $s[$i] = chr(ord($c) - 1);
            $carry = false;
            break;
        }
        $carry = true;
        $s[$i] = $c === '0' ? '9' : chr(ord($c) + 25);
    } while ($i-- > 0);
    if ($carry || ($s[0] === '0' && strlen($s) > 1)) {
        if (strlen($s) === 1) {
            throw new ValueError("str_decrement(): Argument #1 (\$string) \"$string\" is out of decrement range");
        }
        return substr($s, 1);
    }
    return $s;
}

/** PHP 8.4: the headers of the last HTTP response of an http:// stream — phpn has no http:// stream wrapper: null */
function http_get_last_response_headers(): ?array
{
    return null;
}

function http_clear_last_response_headers(): void
{
}
