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
    {/body}
    {dialog bind=$open title="Covered"}
        {text}The native views are hidden below.{/text}
    {/dialog}
{/scaffold}
