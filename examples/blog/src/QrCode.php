<?php

declare(strict_types=1);

namespace Blog;

/**
 * A minimal QR code encoder (ISO/IEC 18004): byte mode, versions 1–40, error correction level M, the mask with the
 * lowest penalty. Enough for an otpauth:// URI; drawn as SVG, so no image library is needed. The structure follows
 * Project Nayuki's QR Code generator (MIT license).
 *
 *   echo QrCode::svg('otpauth://totp/...');
 */
final class QrCode
{
    /** error correction codewords per block, versions 0..40, level M */
    private const ECC_PER_BLOCK = [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28,
        28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28];
    /** error correction blocks, versions 0..40, level M */
    private const BLOCKS = [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31,
        33, 35, 37, 38, 40, 43, 45, 47, 49];
    /** level M in the format information */
    private const FORMAT_BITS = 0;

    public readonly int $size;
    /** @var list<list<bool>> [y][x], true = dark */
    private array $modules = [];
    /** @var list<list<bool>> [y][x], true = finder, timing, alignment, format or version module */
    private array $function = [];

    private function __construct(public readonly int $version)
    {
        $this->size = $version * 4 + 17;
        $row = array_fill(0, $this->size, false);
        $this->modules = array_fill(0, $this->size, $row);
        $this->function = array_fill(0, $this->size, $row);
    }

    /** the smallest QR code that holds $data */
    public static function encode(string $data): self
    {
        $len = strlen($data);
        for ($version = 1; $version <= 40; $version++) {
            $capacity = self::dataCodewords($version) * 8;
            $needed = 4 + ($version < 10 ? 8 : 16) + $len * 8;
            if ($needed <= $capacity) {
                break;
            }
        }
        if ($version > 40) {
            throw new \InvalidArgumentException('too much data for a QR code');
        }
        // mode indicator (byte), character count, the bytes
        $bits = '0100' . str_pad(decbin($len), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach (str_split($data) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $capacity = self::dataCodewords($version) * 8;
        $bits .= str_repeat('0', min(4, $capacity - strlen($bits)));      // terminator
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);             // to a byte boundary
        $codewords = array_map('bindec', str_split($bits, 8));
        for ($pad = 0xEC; count($codewords) < $capacity / 8; $pad ^= 0xEC ^ 0x11) {
            $codewords[] = $pad;
        }

        $qr = new self($version);
        $qr->drawFunctionPatterns();
        $qr->drawCodewords($qr->addEccAndInterleave($codewords));
        $best = 0;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $qr->applyMask($mask);
            $qr->drawFormatBits($mask);
            $penalty = $qr->penalty();
            if ($penalty < $bestPenalty) {
                $best = $mask;
                $bestPenalty = $penalty;
            }
            $qr->applyMask($mask); // XOR again: undo
        }
        $qr->applyMask($best);
        $qr->drawFormatBits($best);
        return $qr;
    }

    /** an SVG image of $data: dark modules as one path, a 4-module quiet zone around them */
    public static function svg(string $data, string $title = ''): string
    {
        $qr = self::encode($data);
        $path = '';
        for ($y = 0; $y < $qr->size; $y++) {
            for ($x = 0; $x < $qr->size; $x++) {
                if ($qr->modules[$y][$x]) {
                    $path .= 'M' . ($x + 4) . ',' . ($y + 4) . 'h1v1h-1z';
                }
            }
        }
        $n = $qr->size + 8;
        $label = $title !== '' ? '<title>' . htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</title>' : '';
        return "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 $n $n\" shape-rendering=\"crispEdges\" role=\"img\" class=\"qr\">$label"
            . "<rect width=\"$n\" height=\"$n\" fill=\"#fff\"/><path d=\"$path\" fill=\"#000\"/></svg>";
    }

    public function dark(int $x, int $y): bool
    {
        return $this->modules[$y][$x];
    }

    private static function rawDataModules(int $version): int
    {
        $result = (16 * $version + 128) * $version + 64;
        if ($version >= 2) {
            $align = intdiv($version, 7) + 2;
            $result -= (25 * $align - 10) * $align - 55;
            if ($version >= 7) {
                $result -= 36;
            }
        }
        return $result;
    }

    private static function dataCodewords(int $version): int
    {
        return intdiv(self::rawDataModules($version), 8) - self::ECC_PER_BLOCK[$version] * self::BLOCKS[$version];
    }

    private function set(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->function[$y][$x] = true;
    }

