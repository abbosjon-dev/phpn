<?php
// User-space stream wrappers: stream_wrapper_register() / stream_wrapper_unregister() / stream_wrapper_restore() /
// stream_get_wrappers(), and the streams and directories they open. Added to a program (module 'stream_wrapper' in
// src/Driver.php) when its source mentions them.
//
// The file functions of the runtime (runtime/stdlib.c, misc.c, net.c, sys.c) hand a call to dispatch() when its path
// has a scheme served here (a registered wrapper, or a built-in one that was unregistered) or its stream is a
// user-space stream (__ustream_new()). The stream layer of PHP (main/streams/streams.c) is reproduced for those
// streams: the read buffer filled chunk_size (8192) bytes at a time, stream_eof() asked after each read, writes in
// chunk_size pieces, seeks inside the buffer, the stat cache of the stat functions, and PHP's diagnostics.

final class __PhpnUW
{
    /** @var list<string> the wrappers stream_get_wrappers() lists, in registration order */
    public static array $list = ['https', 'ftps', 'compress.zlib', 'php', 'file', 'glob', 'data', 'http', 'ftp', 'phar'];
    public const BUILTIN = ['https', 'ftps', 'compress.zlib', 'php', 'file', 'glob', 'data', 'http', 'ftp', 'phar'];
    /** @var array<string, array{0: string, 1: int}> registered user wrappers: scheme => [class, flags] */
    public static array $user = [];
    /** @var array<int, array> the state of each open user-space stream or directory, by resource id */
    public static array $st = [];
    /** @var array<string, array|false> stat cache: 'S' or 'L' . path => statbuf */
    public static array $statCache = [];
    /** the file function being run (for diagnostics) */
    public static string $fn = '';

    public static function sync(): void
    {
        $map = [];
        foreach (self::$user as $k => $_) {
            $map[$k] = 1;
        }
        foreach (self::BUILTIN as $b) {
            if (!isset($map[$b]) && !in_array($b, self::$list, true)) {
                $map[$b] = 0;
            }
        }
        __ustream_setup('__PhpnUW::dispatch', $map); // a string callable: no closure object takes an object id
    }

    public static function warn(string $msg, int $level = E_WARNING): void
    {
        __ustream_warn($level, self::$fn . "(): $msg");
    }

    public static function scheme(string $path): string
    {
        if (preg_match('/^([a-zA-Z0-9+.\-]{2,}):\/\//', $path, $m)) {
            return strtolower($m[1]);
        }
        if (strncasecmp($path, 'data:', 5) === 0) {
            return 'data';
        }
        return 'file';
    }

    public static function has(object $o, string $m): bool
    {
        return method_exists($o, $m) || method_exists($o, '__call');
    }

    /** the wrapper class for a path, or null with PHP's diagnostics (a built-in wrapper that was unregistered) */
    public static function wrapperOf(string $path, string $what = 'stream'): ?string
    {
        $scheme = self::scheme($path);
        if (isset(self::$user[$scheme])) {
            return self::$user[$scheme][0];
        }
        if ($scheme === 'file') {
            self::warn('file:// wrapper is disabled in the server configuration');
        } else {
            self::warn("Unable to find the wrapper \"$scheme\" - did you forget to enable it when you configured PHP?");
        }
        if ($what !== '') {
            self::warn("Failed to open $what: no suitable wrapper could be found");
        }
        return null;
    }

    /** an instance of the wrapper class with its context, as PHP makes one for each operation */
    public static function make(string $cls, mixed $ctx): object
    {
        $o = __new_without_ctor($cls); // PHP sets the context before the constructor runs
        if (property_exists($o, 'context')) {
            $o->context = $ctx;
        } else {
            @$o->context = $ctx;
        }
        if (method_exists($o, '__construct')) {
            $o->__construct();
        }
        return $o;
    }

    public static function &state(mixed $res): array
    {
        $id = get_resource_id($res);
        if (!isset(self::$st[$id])) {
            throw new TypeError(self::$fn . '(): Argument #1 ($stream) must be an open stream resource');
        }
        return self::$st[$id];
    }

    // ---------------------------------------------------------------- opening

    public static function open(string $path, string $mode, int $options, mixed $ctx): mixed
    {
        $cls = self::wrapperOf($path);
        if ($cls === null) {
            return false;
        }
        $ctx ??= stream_context_get_default();
        $o = self::make($cls, $ctx);
        if (!self::has($o, 'stream_open')) {
            self::warn("Failed to open stream: \"$cls::stream_open\" is not implemented");
            return false;
        }
        $opened = null;
        if (!$o->stream_open($path, $mode, $options, $opened)) {
            self::warn("Failed to open stream: \"$cls::stream_open\" call failed");
            return false;
        }
        $res = __ustream_new($mode, false);
        self::$st[get_resource_id($res)] = ['o' => $o, 'cls' => $cls, 'path' => $path, 'mode' => $mode, 'buf' => '',
            'rp' => 0, 'wp' => 0, 'bl' => 0, 'pos' => 0, 'chunk' => 8192, 'eof' => false, 'nobuf' => false,
            'noseek' => false, 'written' => false, 'dir' => false, 'res' => $res];
        $s = &self::$st[get_resource_id($res)];
        if (str_contains($mode, 'a')) { // opened for append: the position is where the wrapper says it is
            $p = 0;
            if (self::opseek($s, 0, SEEK_CUR, $p) === 0) {
                $s['pos'] = $p;
            }
        }
        return $res;
    }

