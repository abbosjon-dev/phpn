{state $on = false, $done = false}

{scaffold}
    {body gap=8}
        {card class="task" tap={echo "card tapped\n"}}
            {text}Task one{/text}
            {text class="note" size=12}inline size wins{/text}
            {button}Edit{/button}
        {/card}
        {card}{text}plain card{/text}{/card}
        {row class="toolbar"}
            {button click={app()->dark = !app()->dark}}Dark{/button}
            {button primary}Remove{/button}
        {/row}
        {column class="inherit" gap=2}
            {text}inherited{/text}
            {text color=success}own color{/text}
            {text muted}muted wins{/text}
            {title}Title keeps its size{/title}
        {/column}
        {row class="p-2 gap-3 bg-surface rounded-lg"}
            {text class="text-lg font-semibold text-primary"}utility{/text}
            {text class="hidden md:flex text-accent"}md and up{/text}
            {Tag label="tag" class="opacity-50"}
        {/row}
        {text class="side"}large only{/text}
        {checkbox class={['done' => $done]} bind=$done label="Check"}
        {column class="box"}{text}box{/text}{/column}
        {text class={$done ? 'note' : ''}}dynamic class{/text}
    {/body}
{/scaffold}
