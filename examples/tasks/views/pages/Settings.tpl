{use TaskStore as $store}
{use AuthStore as $auth}

{scaffold}
    {appbar title=t('settings.title') back}
    {body}
        {card class="panel"}
            {toggle label=t('settings.dark') bind=$app->dark}
            {divider}
            {text class="label"}{'settings.language'|t}{/text}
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
        {card class="form"}
            {text bold}{'sync.title'|t}{/text}
            {input bind=$store->server label=t('sync.address') full}
            {* async: the request runs in the background, the spinner keeps turning *}
            {button primary full icon=check click={$store->startSync()}}{'sync.button'|t}{/button}
            {if $store->syncing}
                {spinner size=20}
            {elseif $store->syncResult}
                {text class="caption"}{$store->syncResult}{if $store->syncedAt} · {$store->syncedAt}{/if}{/text}
            {/if}
            {divider}
            {toggle label=t('sync.live') value=$store->live change={$store->setLive($value)}}
            {if $store->live}
                {text class="meta" color=($store->connected() ? 'success' : 'muted')}● {$store->connected() ? t('sync.connected') : t('sync.disconnected')}{/text}
            {/if}
        {/card}
        {card class="panel"}
            {text bold}{'auth.account'|t}{/text}
            {if $auth->signedIn()}
                {text class="caption"}{t('auth.signed_in_as', name: $auth->name)}{/text}
            {/if}
            {button full icon=settings click={go('/login')}}{$auth->signedIn() ? t('auth.manage') : t('auth.login')}{/button}
        {/card}
        {text class="footer"}phpn · one codebase, every platform{/text}
    {/body}
{/scaffold}