    public static function opendir(string $path, mixed $ctx): mixed
    {
        $cls = self::wrapperOf($path, 'directory');
        if ($cls === null) {
            return false;
        }
        $o = self::make($cls, $ctx ?? stream_context_get_default());
        if (!self::has($o, 'dir_opendir')) {
            self::warn("Failed to open directory: \"$cls::dir_opendir\" is not implemented");
            return false;
        }
        if (!$o->dir_opendir($path, 0)) {
            self::warn("Failed to open directory: \"$cls::dir_opendir\" call failed");
            return false;
        }
        $res = __ustream_new('r', true);
        self::$st[get_resource_id($res)] = ['o' => $o, 'cls' => $cls, 'path' => $path, 'mode' => 'r', 'dir' => true, 'res' => $res,
            'buf' => '', 'rp' => 0, 'wp' => 0, 'bl' => 0, 'pos' => 0, 'chunk' => 8192, 'eof' => false, 'nobuf' => false,
            'noseek' => false, 'written' => false];
        return $res;
    }

    // ---------------------------------------------------------------- the wrapper's stream methods

    /** stream_read($n) and stream_eof(): the data, or false (-1) */
    public static function opread(array &$s, int $n): string|false
    {
        $o = $s['o'];
        if (!self::has($o, 'stream_read')) {
            self::warn("{$s['cls']}::stream_read is not implemented!");
            return false;
        }
        $r = $o->stream_read($n);
        if ($r === false) {
            return false;
        }
        $r = (string)$r;
        if (strlen($r) > $n) {
            self::warn("{$s['cls']}::stream_read - read " . (strlen($r) - $n) . " bytes more data than requested (" . strlen($r)
                . " read, $n max) - excess data will be lost");
            $r = substr($r, 0, $n);
        }
        if (!self::has($o, 'stream_eof')) {
            self::warn("{$s['cls']}::stream_eof is not implemented! Assuming EOF");
            $s['eof'] = true;
            return false;
        }
        if ($o->stream_eof()) {
            $s['eof'] = true;
        }
        return $r;
    }

    /** stream_seek() and stream_tell(): 0 (and the new position in $newpos) or -1 */
    public static function opseek(array &$s, int $offset, int $whence, ?int &$newpos = null): int
    {
        $o = $s['o'];
        if (!self::has($o, 'stream_seek')) {
            $s['noseek'] = true;
            return -1;
        }
        if (!$o->stream_seek($offset, $whence)) {
            return -1;
        }
        if (!self::has($o, 'stream_tell')) {
            self::warn("{$s['cls']}::stream_tell is not implemented!");
            return -1;
        }
        $t = $o->stream_tell();
        if (!is_int($t)) {
            return -1;
        }
        $newpos = $t;
        $s['pos'] = $t;
        return 0;
    }

    public static function opstat(array &$s): array|false
    {
        $o = $s['o'];
        if (!self::has($o, 'stream_stat')) {
            self::warn("{$s['cls']}::stream_stat is not implemented!");
            return false;
        }
        $r = $o->stream_stat();
        return is_array($r) ? self::statbuf($r) : false;
    }

    /** stream_set_option(): true (PHP_STREAM_OPTION_RETURN_OK) or false */
    public static function opoption(array &$s, int $option, int $value, ?int $param): bool
    {
        $o = $s['o'];
        if (!self::has($o, 'stream_set_option')) {
            self::warn("{$s['cls']}::stream_set_option is not implemented!");
            return false;
        }
        return (bool)$o->stream_set_option($option, $value, $param);
    }

    /** liveness check of feof(): the stream ended */
    public static function opeof(array &$s): bool
    {
        $o = $s['o'];
        if (!self::has($o, 'stream_eof')) {
            self::warn("{$s['cls']}::stream_eof is not implemented! Assuming EOF");
            return true;
        }
        $r = $o->stream_eof();
        if (is_bool($r)) {
            return $r;
        }
        self::warn("{$s['cls']}::stream_eof value must be of type bool, " . get_debug_type($r) . ' given');
        return true;
    }

    public static function opflush(array &$s): bool
    {
        $s['written'] = false;
        $o = $s['o'];
        if (!self::has($o, 'stream_flush')) {
            return false;
        }
        return (bool)$o->stream_flush();
    }

