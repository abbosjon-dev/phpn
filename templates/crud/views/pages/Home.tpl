{* the admin menu: phpn make:crud adds a card per resource at the marker *}
{scaffold}
    {appbar title="__APP_TITLE__"}
    {body gap=10}
        {text size=13 muted bold}RESOURCES{/text}
        {* phpn make:crud: menu *}
        {text size=12 muted wrap}Add another: phpn make:crud Customer name:string email:email vip:boolean{/text}
    {/body}
{/scaffold}
