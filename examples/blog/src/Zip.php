<?php

declare(strict_types=1);

namespace Blog;

/**
 * ZIP archives in plain PHP (the blog's binary has no zlib): build() writes stored (uncompressed) entries, read()
 * reads stored and deflated ones (RFC 1951, decoded by inflate()).
 *
 * read() is written for archives from strangers: it works from the central directory, refuses encrypted, ZIP64 and
 * split archives, unknown methods, unsafe names (absolute paths, "..", backslashes, drive letters, control
 * characters: the "zip slip" names), duplicates, too many entries and entries larger than their limit — a deflated
 * entry is never inflated past its limit, so a small "zip bomb" cannot fill the memory. Every entry's CRC-32 is
 * checked. Names are only ever compared with the names the caller expects; nothing is written to disk here.
 */
final class Zip
{
    private const LOCAL = "PK\x03\x04";
    private const CENTRAL = "PK\x01\x02";
    private const END = "PK\x05\x06";

    /**
     * A ZIP archive of $files (name => bytes), stored without compression (images are compressed already).
     * @param array<string, string> $files
     */
    public static function build(array $files, ?int $time = null): string
    {
        [$dosTime, $dosDate] = self::dosTime($time ?? time());
        $out = '';
        $central = '';
        foreach ($files as $name => $data) {
            $name = (string)$name;
            $crc = crc32($data);
            $size = strlen($data);
            // version 2.0, flags: bit 11 = UTF-8 names, method 0 = stored
            $head = pack('vvvvvVVVvv', 20, 0x0800, 0, $dosTime, $dosDate, $crc, $size, $size, strlen($name), 0);
            $central .= self::CENTRAL . pack('v', 0x031E) . $head . pack('vvvVV', 0, 0, 0, 0x81A40000, strlen($out)) . $name;
            $out .= self::LOCAL . $head . $name . $data;
        }
        return $out . $central . self::END . pack('vvvvVVv', 0, 0, count($files), count($files), strlen($central), strlen($out), 0);
    }