    // ---------------------------------------------------------------- PHP's stream layer

    public static function take(array &$s, int $n): string
    {
        $t = substr($s['buf'], 0, $n);
        $s['buf'] = (string)substr($s['buf'], strlen($t));
        $s['rp'] += strlen($t);
        return $t;
    }

    public static function fill(array &$s, int $size): bool
    {
        if ($s['wp'] - $s['rp'] < $size) {
            if ($s['bl'] > 0 && $s['bl'] - $s['wp'] < $s['chunk']) {
                $s['wp'] -= $s['rp'];
                $s['rp'] = 0;
            }
            if ($s['bl'] - $s['wp'] < $s['chunk']) {
                $s['bl'] += $s['chunk'];
            }
            $r = self::opread($s, $s['bl'] - $s['wp']);
            if ($r === false) {
                return false;
            }
            $s['buf'] .= $r;
            $s['wp'] += strlen($r);
        }
        return true;
    }

    /** php_stream_read(): what the buffer has, else one read of the wrapper */
    public static function read(array &$s, int $size): string|false
    {
        $out = '';
        while ($size > 0) {
            if ($s['wp'] > $s['rp']) {
                $t = self::take($s, $size);
                $size -= strlen($t);
                $out .= $t;
            }
            if ($size === 0) {
                break;
            }
            if ($s['nobuf'] || $s['chunk'] === 1) {
                $t = self::opread($s, $size);
                if ($t === false) {
                    if ($out === '') {
                        return false;
                    }
                    break;
                }
            } else {
                if (!self::fill($s, $size)) {
                    if ($out === '') {
                        return false;
                    }
                    break;
                }
                $t = self::take($s, $size);
            }
            if ($t !== '') {
                $out .= $t;
                $size -= strlen($t);
            }
            break;
        }
        $s['pos'] += strlen($out);
        return $out;
    }

    /** php_stream_get_line(): a line (with its "\n"), at most $maxlen - 1 bytes; null at the end */
    public static function line(array &$s, ?int $maxlen): ?string
    {
        $out = '';
        for (;;) {
            $avail = $s['wp'] - $s['rp'];
            if ($avail > 0) {
                $p = strpos($s['buf'], "\n");
                $done = $p !== false;
                $n = $done ? $p + 1 : $avail;
                if ($maxlen !== null && $n >= $maxlen - 1) {
                    $n = $maxlen - 1;
                    $done = true;
                }
                $out .= self::take($s, $n);
                $s['pos'] += $n;
                if ($done) {
                    break;
                }
            } elseif ($s['eof']) {
                break;
            } else {
                self::fill($s, $maxlen === null ? $s['chunk'] : min($maxlen - 1, $s['chunk']));
                if ($s['wp'] - $s['rp'] === 0) {
                    break;
                }
            }
        }
        return $out === '' ? null : $out;
    }

    public static function eof(array &$s): bool
    {
        if ($s['wp'] - $s['rp'] > 0) {
            return false;
        }
        if (!$s['eof'] && self::opeof($s)) {
            $s['eof'] = true;
        }
        return $s['eof'];
    }

    /** php_stream_write(): in chunk_size pieces; the bytes written or -1 */
    public static function write(array &$s, string $data): int
    {
        if ($data === '') {
            return 0;
        }
        if (!$s['noseek'] && $s['rp'] !== $s['wp']) {
            $s['rp'] = $s['wp'] = 0;
            $s['buf'] = '';
            self::opseek($s, $s['pos'], SEEK_SET);
        }
        $o = $s['o'];
        $did = 0;
        $len = strlen($data);
        $ret = 0;
        while ($did < $len) {
            $piece = substr($data, $did, $s['chunk']);
            $count = strlen($piece);
            if (!self::has($o, 'stream_write')) {
                self::warn("{$s['cls']}::stream_write is not implemented!");
                $w = -1;
            } else {
                $r = $o->stream_write($piece);
                $w = $r === false ? -1 : (int)$r;
                if ($w > $count) {
                    self::warn("{$s['cls']}::stream_write wrote " . ($w - $count) . " bytes more data than requested ($w written, $count max)");
                    $w = $count;
                }
            }
            if ($w <= 0) {
                $ret = $did === 0 ? $w : $did;
                break;
            }
            $did += $w;
            $s['pos'] += $w;
            $ret = $did;
        }
        if ($ret !== 0) {
            $s['written'] = true;
        }
        return $ret;
    }

