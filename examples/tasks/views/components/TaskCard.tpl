{props Task $task}
{use TaskStore as $store}

{card class="task" tap={go("/task/{$task->id}")} swipe={$store->remove($task->id)} swipe_label=t('delete')}
    {checkbox value=$task->done change={$store->toggle($task->id)}}
    {column grow}
        {text bold strike=$task->done muted=$task->done}{$task->title}{/text}
        {row}
            {text class="meta" color=$task->color() bold}{t("priority.{$task->priority}")}{/text}
            {if $task->due}
                {text class="meta" color=($task->overdue() ? 'danger' : 'muted')}· {$task->due|date:'medium'}{if $task->overdue()} ({'overdue'|t}){/if}{/text}
            {else}
                {text class="meta" muted}· {$task->created|ago}{/text}
            {/if}
        {/row}
    {/column}
    {icon_button icon=chevron-right ghost size=32}
{/card}
