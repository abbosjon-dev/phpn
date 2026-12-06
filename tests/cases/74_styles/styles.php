<?php

return [
    '@tokens' => [
        'brand' => '#7C3AED',
        'brand_soft' => ['#F3E8FF', '#2E1065'],
    ],
    // type < class < type.class < inline
    'card' => ['pad' => 10, 'radius' => 8, 'gap' => 2],
    '.task' => ['pad' => 12, 'gap' => 4, 'radius' => 4],
    'card.task' => [
        'pad' => 16,
        'shadow' => 2,
        'bg' => 'surface',
        'transition' => 0,
        ':hover' => ['bg' => 'primary_soft'],
        ':pressed' => ['bg' => 'brand_soft'],
        '@dark' => ['bg' => 'brand_soft', ':hover' => ['bg' => 'brand']],
        '@md' => ['pad' => 24],
    ],
    'card text' => ['size' => 15],
    '.note' => ['color' => 'muted', 'size' => 13],
    // the child combinator and responsive direction
    'row.toolbar' => ['gap' => 6, 'direction' => 'column', '@md' => ['direction' => 'row', 'gap' => 10]],
    'row.toolbar > button' => ['small' => true, 'bg' => 'brand', 'color' => 'white', 'radius' => 6],
    'card button' => ['ghost' => true],
    // inherited text properties
    'column.inherit' => ['color' => 'danger', 'size' => 18, 'font_weight' => 'bold', 'letter_spacing' => 1],
    // only on large windows
    '.side' => ['hidden' => true, '@lg' => ['hidden' => false]],
    'checkbox' => [':checked' => ['margin_left' => 12]],
    '.box' => ['margin' => 8, 'pad_x' => 20, 'pad_y' => 4, 'min_height' => 60, 'opacity' => 0.5, 'border' => 'accent', 'border_width' => 2],
    '.chip' => ['pad_x' => 10, 'pad_y' => 2, 'radius' => 9999, 'bg' => 'brand_soft', 'color' => 'brand', 'size' => 12, 'line_height' => 1.6],
];