    /** php_stream_seek(): 0 or -1 */
    public static function seek(array &$s, int $offset, int $whence): int
    {
        if (!$s['nobuf']) {
            if ($whence === SEEK_CUR && $offset > 0 && $offset <= $s['wp'] - $s['rp']) {
                self::take($s, $offset);
                $s['pos'] += $offset;
                $s['eof'] = false;
                return 0;
            }
            if ($whence === SEEK_SET && $offset > $s['pos'] && $offset <= $s['pos'] + $s['wp'] - $s['rp']) {
                self::take($s, $offset - $s['pos']);
                $s['pos'] = $offset;
                $s['eof'] = false;
                return 0;
            }
        }
        if (!$s['noseek']) {
            if ($whence === SEEK_CUR) {
                $offset = $s['pos'] + $offset;
                $whence = SEEK_SET;
            } elseif ($whence === SEEK_SET && $offset < 0) {
                return -1;
            }
            $ret = self::opseek($s, $offset, $whence);
            if (!$s['noseek'] || $ret === 0) {
                if ($ret === 0) {
                    $s['eof'] = false;
                }
                $s['rp'] = $s['wp'] = 0;
                $s['buf'] = '';
                return $ret;
            }
        }
        if ($whence === SEEK_CUR && $offset >= 0) {
            while ($offset > 0) {
                $r = self::read($s, min($offset, 1024));
                if ($r === false || $r === '') {
                    return -1;
                }
                $offset -= strlen($r);
            }
            $s['eof'] = false;
            return 0;
        }
        self::warn('Stream does not support seeking');
        return -1;
    }

    /** _php_stream_copy_to_mem() */
    public static function toMem(array &$s, int $maxlen): string
    {
        if ($maxlen === 0) {
            return '';
        }
        $out = '';
        if ($maxlen > 0 && $maxlen < 4 * 8192) {
            while (strlen($out) < $maxlen && !self::eof($s)) {
                $r = self::read($s, $maxlen - strlen($out));
                if ($r === false || $r === '') {
                    break;
                }
                $out .= $r;
            }
            return $out;
        }
        $st = self::opstat($s);
        $buflen = $st !== false && $st['size'] > 0 ? max($st['size'] - $s['pos'], 0) + 8192 : 8192;
        if ($maxlen > 0 && $buflen > $maxlen) {
            $buflen = $maxlen;
        }
        while (($r = self::read($s, $buflen - strlen($out))) !== false && $r !== '') {
            $out .= $r;
            if (strlen($out) + 2048 >= $buflen) {
                if ($maxlen === strlen($out)) {
                    break;
                }
                $buflen = $maxlen > 0 && $buflen + 8192 > $maxlen ? $maxlen : $buflen + 8192;
            }
        }
        return $out;
    }

    public static function close(mixed $res): bool
    {
        $id = get_resource_id($res);
        $s = &self::$st[$id];
        $ok = true;
        if ($s['dir']) {
            if (method_exists($s['o'], 'dir_closedir') || method_exists($s['o'], '__call')) {
                $s['o']->dir_closedir();
            }
        } else {
            if ($s['written']) {
                $ok = self::opflush($s); // PHP 8.6: a failed flush makes fclose() and file_put_contents() fail
            }
            if (self::has($s['o'], 'stream_close')) {
                $s['o']->stream_close();
            }
        }
        unset(self::$st[$id]);
        __ustream_closed($res);
        return $ok;
    }

    // ---------------------------------------------------------------- stat

    public const STAT_KEYS = ['dev', 'ino', 'mode', 'nlink', 'uid', 'gid', 'rdev', 'size', 'atime', 'mtime', 'ctime', 'blksize', 'blocks'];

    public static function statbuf(array $a): array
    {
        $b = [];
        foreach (self::STAT_KEYS as $k) {
            $b[$k] = isset($a[$k]) ? (int)$a[$k] : 0;
        }
        return $b;
    }

    public static function statArray(array $b): array
    {
        $r = array_values($b);
        foreach ($b as $k => $v) {
            $r[$k] = $v;
        }
        return $r;
    }

    /** url_stat() through the stat cache; false when it failed */
    public static function urlStat(string $path, int $flags): array|false
    {
        $key = (($flags & STREAM_URL_STAT_LINK) ? 'L' : 'S') . $path;
        if (array_key_exists($key, self::$statCache)) {
            return self::$statCache[$key];
        }
        $cls = self::wrapperOf($path, '');
        if ($cls === null) {
            return false;
        }
        $o = self::make($cls, null);
        if (!self::has($o, 'url_stat')) {
            self::warn("$cls::url_stat is not implemented!");
            return false;
        }
        $r = $o->url_stat($path, $flags);
        if (!is_array($r)) {
            return false;
        }
        $b = self::statbuf($r);
        self::$statCache = [];
        if ($flags & STREAM_URL_STAT_LINK) {
            self::$statCache['L' . $path] = $b;
        }
        if (!($flags & STREAM_URL_STAT_LINK) || ($b['mode'] & 0170000) !== 0120000) {
            self::$statCache['S' . $path] = $b;
        }
        return $b;
    }

