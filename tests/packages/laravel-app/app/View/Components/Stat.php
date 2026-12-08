<?php

namespace App\View\Components;

use Illuminate\View\Component;

/** a class component with an inline template */
class Stat extends Component
{
    public function __construct(public string $label, public int|float $value = 0)
    {
    }

    public function render()
    {
        return <<<'BLADE'
<span {{ $attributes->class(['stat', 'stat-big' => $value > 50]) }}><b>{{ $value }}</b> {{ $label }}</span>
BLADE;
    }
}
