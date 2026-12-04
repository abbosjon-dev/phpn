{state $f = form(name: 'required|min:3', city: 'required|in:t,s', date: 'required|date')->fill(['date' => '2026-05-10'])}
{state $section = 'form', $open = false, $panel = false, $tab = 0}

{scaffold}
    {appbar title="Widgets"}
    {if $section == 'form'}
        {body gap=6}
            {input form=$f name=name label="Name" hint="At least 3 letters"}
            {dropdown form=$f name=city label="City" options=['t' => 'Tashkent', 's' => 'Samarkand']}
            {date_picker form=$f name=date label="Date"}
            {button primary full click={$f->submit(save)}}Save{/button}
            {button full click={$open = true}}Dialog{/button}
        {/body}
    {else}
        {tabs bind=$tab change={echo "tab: $value\n"}}
            {tab "Grid" icon=grid}
                {grid cols=2 gap=10 pad=12}
                    {foreach ['Apple', 'Pear', 'Grape'] as $m}
                        {image_card $m subtitle="fruit" tap={echo "card: $m\n"}}
                    {/foreach}
                {/grid}
            {/tab}
            {tab "Panel"}
                {body}{button click={$panel = true}}Sheet{/button}{/body}
            {/tab}
        {/tabs}
    {/if}
    {dialog bind=$open title="Confirm"}
        {text}Continue?{/text}
        {row}{spacer}{button primary click={yes()}}Yes{/button}{/row}
    {/dialog}
    {sheet bind=$panel title="Sort"}
        {button full click={echo "sheet: name\n"; $panel = false}}By name{/button}
    {/sheet}
    {bottom_nav bind=$section change={echo "section: $value\n"}}
        {nav_item "Form" icon=edit value=form}
        {nav_item "Gallery" icon=grid value=gallery}
    {/bottom_nav}
{/scaffold}

{script}
function save(array $d): void
{
    echo 'saved: ' . json_encode($d) . "\n";
}

function yes(): void
{
    echo "dialog: yes\n";
    $open = false;
}

function showErrors(): void
{
    echo 'errors: ' . json_encode($f->errors) . "\n";
}
{/script}
