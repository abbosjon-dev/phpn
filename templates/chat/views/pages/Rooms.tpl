{use ChatStore as $chat}
{state $newRoom = ''}

{scaffold}
    {appbar title="__APP_TITLE__"}
        {icon_button icon=($chat->connected() ? 'check' : 'info') ghost}
    {/appbar}
    {body gap=12 refresh=reloadRooms}
        {card gap=8}
            {input bind=$chat->name label="Your name" full}
            {input bind=$chat->server label="Server" full}
            {row gap=8}
                {text size=13 color=($chat->connected() ? 'success' : 'muted')}● {$chat->connected() ? 'Connected' : 'Not connected'}{/text}
                {spacer}
                {button small click={$chat->connect()}}Reconnect{/button}
            {/row}
        {/card}
        {if $chat->error}
            {text wrap color=danger}{$chat->error}{/text}
        {/if}
        {text size=13 muted bold}ROOMS{/text}
        {foreach $chat->rooms as $room}
            {card row gap=10 tap={$chat->open($room['id'])}}
                {text bold color=primary}#{/text}
                {text grow}{$room.name}{/text}
                {icon name=chevron-right size=18 muted}
            {/card}
        {foreachelse}
            {empty_state icon=list title="No rooms yet" subtitle="Create the first one below"}
        {/foreach}
        {row gap=8}
            {input bind=$newRoom hint="New room" grow enter=create}
            {button primary icon=plus click=create}Create{/button}
        {/row}
    {/body}
{/scaffold}

{script}
function create(): void
{
    if (trim($newRoom) !== '') {
        $chat->createRoom(trim($newRoom));
        $newRoom = '';
    }
}

function reloadRooms(): void
{
    $chat->loadRooms();
}
{/script}
