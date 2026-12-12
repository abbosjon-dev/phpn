<?php

declare(strict_types=1);

namespace Blog;

/**
 * Numbers for /admin/stats: comments a day for the last days, and the bar chart of them as SVG made on the server
 * (no script, no outside library; the colours come from style.css, so it follows the light and dark theme).
 */
final class Stats
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Comments received a day (all but spam) for the last $days days up to today (UTC), oldest first, days without
     * comments included.
     * @return list<array{day: string, count: int}>
     */
    public function commentsPerDay(int $days = 30, ?int $now = null): array
    {
        $now ??= time();
        $first = gmdate('Y-m-d', $now - ($days - 1) * 86400);
        $counts = [];
        foreach ($this->db->all("SELECT SUBSTR(created_at, 1, 10) AS day, COUNT(*) AS n FROM comments
            WHERE created_at >= ? AND status <> 'spam' GROUP BY SUBSTR(created_at, 1, 10)", ["$first 00:00:00"]) as $r) {
            $counts[(string)$r['day']] = (int)$r['n'];
        }
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = gmdate('Y-m-d', $now - $i * 86400);
            $out[] = ['day' => $day, 'count' => $counts[$day] ?? 0];
        }
        return $out;
    }

    /**
     * A bar chart of commentsPerDay() as an inline SVG: one bar a day with its number in a <title> (shown on
     * hover), the day of the month under every fifth bar, grid lines with the scale. $label is the chart's
     * accessible name; $dayTitle formats a bar's title from the date and the count.
     * @param list<array{day: string, count: int}> $days
     * @param callable(string, int): string $dayTitle
     */
    public static function chart(array $days, string $label, callable $dayTitle): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $w = 720;
        $h = 220;
        [$left, $right, $top, $bottom] = [34, 8, 12, 26];
        $plotW = $w - $left - $right;
        $plotH = $h - $top - $bottom;
        $max = max([1, ...array_column($days, 'count')]);
        // a round scale: 1, 2, 5, 10, 20, 50 ... per grid line, at most 4 lines
        $step = 1;
        for ($i = 0; $step * 4 < $max; $i++) {
            $step = [1, 2, 5][($i + 1) % 3] * 10 ** intdiv($i + 1, 3);
        }
        $topValue = (int)(ceil($max / $step) * $step);
        $n = max(1, count($days));
        $slot = $plotW / $n;
        $bar = max(2.0, $slot * 0.7);
        $svg = sprintf('<svg class="chart" viewBox="0 0 %d %d" width="%d" height="%d" role="img" aria-label="%s" xmlns="http://www.w3.org/2000/svg">',
            $w, $h, $w, $h, $e($label));
        $svg .= '<title>' . $e($label) . '</title>';
        for ($v = 0; $v <= $topValue; $v += $step) {
            $y = round($top + $plotH - $plotH * $v / $topValue, 1);
            $svg .= sprintf('<line class="grid" x1="%d" x2="%d" y1="%s" y2="%s"/>', $left, $w - $right, $y, $y);
            $svg .= sprintf('<text class="axis" x="%d" y="%s" text-anchor="end">%d</text>', $left - 6, $y + 4, $v);
        }
        foreach ($days as $i => $d) {
            $x = round($left + $slot * $i + ($slot - $bar) / 2, 1);
            $bh = round($plotH * $d['count'] / $topValue, 1);
            $bh = $d['count'] > 0 ? $bh : 1.0; // days without comments: a thin line
            $svg .= sprintf('<rect class="bar%s" x="%s" y="%s" width="%s" height="%s" rx="1.5"><title>%s</title></rect>',
                $d['count'] === 0 ? ' zero' : '', $x, round($top + $plotH - $bh, 1), round($bar, 1), $bh, $e($dayTitle($d['day'], $d['count'])));
            if ($i % 5 === 0 || $i === $n - 1) {
                $svg .= sprintf('<text class="axis" x="%s" y="%d" text-anchor="middle">%d</text>', round($x + $bar / 2, 1), $h - 8, (int)substr($d['day'], 8, 2));
            }
        }
        return $svg . '</svg>';
    }
}
