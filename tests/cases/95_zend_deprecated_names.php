<?php
// "_", "let" and "is" as names (PHP 8.4 / 8.6 deprecations), "readonly" as a function name; the compile-time ones
// are seen through error_get_last(), the run-time ones (define(), const, class_alias()) through the handler
namespace Foo\Bar {
    $last = error_get_last();
    echo $last['message'] ?? 'none', "\n";
    set_error_handler(function ($no, $msg) { echo "$no: $msg\n"; return true; });
    class is {}
    interface let {}
    function is() { return 'f'; }
    function readonly() { return 'r'; }
    const _ = 5;
    use stdClass as _;
    use const PHP_INT_MAX as let;
}

namespace Other {
    use function strlen as _;
    use function strlen as is;
}

namespace {
    enum _ { case A; }
    const LET = 1;
    define('is', 'x');
    define('foo\\is', 'y');
    define('Plain', 'z');
    define('is', 'again');
    class_alias('stdClass', 'Baz\\Is');
    class_alias('stdClass', 'Ok');
    var_dump(\Foo\Bar\is(), \Foo\Bar\readonly(), \Foo\Bar\_, LET, constant('is'), constant('foo\\is'));
    var_dump(new Baz\Is instanceof stdClass);
}
