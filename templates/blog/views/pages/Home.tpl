{use BlogStore as $blog}
{state $settings = false}

{scaffold}
    {appbar title="__APP_TITLE__"}
        {icon_button icon=settings click={$settings = true}}
    {/appbar}

    {* pull down to refresh *}
    {body gap=12 refresh=reloadPosts}
        {if $blog->error}
            {card gap=8}
                {text wrap color=danger}{$blog->error}{/text}
                {button small icon=check click={$blog->refresh()}}Retry{/button}
            {/card}
        {/if}
        {foreach $blog->posts as $p}
            {PostCard post=$p}
        {foreachelse}
            {if $blog->loading}
                {center}{spinner}{/center}
            {elseif !$blog->error}
                {empty_state icon=list title="No posts yet" subtitle="Write one in the admin area: /admin"}
            {/if}
        {/foreach}
        {if $blog->page < $blog->lastPage && $blog->posts}
            {button full click={$blog->more()}}{if $blog->loading}Loading…{else}Older posts{/if}{/button}
        {/if}
    {/body}

    {sheet bind=$settings title="Blog server"}
        {input bind=$blog->server label="Address" full}
        {button primary full icon=check click={$blog->refresh(); $settings = false}}Connect{/button}
    {/sheet}
{/scaffold}

{script}
function reloadPosts(): void
{
    $blog->refresh();
}
{/script}
