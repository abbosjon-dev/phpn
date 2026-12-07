<?php
// phpn: Spoofchecker without ICU (docs/language/intl.md): ICU's uspoof checks (UTS #39) over the data of
// runtime/intl/spoof.h — confusable skeletons, resolved script sets, restriction levels, mixed numbers, invisible
// marks, hidden overlays and the characters of the allowed locales.

class Spoofchecker
{
    public const SINGLE_SCRIPT_CONFUSABLE = 1;
    public const MIXED_SCRIPT_CONFUSABLE = 2;
    public const WHOLE_SCRIPT_CONFUSABLE = 4;
    public const ANY_CASE = 8;
    public const SINGLE_SCRIPT = 16;
    public const INVISIBLE = 32;
    public const CHAR_LIMIT = 64;
    public const ASCII = 268435456;
    public const HIGHLY_RESTRICTIVE = 805306368;
    public const MODERATELY_RESTRICTIVE = 1073741824;
    public const MINIMALLY_RESTRICTIVE = 1342177280;
    public const UNRESTRICTIVE = 1610612736;
    public const SINGLE_SCRIPT_RESTRICTIVE = 536870912;
    public const MIXED_NUMBERS = 128;
    public const HIDDEN_OVERLAY = 256;

    private const ALL_CHECKS = 0xFFFF;
    private const AUX_INFO = 0x40000000;
    // ICU script codes
    private const LATN = 25;
    private const CYRL = 8;
    private const GREK = 14;
    private const CHER = 6;
    private const HANB = 172;
    private const JPAN = 105;
    private const KORE = 119;

    private int $checks = self::ALL_CHECKS;
    private int $level = self::HIGHLY_RESTRICTIVE;
    /** @var array<int, true>|null the scripts (Script property) of the allowed characters; null: all */
    private ?array $allowed = null;

    public function __construct()
    {
    }

    public function isSuspicious(string $string, &$errorCode = null): bool
    {
        $s = __spoof_fix($string);
        $cps = mb_str_split($s, 1, 'UTF-8');
        $result = 0;
        $level = null;
        if ($this->checks & self::SINGLE_SCRIPT) {
            $level = $this->restrictionLevel($s, $cps);
            if ($level > $this->level) {
                $result |= self::SINGLE_SCRIPT;
            }
        }
        if ($this->checks & self::MIXED_NUMBERS) {
            $zeros = [];
            foreach ($cps as $c) {
                $cp = mb_ord($c, 'UTF-8');
                if ((__uni_prop($cp) & 31) === 9) {
                    $zeros[__spoof_zero($cp)] = true;
                }
            }
            if (count($zeros) > 1) {
                $result |= self::MIXED_NUMBERS;
            }
        }
        if ($this->checks & self::HIDDEN_OVERLAY) {
            $lead = false;
            foreach ($cps as $c) {
                $cp = mb_ord($c, 'UTF-8');
                if ($lead && $cp === 0x307) {
                    $result |= self::HIDDEN_OVERLAY;
                    break;
                }
                $ccc = __uni_prop($cp) >> 11 & 0xFF;
                if ($ccc === 0 || $ccc === 230) {
                    $lead = __spoof_dotlead($cp);
                }
            }
        }
        if (($this->checks & self::CHAR_LIMIT) && !$this->allAllowed($cps)) {
            $result |= self::CHAR_LIMIT;
        }
        if ($this->checks & self::INVISIBLE) {
            // the same nonspacing mark twice in a sequence of marks (on the NFD)
            $first = 0;
            $seen = null;
            foreach (mb_str_split((string)__uni_norm($s, 0), 1, 'UTF-8') as $c) {
                $cp = mb_ord($c, 'UTF-8');
                if ((__uni_prop($cp) & 31) !== 6) {
                    $first = 0;
                    $seen = null;
                    continue;
                }
                if ($first === 0) {
                    $first = $cp;
                    continue;
                }
                if ($seen === null) {
                    $seen = [$first => true];
                }
                if (isset($seen[$cp])) {
                    $result |= self::INVISIBLE;
                    break;
                }
                $seen[$cp] = true;
            }
        }
        if (($this->checks & self::AUX_INFO) && $level !== null) {
            $result |= $level;
        }
        $errorCode = $result;
        return $result !== 0;
    }

    public function areConfusable(string $string1, string $string2, &$errorCode = null): bool
    {
        if (($this->checks & 7) === 0) {
            trigger_error('Spoofchecker::areConfusable(): (27) U_INVALID_STATE_ERROR', E_USER_WARNING);
            return true;
        }
        $a = __spoof_fix($string1);
        $b = __spoof_fix($string2);
        $result = 0;
        if (self::skeleton($a) === self::skeleton($b)) {
            $ra = __spoof_rss($a, -1);
            $rb = __spoof_rss($b, -1);
            if (self::intersects($ra, $rb)) {
                $result |= self::SINGLE_SCRIPT_CONFUSABLE;
            } else {
                $result |= self::MIXED_SCRIPT_CONFUSABLE;
                if (trim($ra, "\0") !== '' && trim($rb, "\0") !== '') {
                    $result |= self::WHOLE_SCRIPT_CONFUSABLE;
                }
            }
            $result &= $this->checks & 7;
        }
        $errorCode = $result;
        return $result !== 0;
    }