    public static function statFn(string $fn, string $path): mixed
    {
        if ($path === '') {
            return false;
        }
        $link = in_array($fn, ['filetype', 'is_link', 'lstat'], true);
        $exists = in_array($fn, ['file_exists', 'is_writable', 'is_readable', 'is_executable', 'is_file', 'is_dir', 'is_link'], true);
        $b = self::urlStat($path, ($link ? STREAM_URL_STAT_LINK : 0) | ($exists ? STREAM_URL_STAT_QUIET : 0));
        if ($b === false) {
            if (!$exists) {
                self::warn(($link ? 'L' : '') . "stat failed for $path");
            }
            return false;
        }
        $mode = $b['mode'];
        $type = $mode & 0170000;
        [$r, $w, $x] = [04, 02, 01];
        if ($b['uid'] === getmyuid()) {
            [$r, $w, $x] = [0400, 0200, 0100];
        } elseif ($b['gid'] === getmygid()) {
            [$r, $w, $x] = [040, 020, 010];
        }
        return match ($fn) {
            'stat', 'lstat' => self::statArray($b),
            'fileperms' => $mode,
            'fileinode' => $b['ino'],
            'filesize' => $b['size'],
            'fileowner' => $b['uid'],
            'filegroup' => $b['gid'],
            'fileatime' => $b['atime'],
            'filemtime' => $b['mtime'],
            'filectime' => $b['ctime'],
            'filetype' => match ($type) {
                0120000 => 'link', 0010000 => 'fifo', 0020000 => 'char', 0040000 => 'dir', 0060000 => 'block',
                0100000 => 'file', 0140000 => 'socket', default => 'unknown',
            },
            'is_writable' => ($mode & $w) !== 0,
            'is_readable' => ($mode & $r) !== 0,
            'is_executable' => ($mode & $x) !== 0,
            'is_file' => $type === 0100000,
            'is_dir' => $type === 0040000,
            'is_link' => $type === 0120000,
            default => true, // file_exists
        };
    }

    // ---------------------------------------------------------------- path operations without a stream

    /** unlink, rename, mkdir, rmdir, stream_metadata: the wrapper's method, true only for a true result */
    public static function pathOp(string $path, string $method, array $args, mixed $ctx): bool
    {
        $cls = self::wrapperOf($path, '');
        if ($cls === null) {
            return false;
        }
        $o = self::make($cls, $ctx ?? stream_context_get_default());
        if (!self::has($o, $method)) {
            self::warn("$cls::$method is not implemented!");
            return false;
        }
        return $o->$method(...$args) === true;
    }

    public static function metadata(string $path, int $option, mixed $value): bool
    {
        self::$statCache = [];
        return self::pathOp($path, 'stream_metadata', [$path, $option, $value], null);
    }

    // ---------------------------------------------------------------- the file functions

    public static function dispatch(string $fn, array $a): mixed
    {
        $saved = self::$fn;
        self::$fn = $fn;
        try {
            return self::run($fn, $a);
        } finally {
            self::$fn = $saved;
        }
    }

