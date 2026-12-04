{state $count = 0, $open = false}

{scaffold}
    {appbar title="Home"}
    {body}
        {text}Count: {$count}{/text}
        {button full click={$count = $count + 1; echo "count: $count\n"}}Add one{/button}
        {button full click={go('/item/7')}}Open item{/button}
        {button primary full click={$open = true}}Options{/button}
    {/body}
    {sheet bind=$open title="Options" close={echo "sheet: dismissed\n"}}
        {text muted}Drag down or tap outside to close{/text}
        {button full click={echo "sheet: alpha\n"; $open = false}}Alpha{/button}
        {button full click={echo "sheet: beta\n"; $open = false}}Beta{/button}
    {/sheet}
    {TabBar}
{/scaffold}
