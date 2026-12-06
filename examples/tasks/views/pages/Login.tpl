{use AuthStore as $auth}
{use TaskStore as $store}
{state $form = form(name: 'max:100', email: 'required|email', password: 'required|min:8')}
{state $mode = 'login'}

{scaffold}
    {appbar title=t('auth.title') back}
    {body}
        {if $auth->signedIn()}
            {card class="panel"}
                {text bold}{t('auth.signed_in_as', name: $auth->name)}{/text}
                {text class="caption"}{$auth->email} · {$auth->server}{/text}
                {button full click={$auth->logout()}}{'auth.logout'|t}{/button}
            {/card}
        {else}
            {card class="form"}
                {segmented bind=$mode options=['login' => t('auth.login'), 'register' => t('auth.register')]}
                {if $mode === 'register'}
                    {input form=$form name=name label=t('auth.name') full}
                {/if}
                {input form=$form name=email label=t('auth.email') full}
                {input form=$form name=password label=t('auth.password') password full}
                {button primary full icon=check click={$form->submit(submit)}}{$mode === 'register' ? t('auth.register') : t('auth.login')}{/button}
                {if $auth->error}
                    {text class="caption" color=danger}{$auth->error}{/text}
                {/if}
            {/card}
            {text class="footer" wrap}{t('auth.hint', server: $store->server)}{/text}
        {/if}
    {/body}
{/scaffold}

{script}
function submit(array $data): bool
{
    $ok = $mode === 'register'
        ? $auth->register($store->server, (string)($data['name'] ?? ''), $data['email'], $data['password'])
        : $auth->login($store->server, $data['email'], $data['password']);
    if (!$ok) {
        return false;
    }
    $store->startSync(); // the account's tasks
    back();
    return true;
}
{/script}
