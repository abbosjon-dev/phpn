# .phpn dialekti

`.phpn` — PHP'ning qisqa yozuvi. Kompilyatsiya paytida oddiy PHP'ga aylanadi (`phpn emit-php fayl.phpn`).

| `.phpn` | PHP |
|---|---|
| fayl boshida `<?php` shart emas | `<?php` |
| qator oxirida `;` ixtiyoriy | `;` |
| `fn nom($x) { ... }` | `function nom($x) { ... }` |
| `fn nom(): int => ifoda` | `function nom(): int { return ifoda; }` |
| `class Nuqta(public int $x, public int $y)` | konstruktorli klass |
| `state array $items = []` (Store ichida) | o'zgarsa UI qayta chiziladigan xossa |
| `use Phpn\Net\Ws` | `use Phpn\Net\Ws;` |

```php
class Vazifa(public int $id, public string $matn, public bool $tayyor = false) {
    fn belgilangan(): bool => $this->tayyor
}

class VazifaStore extends Store {
    state array $vazifalar = []

    fn qosh(string $matn) {
        $this->vazifalar[] = new Vazifa(count($this->vazifalar) + 1, $matn)
    }
    fn qolgan(): int => count(filter($this->vazifalar, fn ($v) => !$v->tayyor))
}
```

!!! warning "Ixtiyoriy `;`"
    `;` faqat qator oxirida tushirib qoldiriladi. Bir qatorli blokda kerak: `try { $x->y(); } catch (E $e) { }`.

## Yordamchi funksiyalar

| Funksiya | Vazifasi |
|---|---|
| `filter($a, fn)` | `array_values(array_filter(...))` |
| `first($a, fn)` | birinchi mos element yoki `null` |
| `remove_where($a, fn)` | mos elementlarsiz massiv |
| `group_by($a, 'kalit')` | kalit bo'yicha guruhlash |
| `validate_rules($in, $rules)` | qoidalar bo'yicha tekshirish ([Formalar](../ui/formalar.md#qoidalar)) |
