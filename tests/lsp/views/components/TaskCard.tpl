{props Task $task, bool $compact = false}
{use TaskStore as $store}
{state $open = false}

{card row gap=12}
    {checkbox value=$task->done}
    {text grow}{$task->title}{/text}
    {button ghost click=toggle}{'x'}{/button}
{/card}

{script}
function toggle(): void
{
    $open = !$open;
    $task->finish();
}
{/script}
