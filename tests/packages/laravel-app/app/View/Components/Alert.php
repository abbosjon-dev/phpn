<?php

namespace App\View\Components;

use Illuminate\View\Component;

/** a class component: <x-alert type="warning" :dismissible="true">...</x-alert> */
class Alert extends Component
{
    public function __construct(public string $type = 'info', public bool $dismissible = false, public ?string $title = null)
    {
    }

    public function icon(): string
    {
        return match ($this->type) {
            'warning' => '!',
            'success' => '+',
            default => 'i',
        };
    }

    public function isLoud(string $level): bool
    {
        return $this->type === $level;
    }

    public function render()
    {
        return $this->view('components.alert');
    }
}
