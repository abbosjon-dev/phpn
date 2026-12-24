<?php
// Stream filters, written in PHP: stream_filter_register(), stream_filter_append/prepend/remove(), php_user_filter and
// the bucket brigade functions, plus the built-in string.* and convert.* filters. Added to a program (module
// 'stream_filter' in src/Driver.php) when its source — or a package it uses — mentions them.
//
// Write filters run on every fwrite() (and when the stream is closed: $closing = true); read filters run once, on the
// unread rest of the stream in 8 KB pieces, before the first read after they are added (runtime/stdlib.c:
// stream_rarg()).

class php_user_filter
{
    public string $filtername = '';
    public mixed $params = '';
    /** @var resource|null */
    public $stream = null;

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        return PSFS_ERR_FATAL;
    }

    public function onCreate(): bool
    {
        return true;
    }

    public function onClose(): void
    {
    }
}

/** a bucket brigade: the $in / $out arguments of php_user_filter::filter() */
final class __PhpnBrigade
{
    /** @var list<object> */
    public array $buckets = [];
}

/** a bucket (PHP 8.3: an object with the properties bucket, data, datalen) */
final class __PhpnBucket
{
    public $bucket = null;

    public function __construct(public string $data = '', public int $datalen = 0)
    {
    }
}

function stream_bucket_make_writeable($brigade): ?object
{
    if (!$brigade instanceof __PhpnBrigade || !$brigade->buckets) {
        return null;
    }
    $b = array_shift($brigade->buckets);
    $b->datalen = strlen($b->data);
    return $b;
}

function stream_bucket_append($brigade, object $bucket): void
{
    $bucket->datalen = strlen($bucket->data);
    $brigade->buckets[] = $bucket;
}

function stream_bucket_prepend($brigade, object $bucket): void
{
    $bucket->datalen = strlen($bucket->data);
    array_unshift($brigade->buckets, $bucket);
}

function stream_bucket_new($stream, string $buffer): object
{
    return new __PhpnBucket($buffer, strlen($buffer));
}

final class __PhpnStreamFilters
{
    /** @var array<string, string> user filters: name (may end in ".*") => class */
    public static array $registry = [];
    /** @var array<int, array{r: list<array{0: int, 1: php_user_filter}>, w: list<array{0: int, 1: php_user_filter}>}> per stream id */
    public static array $chains = [];
    /** @var array<int, array{0: resource, 1: php_user_filter}> filter resource id => [stream, filter] */
    public static array $byRes = [];
    /** @var array<int, string> data a filter left buffered (PSFS_FEED_ME), per filter object */
    public static array $pending = [];

    public const BUILTIN = ['string.rot13', 'string.toupper', 'string.tolower', 'convert.base64-encode', 'convert.base64-decode',
        'convert.quoted-printable-encode', 'convert.quoted-printable-decode'];

    public static function create(string $name, mixed $params): ?php_user_filter
    {
        $lc = strtolower($name);
        $class = self::$registry[$lc] ?? null;
        if ($class === null) {
            // wildcards: "convert.*" matches "convert.foo", "a.b.*" matches "a.b.c"
            $parts = explode('.', $lc);
            while (count($parts) > 1 && $class === null) {
                array_pop($parts);
                $class = self::$registry[implode('.', $parts) . '.*'] ?? null;
            }
        }
        if ($class === null && in_array($lc, self::BUILTIN, true)) {
            $class = __PhpnBuiltinFilter::class;
        }
        if ($class === null) {
            return null;
        }
        $f = new $class();
        $f->filtername = $name;
        $f->params = $params;
        if ($f->onCreate() === false) {
            return null;
        }
        return $f;
    }

    /** runs $data through one filter; returns the output */
    public static function run(php_user_filter $f, string $data, bool $closing): string
    {
        $in = new __PhpnBrigade();
        if ($data !== '') {
            $in->buckets[] = new __PhpnBucket($data, strlen($data));
        }
        $out = new __PhpnBrigade();
        $consumed = 0;
        $r = $f->filter($in, $out, $consumed, $closing);
        if ($r === PSFS_ERR_FATAL) {
            __warn_caller('fwrite(): Unprocessed filter buffer remaining');
            return '';
        }
        $s = '';
        foreach ($out->buckets as $b) {
            $s .= $b->data;
        }
        return $s;
    }

