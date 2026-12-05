{props int $id}
{use ChatStore as $chat}
{state $text = ''}

{scaffold}
    {appbar title=("#" . $chat->roomName()) back}
    {* the newest message is right under the input *}
    {row gap=8 pad=12}
        {input bind=$text hint="Message" grow enter=send}
        {button primary icon=check click=send}Send{/button}
    {/row}
    {body gap=8}
        {foreach $chat->newestFirst() as $m}
            {Bubble message=$m mine=($m['author'] === $chat->name)}
        {foreachelse}
            {empty_state icon=info title="No messages yet" subtitle="Say hello!"}
        {/foreach}
    {/body}
{/scaffold}

{script}
function send(): void
{
    if ($chat->send($text)) {
        $text = '';
    }
}
{/script}
