<?php
// Standard functions written in PHP (module 'std_extra' in src/Driver.php: linked only when the program calls one of
// them): count_chars(), str_shuffle(), convert_uuencode(), convert_uudecode(), preg_filter(),
// dir() and the Directory class, assert_options(). Each follows ext/standard (and ext/pcre) of PHP 8.6.

/** count_chars(): mode 0-2 an array byte => count, mode 3 the bytes used, mode 4 the bytes not used */
function count_chars(string $string, int $mode = 0): array|string
{
    if ($mode < 0 || $mode > 4) {
        throw new ValueError('count_chars(): Argument #2 ($mode) must be between 0 and 4 (inclusive)');
    }
    $counts = array_fill(0, 256, 0);
    foreach (count_chars_bytes($string) as $b => $n) {
        $counts[$b] = $n;
    }
    if ($mode === 0) {
        return $counts;
    }
    $out = $mode >= 3 ? '' : [];
    for ($b = 0; $b < 256; $b++) {
        $used = $counts[$b] > 0;
        if ($mode === 1 && $used || $mode === 2 && !$used) {
            $out[$b] = $counts[$b];
        } elseif ($mode === 3 && $used || $mode === 4 && !$used) {
            $out .= chr($b);
        }
    }
    return $out;
}

/** @internal the byte values of a string with their counts */
function count_chars_bytes(string $s): array
{
    $r = [];
    foreach (unpack('C*', $s) ?: [] as $b) {
        $r[$b] = ($r[$b] ?? 0) + 1;
    }
    return $r;
}

/** str_shuffle(): Fisher-Yates from the end with mt_rand(), as PHP's php_string_shuffle() */
function str_shuffle(string $string): string
{
    for ($n = strlen($string) - 1; $n > 0; $n--) {
        $j = mt_rand(0, $n);
        if ($j !== $n) {
            [$string[$n], $string[$j]] = [$string[$j], $string[$n]];
        }
    }
    return $string;
}

/** convert_uuencode(): ext/standard/uuencode.c php_uuencode() */
function convert_uuencode(string $string): string
{
    $enc = fn (int $c): string => $c ? chr(($c & 077) + 32) : '`';
    $byte = fn (int $i): int => $i < strlen($string) ? ord($string[$i]) : 0;
    $out = '';
    $s = 0;
    $e = strlen($string);
    $len = 45;
    while ($s + 3 < $e) {
        $ee = $s + $len;
        if ($ee > $e) {
            $ee = $e;
            $len = $ee - $s;
            if ($len % 3) {
                $ee = $s + intdiv($len, 3) * 3;
            }
        }
        $out .= $enc($len);
        while ($s < $ee) {
            $out .= $enc($byte($s) >> 2) . $enc((($byte($s) << 4) & 060) | (($byte($s + 1) >> 4) & 017))
                . $enc((($byte($s + 1) << 2) & 074) | (($byte($s + 2) >> 6) & 03)) . $enc($byte($s + 2) & 077);
            $s += 3;
        }
        if ($len === 45) {
            $out .= "\n";
        }
    }
    if ($s < $e) {
        if ($len === 45) {
            $out .= $enc($e - $s);
            $len = 0;
        }
        $out .= $enc($byte($s) >> 2) . $enc((($byte($s) << 4) & 060) | (($byte($s + 1) >> 4) & 017))
            . ($e - $s > 1 ? $enc((($byte($s + 1) << 2) & 074) | (($byte($s + 2) >> 6) & 03)) : '`')
            . ($e - $s > 2 ? $enc($byte($s + 2) & 077) : '`');
    }
    if ($len < 45) {
        $out .= "\n";
    }
    return $out . "`\n";
}

/** convert_uudecode(): ext/standard/uuencode.c php_uudecode(); false with PHP's warning for invalid input */
function convert_uudecode(string $string): string|false
{
    $r = convert_uudecode_raw($string);
    if ($r === null) {
        __warn_caller('convert_uudecode(): Argument #1 ($string) is not a valid uuencoded string');
        return false;
    }
    return $r;
}

