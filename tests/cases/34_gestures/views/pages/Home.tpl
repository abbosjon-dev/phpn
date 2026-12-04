{state $items = [['id' => 1, 'name' => 'Apple'], ['id' => 2, 'name' => 'Pear'], ['id' => 3, 'name' => 'Grape']]}
{scaffold}
    {appbar title="Gestures"}
    {body}
        {list $items as $it gap=10 refresh=reload}
            {card swipe={remove($it.id)} swipe_label="Delete" hold={echo "hold: " . $it.name . "\n"} tap={echo "tap: " . $it.name . "\n"}}
                {text}{$it.name}{/text}
            {/card}
        {/list}
    {/body}
{/scaffold}
{script}
function remove(int $id): void
{
    $items = array_values(array_filter($items, fn ($x) => $x['id'] !== $id));
    echo "swipe: $id (" . count($items) . " left)\n";
}

function reload(): void
{
    $items[] = ['id' => 9, 'name' => 'Pomegranate'];
    echo "refresh: " . count($items) . "\n";
}
{/script}