    private static function run(string $fn, array $a): mixed
    {
        switch ($fn) {
            case 'fopen':
                return self::open((string)$a[0], (string)$a[1], 0, $a[3] ?? null);
            case 'file_get_contents':
                $offset = (int)($a[3] ?? 0);
                $length = $a[4] ?? null;
                if ($length !== null && $length < 0) {
                    throw new ValueError('file_get_contents(): Argument #5 ($length) must be greater than or equal to 0');
                }
                $res = self::open((string)$a[0], 'rb', 0, $a[2] ?? null);
                if ($res === false) {
                    return false;
                }
                $s = &self::state($res);
                if ($offset !== 0 && self::seek($s, $offset, $offset > 0 ? SEEK_SET : SEEK_END) < 0) {
                    self::warn("Failed to seek to position $offset in the stream");
                    self::close($res);
                    return false;
                }
                $out = self::toMem($s, $length === null ? -1 : (int)$length);
                self::close($res);
                return $out;
            case 'file_put_contents':
                $flags = (int)($a[2] ?? 0);
                $data = $a[1];
                if (is_resource($data)) {
                    $data = (string)stream_get_contents($data);
                } elseif (is_array($data)) {
                    $data = implode('', array_map('strval', $data));
                } else {
                    $data = (string)$data;
                }
                $res = self::open((string)$a[0], ($flags & FILE_APPEND) ? 'ab' : 'wb', 0, $a[3] ?? null);
                if ($res === false) {
                    return false;
                }
                $s = &self::state($res);
                $n = self::write($s, $data);
                $closed = self::close($res);
                if ($n !== strlen($data)) {
                    if ($data !== '') {
                        self::warn('Only ' . max($n, 0) . ' of ' . strlen($data) . ' bytes written, possibly out of free disk space');
                    }
                    return false;
                }
                return $closed ? $n : false;
            case 'unlink':
                self::$statCache = [];
                return self::pathOp((string)$a[0], 'unlink', [(string)$a[0]], $a[1] ?? null);
            case 'rename':
                if (self::scheme((string)$a[0]) !== self::scheme((string)$a[1])) {
                    self::warn('Cannot rename a file across wrapper types');
                    return false;
                }
                self::$statCache = [];
                return self::pathOp((string)$a[0], 'rename', [(string)$a[0], (string)$a[1]], $a[2] ?? null);
            case 'mkdir':
                return self::pathOp((string)$a[0], 'mkdir', [(string)$a[0], (int)($a[1] ?? 0777),
                    (($a[2] ?? false) ? STREAM_MKDIR_RECURSIVE : 0) | STREAM_REPORT_ERRORS], $a[3] ?? null);
            case 'rmdir':
                return self::pathOp((string)$a[0], 'rmdir', [(string)$a[0], STREAM_REPORT_ERRORS], $a[1] ?? null);
            case 'touch':
                $t = [];
                if (($a[1] ?? null) !== null || ($a[2] ?? null) !== null) {
                    $m = $a[1] ?? time();
                    $t = [(int)$m, (int)($a[2] ?? $m)];
                }
                return self::metadata((string)$a[0], STREAM_META_TOUCH, $t);
            case 'chmod':
                return self::metadata((string)$a[0], STREAM_META_ACCESS, (int)$a[1]);
            case 'chown':
            case 'lchown':
                return self::metadata((string)$a[0], is_string($a[1]) ? STREAM_META_OWNER_NAME : STREAM_META_OWNER, $a[1]);
            case 'chgrp':
                return self::metadata((string)$a[0], is_string($a[1]) ? STREAM_META_GROUP_NAME : STREAM_META_GROUP, $a[1]);
            case 'clearstatcache':
                self::$statCache = [];
                return null;
            case 'opendir':
                return self::opendir((string)$a[0], $a[1] ?? null);
            case 'scandir':
                $order = (int)($a[1] ?? SCANDIR_SORT_ASCENDING);
                $d = self::opendir((string)$a[0], $a[2] ?? null);
                if ($d === false) {
                    self::warn('(errno 0): Success');
                    return false;
                }
                $names = [];
                while (($n = self::run('readdir', [$d])) !== false) {
                    $names[] = $n;
                }
                self::close($d);
                if ($order === SCANDIR_SORT_ASCENDING) {
                    sort($names, SORT_STRING);
                } elseif ($order === SCANDIR_SORT_DESCENDING) {
                    rsort($names, SORT_STRING);
                }
                return $names;
            case 'readdir':
                $s = &self::state($a[0]);
                if (!self::has($s['o'], 'dir_readdir')) {
                    self::warn("{$s['cls']}::dir_readdir is not implemented!");
                    return false;
                }
                $r = $s['o']->dir_readdir();
                return is_bool($r) ? false : (string)$r;
            case 'rewinddir':
                $s = &self::state($a[0]);
                if (self::has($s['o'], 'dir_rewinddir')) {
                    $s['o']->dir_rewinddir();
                }
                return null;
            case 'closedir':
                self::state($a[0]);
                self::close($a[0]);
                return null;
            case 'copy':
                return self::copy((string)$a[0], (string)$a[1], $a[2] ?? null);
            case 'stat': case 'lstat': case 'file_exists': case 'is_file': case 'is_dir': case 'is_link': case 'is_readable':
            case 'is_writable': case 'is_executable': case 'filesize': case 'filemtime': case 'fileatime': case 'filectime':
            case 'fileperms': case 'fileinode': case 'fileowner': case 'filegroup': case 'filetype':
                return self::statFn($fn, (string)$a[0]);
        }
        // the functions on an open stream
        $res = $a[0];
        $s = &self::state($res);
        switch ($fn) {
            case 'fclose':
                return self::close($res);
            case 'fread':
                $n = (int)$a[1];
                if ($n <= 0) {
                    throw new ValueError('fread(): Argument #2 ($length) must be greater than 0');
                }
                return self::read($s, $n);
            case 'fgets':
                $len = $a[1] ?? null;
                if ($len !== null && $len <= 0) {
                    throw new ValueError('fgets(): Argument #2 ($length) must be greater than 0');
                }
                return self::line($s, $len === null ? null : (int)$len) ?? false;
            case 'fgetc':
                $c = self::read($s, 1);
                return $c === false || $c === '' ? false : $c;
            case 'feof':
                return self::eof($s);
            case 'fwrite':
                $data = (string)$a[1];
                if (($a[2] ?? null) !== null) {
                    $data = $a[2] <= 0 ? '' : substr($data, 0, (int)$a[2]);
                }
                if ($data === '') {
                    return 0;
                }
                $n = self::write($s, $data);
                return $n < 0 ? false : $n;
            case 'fflush':
                return self::opflush($s);
            case 'fseek':
                return self::seek($s, (int)$a[1], (int)($a[2] ?? SEEK_SET));
            case 'rewind':
                return self::seek($s, 0, SEEK_SET) === 0;
            case 'ftell':
                return $s['pos'];
            case 'fstat':
                $b = self::opstat($s);
                return $b === false ? false : self::statArray($b);
            case 'ftruncate':
                if ((int)$a[1] < 0) {
                    throw new ValueError('ftruncate(): Argument #2 ($size) must be greater than or equal to 0');
                }
                if (!method_exists($s['o'], 'stream_truncate') && !method_exists($s['o'], '__call')) {
                    self::warn("Can't truncate this stream!");
                    return false;
                }
                $r = $s['o']->stream_truncate((int)$a[1]);
                if (is_bool($r)) {
                    return $r;
                }
                self::warn("{$s['cls']}::stream_truncate value must be of type bool, " . get_debug_type($r) . ' given');
                return false;
            case 'flock':
                $op = (int)$a[1];
                if (($op & 3) === 0) {
                    throw new ValueError('flock(): Argument #2 ($operation) must be one of LOCK_SH, LOCK_EX, or LOCK_UN');
                }
                if (!self::has($s['o'], 'stream_lock')) {
                    self::warn("{$s['cls']}::stream_lock is not implemented!");
                    return false;
                }
                return $s['o']->stream_lock($op) === true;
            case 'stream_supports_lock':
                if (!self::has($s['o'], 'stream_lock')) {
                    return true;
                }
                return $s['o']->stream_lock(0) === true;
            case 'stream_set_blocking':
                return self::opoption($s, STREAM_OPTION_BLOCKING, (int)(bool)$a[1], null);
            case 'stream_set_timeout':
                return self::opoption($s, STREAM_OPTION_READ_TIMEOUT, (int)$a[1], (int)($a[2] ?? 0));
            case 'stream_set_write_buffer':
            case 'stream_set_read_buffer':
                $size = (int)$a[1];
                $opt = $fn === 'stream_set_write_buffer' ? STREAM_OPTION_WRITE_BUFFER : STREAM_OPTION_READ_BUFFER;
                $ok = $size === 0 ? self::opoption($s, $opt, STREAM_BUFFER_NONE, 8192) : self::opoption($s, $opt, STREAM_BUFFER_FULL, $size);
                return $ok ? 0 : -1;
            case 'stream_set_chunk_size':
                $size = (int)$a[1];
                if ($size <= 0) {
                    throw new ValueError('stream_set_chunk_size(): Argument #2 ($size) must be greater than 0');
                }
                $old = $s['chunk'];
                $s['chunk'] = $size;
                return $old;
            case 'stream_get_meta_data':
                return ['timed_out' => false, 'blocked' => true, 'eof' => $s['eof'], 'wrapper_data' => $s['o'],
                    'wrapper_type' => 'user-space', 'stream_type' => $s['dir'] ? 'dir' : 'user-space', 'mode' => $s['mode'],
                    'unread_bytes' => $s['wp'] - $s['rp'], 'seekable' => !$s['noseek'], 'uri' => $s['path']];
            case 'stream_get_contents':
                $length = $a[1] ?? null;
                $offset = (int)($a[2] ?? -1);
                if ($length !== null && $length < -1) {
                    throw new ValueError('stream_get_contents(): Argument #2 ($length) must be greater than or equal to -1');
                }
                if ($offset >= 0) {
                    $ret = 0;
                    if ($offset > $s['pos']) {
                        $ret = self::seek($s, $offset - $s['pos'], SEEK_CUR);
                    } elseif ($offset < $s['pos']) {
                        $ret = self::seek($s, $offset, SEEK_SET);
                    }
                    if ($ret !== 0) {
                        self::warn("Failed to seek to position $offset in the stream");
                        return false;
                    }
                }
                return self::toMem($s, $length === null ? -1 : (int)$length);
            case 'stream_get_line':
                $max = (int)$a[1];
                $end = (string)($a[2] ?? '');
                $max = $max <= 0 ? 8192 : $max;
                $out = '';
                while (strlen($out) < $max) {
                    if ($end !== '' && ($p = strpos($out, $end)) !== false) {
                        // give back what follows the delimiter
                        $rest = substr($out, $p + strlen($end));
                        $s['buf'] = $rest . $s['buf'];
                        $s['rp'] -= strlen($rest);
                        $s['pos'] -= strlen($rest);
                        return substr($out, 0, $p);
                    }
                    $r = self::read($s, $max - strlen($out));
                    if ($r === false || $r === '') {
                        break;
                    }
                    $out .= $r;
                }
                if ($end !== '' && ($p = strpos($out, $end)) !== false) {
                    $rest = substr($out, $p + strlen($end));
                    $s['buf'] = $rest . $s['buf'];
                    $s['rp'] -= strlen($rest);
                    $s['pos'] -= strlen($rest);
                    return substr($out, 0, $p);
                }
                return $out === '' ? false : $out;
            case 'fpassthru':
                $n = 0;
                while (($r = self::read($s, 8192)) !== false && $r !== '') {
                    echo $r;
                    $n += strlen($r);
                }
                return $n;
            case 'stream_copy_to_stream':
                return self::copyStreams($a[0], $a[1], $a[2] ?? null, (int)($a[3] ?? 0));
            case 'stream_isatty':
                return false;
            case 'stream_is_local':
                $flags = self::$user[self::scheme($s['path'])][1] ?? 0;
                return ($flags & STREAM_IS_URL) === 0;
            case 'fsync':
            case 'fdatasync':
                self::warn("Can't fsync this stream!");
                return false;
        }
        throw new Error("$fn() is not supported on a user-space stream");
    }

