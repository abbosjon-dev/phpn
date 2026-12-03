{props Vazifa $v}
{use VazifaStore as $vs}

{card row gap=12 tap={go("/vazifa/{$v->id}")}}
    {checkbox value=$v->tayyor change={$vs->almashtir($v->id)}}
    {column grow gap=2}
        {text bold strike=$v->tayyor muted=$v->tayyor}{$v->matn}{/text}
        {text size=12 muted}{$v->yaratilgan|ago}{/text}
    {/column}
    {icon_button icon=trash ghost size=36 click={$vs->ochir($v->id)}}
{/card}
