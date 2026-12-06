<?php
// Router of `phpn playground` (php -S): every request goes to Phpn\Tools\Playground::handle().
// The configuration comes from PHPN_PLAY_* environment variables set by `phpn playground`.

declare(strict_types=1);

require __DIR__ . '/../../src/Tools/Playground.php';

\Phpn\Tools\Playground::fromEnv(dirname(__DIR__, 2))->handle();
return true;