    public static function copyStreams(mixed $from, mixed $to, ?int $length, int $offset): int|false
    {
        if ($offset > 0 && fseek($from, $offset, SEEK_SET) < 0) {
            self::warn("Failed to seek to position $offset in the stream");
            return false;
        }
        $n = 0;
        while ($length === null || $length < 0 || $n < $length) {
            $want = $length === null || $length < 0 ? 8192 : min(8192, $length - $n);
            $r = fread($from, $want);
            if ($r === false || $r === '') {
                break;
            }
            $w = fwrite($to, $r);
            if ($w === false) {
                return false;
            }
            $n += $w;
            if ($w < strlen($r)) {
                break;
            }
        }
        return $n;
    }

    public static function copy(string $from, string $to, mixed $ctx): bool
    {
        if (self::scheme($from) !== 'file' || isset(self::$user['file'])) {
            $b = self::urlStat($from, 0);
            if ($b !== false && ($b['mode'] & 0170000) === 0040000) {
                self::warn('The first argument to copy() function cannot be a directory');
                return false;
            }
        }
        $in = fopen($from, 'rb', false, $ctx);
        if ($in === false) {
            return false;
        }
        $out = fopen($to, 'wb', false, $ctx);
        if ($out === false) {
            fclose($in);
            return false;
        }
        $ok = self::copyStreams($in, $out, null, 0) !== false;
        fclose($in);
        return fclose($out) && $ok;
    }
}