    /**
     * The entries of an archive (name => bytes; directory entries are left out).
     * @param \Closure(string): ?int $limit the largest size of an entry by its name, null: a name that is not wanted
     *        (ZipError "unexpected")
     * @throws ZipError
     * @return array<string, string>
     */
    public static function read(string $zip, \Closure $limit, int $maxEntries = 5000, int $maxTotal = 512 * 1048576): array
    {
        $n = strlen($zip);
        $end = strrpos(substr($zip, max(0, $n - 65557)), self::END);
        if ($end === false || $n < 22) {
            throw new ZipError('corrupt');
        }
        $end += max(0, $n - 65557);
        $e = unpack('vdisk/vcdisk/vhere/ventries/Vsize/Voffset/vcomment', substr($zip, $end + 4, 18));
        if ($e === false || $e['disk'] !== 0 || $e['cdisk'] !== 0 || $e['here'] !== $e['entries']) {
            throw new ZipError('corrupt');
        }
        if ($e['entries'] === 0xFFFF || $e['offset'] === 0xFFFFFFFF || $e['size'] === 0xFFFFFFFF) {
            throw new ZipError('zip64');
        }
        if ($e['entries'] > $maxEntries) {
            throw new ZipError('too_many', ['n' => $maxEntries]);
        }
        if ($e['offset'] + $e['size'] > $end) {
            throw new ZipError('corrupt');
        }
        $files = [];
        $total = 0;
        $p = $e['offset'];
        for ($i = 0; $i < $e['entries']; $i++) {
            if (substr($zip, $p, 4) !== self::CENTRAL || $p + 46 > $end) {
                throw new ZipError('corrupt');
            }
            $c = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/vxlen/vclen/vdisk/vint/Vext/Voffset', substr($zip, $p + 4, 42));
            $name = substr($zip, $p + 46, $c['nlen']);
            $p += 46 + $c['nlen'] + $c['xlen'] + $c['clen'];
            if (strlen($name) !== $c['nlen'] || $p > $end) {
                throw new ZipError('corrupt');
            }
            if (!self::safeName($name)) {
                throw new ZipError('unsafe', ['name' => self::printable($name)]);
            }
            if (isset($files[$name])) {
                throw new ZipError('duplicate', ['name' => $name]);
            }
            if (str_ends_with($name, '/')) {
                continue; // a directory
            }
            if ($c['flags'] & 0x41) {
                throw new ZipError('encrypted', ['name' => $name]);
            }
            if ($c['csize'] === 0xFFFFFFFF || $c['size'] === 0xFFFFFFFF || $c['offset'] === 0xFFFFFFFF) {
                throw new ZipError('zip64');
            }
            $max = $limit($name);
            if ($max === null) {
                throw new ZipError('unexpected', ['name' => $name]);
            }
            if ($c['size'] > $max) {
                throw new ZipError('too_large', ['name' => $name, 'n' => $max]);
            }
            $total += $c['size'];
            if ($total > $maxTotal) {
                throw new ZipError('too_large_total', ['n' => $maxTotal]);
            }
            // the local header repeats the name and may carry another extra field: the data starts after both
            $o = $c['offset'];
            if (substr($zip, $o, 4) !== self::LOCAL || $o + 30 > $n) {
                throw new ZipError('corrupt');
            }
            $l = unpack('vnlen/vxlen', substr($zip, $o + 26, 4));
            $start = $o + 30 + $l['nlen'] + $l['xlen'];
            if ($start + $c['csize'] > $end) {
                throw new ZipError('corrupt');
            }
            $raw = substr($zip, $start, $c['csize']);
            $data = match ($c['method']) {
                0 => $raw,
                8 => self::inflate($raw, $c['size']),
                default => throw new ZipError('method', ['name' => $name]),
            };
            if (strlen($data) !== $c['size'] || (crc32($data) & 0xFFFFFFFF) !== $c['crc']) {
                throw new ZipError('crc', ['name' => $name]);
            }
            $files[$name] = $data;
        }
        return $files;
    }

