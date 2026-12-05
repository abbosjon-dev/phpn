{state $notes = '', $f = form(feedback: 'required|min:10|max:280'), $sent = ''}

{* multi-line text areas and context menus: right click (long press on touch screens) *}
{scaffold}
    {Bar title=t('text.title') back}
    {body}
        {Section title=t('text.area')}
            {textarea bind=$notes rows=3 max_rows=6 hint=t('text.notes_hint')}
            {text size=12 muted wrap}{'text.area_help'|t}{/text}
        {/Section}

        {Section title=t('text.form')}
            {textarea form=$f name=feedback label=t('text.feedback') rows=2 max_rows=5 maxlength=280 submit={$f->submit(send)}}
            {button primary full icon=check click={$f->submit(send)}}{'text.send'|t}{/button}
            {if $sent !== ''}{text muted wrap}{$sent}{/text}{/if}
        {/Section}

        {Section title=t('text.menu')}
            {text size=12 muted wrap}{'text.menu_help'|t}{/text}
            {card padding=14}
                {text}{'text.menu_target'|t}{/text}
                {menu}
                    {item icon=copy tap={copyNote()}}{'text.copy'|t}{/item}
                    {item icon=star tap={toast(t('text.starred'))}}{'text.star'|t}{/item}
                    {item icon=trash tap={toast(t('overlays.deleted'))}}{'basics.delete'|t}{/item}
                {/menu}
            {/card}
        {/Section}
    {/body}
{/scaffold}

{script}
function send(array $d): void
{
    $sent = t('text.sent', n: mb_strlen($d['feedback']));
}

function copyNote(): void
{
    __ui_clipboard_set(t('text.menu_target'));
    toast(t('text.copied'));
}
{/script}
