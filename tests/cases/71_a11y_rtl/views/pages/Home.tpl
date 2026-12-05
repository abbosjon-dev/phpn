{state $name = '', $agree = false, $wifi = true, $vol = 40, $items = ['One', 'Two', 'Three']}

{scaffold}
    {appbar title="Settings"}
    {body gap=8}
        {title}Profile{/title}
        {input bind=$name label="Name" hint="Your name" enter={echo 'name: ' . json_encode($value) . "\n"}}
        {checkbox bind=$agree label="Agree" change={echo 'agree: ' . ($value ? 'yes' : 'no') . "\n"}}
        {toggle bind=$wifi label="Wi-Fi" change={echo 'wifi: ' . ($value ? 'on' : 'off') . "\n"}}
        {row gap=8}
            {button primary click={echo "saved\n"}}Save{/button}
            {icon_button icon="trash" label="Delete" click={echo "deleted\n"}}
            {card tap={echo "card\n"} padding=8}{text}Open details{/text}{/card}
        {/row}
        {progress value=0.25}
        {row gap=8}
            {image src="assets/logo.png" width=24 height=24 alt="Company logo"}
            {image src="assets/logo.png" width=24 height=24}
            {image src="assets/logo.png" width=24 height=24 alt=""}
            {text label="Status: online"}●{/text}
        {/row}
        {list $items as $it height=132 row_height=44 gap=0 label="Order" reorder={move($from, $to)}}
            {row gap=8}{handle}{text}{$it}{/text}{/row}
        {/list}
        {button click={go('/rtl')}}Right to left{/button}
    {/body}
{/scaffold}

{script}
function move(int $from, int $to): void
{
    $x = array_splice($items, $from, 1);
    array_splice($items, $to, 0, $x);
    echo 'order: ' . implode(' ', $items) . "\n";
}
{/script}
