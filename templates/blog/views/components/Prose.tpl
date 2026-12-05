{* markdown drawn with widgets: the blocks of App\Support\Markdown::blocks() *}
{props array $blocks}

{column gap=12}
    {foreach $blocks as $b}
        {if $b.type == 'heading'}
            {title size=($b.level == 1 ? 24 : ($b.level == 2 ? 20 : 17))}{Markdown::plain($b.text)}{/title}
        {elseif $b.type == 'list'}
            {column gap=4}
                {foreach $b.items as $item}
                    {row gap=8}
                        {text color=primary bold}{if $b.ordered}{$item@iteration}.{else}•{/if}{/text}
                        {text wrap grow}{Markdown::plain($item)}{/text}
                    {/row}
                {/foreach}
            {/column}
        {elseif $b.type == 'quote'}
            {row gap=10 pad=12 bg=surface radius=8}
                {text bold color=primary}“{/text}
                {text wrap muted grow}{Markdown::plain($b.text)}{/text}
            {/row}
        {elseif $b.type == 'code'}
            {card gap=2}
                {foreach explode("\n", $b.text) as $line}
                    {text size=13}{$line}{/text}
                {/foreach}
            {/card}
        {elseif $b.type == 'hr'}
            {divider}
        {else}
            {text wrap}{Markdown::plain($b.text)}{/text}
        {/if}
    {/foreach}
{/column}
