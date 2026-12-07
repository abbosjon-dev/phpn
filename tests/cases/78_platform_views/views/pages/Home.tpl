{state $sheet = false, $url = 'https://example.com/docs'}

{scaffold}
    {appbar title="Platform views"}
    {body gap=10}
        {webview url=$url height=200 on_load={echo "load: $value\n"} on_open={echo "open: $value\n"} on_error={echo "error: $value\n"}}
        {webview html="<h1>Hello</h1><p>From PHP</p>" height=120 on_message={echo "message: $value\n"}}
        {video src="https://example.com/media/intro.mp4" controls loop height=150 on_ended={echo "ended\n"} on_open={echo "play: $value\n"}}
        {map lat=41.3111 lng=69.2797 zoom=12 height=200 markers=[['lat' => 41.3111, 'lng' => 69.2797, 'label' => 'Tashkent'], ['lat' => 41.33, 'lng' => 69.32]]
            on_marker={echo 'marker: ' . ($value['label'] ?? '?') . "\n"} on_move={echo 'map: ' . json_encode($value) . "\n"}}
        {button full click={$sheet = true}}Sheet{/button}
        {button full click={$url = 'https://example.org/'}}Change URL{/button}
        {button full click={native()}}Native{/button}
    {/body}
    {sheet bind=$sheet title="Help" height=0.5}
        {webview url="https://example.com/help" height=120}
    {/sheet}
{/scaffold}

{script}
function native(): void
{
    putenv('PHPN_UI_PVIEW_NATIVE=webview,video,map');
    go('/native');
}
{/script}
