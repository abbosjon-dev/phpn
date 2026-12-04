# Xatolar va stack trace

## Kompilyatsiya xatolari

rustc uslubida: fayl va qator, manba qatori, `^~~~` belgisi va yordam.

```
xato: Call to undefined function strlenn()
  --> app.php:3
  |
2 | $s = "a";
3 | echo strlenn($s);
  |      ^~~~~~~
  = yordam: balki `strlen()` demoqchisiz?
```

Shablon (`.tpl`) xatolari asl fayl va qatorga ko'rsatiladi. Ranglar: `PHPN_COLOR=1` / `NO_COLOR`.
Muharrir uchun: `phpn check fayl --format=json`.

## Ishlash vaqtidagi xatolar

- Ushlanmagan exception chiqishi PHP bilan baytma-bayt bir xil (`PHP Fatal error: Uncaught ...` va stack trace).
- `getTrace()`, `getTraceAsString()`, `getLine()`, `getFile()` ishlaydi (soya chaqiruv steki).
- Cheksiz rekursiya → `Maximum call stack size` xatosi.
- `intdiv(1, 0)`, `null->metod()` kabi xatolar `catch` bilan ushlanadi (`DivisionByZeroError`, `Error`).
