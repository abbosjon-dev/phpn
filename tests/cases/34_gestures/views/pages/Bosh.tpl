{state $items = [['id' => 1, 'nom' => 'Olma'], ['id' => 2, 'nom' => 'Nok'], ['id' => 3, 'nom' => 'Uzum']]}
{scaffold}
    {appbar title="Imo-ishoralar"}
    {body}
        {list $items as $it gap=10 refresh=yangila}
            {card swipe={ochir($it.id)} swipe_label="O'chirish" hold={echo "hold: " . $it.nom . "\n"} tap={echo "tap: " . $it.nom . "\n"}}
                {text}{$it.nom}{/text}
            {/card}
        {/list}
    {/body}
{/scaffold}
{script}
function ochir(int $id): void
{
    $items = array_values(array_filter($items, fn ($x) => $x['id'] !== $id));
    echo "swipe: $id (qoldi " . count($items) . ")\n";
}

function yangila(): void
{
    $items[] = ['id' => 9, 'nom' => 'Anor'];
    echo "refresh: " . count($items) . "\n";
}
{/script}
