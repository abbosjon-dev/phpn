<?php
// the helpers of test.php, in another file

function frames(array $trace): string
{
    $out = [];
    foreach ($trace as $f) {
        $fn = preg_replace('/^\{closure.*\}$/', '{closure}', $f['function']);
        $out[] = ($f['class'] ?? '') . ($f['type'] ?? '') . $fn . '@' . basename($f['file'] ?? '-') . ':' . ($f['line'] ?? '-')
            . (isset($f['object']) ? '[' . get_class($f['object']) . ']' : '') . (array_key_exists('args', $f) ? '+args' : '');
    }
    return implode(' < ', $out);
}

function fail_here(string $why): never
{
    throw new RuntimeException($why);
}
