{state $f = form(nom: 'required|min:3', shahar: 'required|in:t,s', sana: 'required|date')->fill(['sana' => '2026-05-10'])}
{state $bolim = 'forma', $ochiq = false, $panel = false, $tab = 0}

{scaffold}
    {appbar title="Vidjetlar"}
    {if $bolim == 'forma'}
        {body gap=6}
            {input form=$f name=nom label="Nom" hint="Kamida 3 harf"}
            {dropdown form=$f name=shahar label="Shahar" options=['t' => 'Toshkent', 's' => 'Samarqand']}
            {date_picker form=$f name=sana label="Sana"}
            {button primary full click={$f->submit(saqla)}}Saqlash{/button}
            {button full click={$ochiq = true}}Dialog{/button}
        {/body}
    {else}
        {tabs bind=$tab change={echo "tab: $value\n"}}
            {tab "To'r" icon=grid}
                {grid cols=2 gap=10 pad=12}
                    {foreach ['Olma', 'Nok', 'Uzum'] as $m}
                        {image_card $m subtitle="meva" tap={echo "karta: $m\n"}}
                    {/foreach}
                {/grid}
            {/tab}
            {tab "Panel"}
                {body}{button click={$panel = true}}Sheet{/button}{/body}
            {/tab}
        {/tabs}
    {/if}
    {dialog bind=$ochiq title="Tasdiqlash"}
        {text}Davom etilsinmi?{/text}
        {row}{spacer}{button primary click={ha()}}Ha{/button}{/row}
    {/dialog}
    {sheet bind=$panel title="Saralash"}
        {button full click={echo "sheet: nom\n"; $panel = false}}Nom bo'yicha{/button}
    {/sheet}
    {bottom_nav bind=$bolim change={echo "bolim: $value\n"}}
        {nav_item "Forma" icon=edit value=forma}
        {nav_item "Galereya" icon=grid value=galereya}
    {/bottom_nav}
{/scaffold}

{script}
function saqla(array $d): void
{
    echo 'saqlandi: ' . json_encode($d) . "\n";
}

function ha(): void
{
    echo "dialog: ha\n";
    $ochiq = false;
}

function xatolar(): void
{
    echo 'xatolar: ' . json_encode($f->errors) . "\n";
}
{/script}
