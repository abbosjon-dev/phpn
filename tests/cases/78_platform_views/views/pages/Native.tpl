{state $open = false}

{scaffold}
    {appbar title="Native" back}
    {body gap=10}
        {webview url="https://example.com/native" height=180 on_load={echo "native load: $value\n"} on_message={echo "native message: $value\n"}}
        {video src="https://example.com/a.mp4" autoplay muted height=120 on_ended={echo "native ended\n"}}
        {scroll height=100}
            {webview url="https://example.com/inner" height=300}
        {/scroll}
        {button full click={$open = true}}Dialog{/button}
        {map lat=41.3111 lng=69.2797 zoom=12 height=80 markers=[['lat' => 41.3111, 'lng' => 69.2797, 'label' => 'Tashkent', 'color' => '#EA580C'], 'bad', ['lat' => 41.33, 'lng' => 69.32]]
            on_marker={echo 'native marker: ' . ($value['label'] ?? '?') . "\n"} on_move={echo 'native map: ' . json_encode($value) . "\n"}}
    {/body}
    {dialog bind=$open title="Covered"}
        {text}The native views are hidden below.{/text}
    {/dialog}
{/scaffold}
