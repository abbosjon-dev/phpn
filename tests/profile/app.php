<?php
// CPU-bound program for the profiler smoke test (tests/profile.php)
final class Parser
{
    public function tokens(string $s): array
    {
        return preg_split('/\s+/', trim($s));
    }

    public function parse(string $s): array
    {
        $out = [];
        foreach ($this->tokens($s) as $t) {
            $out[] = strtoupper($t) . ':' . strlen($t);
        }
        return $out;
    }
}

function render(array $rows): string
{
    $html = '';
    foreach ($rows as $r) {
        $html .= '<li>' . htmlspecialchars($r) . '</li>';
    }
    return $html;
}

function hashAll(int $n): string
{
    $h = '';
    for ($i = 0; $i < $n; $i++) {
        $h = md5($h . $i);
    }
    return $h;
}

function handle(Parser $p, int $i): int
{
    $rows = $p->parse(str_repeat("alpha beta gamma delta $i ", 20));
    return strlen(render($rows));
}

$limit = (int)($argv[1] ?? 1);
$p = new Parser();
$total = 0;
$start = microtime(true);
while (microtime(true) - $start < 0.4 * $limit) {
    for ($i = 0; $i < 200; $i++) {
        $total += handle($p, $i);
    }
    hashAll(3000);
}
echo $total > 0 ? "done\n" : "fail\n";
