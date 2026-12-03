<?php
declare(strict_types=1);

function strict_int(int $x): int { return $x * 2; }
function strict_float(float $x): float { return $x / 2; }
function strict_ret(): string { return 42; }
