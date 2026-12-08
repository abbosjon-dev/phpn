{state $typed = '', $where = ''}

{* The web page fills its view with one color (#E11D48: the CI looks for it in screenshots), has a text field (a tap
   gives it the keyboard) and reports what is typed with phpn.postMessage(); eval= runs a script in it after it loads
   (its result: on_result). The map draws OpenStreetMap tiles (on_load once they are all shown; MapKit on iOS/macOS). *}
{scaffold}
    {appbar title="Platform views"}
    {body gap=10}
        {webview html=page() height=200 label="Web page" eval="document.title = 'phpn'; 6 * 7"
            on_load={say('webview load')} on_message={$typed = message($value, $typed)} on_error={say("webview error $value")}
            on_result={say("webview result $value")}}
        {text size=13 muted wrap}{$typed !== '' ? "Typed in the page: $typed" : 'Tap the field in the page and type.'}{/text}
        {video src="https://interactive-examples.mdn.mozilla.net/media/cc0-videos/flower.mp4" controls muted autoplay loop height=150
            on_load={say('video load')} on_play={say('video play')} on_error={say("video error $value")}}
        {map lat=41.3111 lng=69.2797 zoom=11 height=200 markers=pins()
            on_load={say("map load $value")} on_marker={$where = marker($value)} on_move={$where = moved($value)}}
        {text size=13 muted}{$where !== '' ? $where : 'Drag the map, tap a marker.'}{/text}
    {/body}
{/scaffold}

{script}
function page(): string
{
    return '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<body style="margin:0;height:100vh;background:#E11D48;color:#fff;font:16px system-ui,sans-serif">'
        . '<div style="padding:12px"><b>HTML from PHP</b>'
        . '<input id="t" placeholder="Type here" autocomplete="off" style="display:block;box-sizing:border-box;width:100%;'
        . 'height:56px;margin-top:10px;font-size:18px;border:0;border-radius:8px;padding:0 12px">'
        . '</div><script>'
        . 'document.getElementById("t").addEventListener("input", function (e) { phpn.postMessage("typed:" + e.target.value); });'
        . 'phpn.postMessage("ready");'
        . '</script></body>';
}

/** a line for the CI ("pview: ..."), on stderr: not buffered (Android: logcat) */
function say(string $s): void
{
    fwrite(STDERR, "pview: $s\n");
}

/** a message from the page (printed), "typed:TEXT" -> the text shown below the page */
function message(string $m, string $old): string
{
    say("message $m");
    return str_starts_with($m, 'typed:') ? substr($m, 6) : $old;
}

function marker(array $m): string
{
    say('marker ' . ($m['label'] ?? ''));
    return $m['label'] ?? '';
}

function moved(array $v): string
{
    say('map move ' . json_encode($v));
    return sprintf('%.4f, %.4f', $v['lat'], $v['lng']);
}

function pins(): array
{
    return [
        ['lat' => 41.3111, 'lng' => 69.2797, 'label' => 'Tashkent'],
        ['lat' => 41.3260, 'lng' => 69.2286, 'label' => 'Chorsu', 'color' => '#EA580C'],
    ];
}
{/script}
