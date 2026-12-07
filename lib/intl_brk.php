<?php
// phpn: IntlBreakIterator without ICU (docs/language/intl.md). The boundaries come from ICU's compiled break rules
// (runtime/intl/brk.h), run by runtime/mod_intl_brk.c over the whole text when it is set; the navigation here
// follows ICU's RuleBasedBreakIterator (offsets are UTF-8 byte offsets, as in PHP).

class IntlBreakIterator implements IteratorAggregate
{
    public const DONE = -1;
    public const WORD_NONE = 0;
    public const WORD_NONE_LIMIT = 100;
    public const WORD_NUMBER = 100;
    public const WORD_NUMBER_LIMIT = 200;
    public const WORD_LETTER = 200;
    public const WORD_LETTER_LIMIT = 300;
    public const WORD_KANA = 300;
    public const WORD_KANA_LIMIT = 400;
    public const WORD_IDEO = 400;
    public const WORD_IDEO_LIMIT = 500;
    public const LINE_SOFT = 0;
    public const LINE_SOFT_LIMIT = 100;
    public const LINE_HARD = 100;
    public const LINE_HARD_LIMIT = 200;
    public const SENTENCE_TERM = 0;
    public const SENTENCE_TERM_LIMIT = 100;
    public const SENTENCE_SEP = 100;
    public const SENTENCE_SEP_LIMIT = 200;

    /** @internal the text (null: never set) */
    protected ?string $__text = null;
    /** @internal ICU's valid / actual locale */
    protected string $__valid = '';
    protected string $__actual = '';

    public static function createCharacterInstance(?string $locale = null): ?IntlBreakIterator
    {
        return IntlRuleBasedBreakIterator::__create($locale, 0);
    }

    public static function createWordInstance(?string $locale = null): ?IntlBreakIterator
    {
        return IntlRuleBasedBreakIterator::__create($locale, 1);
    }

    public static function createLineInstance(?string $locale = null): ?IntlBreakIterator
    {
        return IntlRuleBasedBreakIterator::__create($locale, 2);
    }

    public static function createSentenceInstance(?string $locale = null): ?IntlBreakIterator
    {
        return IntlRuleBasedBreakIterator::__create($locale, 3);
    }

    public static function createTitleInstance(?string $locale = null): ?IntlBreakIterator
    {
        return IntlRuleBasedBreakIterator::__create($locale, 4);
    }

    public static function createCodePointInstance(): IntlCodePointBreakIterator
    {
        return new IntlCodePointBreakIterator();
    }

    public function getText(): ?string
    {
        return $this->__text;
    }

    public function setText(string $text): bool
    {
        $this->__text = $text;
        $this->__reset();
        return true;
    }

    /** @internal recomputes the boundaries of the text */
    protected function __reset(): void
    {
    }

    public function first(): int
    {
        return 0;
    }

    public function last(): int
    {
        return 0;
    }

    public function previous(): int
    {
        return self::DONE;
    }

    public function next(?int $offset = null): int
    {
        return self::DONE;
    }

    public function current(): int
    {
        return 0;
    }

    public function following(int $offset): int
    {
        return self::DONE;
    }

    public function preceding(int $offset): int
    {
        return self::DONE;
    }

    public function isBoundary(int $offset): bool
    {
        return false;
    }

    /** @internal the rule status of the current boundary (0 for iterators without rules) */
    public function __status(): int
    {
        return 0;
    }

    public function getLocale(int $type): string|false
    {
        if ($type === 0) { // Locale::ACTUAL_LOCALE
            return $this->__actual;
        }
        if ($type === 1) { // Locale::VALID_LOCALE
            return $this->__valid;
        }
        __Intl::error(1, 'breakiter_get_locale: Call to ICU method has failed');
        return false;
    }

    public function getPartsIterator(string|int $type = IntlPartsIterator::KEY_SEQUENTIAL): IntlPartsIterator
    {
        return IntlPartsIterator::__of($this, (int)$type);
    }

    public function getIterator(): Iterator
    {
        return IntlIterator::__of($this);
    }

    public function getErrorCode(): int
    {
        return 0;
    }

    public function getErrorMessage(): string
    {
        return 'U_ZERO_ERROR';
    }

