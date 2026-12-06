{use TaskStore as $store}
{state $form = form(title: 'required|min:2|max:200', priority: 'required|in:low,normal,high', due: 'date')->fill(['priority' => 'normal'])}
{state $open = false}

{scaffold}
    {appbar title=t('app.title')}
        {icon_button icon=settings click={go('/settings')}}
    {/appbar}

    {body}
        {segmented bind=$store->filter options=['all' => t('filter.all'), 'active' => t('filter.active'), 'done' => t('filter.done')]}

        {row}
            {text class="caption"}{t('home.remaining', n: $store->remaining())}{/text}
            {spacer}
            {if $store->remaining() < count($store->tasks)}
                {button ghost small click={$store->clearDone()}}{'home.clear'|t}{/button}
            {/if}
        {/row}
        {progress value=$store->progress()}

        {* pull to refresh — sync with the server; swipe a card left — delete *}
        {list $store->visible() as $task gap=10 animate refresh=refresh}
            {TaskCard task=$task}
        {empty}
            {empty_state icon=check title=t('home.empty') subtitle=t('home.empty_hint')}
        {/list}
    {/body}

    {fab icon=plus click={$open = true}}

    {sheet bind=$open title=t('new.title')}
        {input form=$form name=title label=t('new.task') hint=t('new.hint') full}
        {row class="actions"}
            {dropdown form=$form name=priority label=t('priority.label') options=priorities() grow}
            {date_picker form=$form name=due label=t('new.due') hint=t('new.optional') min=today clearable grow}
        {/row}
        {button primary full icon=check click={$form->submit(save)}}{'new.add'|t}{/button}
    {/sheet}
{/scaffold}

{script}
function priorities(): array
{
    $out = [];
    foreach (Task::PRIORITIES as $p) {
        $out[$p] = t("priority.$p");
    }
    return $out;
}

function save(array $data): bool
{
    $store->add($data);
    $open = false;
    $form->reset(['priority' => 'normal']);
    return false;
}

function refresh(): void
{
    try {
        toast($store->sync());
    } catch (FetchError $e) {
        toast("Server: {$e->getMessage()}");
    }
}
{/script}
