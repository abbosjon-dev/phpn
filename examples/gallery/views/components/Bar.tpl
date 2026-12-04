{props string $title, bool $back = false}

{* page header with a dark mode switch on every page *}
{appbar title=$title back=$back}
    {icon_button icon=($app->dark ? 'sun' : 'moon') ghost click={$app->dark = !$app->dark}}
{/appbar}
