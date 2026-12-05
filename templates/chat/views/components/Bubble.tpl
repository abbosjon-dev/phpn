{props array $message, bool $mine = false}

{row}
    {if $mine}{spacer}{/if}
    {card gap=2 bg=($mine ? 'primary' : 'surface')}
        {row gap=8}
            {text size=12 bold color=($mine ? 'white' : 'primary')}{$message.author}{/text}
            {text size=12 color=($mine ? 'white' : 'muted')}{$message.created_at|date_format:'H:i'}{/text}
        {/row}
        {text wrap color=($mine ? 'white' : 'text')}{$message.text}{/text}
    {/card}
    {if !$mine}{spacer}{/if}
{/row}
