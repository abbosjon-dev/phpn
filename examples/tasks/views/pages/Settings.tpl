{use TaskStore as $store}
{state $result = ''}

{scaffold}
    {appbar title=t('settings.title') back}
    {body}
        {card gap=8}
            {toggle label=t('settings.dark') bind=$app->dark}
            {divider}
            {text size=13 muted bold}{'settings.language'|t}{/text}
            {segmented bind=$app->locale options=['en' => 'English', 'uz' => "O'zbekcha"]}
            {divider}
            {row}
                {text}{'settings.total'|t}{/text}
                {spacer}
                {text bold}{count($store->tasks)}{/text}
            {/row}
            {row}
                {text}{'settings.version'|t}{/text}
                {spacer}
                {text muted}{$app->version}{/text}
            {/row}
        {/card}
        {card gap=10}
            {text bold}{'sync.title'|t}{/text}
            {input bind=$store->server label=t('sync.address') full}
            {button primary full icon=check click=sync}{'sync.button'|t}{/button}
            {if $result}{text size=13 muted}{$result}{if $store->syncedAt} · {$store->syncedAt}{/if}{/text}{/if}
            {divider}
            {toggle label=t('sync.live') value=$store->live change={$store->setLive($value)}}
            {if $store->live}
                {text size=12 color=($store->connected() ? 'success' : 'muted')}● {$store->connected() ? t('sync.connected') : t('sync.disconnected')}{/text}
            {/if}
        {/card}
        {text muted size=12 align=center}phpn · one codebase, every platform{/text}
    {/body}
{/scaffold}

{script}
function sync(): void
{
    try {
        $result = $store->sync();
    } catch (FetchError $e) {
        $result = $e->offline() ? t('sync.unreachable') : t('sync.error', message: $e->getMessage());
    }
}
{/script}
