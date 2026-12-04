{props int $id}

{scaffold}
    {appbar title="Item {$id}" back}
    {body}
        {text}Item number {$id}{/text}
        {button full click={echo "item: $id\n"}}Ping{/button}
    {/body}
    {TabBar}
{/scaffold}
