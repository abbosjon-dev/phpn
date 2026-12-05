<?php
// exec(), system(), passthru(): the command runs through /bin/sh -c (cmd.exe on Windows); output is read by
// the runtime (__exec in runtime/stdlib.c). Not available in the browser (web target).

function exec(string $command, mixed &$output = null, mixed &$result_code = null): string|false
{
    [$out, $lines, $code] = __exec($command, 0);
    if (!is_array($output)) {
        $output = [];
    }
    foreach ($lines as $l) {
        $output[] = $l;
    }
    $result_code = $code;
    return $out === false ? false : ($lines === [] ? '' : $lines[count($lines) - 1]);
}

function system(string $command, mixed &$result_code = null): string|false
{
    [$out, $lines, $code] = __exec($command, 1);
    $result_code = $code;
    return $out === false ? false : ($lines === [] ? '' : $lines[count($lines) - 1]);
}

function passthru(string $command, mixed &$result_code = null): ?bool
{
    [$out, , $code] = __exec($command, 2);
    $result_code = $code;
    return $out === false ? false : null;
}
