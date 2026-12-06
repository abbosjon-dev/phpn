<?php
// The gallery's stylesheet (docs/ui/styles.md). Checked when the app is built: an unknown property, selector,
// state or color is an error with this file's name and line. Used by views/pages/Styles.tpl.

return [
    // custom colors: one value (dark mode derives its own) or [light, dark]
    '@tokens' => [
        'brand' => '#7C3AED',
        'brand_soft' => ['#F3E8FF', '#2A1B4A'],
    ],

    '.hint' => ['size' => 12, 'muted' => true, 'wrap' => true],

    // states: hover, press and selection, with a short color transition
    'row.choices' => ['gap' => 8],
    'card.choice' => [
        'grow' => true,
        'pad_y' => 14,
        'pad_x' => 8,
        'gap' => 6,
        'align' => 'center',
        'bg' => 'surface',
        'transition' => 180,
        ':hover' => ['bg' => 'hover'],
        ':pressed' => ['bg' => 'primary_soft'],
        ':selected' => ['bg' => 'primary_soft', 'border_color' => 'primary', 'border_width' => 2, 'color' => 'primary'],
    ],
    'card.choice text' => ['size' => 13, 'font_weight' => 'semibold'],
    'button.pill' => [
        'radius' => 9999,
        'bg' => 'brand',
        'color' => 'white',
        'border' => false,
        ':hover' => ['bg' => 'primary'],
        ':pressed' => ['bg' => 'primary_hover'],
    ],

    // breakpoints: a column on phones, a row from @md (768 dp)
    'row.stats' => ['direction' => 'column', 'gap' => 8, '@md' => ['direction' => 'row', 'gap' => 12]],
    'card.stat' => ['direction' => 'row', 'align' => 'center', 'pad' => 14, 'gap' => 12, 'shadow' => 1,
        '@md' => ['direction' => 'column', 'align' => 'stretch', 'grow' => true, 'gap' => 4, 'pad' => 18]],
    '.stat-value' => ['size' => 24, 'font_weight' => 'bold', 'color' => 'brand'],
    '.stat-label' => ['size' => 11, 'color' => 'muted', 'upper' => true, 'letter_spacing' => 1, 'font_weight' => 'semibold'],

    // a child combinator and inheritance: the banner's text takes its color from the column
    'column.banner' => [
        'pad' => 16,
        'gap' => 4,
        'radius' => 14,
        'bg' => 'brand',
        'color' => 'white',
        'shadow' => 3,
        '@dark' => ['bg' => 'brand_soft', 'color' => 'brand'],
    ],
    'column.banner > title' => ['size' => 20],
];
