{use TaskStore as $store}
{use AuthStore as $auth}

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
            {* async: the request runs in the background, the spinner keeps turning *}
            {button primary full icon=check click={$store->startSync()}}{'sync.button'|t}{/button}
            {if $store->syncing}
                {spinner size=20}
            {elseif $store->syncResult}
                {text size=13 muted}{$store->syncResult}{if $store->syncedAt} · {$store->syncedAt}{/if}{/text}
            {/if}
            {divider}
            {toggle label=t('sync.live') value=$store->live change={$store->setLive($value)}}
            {if $store->live}
                {text size=12 color=($store->connected() ? 'success' : 'muted')}● {$store->connected() ? t('sync.connected') : t('sync.disconnected')}{/text}
            {/if}
        {/card}
        {card gap=8}
            {text bold}{'auth.account'|t}{/text}
            {if $auth->signedIn()}
                {text size=13 muted}{t('auth.signed_in_as', name: $auth->name)}{/text}
            {/if}
            {button full icon=settings click={go('/login')}}{$auth->signedIn() ? t('auth.manage') : t('auth.login')}{/button}
        {/card}
        {text muted size=12 align=center}phpn · one codebase, every platform{/text}
    {/body}
{/scaffold}
