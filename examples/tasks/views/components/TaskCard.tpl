{props Task $task}
{use TaskStore as $store}

{card row gap=12 tap={go("/task/{$task->id}")} swipe={$store->remove($task->id)} swipe_label=t('delete')}
    {checkbox value=$task->done change={$store->toggle($task->id)}}
    {column grow gap=2}
        {text bold strike=$task->done muted=$task->done}{$task->title}{/text}
        {row gap=6}
            {text size=12 color=$task->color() bold}{t("priority.{$task->priority}")}{/text}
            {if $task->due}
                {text size=12 color=($task->overdue() ? 'danger' : 'muted')}· {$task->due|date:'medium'}{if $task->overdue()} ({'overdue'|t}){/if}{/text}
            {else}
                {text size=12 muted}· {$task->created|ago}{/text}
            {/if}
        {/row}
    {/column}
    {icon_button icon=chevron-right ghost size=32}
{/card}