    /** @internal the start of the code point at $off in the text (ICU's utext_setNativeIndex on UTF-8), clamped */
    protected function __snap(int $off): int
    {
        $s = (string)$this->__text;
        $n = strlen($s);
        if ($off <= 0) {
            return 0;
        }
        if ($off >= $n) {
            return $n;
        }
        if ((ord($s[$off]) & 0xC0) !== 0x80) {
            return $off;
        }
        for ($k = 1; $k <= 3 && $off - $k >= 0; $k++) {
            $b = ord($s[$off - $k]);
            if (($b & 0xC0) === 0x80) {
                continue;
            }
            $len = $b >= 0xF0 && $b <= 0xF4 ? 4 : ($b >= 0xE0 ? 3 : ($b >= 0xC2 && $b <= 0xDF ? 2 : 1));
            if ($len > $k && $off - $k + $len <= $n && mb_check_encoding(substr($s, $off - $k, $len), 'UTF-8')) {
                return $off - $k;
            }
            break;
        }
        return $off;
    }
}

class IntlRuleBasedBreakIterator extends IntlBreakIterator
{
    private string $__rules = '';
    /** @var list<int> the boundaries of the text and the rule status index of each */
    private array $__b = [0];
    private array $__tg = [0];
    private int $__i = 0;
    private int $__pos = 0;
    private int $__tag = 0;
    private bool $__done = false;
    /** @var list<int> ICU's rule status table */
    private array $__st = [1, 0];

    public function __construct(string $rules, bool $compiled = false)
    {
        __Intl::ok();
        if (!$compiled) {
            $blob = __IntlBrkRules::compile($rules, $err);
            if ($blob === null) {
                __Intl::error(9, 'rbbi_create_instance: unable to create RuleBasedBreakIterator from rules (' . $err . ')');
                throw new IntlException('IntlRuleBasedBreakIterator::__construct(): unable to create RuleBasedBreakIterator from rules (' . $err . ')');
            }
            $rules = $blob;
        }
        if (!$this->__load($rules)) {
            __Intl::error(3, 'rbbi_create_instance: unable to create instance from compiled rules');
            throw new IntlException('IntlRuleBasedBreakIterator::__construct(): unable to create instance from compiled rules');
        }
    }

    /** @internal a break iterator of a type (0 character, 1 word, 2 line, 3 sentence, 4 title) for a locale */
    public static function __create(?string $locale, int $type): IntlRuleBasedBreakIterator
    {
        $id = $locale === null || $locale === '' ? __Intl::defaultLocale() : $locale;
        [$blob, $valid, $actual] = __brk_rules(__Intl::baseId($id), $type);
        $bi = new IntlRuleBasedBreakIterator($blob, true);
        $bi->__valid = $valid;
        $bi->__actual = $actual;
        return $bi;
    }

    private function __load(string $blob): bool
    {
        if (strlen($blob) < 80) {
            return false;
        }
        $h = unpack('V20', $blob);
        if ($h[1] !== 0xb1a0 || __brk_run($blob, '') === null || $h[13] + $h[14] > strlen($blob) || $h[11] + $h[12] > strlen($blob)) {
            return false;
        }
        $this->__rules = $blob;
        $this->__st = $h[14] >= 8 ? array_values(unpack('V*', substr($blob, $h[13], $h[14]))) : [1, 0];
        $this->__reset();
        return true;
    }

    protected function __reset(): void
    {
        $r = __brk_run($this->__rules, (string)$this->__text) ?? [0, 0];
        $this->__b = [];
        $this->__tg = [];
        for ($k = 0, $n = count($r); $k < $n; $k += 2) {
            $this->__b[] = $r[$k];
            $this->__tg[] = $r[$k + 1];
        }
        $this->__i = 0;
        $this->__pos = 0;
        $this->__tag = 0;
        $this->__done = false;
    }

    public function getRules(): string|false
    {
        $h = unpack('V20', $this->__rules);
        return rtrim(substr($this->__rules, $h[11], $h[12]), "\0");
    }

    public function getBinaryRules(): string|false
    {
        return $this->__rules;
    }

    public function getRuleStatus(): int
    {
        return $this->__status();
    }

    public function __status(): int
    {
        $t = $this->__tag;
        return $this->__st[$t + ($this->__st[$t] ?? 0)] ?? 0;
    }

    public function getRuleStatusVec(): array|false
    {
        $t = $this->__tag;
        return array_slice($this->__st, $t + 1, $this->__st[$t] ?? 0);
    }

    /** BreakCache::current(): the iterator takes the boundary at index $i */
    private function __at(int $i): int
    {
        $this->__i = $i;
        $this->__pos = $this->__b[$i];
        $this->__tag = $this->__tg[$i];
        $this->__done = false;
        return $this->__pos;
    }

