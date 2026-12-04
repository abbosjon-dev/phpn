{use VazifaStore as $vs}
{state $natija = ''}

{scaffold}
    {appbar title=t('sozlamalar') back}
    {body}
        {card gap=8}
            {toggle label=t('tungi') bind=$app->dark}
            {divider}
            {text size=13 muted bold}{'til'|t}{/text}
            {segmented bind=$app->locale options=['uz' => "O'zbekcha", 'en' => 'English']}
            {divider}
            {row}
                {text}{'jami'|t}{/text}
                {spacer}
                {text bold}{count($vs->vazifalar)}{/text}
            {/row}
            {row}
                {text}{'versiya'|t}{/text}
                {spacer}
                {text muted}{$app->version}{/text}
            {/row}
        {/card}
        {card gap=10}
            {text bold}{'server'|t}{/text}
            {input bind=$vs->server label=t('manzil') full}
            {button primary full icon=check click=sinxron}{'sinxron'|t}{/button}
            {if $natija}{text size=13 muted}{$natija}{if $vs->sinxronVaqt} · {$vs->sinxronVaqt}{/if}{/text}{/if}
            {divider}
            {toggle label=t('jonli') value=$vs->jonli change={$vs->jonliAlmashtir($value)}}
            {if $vs->jonli}
                {text size=12 color=($vs->ulangan() ? 'success' : 'muted')}● {$vs->ulangan() ? t('ulangan') : t('ulanmagan')}{/text}
            {/if}
        {/card}
        {text muted size=12 align=center}phpn · bitta kod — barcha platformalar{/text}
    {/body}
{/scaffold}

{script}
function sinxron(): void
{
    try {
        $natija = $vs->sinxron();
    } catch (FetchError $e) {
        $natija = $e->offline() ? "Serverga ulanib bo'lmadi" : "Xato: {$e->getMessage()}";
    }
}
{/script}
