{props string $title, bool $highlight = false}
{card gap=6 bg=($highlight ? '#E0F2FE' : null)}
    {text bold}{$title|upper}{/text}
    {slot}
{/card}
