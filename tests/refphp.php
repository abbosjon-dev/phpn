<?php

declare(strict_types=1);

/**
 * The real PHP that differential tests and benchmarks compare phpn against: $PHPN_PHP when set, otherwise the newest
 * /opt/php*\/bin/php (e.g. /opt/php86/bin/php, a PHP built from source), otherwise `php` from PATH.
 * The scripts themselves may run on an older PHP: only the reference output comes from this one.
 */
function phpnRefPhp(): string
{
    static $php = null;
    if ($php !== null) {
        return $php;
    }
    $env = getenv('PHPN_PHP');
    if ($env !== false && $env !== '') {
        return $php = $env;
    }
    $found = array_filter(glob('/opt/php[0-9]*/bin/php') ?: [], 'is_executable');
    usort($found, fn ($a, $b) => strnatcmp($b, $a));
    return $php = $found[0] ?? 'php';
}