function stream_wrapper_register(string $protocol, string $class, int $flags = 0): bool
{
    if (!class_exists($class) && !interface_exists($class) && !trait_exists($class)) {
        throw new TypeError("stream_wrapper_register(): Argument #2 (\$class) must be a valid class name, \"$class\" given");
    }
    if ((__class_flags($class) & 27) !== 0) {
        throw new ValueError('stream_wrapper_register(): Argument #2 ($class) must be a concrete class');
    }
    $lc = strtolower($protocol);
    if (in_array($lc, __PhpnUW::$list, true) || isset(__PhpnUW::$user[$lc])) {
        __warn_caller("stream_wrapper_register(): Protocol $protocol:// is already defined.");
        return false;
    }
    if ($protocol === '' || !preg_match('/^[a-zA-Z0-9+.\-]+$/', $protocol)) {
        __warn_caller("stream_wrapper_register(): Invalid protocol scheme specified. Unable to register wrapper class $class to $protocol://");
        return false;
    }
    __ustream_new('', false); // PHP registers each wrapper as a resource: it takes a resource id
    __PhpnUW::$user[$lc] = [$class, $flags];
    __PhpnUW::$list[] = $protocol;
    __PhpnUW::sync();
    return true;
}

function stream_register_wrapper(string $protocol, string $class, int $flags = 0): bool
{
    return stream_wrapper_register($protocol, $class, $flags);
}

function stream_wrapper_unregister(string $protocol): bool
{
    $lc = strtolower($protocol);
    $i = array_search($lc, array_map('strtolower', __PhpnUW::$list), true);
    if ($i === false) {
        __warn_caller("stream_wrapper_unregister(): Unable to unregister protocol $protocol://");
        return false;
    }
    array_splice(__PhpnUW::$list, $i, 1);
    unset(__PhpnUW::$user[$lc]);
    __PhpnUW::sync();
    return true;
}

function stream_wrapper_restore(string $protocol): bool
{
    $lc = strtolower($protocol);
    if (!in_array($lc, __PhpnUW::BUILTIN, true)) {
        __warn_caller("stream_wrapper_restore(): $protocol:// never existed, nothing to restore");
        return false;
    }
    if (!isset(__PhpnUW::$user[$lc]) && in_array($lc, __PhpnUW::$list, true)) {
        __notice_caller("stream_wrapper_restore(): $protocol:// was never changed, nothing to restore");
        return true;
    }
    unset(__PhpnUW::$user[$lc]);
    $i = array_search($lc, __PhpnUW::$list, true);
    if ($i !== false) {
        array_splice(__PhpnUW::$list, $i, 1);
    }
    __PhpnUW::$list[] = $lc;
    __PhpnUW::sync();
    return true;
}

function stream_get_wrappers(): array
{
    return __PhpnUW::$list;
}
