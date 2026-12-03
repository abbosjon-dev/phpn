{use VazifaStore as $vs}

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
        {text muted size=12 align=center}phpn · Smarty sintaksisi, Flutter arxitekturasi{/text}
    {/body}
{/scaffold}
