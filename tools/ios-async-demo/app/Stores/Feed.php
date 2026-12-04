<?php

namespace App\Stores;

use Phpn\Net\FetchError;
use Phpn\Store;

class Feed extends Store
{
    public bool $loading = false;
    public array $items = [];
    public string $error = '';
    public int $taps = 0;
    private int $pending = 0;

    public function __construct(private string $server) {}

    public function load(): void
    {
        $this->loading = true;
        $this->items = [];
        $this->error = '';
        $this->pending = 2;
        self::log('start ' . $this->server);
        foreach ([['id' => 'slow', 'ms' => 2000], ['id' => 'fast', 'ms' => 800]] as $q) {
            http($this->server)->async()->get('/slow', $q)
                ->then(function (array $r) {
                    $this->items[] = $r['id'] . ' (' . $r['ms'] . ' ms)';
                    self::log('loaded ' . $r['id']);
                })
                ->catch(function (FetchError $e) {
                    $this->error = $e->getMessage();
                    self::log('error ' . $e->getMessage());
                })
                ->finally(function () {
                    if (--$this->pending === 0) {
                        $this->loading = false;
                        self::log('done ' . implode(', ', $this->items) . ' (taps while loading: ' . $this->taps . ')');
                    }
                });
        }
        self::log('returned at once');
    }

    public function tap(): void
    {
        if ($this->loading) {
            $this->taps++;
        }
        self::log('tap: loading=' . json_encode($this->loading));
    }

    private static function log(string $s): void
    {
        fwrite(STDERR, "async: $s\n");
    }
}
