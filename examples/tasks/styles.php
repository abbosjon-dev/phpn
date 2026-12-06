<?php
// The look of the Tasks app (docs/ui/styles.md): templates name these classes (class="meta") instead of repeating
// sizes and gaps. Inline attributes still win, so values that depend on data (color=$task->color()) stay there.

return [
    // a task in the list (components/TaskCard.tpl)
    'card.task' => ['row' => true, 'gap' => 12],
    'card.task > column' => ['gap' => 2],
    'card.task row' => ['gap' => 6],
    '.meta' => ['size' => 12],

    // the cards of Settings, Login and Detail
    'card.panel' => ['gap' => 8],
    'card.form' => ['gap' => 10],
    'row.info' => ['gap' => 8],
    'row.actions' => ['gap' => 10],

    // small print
    '.caption' => ['size' => 13, 'muted' => true],
    '.label' => ['size' => 13, 'muted' => true, 'bold' => true],
    '.footer' => ['size' => 12, 'muted' => true, 'text_align' => 'center'],
];
