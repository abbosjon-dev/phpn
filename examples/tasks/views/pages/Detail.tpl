{props int $id}
{use TaskStore as $store}
{state $confirm = false}

{$task = $store->find($id)}
{scaffold}
    {appbar title=t('detail.title', id: $id) back}
    {body}
        {if $task}
            {card gap=10}
                {title size=20}{$task->title}{/title}
                {row gap=8}
                    {icon name=check size=18 color=($task->done ? 'success' : 'muted')}
                    {text muted}{t($task->status())} · {$task->created|date_format:'d.m.Y H:i'}{/text}
                {/row}
                {row gap=8}
                    {icon name=star size=18 color=$task->color()}
                    {text}{'priority.label'|t}: {t("priority.{$task->priority}")}{/text}
                {/row}
                {if $task->due}
                    {row gap=8}
                        {icon name=calendar size=18 color=($task->overdue() ? 'danger' : 'muted')}
                        {text}{'new.due'|t}: {$task->due|date_format:'d.m.Y'}{/text}
                    {/row}
                {/if}
            {/card}
            {toggle label=t('status.done') value=$task->done change={$store->toggle($id)}}
            {spacer}
            {button danger full icon=trash click={$confirm = true}}{'delete'|t}{/button}
        {else}
            {empty_state icon=info title=t('detail.not_found')}
        {/if}
    {/body}

    {dialog bind=$confirm title=t('detail.confirm')}
        {text muted}{'detail.confirm_hint'|t}{/text}
        {row gap=8}
            {spacer}
            {button ghost click={$confirm = false}}{'cancel'|t}{/button}
            {button danger click={$confirm = false; $store->remove($id); back()}}{'delete'|t}{/button}
        {/row}
    {/dialog}
{/scaffold}
