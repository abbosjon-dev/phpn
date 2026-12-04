# Errors and stack traces

## Compile errors

rustc style: file and line, the source line, a `^~~~` marker and a hint.

```
error: Call to undefined function strlenn()
  --> app.php:3
  |
2 | $s = "a";
3 | echo strlenn($s);
  |      ^~~~~~~
  = help: did you mean `strlen()`?
```

Template (`.tpl`) errors point to the original file and line. Colors: `PHPN_COLOR=1` / `NO_COLOR`.
For editors: `phpn check file --format=json`.

## Runtime errors

- Uncaught exception output is byte-for-byte identical to PHP (`PHP Fatal error: Uncaught ...` plus the stack trace).
- `getTrace()`, `getTraceAsString()`, `getLine()`, `getFile()` work (shadow call stack).
- Infinite recursion → a `Maximum call stack size` error.
- Errors such as `intdiv(1, 0)` and `null->method()` can be caught with `catch` (`DivisionByZeroError`, `Error`).
