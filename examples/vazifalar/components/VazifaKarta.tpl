{props Vazifa $v}
{use VazifaStore as $vs}

{card row gap=12 tap={go("/vazifa/{$v->id}")} swipe={$vs->ochir($v->id)} swipe_label=t('ochirish')}
    {checkbox value=$v->tayyor change={$vs->almashtir($v->id)}}
    {column grow gap=2}
        {text bold strike=$v->tayyor muted=$v->tayyor}{$v->matn}{/text}
        {row gap=6}
            {text size=12 color=$v->rang() bold}{Vazifa::USTUVORLIK[$v->ustuvorlik]}{/text}
            {if $v->muddat}
                {text size=12 color=($v->kechikkan() ? 'danger' : 'muted')}· {$v->muddat|date:'medium'}{if $v->kechikkan()} ({'kechikdi'|t}){/if}{/text}
            {else}
                {text size=12 muted}· {$v->yaratilgan|ago}{/text}
            {/if}
        {/row}
    {/column}
    {icon_button icon=chevron-right ghost size=32}
{/card}