/** @internal the decoded string, null when it is not valid */
function convert_uudecode_raw(string $string): ?string
{
    $dec = fn (int $i): int => (($i < strlen($string) ? ord($string[$i]) : 0) - 32) & 077;
    $n = strlen($string);
    if ($n === 0) {
        return null;
    }
    $out = '';
    $total = 0;
    $s = 0;
    while ($s < $n) {
        if (($len = $dec($s++)) === 0) {
            break;
        }
        if ($len > $n) {
            return null;
        }
        $total += $len;
        $ee = $s + ($len === 45 ? 60 : (int)floor($len * 1.33));
        if ($ee > $n) {
            return null;
        }
        while ($s < $ee) {
            if ($s + 4 > $n) {
                return null;
            }
            $out .= chr((($dec($s) << 2) | ($dec($s + 1) >> 4)) & 255) . chr((($dec($s + 1) << 4) | ($dec($s + 2) >> 2)) & 255)
                . chr((($dec($s + 2) << 6) | $dec($s + 3)) & 255);
            $s += 4;
        }
        if ($len < 45) {
            break;
        }
        $s++; // the newline
    }
    if ($total > strlen($out)) {
        $out .= chr((($dec($s) << 2) | ($dec($s + 1) >> 4)) & 255);
        if ($total > 1) {
            $out .= chr((($dec($s + 1) << 4) | ($dec($s + 2) >> 2)) & 255);
            if ($total > 2) {
                $out .= chr((($dec($s + 2) << 6) | $dec($s + 3)) & 255);
            }
        }
    }
    return substr($out, 0, $total);
}

/** preg_filter(): preg_replace() that returns only the subjects where a pattern matched */
function preg_filter(string|array $pattern, string|array $replacement, string|array $subject, int $limit = -1, &$count = null): string|array|null
{
    $count = 0;
    if (!is_array($subject)) {
        $r = preg_replace($pattern, $replacement, $subject, $limit, $n);
        $count = $n;
        return $n > 0 ? $r : null;
    }
    $out = [];
    foreach ($subject as $k => $s) {
        $r = preg_replace($pattern, $replacement, (string)$s, $limit, $n);
        $count += $n;
        if ($n > 0) {
            $out[$k] = $r;
        }
    }
    return $out;
}

/** dir(): a Directory object for opendir() */
function dir(string $directory, $context = null): Directory|false
{
    $h = $context === null ? @opendir($directory) : @opendir($directory, $context);
    if ($h === false) {
        $e = error_get_last();
        __warn_caller('dir(): ' . preg_replace('/^opendir\(\): /', '', (string)($e['message'] ?? 'Failed to open directory')));
        return false;
    }
    return Directory::__open($directory, $h);
}

final class Directory
{
    public readonly string $path;
    /** @var resource */
    public readonly mixed $handle;

    private static bool $opening = false;

    public function __construct()
    {
        if (!self::$opening) {
            throw new Error('Cannot directly construct Directory, use dir() instead');
        }
    }

    /** @internal dir() */
    public static function __open(string $path, $handle): Directory
    {
        self::$opening = true;
        $d = new Directory();
        self::$opening = false;
        $d->path = $path;
        $d->handle = $handle;
        return $d;
    }

    public function read(): string|false
    {
        $this->check('read');
        return readdir($this->handle);
    }

    public function rewind(): void
    {
        $this->check('rewind');
        rewinddir($this->handle);
    }

    public function close(): void
    {
        $this->check('close');
        closedir($this->handle);
    }

    private function check(string $m): void
    {
        if (!isset($this->handle)) {
            throw new Error('Unable to find my handle property');
        }
        if (!is_resource($this->handle)) {
            throw new TypeError("Directory::$m(): supplied resource is not a valid Directory resource");
        }
    }
}

/** assert_options(): the assert.* ini settings (deprecated since PHP 8.3) */
function assert_options(int $option, mixed $value = null): mixed
{
    $names = [1 => 'assert.active', 2 => 'assert.callback', 3 => 'assert.bail', 4 => 'assert.warning', 5 => 'assert.exception'];
    if (!isset($names[$option])) {
        throw new ValueError('assert_options(): Argument #1 ($option) must be an ASSERT_* constant');
    }
    $name = $names[$option];
    $old = ini_get($name);
    $ret = $option === 2 ? ($old === '' ? null : $old) : (int)$old;
    if (func_num_args() > 1) {
        if ($option === 2) {
            ini_set($name, is_string($value) ? $value : '');
        } else {
            ini_set($name, is_bool($value) ? ($value ? '1' : '0') : (string)$value);
        }
    }
    return $ret;
}
