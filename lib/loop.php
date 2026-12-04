<?php
// phpn: the background task loop shared by WebSocket clients and async HTTP requests.

/**
 * Background tasks (WebSocket, async http()): run every frame in a UI app (Phpn\Ui\Ui::run), elsewhere via
 * PhpnLoop::run() (one pass) or PhpnLoop::wait() (until nothing is left in flight).
 */
final class PhpnLoop
{
    /** @var list<\Closure(): bool> returning true triggers a UI redraw */
    public static array $tasks = [];
    /** operations in flight that want the UI loop to wake up often (async requests): the UI polls every ~16 ms */
    public static int $busy = 0;
    /** set by the transport: sleeps a few milliseconds and lets the network make progress (web: yields to the browser) */
    public static ?\Closure $idle = null;

    public static function run(): bool
    {
        $changed = false;
        foreach (self::$tasks as $t) {
            if ($t()) {
                $changed = true;
            }
        }
        return $changed;
    }

    /** console programs: run the tasks until nothing is in flight (or $timeout seconds pass); false — timed out */
    public static function wait(float $timeout = 0): bool
    {
        $end = $timeout > 0 ? microtime(true) + $timeout : 0;
        while (true) {
            self::run();
            if (self::$busy <= 0) {
                return true;
            }
            if ($end > 0 && microtime(true) >= $end) {
                return false;
            }
            self::sleep(2);
        }
    }

    /** a short pause that lets network events arrive */
    public static function sleep(int $ms): void
    {
        $f = self::$idle;
        if ($f !== null) {
            $f($ms);
        } else {
            usleep($ms * 1000);
        }
    }
}
