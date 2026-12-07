# intl (without ICU)

phpn implements the classes and functions of PHP's `intl` extension without linking ICU. The locale data, the
Unicode tables, the collation elements and the transliteration tables are compact tables generated from CLDR/ICU
by `tools/gen-intl.php` and committed in `runtime/intl/`. A program links them only when it uses intl, and only the
parts it uses:

| Module | Linked when the program uses | Data |
|---|---|---|
| `intl` | `NumberFormatter`, `IntlDateFormatter`, `MessageFormatter`, `IntlCalendar`, `IntlTimeZone`, `Locale` | the configured locales (`runtime/intl/loc_*.h`) |
| `intl_text` | `Normalizer`, `IntlChar`, `grapheme_*`, `idn_*` | Unicode 15.1 tables (`unicode.h`) |
| `intl_coll` | `Collator`, `collator_*` | collation elements (`coll.h`); the Han collations of the linked `zh` / `ja` / `ko` locales (`coll_cjk_*.h`) |
| `intl_brk` | `IntlBreakIterator`, `IntlRuleBasedBreakIterator`, `IntlCodePointBreakIterator`, `IntlPartsIterator` | ICU's compiled break rules (`brk.h`); the line / word variants of the linked locales (`brk_*.h`) |
| `intl_spoof` | `Spoofchecker` | UTS #39 confusables and script extensions (`spoof.h`) |
| `intl_translit` | `Transliterator`, `transliterator_*` | transliteration tables (`translit.h`) |
| `intl_base` | `intl_get_error_code/message`, `intl_error_name`, `IntlException` | — |

The output is checked against PHP 8.3 with ICU 74.2 (`tests/cases/78_intl_*.php`, `79_intl_*.php`), on every target. Its output is pinned in `78_intl_*.expected` / `79_intl_*.expected`, because hosts with another ICU version (e.g. Homebrew PHP on macOS) format some values differently; regenerate those files with a PHP built against ICU 74.2 when the tables are regenerated.

## Locales

The generated locales are `en`, `en_GB`, `en_US`, `en_US_POSIX`, `uz`, `uz_Cyrl`, `uz_UZ`, `uz_Cyrl_UZ`, `ru`, `ru_RU`,
`de`, `de_DE`, `fr`, `fr_FR`, `es`, `es_ES`, `tr`, `tr_TR`, `ar`, `ar_EG`, `ja`, `ja_JP`, `ko`, `ko_KR`, `zh`, `zh_CN`
(`runtime/intl/locales.json`). A program links the locales it needs, from the first of:

1. `PHPN_INTL_LOCALES=en,ru` in the environment of `phpn build`;
2. `"intl": {"locales": ["en", "ru"]}` in `phpn.json`;
3. the languages of the project's `lang/*.json` files;
4. otherwise every generated locale.