    /** the index of the last boundary at or before $off */
    private function __seek(int $off): int
    {
        $lo = 0;
        $hi = count($this->__b) - 1;
        while ($lo < $hi) {
            $mid = ($lo + $hi + 1) >> 1;
            if ($this->__b[$mid] <= $off) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return $lo;
    }

    public function first(): int
    {
        return $this->__at(0);
    }

    public function last(): int
    {
        $this->isBoundary(strlen((string)$this->__text));
        return $this->__pos;
    }

    public function current(): int
    {
        return $this->__pos;
    }

    private function __next(): void
    {
        if ($this->__i >= count($this->__b) - 1) {
            $this->__done = true;
            $this->__pos = $this->__b[$this->__i];
            $this->__tag = $this->__tg[$this->__i];
            return;
        }
        $this->__i++;
        $this->__pos = $this->__b[$this->__i];
        $this->__tag = $this->__tg[$this->__i];
    }

    private function __previous(): void
    {
        if ($this->__i === 0) {
            $this->__done = true;
        } else {
            $this->__i--;
            $this->__done = false;
        }
        $this->__pos = $this->__b[$this->__i];
        $this->__tag = $this->__tg[$this->__i];
    }

    public function next(?int $offset = null): int
    {
        if ($offset === null) {
            $this->__next();
            return $this->__done ? self::DONE : $this->__pos;
        }
        $r = 0;
        if ($offset > 0) {
            for (; $offset > 0 && $r !== self::DONE; $offset--) {
                $r = $this->next();
            }
        } elseif ($offset < 0) {
            for (; $offset < 0 && $r !== self::DONE; $offset++) {
                $r = $this->previous();
            }
        } else {
            $r = $this->__pos;
        }
        return $r;
    }

    public function previous(): int
    {
        $this->__previous();
        return $this->__done ? self::DONE : $this->__pos;
    }

    public function following(int $offset): int
    {
        if ($offset < 0) {
            return $this->first();
        }
        $this->__at($this->__seek($this->__snap($offset)));
        $this->__next();
        return $this->__done ? self::DONE : $this->__pos;
    }

    public function preceding(int $offset): int
    {
        if ($offset > strlen((string)$this->__text)) {
            return $this->last();
        }
        $adj = $this->__snap($offset);
        $i = $this->__seek($adj);
        if ($this->__b[$i] === $adj) {
            $this->__i = $i;
            $this->__previous();
        } else {
            $this->__at($i);
        }
        return $this->__done ? self::DONE : $this->__pos;
    }

    public function isBoundary(int $offset): bool
    {
        if ($offset < 0) {
            $this->first();
            return false;
        }
        $adj = $this->__snap($offset);
        $result = $this->__at($this->__seek($adj)) === $offset;
        if ($result && $adj < $offset && $offset >= strlen((string)$this->__text)) {
            return false;
        }
        if (!$result) {
            $this->__next();
        }
        return $result;
    }
}

class IntlCodePointBreakIterator extends IntlBreakIterator
{
    private int $__idx = 0;
    private int $__last = -1;

    protected function __reset(): void
    {
        $this->__idx = 0;
        $this->__last = -1;
    }

    public function getLastCodePoint(): int
    {
        return $this->__last;
    }

    /** the code point at $i and its end ([-1, $i] at the end of the text) */
    private function __cpAt(int $i): array
    {
        $s = (string)$this->__text;
        $n = strlen($s);
        if ($i >= $n) {
            return [-1, $n];
        }
        $b = ord($s[$i]);
        $len = $b < 0x80 ? 1 : ($b >= 0xF0 && $b <= 0xF4 ? 4 : ($b >= 0xE0 && $b <= 0xEF ? 3 : ($b >= 0xC2 && $b <= 0xDF ? 2 : 0)));
        if ($len === 0 || $i + $len > $n || ($len > 1 && !mb_check_encoding(substr($s, $i, $len), 'UTF-8'))) {
            return [0xFFFD, $i + 1];
        }
        return [mb_ord(substr($s, $i, $len), 'UTF-8'), $i + $len];
    }

    /** the start of the code point before $i ([-1, 0] at the start) */
    private function __cpBefore(int $i): array
    {
        if ($i <= 0) {
            return [-1, 0];
        }
        $start = $this->__snap($i - 1);
        [$cp] = $this->__cpAt($start);
        return [$cp, $start];
    }

    public function first(): int
    {
        $this->__idx = 0;
        $this->__last = -1;
        return 0;
    }

    public function last(): int
    {
        $this->__idx = strlen((string)$this->__text);
        $this->__last = -1;
        return $this->__idx;
    }

    public function current(): int
    {
        return $this->__idx;
    }

