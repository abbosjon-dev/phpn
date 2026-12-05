{state $items = ['Milk', 'Bread', 'Eggs', 'Apples', 'Coffee', 'Rice', 'Butter', 'Tea', 'Lemons', 'Honey'], $basket = [], $files = []}

{* {list reorder=...}: drag a row by its handle; draggable cards onto a drop target; files from the desktop *}
{scaffold}
    {Bar title=t('reorder.title') back}
    {body}
        {Section title=t('reorder.list')}
            {text size=12 muted wrap}{'reorder.help'|t}{/text}
            {list $items as $it height=264 row_height=44 gap=0 reorder={move($from, $to)}}
                {row gap=10}
                    {handle}
                    {text}{$it}{/text}
                {/row}
            {/list}
        {/Section}

        {Section title=t('reorder.drag')}
            {row gap=8}
                {card drag="red" padding=12}{text}{'reorder.red'|t}{/text}{/card}
                {card drag="blue" padding=12}{text}{'reorder.blue'|t}{/text}{/card}
                {card grow padding=12 drop={$basket[] = $value} files={$files = $value}}
                    {text}{t('reorder.basket', n: count($basket))}{/text}
                {/card}
            {/row}
            {text size=12 muted wrap}{count($files) ? t('reorder.files', names: implode(', ', array_map('basename', $files))) : t('reorder.files_help')}{/text}
        {/Section}
    {/body}
{/scaffold}

{script}
function move(int $from, int $to): void
{
    $x = array_splice($items, $from, 1);
    array_splice($items, $to, 0, $x);
}
{/script}
