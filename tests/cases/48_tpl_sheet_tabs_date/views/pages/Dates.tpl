{state $f = form(due: 'required|date')->fill(['due' => '2026-05-10'])}
{state $open = false, $day = '2026-05-10'}

{scaffold}
    {appbar title="Dates"}
    {body}
        {date_picker form=$f name=due label="Due date" min="2026-05-05" max="2026-06-15" clearable change={echo "due: " . ($value ?? "none") . "\n"}}
        {button full click={$open = true}}Pick in a sheet{/button}
        {text}Picked: {$day}{/text}
        {button primary full click={$f->submit(save)}}Save{/button}
    {/body}
    {sheet bind=$open title="Choose a day"}
        {date_picker inline bind=$day min="2026-05-05" change={echo "inline: $value\n"}}
        {button primary full click={$open = false}}Done{/button}
    {/sheet}
    {TabBar}
{/scaffold}

{script}
function save(array $d): void
{
    echo 'saved: ' . json_encode($d) . "\n";
}
{/script}
