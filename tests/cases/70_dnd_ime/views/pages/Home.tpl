{state $items = ['Apples', 'Bread', 'Cheese', 'Dates', 'Eggs', 'Flour', 'Grapes', 'Honey', 'Ice', 'Jam', 'Kale', 'Lemons'], $basket = [], $word = '', $note = ''}

{scaffold}
    {appbar title="Drag and drop"}
    {body gap=8}
        {input bind=$word hint="Word" enter={echo 'word: ' . json_encode($value, JSON_UNESCAPED_UNICODE) . "\n"}}
        {textarea bind=$note rows=2 hint="Note" submit={echo 'note: ' . json_encode($value, JSON_UNESCAPED_UNICODE) . "\n"}}
        {row gap=8}
            {card drag="star" padding=12}{text}Star{/text}{/card}
            {card drag="moon" padding=12}{text}Moon{/text}{/card}
            {card grow padding=12 drop={$basket[] = $value; echo 'basket: ' . implode(' ', $basket) . "\n"} files={echo 'files: ' . implode(', ', $value) . "\n"}}
                {text}Basket ({count($basket)}){/text}
            {/card}
        {/row}
        {list $items as $it height=264 row_height=44 gap=0 reorder={move($from, $to)}}
            {row gap=8}
                {handle}
                {text}{$it}{/text}
            {/row}
        {/list}
    {/body}
{/scaffold}

{script}
function move(int $from, int $to): void
{
    $x = array_splice($items, $from, 1);
    array_splice($items, $to, 0, $x);
    echo "reorder: $from -> $to: " . implode(' ', array_slice($items, 0, 6)) . "\n";
}
{/script}