    public static function runChain(array $chain, string $data, bool $closing): string
    {
        foreach ($chain as [, $f]) {
            $data = self::run($f, $data, $closing);
        }
        return $data;
    }

    /** installs (or removes) the runtime hooks for the stream's current chains */
    public static function sync($stream): void
    {
        $id = get_resource_id($stream);
        $c = self::$chains[$id] ?? ['r' => [], 'w' => []];
        $w = $c['w'] ? function ($s, string $data, bool $closing) use ($id): string {
            $out = self::runChain(self::$chains[$id]['w'] ?? [], $data, $closing);
            if ($closing) {
                foreach (self::$chains[$id]['w'] ?? [] as [, $f]) {
                    $f->onClose();
                }
                unset(self::$chains[$id]);
            }
            return $out;
        } : null;
        $r = $c['r'] ? function ($s) use ($id): void {
            // the unread rest goes through the chain in 8 KB pieces (PHP's buckets), so the memory used stays bounded
            $chain = self::$chains[$id]['r'] ?? [];
            self::$chains[$id]['r'] = []; // applied
            $tmp = fopen('php://temp', 'w+b');
            while (($piece = fread($s, 8192)) !== false && $piece !== '') {
                fwrite($tmp, self::runChain($chain, $piece, false));
            }
            fwrite($tmp, self::runChain($chain, '', true));
            __stream_replace($s, $tmp);
        } : null;
        __stream_filters($stream, $w, $r);
    }

    public static function add($stream, string $name, int $mode, mixed $params, bool $prepend, string $fn)
    {
        if (!is_resource($stream)) {
            throw new TypeError("$fn(): Argument #1 (\$stream) must be of type resource, " . get_debug_type($stream) . ' given');
        }
        if ($mode === 0) {
            $mode = __stream_rw($stream); // the read chain if the stream is readable, the write chain if writable
        }
        $id = get_resource_id($stream);
        $res = null;
        foreach (['r' => STREAM_FILTER_READ, 'w' => STREAM_FILTER_WRITE] as $k => $bit) {
            if (!($mode & $bit)) {
                continue;
            }
            $f = self::create($name, $params);
            if ($f === null) {
                __warn_caller("$fn(): Unable to create or locate filter \"$name\"");
                return false;
            }
            $f->stream = $stream;
            $res ??= __filter_resource();
            $entry = [get_resource_id($res), $f];
            self::$chains[$id][$k] ??= [];
            if ($prepend) {
                array_unshift(self::$chains[$id][$k], $entry);
            } else {
                self::$chains[$id][$k][] = $entry;
            }
            self::$byRes[get_resource_id($res)][] = [$stream, $f, $k];
        }
        self::$chains[$id]['r'] ??= [];
        self::$chains[$id]['w'] ??= [];
        self::sync($stream);
        return $res;
    }
}

/** string.rot13, string.toupper, string.tolower, convert.base64-encode/-decode, convert.quoted-printable-encode/-decode */
final class __PhpnBuiltinFilter extends php_user_filter
{
    private string $buf = '';

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        $data = '';
        while ($b = stream_bucket_make_writeable($in)) {
            $data .= $b->data;
            $consumed += $b->datalen;
        }
        $name = strtolower($this->filtername);
        if ($name === 'convert.base64-encode' || $name === 'convert.base64-decode') {
            // whole groups only (3 bytes in, 4 characters out) until the stream closes
            $data = $this->buf . $data;
            $group = $name === 'convert.base64-encode' ? 3 : 4;
            if ($name === 'convert.base64-decode') {
                $data = preg_replace('/\s+/', '', $data);
            }
            $n = $closing ? strlen($data) : strlen($data) - strlen($data) % $group;
            $this->buf = (string)substr($data, $n);
            $data = substr($data, 0, $n);
        }
        $res = match ($name) {
            'string.rot13' => str_rot13($data),
            'string.toupper' => strtoupper($data),
            'string.tolower' => strtolower($data),
            'convert.base64-encode' => base64_encode($data),
            'convert.base64-decode' => (string)base64_decode($data),
            'convert.quoted-printable-encode' => quoted_printable_encode($data),
            default => quoted_printable_decode($data),
        };
        if ($res !== '') {
            stream_bucket_append($out, stream_bucket_new($this->stream, $res));
        }
        return PSFS_PASS_ON;
    }
}

