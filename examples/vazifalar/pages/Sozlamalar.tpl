{use VazifaStore as $vs}
{state $natija = ''}

{scaffold}
    {appbar title="Sozlamalar" back}
    {body}
        {card gap=4}
            {toggle label="Tungi rejim" bind=$app->dark}
            {divider}
            {row}
                {text}Jami vazifalar{/text}
                {spacer}
                {text bold}{count($vs->vazifalar)}{/text}
            {/row}
            {row}
                {text}Ilova versiyasi{/text}
                {spacer}
                {text muted}{$app->version}{/text}
            {/row}
        {/card}
        {card gap=10}
            {text bold}Server bilan sinxronlash{/text}
            {input bind=$vs->server label="Server manzili" full}
            {button primary full icon=check click=sinxron}Sinxronlash{/button}
            {if $natija}{text size=13 muted}{$natija}{if $vs->sinxronVaqt} · {$vs->sinxronVaqt}{/if}{/text}{/if}
        {/card}
        {text muted size=12 align=center}phpn · Smarty sintaksisi, Flutter arxitekturasi{/text}
    {/body}
{/scaffold}

{script}
fn sinxron() {
    try {
        $natija = $vs->sinxron()
    } catch (FetchError $e) {
        $natija = $e->offline() ? "Serverga ulanib bo'lmadi" : "Xato: {$e->getMessage()}"
    }
}
{/script}