    public function next(?int $offset = null): int
    {
        if ($offset === null) {
            [$cp, $end] = $this->__cpAt($this->__idx);
            $this->__last = $cp;
            if ($cp === -1) {
                return self::DONE;
            }
            $this->__idx = $end;
            return $end;
        }
        // utext_moveIndex32, then the code point at the new position
        for ($k = $offset; $k > 0; $k--) {
            [$cp, $end] = $this->__cpAt($this->__idx);
            if ($cp === -1) {
                $this->__last = -1;
                return self::DONE;
            }
            $this->__idx = $end;
        }
        for ($k = $offset; $k < 0; $k++) {
            [$cp, $start] = $this->__cpBefore($this->__idx);
            if ($cp === -1) {
                $this->__last = -1;
                return self::DONE;
            }
            $this->__idx = $start;
        }
        $this->__last = $this->__cpAt($this->__idx)[0];
        return $this->__idx;
    }

    public function previous(): int
    {
        [$cp, $start] = $this->__cpBefore($this->__idx);
        $this->__last = $cp;
        if ($cp === -1) {
            return self::DONE;
        }
        $this->__idx = $start;
        return $start;
    }

    public function following(int $offset): int
    {
        $this->__idx = $this->__snap($offset);
        return $this->next();
    }

    public function preceding(int $offset): int
    {
        $this->__idx = $this->__snap($offset);
        return $this->previous();
    }

    public function isBoundary(int $offset): bool
    {
        $this->__idx = $this->__snap($offset);
        return $this->__idx === $offset;
    }
}

class IntlIterator implements Iterator
{
    /** @internal */
    protected ?IntlBreakIterator $__bi = null;
    protected int $__index = 0;
    protected mixed $__cur = null;
    protected bool $__valid = false;
    protected bool $__started = false;

    /** @internal the boundaries of a break iterator (IntlBreakIterator::getIterator) */
    public static function __of(IntlBreakIterator $bi): IntlIterator
    {
        $it = new IntlIterator();
        $it->__bi = $bi;
        return $it;
    }

    /** the iterator of getIterator() is rewound on first use, as PHP's InternalIterator */
    private function __start(): void
    {
        if (!$this->__started && get_class($this) === 'IntlIterator') {
            $this->rewind();
        }
    }

    public function current(): mixed
    {
        $this->__start();
        return $this->__valid ? $this->__cur : null;
    }

    public function key(): mixed
    {
        $this->__start();
        return $this->__index;
    }

    public function next(): void
    {
        $this->__start();
        $this->__forward();
        $this->__index++;
    }

    public function rewind(): void
    {
        $this->__started = true;
        $this->__index = 0;
        $this->__cur = $this->__bi->first();
        $this->__valid = true;
    }

    public function valid(): bool
    {
        $this->__start();
        return $this->__valid;
    }

    /** @internal */
    protected function __forward(): void
    {
        $this->__valid = false;
        $pos = $this->__bi->next();
        if ($pos !== IntlBreakIterator::DONE) {
            $this->__cur = $pos;
            $this->__valid = true;
        }
    }
}

class IntlPartsIterator extends IntlIterator
{
    public const KEY_SEQUENTIAL = 0;
    public const KEY_LEFT = 1;
    public const KEY_RIGHT = 2;

    private int $__keyType = 0;
    private int $__key = 0;

    /** @internal */
    public static function __of(IntlBreakIterator $bi, int $keyType = 0): IntlPartsIterator
    {
        $it = new IntlPartsIterator();
        $it->__bi = $bi;
        $it->__keyType = $keyType;
        return $it;
    }

    public function getBreakIterator(): IntlBreakIterator
    {
        return $this->__bi;
    }

    public function getRuleStatus(): int
    {
        return $this->__bi->__status();
    }

    public function key(): mixed
    {
        return $this->__keyType === self::KEY_SEQUENTIAL ? $this->__index : $this->__key;
    }

    public function rewind(): void
    {
        $this->__index = 0;
        $this->__valid = false;
        $this->__bi->first();
        $this->__forward();
    }

    protected function __forward(): void
    {
        $this->__valid = false;
        $cur = $this->__bi->current();
        if ($cur === IntlBreakIterator::DONE) {
            return;
        }
        if ($this->__keyType === self::KEY_LEFT) {
            $this->__key = $cur;
        }
        $next = $this->__bi->next();
        if ($next === IntlBreakIterator::DONE) {
            return;
        }
        if ($this->__keyType === self::KEY_RIGHT) {
            $this->__key = $next;
        }
        $this->__cur = substr((string)$this->__bi->getText(), $cur, $next - $cur);
        $this->__valid = true;
    }
}

/** @internal compiles break rules from their source (not supported yet) */
final class __IntlBrkRules
{
    public static function compile(string $src, &$err): ?string
    {
        $err = 'parse error on line 1, offset 1';
        return null;
    }
}
