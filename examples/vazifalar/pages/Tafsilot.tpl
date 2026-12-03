{props int $id}
{use VazifaStore as $vs}

{$v = $vs->top($id)}
{scaffold}
    {appbar title="Vazifa #{$id}" back}
    {body}
        {if $v}
            {card gap=10}
                {title size=20}{$v->matn}{/title}
                {row gap=8}
                    {icon name=check size=18 color=($v->tayyor ? 'success' : 'muted')}
                    {text muted}{$v->holat()} · {$v->yaratilgan|date_format:'d.m.Y H:i'}{/text}
                {/row}
            {/card}
            {toggle label="Bajarildi" value=$v->tayyor change={$vs->almashtir($id)}}
            {spacer}
            {button danger full icon=trash click={$vs->ochir($id); back()}}O'chirish{/button}
        {else}
            {empty_state icon=info title="Vazifa topilmadi"}
        {/if}
    {/body}
{/scaffold}