    /**
     * Whether an entry name is a plain relative path: no absolute path, drive letter, backslash, "." or ".." part,
     * empty part (but a directory's trailing slash), NUL or other control character, at most 255 bytes of UTF-8.
     */
    public static function safeName(string $name): bool
    {
        if ($name === '' || strlen($name) > 255 || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1F\x7F\\\\:]/', $name)) {
            return false;
        }
        $parts = explode('/', str_ends_with($name, '/') ? substr($name, 0, -1) : $name);
        foreach ($parts as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }
        return true;
    }

    /** a name for an error message: control characters and invalid UTF-8 replaced */
    private static function printable(string $name): string
    {
        $name = mb_check_encoding($name, 'UTF-8') ? $name : mb_convert_encoding($name, 'UTF-8', 'UTF-8');
        return mb_substr((string)preg_replace('/[\x00-\x1F\x7F]/', '?', $name), 0, 120);
    }

    /** [time, date] in MS-DOS format (2-second steps, from 1980), UTC */
    private static function dosTime(int $t): array
    {
        [$y, $mo, $d, $h, $mi, $s] = array_map('intval', explode(' ', gmdate('Y n j G i s', max($t, 315532800))));
        return [($h << 11) | ($mi << 5) | intdiv($s, 2), (($y - 1980) << 9) | ($mo << 5) | $d];
    }

    // ---- inflate (RFC 1951), after Mark Adler's puff.c: small and careful rather than fast

    /** length codes 257..285: base lengths and extra bits; distance codes 0..29 */
    private const LBASE = [3, 4, 5, 6, 7, 8, 9, 10, 11, 13, 15, 17, 19, 23, 27, 31, 35, 43, 51, 59, 67, 83, 99, 115, 131, 163, 195, 227, 258];
    private const LEXT = [0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1, 1, 2, 2, 2, 2, 3, 3, 3, 3, 4, 4, 4, 4, 5, 5, 5, 5, 0];
    private const DBASE = [1, 2, 3, 4, 5, 7, 9, 13, 17, 25, 33, 49, 65, 97, 129, 193, 257, 385, 513, 769, 1025, 1537, 2049, 3073, 4097, 6145, 8193, 12289, 16385, 24577];
    private const DEXT = [0, 0, 0, 0, 1, 1, 2, 2, 3, 3, 4, 4, 5, 5, 6, 6, 7, 7, 8, 8, 9, 9, 10, 10, 11, 11, 12, 12, 13, 13];
    /** the order of the code length code lengths */
    private const CLORDER = [16, 17, 18, 0, 8, 7, 9, 6, 10, 5, 11, 4, 12, 3, 13, 2, 14, 1, 15];

    /** @var list<list<int>> the fixed Huffman tables, made once */
    private static array $fixed = [];

    private string $in = '';
    private int $pos = 0;
    private int $bitBuf = 0;
    private int $bitCount = 0;
    private string $out = '';

    /**
     * Raw deflate data -> bytes; never more than $max bytes (more: ZipError "bomb"); broken data: ZipError "corrupt".
     */
    public static function inflate(string $data, int $max): string
    {
        $z = new self();
        $z->in = $data;
        do {
            $last = $z->bits(1);
            $type = $z->bits(2);
            match ($type) {
                0 => $z->stored($max),
                1 => $z->codes($max, ...self::fixedTables()),
                2 => $z->codes($max, ...$z->dynamicTables()),
                default => throw new ZipError('corrupt'),
            };
        } while ($last === 0);
        return $z->out;
    }

    private function bits(int $need): int
    {
        $val = $this->bitBuf;
        while ($this->bitCount < $need) {
            if ($this->pos >= strlen($this->in)) {
                throw new ZipError('corrupt');
            }
            $val |= ord($this->in[$this->pos++]) << $this->bitCount;
            $this->bitCount += 8;
        }
        $this->bitBuf = $val >> $need;
        $this->bitCount -= $need;
        return $val & ((1 << $need) - 1);
    }

    private function stored(int $max): void
    {
        $this->bitBuf = 0;
        $this->bitCount = 0; // to the next byte
        if ($this->pos + 4 > strlen($this->in)) {
            throw new ZipError('corrupt');
        }
        $len = ord($this->in[$this->pos]) | ord($this->in[$this->pos + 1]) << 8;
        $nlen = ord($this->in[$this->pos + 2]) | ord($this->in[$this->pos + 3]) << 8;
        $this->pos += 4;
        if ($len !== (~$nlen & 0xFFFF) || $this->pos + $len > strlen($this->in)) {
            throw new ZipError('corrupt');
        }
        if (strlen($this->out) + $len > $max) {
            throw new ZipError('bomb');
        }
        $this->out .= substr($this->in, $this->pos, $len);
        $this->pos += $len;
    }

    /**
     * A Huffman code from code lengths: [counts per length, symbols ordered by code]. Over-subscribed codes are
     * refused; incomplete ones are allowed (single distance codes).
     * @param list<int> $lengths
     * @return array{list<int>, list<int>}
     */
    private static function table(array $lengths): array
    {
        $count = array_fill(0, 16, 0);
        foreach ($lengths as $len) {
            $count[$len]++;
        }
        $left = 1;
        for ($len = 1; $len <= 15; $len++) {
            $left = ($left << 1) - $count[$len];
            if ($left < 0) {
                throw new ZipError('corrupt');
            }
        }
        $offs = [0, 0];
        for ($len = 1; $len < 15; $len++) {
            $offs[$len + 1] = $offs[$len] + $count[$len];
        }
        $symbol = array_fill(0, count($lengths), 0);
        foreach ($lengths as $sym => $len) {
            if ($len !== 0) {
                $symbol[$offs[$len]++] = $sym;
            }
        }
        return [$count, $symbol];
    }

    private function decode(array $count, array $symbol): int
    {
        $code = $first = $index = 0;
        for ($len = 1; $len <= 15; $len++) {
            $code |= $this->bits(1);
            $c = $count[$len];
            if ($code - $c < $first) {
                return $symbol[$index + ($code - $first)];
            }
            $index += $c;
            $first = ($first + $c) << 1;
            $code <<= 1;
        }
        throw new ZipError('corrupt');
    }

    /** @return array{list<int>, list<int>, list<int>, list<int>} */
    private static function fixedTables(): array
    {
        if (self::$fixed === []) {
            $l = array_merge(array_fill(0, 144, 8), array_fill(0, 112, 9), array_fill(0, 24, 7), array_fill(0, 8, 8));
            [$lc, $ls] = self::table($l);
            [$dc, $ds] = self::table(array_fill(0, 30, 5));
            self::$fixed = [$lc, $ls, $dc, $ds];
        }
        return self::$fixed;
    }

    /** @return array{list<int>, list<int>, list<int>, list<int>} */
    private function dynamicTables(): array
    {
        $nlen = $this->bits(5) + 257;
        $ndist = $this->bits(5) + 1;
        $ncode = $this->bits(4) + 4;
        if ($nlen > 286 || $ndist > 30) {
            throw new ZipError('corrupt');
        }
        $lengths = array_fill(0, 19, 0);
        for ($i = 0; $i < $ncode; $i++) {
            $lengths[self::CLORDER[$i]] = $this->bits(3);
        }
        [$cc, $cs] = self::table($lengths);
        $lengths = [];
        while (count($lengths) < $nlen + $ndist) {
            $sym = $this->decode($cc, $cs);
            if ($sym < 16) {
                $lengths[] = $sym;
                continue;
            }
            if ($sym === 16) {
                if ($lengths === []) {
                    throw new ZipError('corrupt');
                }
                $len = $lengths[count($lengths) - 1];
                $repeat = 3 + $this->bits(2);
            } else {
                $len = 0;
                $repeat = $sym === 17 ? 3 + $this->bits(3) : 11 + $this->bits(7);
            }
            if (count($lengths) + $repeat > $nlen + $ndist) {
                throw new ZipError('corrupt');
            }
            for ($i = 0; $i < $repeat; $i++) {
                $lengths[] = $len;
            }
        }
        if ($lengths[256] === 0) {
            throw new ZipError('corrupt'); // no end-of-block code
        }
        [$lc, $ls] = self::table(array_slice($lengths, 0, $nlen));
        [$dc, $ds] = self::table(array_slice($lengths, $nlen));
        return [$lc, $ls, $dc, $ds];
    }

    private function codes(int $max, array $lc, array $ls, array $dc, array $ds): void
    {
        while (true) {
            $sym = $this->decode($lc, $ls);
            if ($sym < 256) {
                if (strlen($this->out) >= $max) {
                    throw new ZipError('bomb');
                }
                $this->out .= chr($sym);
                continue;
            }
            if ($sym === 256) {
                return;
            }
            $sym -= 257;
            if ($sym >= 29) {
                throw new ZipError('corrupt');
            }
            $len = self::LBASE[$sym] + $this->bits(self::LEXT[$sym]);
            $dsym = $this->decode($dc, $ds);
            if ($dsym >= 30) {
                throw new ZipError('corrupt');
            }
            $dist = self::DBASE[$dsym] + $this->bits(self::DEXT[$dsym]);
            $have = strlen($this->out);
            if ($dist > $have) {
                throw new ZipError('corrupt');
            }
            if ($have + $len > $max) {
                throw new ZipError('bomb');
            }
            if ($dist >= $len) {
                $this->out .= substr($this->out, $have - $dist, $len);
            } else {
                // the copy overlaps what it writes: the last $dist bytes repeat
                $chunk = substr($this->out, $have - $dist, $dist);
                $this->out .= substr(str_repeat($chunk, intdiv($len, $dist) + 1), 0, $len);
            }
        }
    }
}