`en` and `en_US_POSIX` (ICU's default locale when `LANG` is not set) are always linked, with the region variants of
each linked language (`tr` → `tr_TR`). Asking for a locale that was not generated is a build error.

A locale that is not linked falls back to its parent (`uz_UZ` → `uz`) and then to `en`, as ICU falls back to root.
To add a locale, generate it with the host's PHP + intl: `php tools/gen-intl.php --locales pt_BR,ko`.

The locale selection also decides the larger per-language tables of `Collator` and `IntlBreakIterator`: the Han
collations of `zh` (pinyin, ~64 KB), `ja` (JIS order, ~19 KB) and `ko` (Hanja by reading, ~37 KB), and the CJK
line-break rules of `ja` / `ko` and `zh` (~45 KB each) are only linked when one of those locales is.

## What is supported

- **NumberFormatter**: `DECIMAL`, `CURRENCY`, `CURRENCY_ACCOUNTING`, `PERCENT`, `SCIENTIFIC`, `SPELLOUT`, `ORDINAL`,
  `DURATION`, `PATTERN_DECIMAL`; `format`, `formatCurrency`, `parse`, `parseCurrency`, attributes (fraction / integer /
  significant digits, rounding mode, grouping, multiplier, padding), text attributes (prefixes, suffixes, rule sets),
  symbols, `setPattern/getPattern`; the rule-based spellout and ordinals of each locale (`%spellout-ordinal`,
  `%spellout-numbering-year`, ...).
- **IntlDateFormatter**: all date/time styles including the relative ones, ICU patterns (every pattern letter), time
  zones (names, GMT and ISO formats), calendars (Gregorian), `format`, `formatObject`, `parse` (lenient and strict),
  `localtime`. **IntlCalendar / IntlGregorianCalendar** (fields, `add`, `set`, `roll`-free arithmetic, week rules)
  and **IntlTimeZone** basics.
- **MessageFormatter**: arguments with `number`, `date`, `time`, `spellout`, `ordinal`, `duration`, `plural`
  (with `offset:` and `=N`), `selectordinal`, `select`, `choice`; number skeletons (`::currency/EUR`, `::percent`,
  `::.00`); `parse` for simple messages.
- **Locale**: `getDefault/setDefault`, `parseLocale`, `composeLocale`, `canonicalize`, `getDisplayName/Language/Region/
  Script/Variant`, `acceptFromHttp`, `lookup`, `filterMatches`, `getKeywords`, `getPrimaryLanguage`, ...
- **Collator**: `compare`, `sort`, `asort`, `sortWithSortKeys`, `getSortKey` (ICU's key bytes), strength (primary to
  identical), `ALTERNATE_HANDLING` (shifted), `CASE_FIRST`, `NUMERIC_COLLATION`, `FRENCH_COLLATION`,
  `NORMALIZATION_MODE`. The root collation (CLDR's UCA order) for Latin, Greek, Cyrillic, Arabic, Hebrew, Indic, Thai,
  Hangul, Kana, symbols and emoji, and the tailorings of `ru`, `uz`, `tr`, `es` (+ `@collation=traditional`), `de`
  (`@collation=phonebook`), `ar`, `ja`, `ko`, `zh` and `en_US_POSIX` (script reordering, letters such as `ch`, `oʻ`,
  `ñ`, `ı`). Han characters: ICU's radical-stroke order in the root collation (all of Unicode 15.1's CJK ideographs,
  extensions A to I), pinyin order in `zh` (with the CLDR compounds `重庆`, `沈阳`, `藏文`), the JIS level 1/2 order
  in `ja`, and in `ko` the Hanja sorted with the Hangul syllable of their reading. `sort()`, `asort()` and
  `sortWithSortKeys()` use PHP's own (unstable) sort algorithm, so elements that compare equal end up in PHP's
  order.
- **IntlBreakIterator**: `createCharacterInstance`, `createWordInstance`, `createLineInstance`,
  `createSentenceInstance` and `createTitleInstance` run ICU 74.2's own compiled rule tables (UAX #29 grapheme
  clusters, words and sentences, UAX #14 line breaks) with a port of ICU's state machine, so the boundaries and rule statuses
  (`getRuleStatus`, `getRuleStatusVec`: `WORD_NONE`, `WORD_NUMBER`, `WORD_LETTER`, `WORD_KANA`, `WORD_IDEO`,
  `LINE_SOFT`, `LINE_HARD`, `SENTENCE_TERM`, `SENTENCE_SEP`) are ICU's; the locale variants that exist for the
  generated locales (`ja` / `ko` and `zh` line breaking, `en_US_POSIX` words). `createCodePointInstance`.
  `first`, `last`, `next` (with a count), `previous`, `current`, `following`, `preceding`, `isBoundary`, `getText`,
  `setText`, `getLocale`, `getErrorCode/Message`, `foreach` (`IteratorAggregate`), `getPartsIterator` with
  `KEY_SEQUENTIAL` / `KEY_LEFT` / `KEY_RIGHT`. **IntlRuleBasedBreakIterator**: `getRules`, `getBinaryRules`, and
  `new IntlRuleBasedBreakIterator($binaryRules, true)` with rules compiled by ICU.
- **Spoofchecker**: `isSuspicious` (with the `$errorCode` flags), `areConfusable`, `setChecks`, `setAllowedLocales`,
  `setRestrictionLevel` and all check constants (single / mixed / whole script confusables, `INVISIBLE`,
  `CHAR_LIMIT`, `MIXED_NUMBERS`, `HIDDEN_OVERLAY`, the restriction levels from `ASCII` to `MINIMALLY_RESTRICTIVE`),
  from the UTS #39 data of Unicode 15.1 (`confusables.txt`, script extensions).
- **Normalizer**: NFC, NFD, NFKC, NFKD, NFKC_Casefold; `isNormalized`, `getRawDecomposition`.
- **Transliterator**: `Any-Latin`, `Latin-ASCII`, `Cyrillic-Latin`, `Latin-Cyrillic`, `uz_Cyrl-uz_Latn`,
  `uz_Latn-uz_Cyrl`, `Greek-Latin`, `Arabic-Latin`, `Hebrew-Latin`, `Armenian-Latin`, `Georgian-Latin`,
  `Hiragana-Latin`, `Katakana-Latin`, `Hangul-Latin`, `Han-Latin`, `Thai-Latin`, `Devanagari-Latin`,
  `Hiragana-Katakana`, `Katakana-Hiragana`, `Lower`, `Upper`, `Title`, `NFC/NFD/NFKC/NFKD`, `Remove`, `Null`,
  `Any-Hex`, `Hex-Any`; compound ids (`Any-Latin; Latin-ASCII; Lower()`), filters (`[:Nonspacing Mark:] Remove`,
  `[:Latin:] Upper`, `[^a-z]`), `createInverse`, `REVERSE`, `start`/`end` offsets, and `createFromRules` with plain
  `a > b;` rules and `::Id;` steps.
- **grapheme_\***: all functions (extended grapheme clusters of Unicode 15.1, emoji sequences, Indic conjuncts),
  including PHP 8.4's `grapheme_str_split`.
- **IntlChar**: properties, categories, case mapping, digits, `charType`, `getCombiningClass`, all constants.
- **idn_to_ascii / idn_to_utf8**: UTS #46 (transitional and non-transitional) with the `$idna_info` array.
- **Errors**: `intl_get_error_code/message`, the `getErrorCode/getErrorMessage` of each class, ICU's error names
  and messages.

```php
$fmt = new NumberFormatter('uz', NumberFormatter::CURRENCY);
echo $fmt->formatCurrency(1234567.5, 'UZS');          // 1 234 567,50 soʻm

$coll = new Collator('uz');
$words = ['choy', 'olma', 'shahar', 'gʻoz', 'sabzi', 'oʻrik'];
$coll->sort($words);                                    // olma sabzi oʻrik gʻoz shahar choy

echo transliterator_transliterate('uz_Cyrl-uz_Latn', 'Тошкент шаҳри'); // Toshkent shahri
echo transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', 'Привет, мир'); // privet, mir

echo MessageFormatter::formatMessage('ru', '{n, plural, one{# файл} few{# файла} other{# файлов}}', ['n' => 3]);
```

## Size

A program that does not use intl links none of it (hello world: unchanged). The data a program links when it uses
each part, on Linux x86-64:

| Part | Added to the binary |
|---|---|
| `NumberFormatter` with all 24 locales | 1.7 MB |
| `NumberFormatter` with `PHPN_INTL_LOCALES=en` | 1.4 MB |
| `Normalizer` / `grapheme_*` (Unicode tables) | 650 KB |
| `Collator` with `PHPN_INTL_LOCALES=en` | 520 KB |
| `Collator` with all locales (+ `zh`, `ja`, `ko` Han collations) | 640 KB |
| `IntlBreakIterator` with `PHPN_INTL_LOCALES=en` | 325 KB |
| `IntlBreakIterator` with all locales (+ CJK line rules) | 390 KB |
| `Spoofchecker` | 285 KB |
| `Transliterator` (`Any-Latin`) | 670 KB |
| everything, all locales | 3.5 MB |

## Differences from ICU

The tables are generated from ICU 74.2; what they do not cover behaves as follows.

- **Locales**: only the generated ones (above); others fall back to their language, then to `en`. Calendars other than
  Gregorian are not available (`@calendar=...` is ignored).
- **Collator**: the characters of scripts outside the stored blocks (historic scripts) get ICU's weights for
  unassigned code points, and a few symbols whose root weight is an expansion with special tertiary weights
  (`〆`, some Vietnamese letters in `zh`) are not stored. Languages with a tailoring in ICU that is not generated
  (`sr`, `pl`, `sv`, ...) use the root order. The alternative CJK collations (`zh@collation=stroke`, `zhuyin`,
  `unihan`, `big5han`, `gb2312han`, `ja@collation=unihan`, `ko@collation=search`) are not available: they use the
  default collation of the language (`zh_Hant` / `zh_TW`, whose default in ICU is `stroke`, get pinyin). The Han
  collations of `zh`, `ja`, `ko` are only there when that locale is linked; otherwise Han characters use the root
  radical-stroke order. `CASE_LEVEL` and `HIRAGANA_QUATERNARY_MODE` are stored but not applied.
- **IntlBreakIterator**: ICU's dictionary-based segmentation (Thai, Lao, Khmer, Myanmar words and lines, Chinese and
  Japanese words) is not included: a run of those characters is one word / one line-break unit, where ICU splits it
  into dictionary words (Hangul has no dictionary in ICU either and matches). Only the locale variants of the
  generated locales exist (`el`, `fi`, `sv` sentence and word variants fall back to the root rules), and the
  `@lb=strict|loose|normal`, `@ss=standard` and `@lw=` keywords are ignored. `new IntlRuleBasedBreakIterator($rules)`
  with rule source text is not supported (ICU's rule compiler is not included): it throws like a rule syntax error;
  binary rules from `getBinaryRules()` work. `getIterator()` returns an `IntlIterator` (PHP: `InternalIterator`).
  `createTitleInstance()` reports the valid locale of the word rules (`de_DE` → `de`; ICU: the requested locale when
  ICU has data for it).
- **Transliterator**: the script transliterators are learned from ICU as character and character-pair tables
  (at the start of a word and inside one); rules that look further around a character are not covered (Thai-Latin is
  the least exact). The Latin-to-script inverses other than `Latin-Cyrillic` and `uz_Latn-uz_Cyrl` (`Latin-Greek`,
  `Latin-Katakana`, ...) exist as ids but leave the text unchanged. `listIDs()` lists the supported ids only.
  `createFromRules()` does not support contexts (`a } b > c`), variables or quantifiers.
- **MessageFormatter**: `parse()` handles messages with `none`/`number` arguments only.
- **Spoofchecker**: the confusable data is UTS #39 for Unicode 15.1 as in ICU 74.2; the allowed-locale scripts are
  generated for the locales known to the host ICU (`setAllowedLocales` of other locales allows nothing extra).
- **UConverter, ResourceBundle** are not implemented.

## Regenerating the data

```bash
php tools/gen-intl.php                     # everything (needs PHP with intl)
php tools/gen-intl.php --only coll         # one part: loc | unicode | coll | translit | brk | spoof
php tools/gen-intl.php --locales pt_BR     # add a locale
```

The generators check what they store: the collation elements of each character must rebuild ICU's sort key (also
each Han character of the `zh`, `ja` and `ko` tables), and the transliteration tables report how many random strings
they transliterate like ICU. The break rules are ICU's own binary rules (`getBinaryRules()`), so they are exact by
construction. `--only spoof` downloads `confusables.txt` and `ScriptExtensions.txt` of Unicode 15.1 (cached in the
system temp directory).
