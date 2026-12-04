{use Hisoblagich as $h}
{state $ism = '', $tanlov = 'b', $belgi = false}

{scaffold}
    {appbar title="Bosh {$h->n}"}
    {body gap=8}
        {Panel sarlavha="hisob" yorqin}
            {row}
                {text}n = {$h->n}{/text}
                {spacer}
                {button primary small click={$h->oshir(5)}}+5{/button}
            {/row}
        {/Panel}
        {input bind=$ism hint="Ism" change=yozildi enter={salom($value)}}
        {segmented bind=$tanlov options=['a' => 'A', 'b' => 'B'] change={echo "tanlov: $value\n"}}
        {checkbox bind=$belgi label="Belgi" change={echo 'belgi: ' . json_encode($value) . "\n"}}
        {foreach ['olma', 'nok'] as $i => $m}
            {text size=12}{$m@iteration}. {$m|capitalize}{if $m@last} (oxirgi){/if}{/text}
        {/foreach}
        {await $h->sekin() as $natija}
            {loading}{spinner}{/loading}
            {text}{$natija}{/text}
        {/await}
        {button full click={go('/mahsulot/7/Choy')}}Ochish{/button}
    {/body}
{/scaffold}

{script}
function yozildi(string $v): void
{
    if (strlen($v) === 3) {
        echo "ism: $v\n";
    }
}

function salom(string $kim): void
{
    echo "Salom, $kim! (state: $ism)\n";
    $ism = '';
}
{/script}