    private function drawFunctionPatterns(): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$this->size - 4, 3], [3, $this->size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $this->size && $y >= 0 && $y < $this->size) {
                        $d = max(abs($dx), abs($dy));
                        $this->set($x, $y, $d !== 2 && $d !== 4);
                    }
                }
            }
        }
        $pos = $this->alignmentPositions();
        $n = count($pos);
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $n - 1) || ($i === $n - 1 && $j === 0)) {
                    continue; // the finder patterns are there
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($pos[$i] + $dx, $pos[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->drawFormatBits(0); // reserves the area; the real bits come with the mask
        if ($this->version >= 7) {
            $rem = $this->version;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $bits = $this->version << 12 | $rem;
            for ($i = 0; $i < 18; $i++) {
                $bit = (($bits >> $i) & 1) === 1;
                $a = $this->size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($a, $b, $bit);
                $this->set($b, $a, $bit);
            }
        }
    }

    /** @return list<int> */
    private function alignmentPositions(): array
    {
        if ($this->version === 1) {
            return [];
        }
        $n = intdiv($this->version, 7) + 2;
        $step = $this->version === 32 ? 26 : (int)ceil(($this->version * 4 + 4) / ($n * 2 - 2)) * 2;
        $result = [];
        for ($i = 0, $pos = $this->size - 7; $i < $n - 1; $i++, $pos -= $step) {
            array_unshift($result, $pos);
        }
        array_unshift($result, 6);
        return $result;
    }

    private function drawFormatBits(int $mask): void
    {
        $data = self::FORMAT_BITS << 3 | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = ($data << 10 | $rem) ^ 0x5412;
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $bit($i));
        }
        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set($this->size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $this->size - 15 + $i, $bit($i));
        }
        $this->set(8, $this->size - 8, true); // the dark module
    }

    /**
     * @param list<int> $data
     * @return list<int>
     */
    private function addEccAndInterleave(array $data): array
    {
        $blocks = self::BLOCKS[$this->version];
        $eccLen = self::ECC_PER_BLOCK[$this->version];
        $raw = intdiv(self::rawDataModules($this->version), 8);
        $short = $blocks - $raw % $blocks;
        $shortLen = intdiv($raw, $blocks);
        $divisor = self::rsDivisor($eccLen);
        $all = [];
        for ($i = 0, $k = 0; $i < $blocks; $i++) {
            $len = $shortLen - $eccLen + ($i < $short ? 0 : 1);
            $dat = array_slice($data, $k, $len);
            $k += $len;
            $ecc = self::rsRemainder($dat, $divisor);
            if ($i < $short) {
                $dat[] = 0; // placeholder, skipped when interleaving
            }
            $all[] = array_merge($dat, $ecc);
        }
        $result = [];
        $blockLen = count($all[0]);
        for ($i = 0; $i < $blockLen; $i++) {
            for ($j = 0; $j < $blocks; $j++) {
                if ($i !== $shortLen - $eccLen || $j >= $short) {
                    $result[] = $all[$j][$i];
                }
            }
        }
        return $result;
    }

    /** @param list<int> $codewords */
    private function drawCodewords(array $codewords): void
    {
        $total = count($codewords) * 8;
        $i = 0;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5; // skip the vertical timing pattern
            }
            for ($v = 0; $v < $this->size; $v++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $y = (($right + 1) & 2) === 0 ? $this->size - 1 - $v : $v;
                    if (!$this->function[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->function[$y][$x]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($invert) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    /** penalty rules 1 (runs of 5+), 2 (2x2 blocks), 3 (finder-like patterns) and 4 (dark/light balance) */
    private function penalty(): int
    {
        $n = $this->size;
        $score = 0;
        $dark = 0;
        for ($pass = 0; $pass < 2; $pass++) {
            for ($a = 0; $a < $n; $a++) {
                $line = [];
                for ($b = 0; $b < $n; $b++) {
                    $line[] = $pass === 0 ? $this->modules[$a][$b] : $this->modules[$b][$a];
                }
                $run = 1;
                for ($b = 1; $b <= $n; $b++) {
                    if ($b < $n && $line[$b] === $line[$b - 1]) {
                        $run++;
                        continue;
                    }
                    if ($run >= 5) {
                        $score += $run - 2;
                    }
                    $run = 1;
                }
                $s = implode('', array_map(static fn (bool $m): string => $m ? '1' : '0', $line));
                $padded = '0000' . $s . '0000';
                $score += 40 * (substr_count($padded, '00001011101') + substr_count($padded, '10111010000'));
            }
        }
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $m = $this->modules[$y][$x];
                if ($m) {
                    $dark++;
                }
                if ($x < $n - 1 && $y < $n - 1 && $m === $this->modules[$y][$x + 1] && $m === $this->modules[$y + 1][$x] && $m === $this->modules[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }
        $total = $n * $n;
        $k = (int)ceil(abs($dark * 20 - $total * 10) / $total) - 1;
        return $score + max(0, $k) * 10;
    }

    /** @return list<int> the generator polynomial of degree $degree (highest coefficient dropped) */
    private static function rsDivisor(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::gfMul($result[$j], $root);
                if ($j + 1 < $degree) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = self::gfMul($root, 0x02);
        }
        return $result;
    }

    /**
     * @param list<int> $data
     * @param list<int> $divisor
     * @return list<int>
     */
    private static function rsRemainder(array $data, array $divisor): array
    {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $d) {
                $result[$i] ^= self::gfMul($d, $factor);
            }
        }
        return $result;
    }

    /** multiplication in GF(2^8) modulo x^8 + x^4 + x^3 + x^2 + 1 */
    private static function gfMul(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z;
    }
}
