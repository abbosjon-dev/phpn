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
- Fatal errors (`Allowed memory size of ... exhausted`, `trigger_error(..., E_USER_ERROR)`, ...) are printed as
  PHP 8.5+ prints them: `PHP Fatal error:  <message> in <file> on line <n>`, then the stack trace
  (`fatal_error_backtraces`, on by default; `ini_set('fatal_error_backtraces', '0')` or `phpn build -d
  fatal_error_backtraces=0` turns it off). A builtin that raised the error is the trace's first frame
  (`#0 app.php(3): str_repeat()`); the memory limit error shows only that frame and discards the output buffers,
  as PHP 8.6 does. `error_get_last()` in a shutdown function has the error and, except for the memory limit, its
  `trace`.
- `getTrace()`, `getTraceAsString()`, `getLine()`, `getFile()` work (shadow call stack).
- Infinite recursion → a `Maximum call stack size` error.
- Errors such as `intdiv(1, 0)` and `null->method()` can be caught with `catch` (`DivisionByZeroError`, `Error`).
