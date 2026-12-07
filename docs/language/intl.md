# intl (without ICU)

phpn implements the classes and functions of PHP's `intl` extension without linking ICU. The locale data, the
Unicode tables, the collation elements and the transliteration tables are compact tables generated from CLDR/ICU
by `tools/gen-intl.php` and committed in `runtime/intl/`. A program links them only when it uses intl, and only the
parts it uses:

| Module | Linked when the program uses | Data |
|---|---|---|
| `intl` | `NumberFormatter`, `IntlDateFormatter`, `MessageFormatter`, `IntlCalendar`, `IntlTimeZone`, `Locale` | the configured locales (`runtime/intl/loc_*.h`) |
| `intl_text` | `Normalizer`, `IntlChar`, `grapheme_*`, `idn_*` | Unicode 15.1 tables (`unicode.h`) |
| `intl_coll` | `Collator`, `collator_*` | collation elements (`coll.h`) |
| `intl_translit` | `Transliterator`, `transliterator_*` | transliteration tables (`translit.h`) |
| `intl_base` | `intl_get_error_code/message`, `intl_error_name`, `IntlException` | — |

The output is checked against PHP 8.3 with ICU 74.2 (`tests/cases/78_intl_*.php`), on every target. Its output is pinned in `78_intl_*.expected`, because hosts with another ICU version (e.g. Homebrew PHP on macOS) format some values differently; regenerate those files with a PHP built against ICU 74.2 when the tables are regenerated.

## Locales

The generated locales are `en`, `en_GB`, `en_US`, `en_US_POSIX`, `uz`, `uz_Cyrl`, `uz_UZ`, `uz_Cyrl_UZ`, `ru`, `ru_RU`,
`de`, `de_DE`, `fr`, `fr_FR`, `es`, `es_ES`, `tr`, `tr_TR`, `ar`, `ar_EG`, `ja`, `ja_JP`, `zh`, `zh_CN`
(`runtime/intl/locales.json`). A program links the locales it needs, from the first of:

1. `PHPN_INTL_LOCALES=en,ru` in the environment of `phpn build`;
2. `"intl": {"locales": ["en", "ru"]}` in `phpn.json`;
3. the languages of the project's `lang/*.json` files;
4. otherwise every generated locale.

`en` and `en_US_POSIX` (ICU's default locale when `LANG` is not set) are always linked, with the region variants of
each linked language (`tr` → `tr_TR`). Asking for a locale that was not generated is a build error.

A locale that is not linked falls back to its parent (`uz_UZ` → `uz`) and then to `en`, as ICU falls back to root.
To add a locale, generate it with the host's PHP + intl: `php tools/gen-intl.php --locales pt_BR,ko`.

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
  (`@collation=phonebook`), `ar`, `ja`, `zh` and `en_US_POSIX` (script reordering, letters such as `ch`, `oʻ`, `ñ`,
  `ı`).
- **Normalizer**: NFC, NFD, NFKC, NFKD, NFKC_Casefold; `isNormalized`, `getRawDecomposition`.
- **Transliterator**: `Any-Latin`, `Latin-ASCII`, `Cyrillic-Latin`, `Latin-Cyrillic`, `uz_Cyrl-uz_Latn`,
  `uz_Latn-uz_Cyrl`, `Greek-Latin`, `Arabic-Latin`, `Hebrew-Latin`, `Armenian-Latin`, `Georgian-Latin`,
  `Hiragana-Latin`, `Katakana-Latin`, `Hangul-Latin`, `Han-Latin`, `Thai-Latin`, `Devanagari-Latin`,
  `Hiragana-Katakana`, `Katakana-Hiragana`, `Lower`, `Upper`, `Title`, `NFC/NFD/NFKC/NFKD`, `Remove`, `Null`,
  `Any-Hex`, `Hex-Any`; compound ids (`Any-Latin; Latin-ASCII; Lower()`), filters (`[:Nonspacing Mark:] Remove`,
  `[:Latin:] Upper`, `[^a-z]`), `createInverse`, `REVERSE`, `start`/`end` offsets, and `createFromRules` with plain
  `a > b;` rules and `::Id;` steps.
- **grapheme_\***: all functions (extended grapheme clusters of Unicode 15.1, emoji sequences, Indic conjuncts).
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
| `Collator` | 400 KB |
| `Transliterator` (`Any-Latin`) | 670 KB |
| everything, all locales | 2.9 MB |

## Differences from ICU

The tables are generated from ICU 74.2; what they do not cover behaves as follows.

- **Locales**: only the generated ones (above); others fall back to their language, then to `en`. Calendars other than
  Gregorian are not available (`@calendar=...` is ignored).
- **Collator**: Han characters (CJK ideographs) are ordered by code point (ICU: radical-stroke order, or pinyin / JIS
  order in the `zh` / `ja` tailorings), so their `getSortKey()` bytes differ from ICU; the characters of scripts outside
  the stored blocks (historic scripts, CJK extensions) get ICU's weights for unassigned code points. Languages with a
  tailoring in ICU that is not generated (`sr`, `pl`, `sv`, ...) use the root order. `CASE_LEVEL` and
  `HIRAGANA_QUATERNARY_MODE` are stored but not applied. `sort()` with `SORT_REGULAR` compares numeric strings as
  numbers like PHP, but equal elements can end up in a different order than PHP's (PHP's sort is not stable for
  `Collator`).
- **Transliterator**: the script transliterators are learned from ICU as character and character-pair tables
  (at the start of a word and inside one); rules that look further around a character are not covered (Thai-Latin is
  the least exact). The Latin-to-script inverses other than `Latin-Cyrillic` and `uz_Latn-uz_Cyrl` (`Latin-Greek`,
  `Latin-Katakana`, ...) exist as ids but leave the text unchanged. `listIDs()` lists the supported ids only.
  `createFromRules()` does not support contexts (`a } b > c`), variables or quantifiers.
- **MessageFormatter**: `parse()` handles messages with `none`/`number` arguments only.
- **IntlBreakIterator, Spoofchecker, UConverter, ResourceBundle** are not implemented.

## Regenerating the data

```bash
php tools/gen-intl.php                     # everything (needs PHP with intl)
php tools/gen-intl.php --only coll         # one part: loc | unicode | coll | translit
php tools/gen-intl.php --locales pt_BR     # add a locale
```

The generators check what they store: the collation elements of each character must rebuild ICU's sort key, and
the transliteration tables report how many random strings they transliterate like ICU.
