<?php
// extends another data file with a static require (as Carbon's locale files do)
return array_replace_recursive(require __DIR__ . '/en.php', [
    'hello' => 'Hallo',
    'months' => ['Januar', 'Februar', 'März'],
    'plural' => static function (int $n): string {
        return $n === 1 ? 'eins' : 'viele';
    },
    'file' => basename(__FILE__),
]);
