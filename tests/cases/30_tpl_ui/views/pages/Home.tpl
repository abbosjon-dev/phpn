{use Counter as $h}
{state $name = '', $choice = 'b', $flag = false}

{scaffold}
    {appbar title="Home {$h->n}"}
    {body gap=8}
        {Panel title="counter" highlight}
            {row}
                {text}n = {$h->n}{/text}
                {spacer}
                {button primary small click={$h->increment(5)}}+5{/button}
            {/row}
        {/Panel}
        {input bind=$name hint="Name" change=typed enter={greet($value)}}
        {segmented bind=$choice options=['a' => 'A', 'b' => 'B'] change={echo "choice: $value\n"}}
        {checkbox bind=$flag label="Flag" change={echo 'flag: ' . json_encode($value) . "\n"}}
        {foreach ['apple', 'pear'] as $i => $m}
            {text size=12}{$m@iteration}. {$m|capitalize}{if $m@last} (last){/if}{/text}
        {/foreach}
        {await $h->slow() as $result}
            {loading}{spinner}{/loading}
            {text}{$result}{/text}
        {/await}
        {button full click={go('/product/7/Tea')}}Open{/button}
    {/body}
{/scaffold}

{script}
function typed(string $v): void
{
    if (strlen($v) === 3) {
        echo "name: $v\n";
    }
}

function greet(string $who): void
{
    echo "Hello, $who! (state: $name)\n";
    $name = '';
}
{/script}
