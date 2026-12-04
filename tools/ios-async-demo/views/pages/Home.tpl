{use Feed as $feed}

{scaffold}
    {appbar title="Async http()"}
    {body gap=8}
        {button primary full click={$feed->load()}}Load{/button}
        {button full click={$feed->tap()}}Tap{/button}
        {if $feed->loading}{spinner}{/if}
        {foreach $feed->items as $it}{text}item: {$it}{/text}{/foreach}
        {if $feed->error}{text}error: {$feed->error}{/text}{/if}
    {/body}
{/scaffold}
