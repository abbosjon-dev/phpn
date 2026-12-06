{props int $id}
{use TaskStore as $store}
{state $confirm = false, $dueOpen = false, $due = ''}

{$task = $store->find($id)}
{scaffold}
    {appbar title=t('detail.title', id: $id) back}
    {body}
        {if $task}
            {card class="form"}
                {title size=20}{$task->title}{/title}
                {row class="info"}
                    {icon name=check size=18 color=($task->done ? 'success' : 'muted')}
                    {text muted}{t($task->status())} · {$task->created|date_format:'d.m.Y H:i'}{/text}
                {/row}
                {row class="info"}
                    {icon name=star size=18 color=$task->color()}
                    {text}{'priority.label'|t}: {t("priority.{$task->priority}")}{/text}
                {/row}
                {row class="info"}
                    {icon name=calendar size=18 color=($task->overdue() ? 'danger' : 'muted')}
                    {if $task->due}
                        {text}{'new.due'|t}: {$task->due|date_format:'d.m.Y'}{/text}
                    {else}
                        {text muted}{'detail.no_due'|t}{/text}
                    {/if}
                {/row}
            {/card}
            {* due date: a month grid in a bottom sheet *}
            {button full icon=calendar click={$due = $task->due; $dueOpen = true}}{'detail.due_change'|t}{/button}
            {toggle label=t('status.done') value=$task->done change={$store->toggle($id)}}
            {spacer}
            {button danger full icon=trash click={$confirm = true}}{'delete'|t}{/button}
        {else}
            {empty_state icon=info title=t('detail.not_found')}
        {/if}
    {/body}

    {sheet bind=$dueOpen title=t('detail.due_change')}
        {date_picker inline bind=$due}
        {row class="actions"}
            {button ghost grow click={$store->setDue($id, null); $dueOpen = false}}{'detail.due_remove'|t}{/button}
            {button primary grow icon=check click={$store->setDue($id, $due); $dueOpen = false}}{'detail.due_save'|t}{/button}
        {/row}
    {/sheet}

    {dialog bind=$confirm title=t('detail.confirm')}
        {text muted}{'detail.confirm_hint'|t}{/text}
        {row class="info"}
            {spacer}
            {button ghost click={$confirm = false}}{'cancel'|t}{/button}
            {button danger click={$confirm = false; $store->remove($id); back()}}{'delete'|t}{/button}
        {/row}
    {/dialog}
{/scaffold}
