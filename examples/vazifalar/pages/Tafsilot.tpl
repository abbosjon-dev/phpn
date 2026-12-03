{props int $id}
{use VazifaStore as $vs}
{state $sorov = false}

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
                {row gap=8}
                    {icon name=star size=18 color=$v->rang()}
                    {text}Ustuvorlik: {Vazifa::USTUVORLIK[$v->ustuvorlik]}{/text}
                {/row}
                {if $v->muddat}
                    {row gap=8}
                        {icon name=calendar size=18 color=($v->kechikkan() ? 'danger' : 'muted')}
                        {text}Muddat: {$v->muddat|date_format:'d.m.Y'}{/text}
                    {/row}
                {/if}
            {/card}
            {toggle label="Bajarildi" value=$v->tayyor change={$vs->almashtir($id)}}
            {spacer}
            {button danger full icon=trash click={$sorov = true}}O'chirish{/button}
        {else}
            {empty_state icon=info title="Vazifa topilmadi"}
        {/if}
    {/body}

    {dialog bind=$sorov title="O'chirilsinmi?"}
        {text muted}Bu vazifani qaytarib bo'lmaydi.{/text}
        {row gap=8}
            {spacer}
            {button ghost click={$sorov = false}}Bekor{/button}
            {button danger click={$sorov = false; $vs->ochir($id); back()}}O'chirish{/button}
        {/row}
    {/dialog}
{/scaffold}
