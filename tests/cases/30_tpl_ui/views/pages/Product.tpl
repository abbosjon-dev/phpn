{props int $id, string $name}
{state $qty = 1}
{scaffold}
    {appbar title="{$name} #{$id}" back}
    {body}
        {list range(1, 30) as $k gap=4}
            {row}
                {text}Row {$k}{/text}
                {spacer}
                {button small click={pick($k)}}pick{/button}
            {/row}
        {/list}
    {/body}
{/scaffold}
{script}
function pick(int $k): void
{
    $qty += $k;
    echo "$name: picked $k (total $qty, id $id)\n";
}
{/script}