function stream_filter_register(string $filter_name, string $class): bool
{
    if ($filter_name === '') {
        throw new ValueError('stream_filter_register(): Argument #1 ($filter_name) must be a non-empty string');
    }
    if ($class === '') {
        throw new ValueError('stream_filter_register(): Argument #2 ($class) must be a non-empty string');
    }
    $lc = strtolower($filter_name);
    if (isset(__PhpnStreamFilters::$registry[$lc]) || in_array($lc, __PhpnStreamFilters::BUILTIN, true)) {
        return false;
    }
    __PhpnStreamFilters::$registry[$lc] = $class;
    return true;
}

function stream_get_filters(): array
{
    return array_merge(['string.rot13', 'string.toupper', 'string.tolower', 'convert.*'], array_keys(__PhpnStreamFilters::$registry));
}

function stream_filter_append($stream, string $filter_name, int $mode = 0, mixed $params = null)
{
    return __PhpnStreamFilters::add($stream, $filter_name, $mode, $params, false, 'stream_filter_append');
}

function stream_filter_prepend($stream, string $filter_name, int $mode = 0, mixed $params = null)
{
    return __PhpnStreamFilters::add($stream, $filter_name, $mode, $params, true, 'stream_filter_prepend');
}

function stream_filter_remove($stream_filter): bool
{
    if (!is_resource($stream_filter) || get_resource_type($stream_filter) !== 'stream filter') {
        throw new TypeError('stream_filter_remove(): Argument #1 ($stream_filter) must be of type resource, ' . get_debug_type($stream_filter) . ' given');
    }
    $rid = get_resource_id($stream_filter);
    $entries = __PhpnStreamFilters::$byRes[$rid] ?? null;
    if ($entries === null) {
        __warn_caller('stream_filter_remove(): Unable to flush filter, not removing');
        return false;
    }
    unset(__PhpnStreamFilters::$byRes[$rid]);
    foreach ($entries as [$stream, $f, $k]) {
        $id = get_resource_id($stream);
        $chain = __PhpnStreamFilters::$chains[$id][$k] ?? [];
        foreach ($chain as $i => [$fid]) {
            if ($fid === $rid) {
                if ($k === 'w' && is_resource($stream)) {
                    // flush what the filter holds back, through the filters after it
                    $rest = __PhpnStreamFilters::runChain(array_slice($chain, $i + 1), __PhpnStreamFilters::run($f, '', true), false);
                    array_splice($chain, $i, 1);
                    __PhpnStreamFilters::$chains[$id][$k] = $chain;
                    __PhpnStreamFilters::sync($stream);
                    if ($rest !== '') {
                        $saved = __PhpnStreamFilters::$chains[$id]['w'];
                        __PhpnStreamFilters::$chains[$id]['w'] = [];
                        __PhpnStreamFilters::sync($stream);
                        fwrite($stream, $rest);
                        __PhpnStreamFilters::$chains[$id]['w'] = $saved;
                        __PhpnStreamFilters::sync($stream);
                    }
                } else {
                    array_splice($chain, $i, 1);
                    __PhpnStreamFilters::$chains[$id][$k] = $chain;
                    if (is_resource($stream)) {
                        __PhpnStreamFilters::sync($stream);
                    }
                }
                $f->onClose();
                break;
            }
        }
    }
    return true;
}