    public function setAllowedLocales(string $locales): void
    {
        $n = strlen($locales);
        $start = 0;
        $count = 0;
        $scripts = [];
        do {
            $end = strpos($locales, ',', $start);
            if ($end === false) {
                $end = $n;
            }
            while ($start < $n && $locales[$start] === ' ') {
                $start++;
            }
            $te = $end - 1;
            while ($te > $start && $locales[$te] === ' ') {
                $te--;
            }
            if ($te <= $start) {
                break;
            }
            $count++;
            $id = strtolower(str_replace('-', '_', substr($locales, $start, $te + 1 - $start)));
            foreach (explode(',', __spoof_locale_scripts($id)) as $sc) {
                if ($sc !== '') {
                    $scripts[(int)$sc] = true;
                }
            }
            $start = $end + 1;
        } while ($start < $n);
        if ($count === 0) {
            $this->allowed = null;
            $this->checks &= ~self::CHAR_LIMIT;
            return;
        }
        $this->allowed = $scripts + [0 => true, 1 => true]; // Common, Inherited
        $this->checks |= self::CHAR_LIMIT;
    }

    public function setChecks(int $checks): void
    {
        if ($checks & ~(self::ALL_CHECKS | self::AUX_INFO)) {
            trigger_error('Spoofchecker::setChecks(): (1) U_ILLEGAL_ARGUMENT_ERROR', E_USER_WARNING);
            return;
        }
        $this->checks = $checks;
    }

    public function setRestrictionLevel(int $level): void
    {
        if (!in_array($level, [self::ASCII, self::SINGLE_SCRIPT_RESTRICTIVE, self::HIGHLY_RESTRICTIVE, self::MODERATELY_RESTRICTIVE,
            self::MINIMALLY_RESTRICTIVE, self::UNRESTRICTIVE], true)) {
            throw new ValueError('Spoofchecker::setRestrictionLevel(): Argument #1 ($level) must be one of Spoofchecker::ASCII, '
                . 'Spoofchecker::SINGLE_SCRIPT_RESTRICTIVE, Spoofchecker::SINGLE_HIGHLY_RESTRICTIVE, '
                . 'Spoofchecker::SINGLE_MODERATELY_RESTRICTIVE, Spoofchecker::SINGLE_MINIMALLY_RESTRICTIVE, or Spoofchecker::UNRESTRICTIVE');
        }
        $this->level = $level;
        $this->checks |= self::SINGLE_SCRIPT;
    }

    /** UTS #39 skeleton: NFD, each character replaced by its prototype (default ignorables dropped), NFD */
    private static function skeleton(string $s): string
    {
        return (string)__uni_norm(__spoof_map((string)__uni_norm($s, 0)), 0);
    }

    private function allAllowed(array $cps): bool
    {
        if ($this->allowed === null) {
            return true;
        }
        foreach ($cps as $c) {
            if (!isset($this->allowed[__spoof_script(mb_ord($c, 'UTF-8'))])) {
                return false;
            }
        }
        return true;
    }

    private static function intersects(string $a, string $b): bool
    {
        for ($i = 0; $i < 32; $i++) {
            if ((ord($a[$i]) & ord($b[$i])) !== 0) {
                return true;
            }
        }
        return false;
    }

    private static function has(string $set, int $script): bool
    {
        return (ord($set[$script >> 3]) >> ($script & 7) & 1) === 1;
    }

    /** SpoofImpl::getRestrictionLevel (UTS #39 section 5.2) */
    private function restrictionLevel(string $s, array $cps): int
    {
        if (!$this->allAllowed($cps)) {
            return self::UNRESTRICTIVE;
        }
        if (!preg_match('/[\x80-\xff]/', $s)) {
            return self::ASCII;
        }
        if (trim(__spoof_rss($s, -1), "\0") !== '') {
            return self::SINGLE_SCRIPT_RESTRICTIVE;
        }
        $noLatn = __spoof_rss($s, self::LATN);
        if (self::has($noLatn, self::HANB) || self::has($noLatn, self::JPAN) || self::has($noLatn, self::KORE)) {
            return self::HIGHLY_RESTRICTIVE;
        }
        if (trim($noLatn, "\0") !== '' && !self::has($noLatn, self::CYRL) && !self::has($noLatn, self::GREK) && !self::has($noLatn, self::CHER)) {
            return self::MODERATELY_RESTRICTIVE;
        }
        return self::MINIMALLY_RESTRICTIVE;
    }
}
