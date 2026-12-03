{props int $id, string $nom}
{state $miqdor = 1}
{scaffold}
    {appbar title="{$nom} #{$id}" back}
    {body}
        {list range(1, 30) as $k gap=4}
            {row}
                {text}Qator {$k}{/text}
                {spacer}
                {button small click={tanla($k)}}tanla{/button}
            {/row}
        {/list}
    {/body}
{/scaffold}
{script}
fn tanla(int $k) {
    $miqdor += $k
    echo "$nom: tanlandi $k (jami $miqdor, id $id)\n"
}
{/script}
