{state $count = 0}

{scaffold}
    {appbar title=title}
    {body gap=8}
        {button full click=search}Search{/button}
        {Probe icon=search label=title on_pick=picked tap=search color=primary}
        {row}
            {icon name=search size=18}
            {text grow search}{$count}{/text}
        {/row}
    {/body}
{/scaffold}

{script}
function search(): void
{
    $count++;
    echo "search called ($count)\n";
}

function title(): string
{
    echo "title() called — wrong: a bare word is a string\n";
    return 'T';
}

function picked(): void
{
    echo "picked\n";
}
{/script}
