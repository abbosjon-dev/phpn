# Runtime

## Qiymatlar

Har PHP qiymati C'da 16 baytli `Value` (tegli union): null, bool, int, float, string, array, object, closure.

| Tur | Model |
|---|---|
| Massiv | tartiblangan hash-jadval + packed rejim; **copy-on-write** (`rc > 1` bo'lsa yozishda nusxa) |
| Satr | o'zgarmas; `.=` amortizatsiyalangan O(1) |
| Obyekt | handle; xossalar slot'larda; `$this->x` → slot raqami, boshqalari chaqiruv joyidagi inline-kesh |
| Arifmetika | PHP 8: int to'lsa float, `"5" + 5`, `"abc" + 1` → TypeError, `==` jadvali |

## Tur chiqarish

Funksiya ichida faqat `int` yoki faqat `float` bo'ladigan lokal o'zgaruvchilar C'da `int64_t`/`double`.
Havola, `global`, closure `use`, `compact/extract` va to'lib ketishi mumkin bo'lgan amallar uni `Value`ga qaytaradi.

## Xotira

O'z allokator + konservativ **mark & sweep GC**:

- O'lcham sinflari bo'yicha 64 KB sahifalar (bitmap), katta bloklar alohida.
- Ildizlar: global o'zgaruvchilar, C steki va registrlar, generator steklari.
- Aylanma havolalar tozalanadi.
- `__destruct` — GC topganda keyingi statement boshida, qolganlari dastur oxirida (teskari tartibda).
- `PHPN_GC_STRESS=N` — har N ajratishda GC; `PHPN_GC_DEBUG=1` — statistika.

## Exception va generatorlar

- Exception: `setjmp`/`longjmp`; runtime xatolar ham ushlanadi.
- Generator: har biri o'z stekida, assemblerda kontekst almashtirish (x86_64 SysV, Win64, ARM64).
- Chaqiruv steki: `PHPN_FRAME` soya steki → stack trace.
