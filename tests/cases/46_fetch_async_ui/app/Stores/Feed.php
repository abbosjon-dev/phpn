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
    /** pages built (one per rendered frame) while loading */
    public int $frames = 0;

    public function __construct(private string $server) {}

    public function load(): void
    {
        $this->loading = true;
        $this->frames = 0;
        echo "load: start\n";
        http($this->server)->async()->get('/slow', ['ms' => 2500, 'id' => 'feed'])
            ->then(function (array $r) {
                $this->items[] = $r['id'];
                echo 'loaded: ', $r['id'], ' (frames while loading: ', $this->frames >= 5 ? '5+' : $this->frames, ', taps: ', $this->taps, ")\n";
            })
            ->catch(function (FetchError $e) {
                $this->error = $e->getMessage();
            })
            ->finally(function () {
                $this->loading = false;
            });
        echo "load: returned at once\n";
    }

    public function tap(): void
    {
        $this->taps++;
        echo 'tap: loading=', json_encode($this->loading), "\n";
    }

    public function frame(): string
    {
        if ($this->loading) {
            $this->frames++;
        }
        return '';
    }
}
