{state $log = '', $where = ''}

{* Platform views: a real web view and video player where the platform has one (web, Android, iOS, macOS); elsewhere
   a placeholder with an "Open in browser" / play action. The map is drawn by phpn itself on every platform.
   See docs/ui/platform-views.md. *}
{scaffold}
    {Bar title=t('native.title') back}
    {body}
        {Section title=t('native.web')}
            {webview html=page() height=150 on_message={$log = t('native.got', text: $value)}}
            {text size=12 muted wrap}{$log !== '' ? $log : t('native.web_help')}{/text}
            {webview url="https://example.com/" height=160}
        {/Section}

        {Section title=t('native.video')}
            {video src="https://interactive-examples.mdn.mozilla.net/media/cc0-videos/flower.mp4" poster="assets/sunset.jpg" controls loop}
        {/Section}

        {Section title=t('native.map')}
            {map lat=41.3111 lng=69.2797 zoom=11 height=240 markers=pins()
                on_marker={$where = $value['label'] ?? ''} on_move={$where = sprintf('%.4f, %.4f', $value['lat'], $value['lng'])}}
            {text size=12 muted wrap}{$where !== '' ? $where : t('native.map_help')}{/text}
        {/Section}
    {/body}
{/scaffold}

{script}
/** the page shown by the first web view: its button calls phpn.postMessage() -> on_message */
function page(): string
{
    return '<body style="font:15px system-ui;margin:12px"><b>HTML from PHP</b><p>JavaScript talks back:</p>'
        . '<button onclick="phpn.postMessage(\'Hello from JavaScript\')">Send a message</button></body>';
}

function pins(): array
{
    return [
        ['lat' => 41.3111, 'lng' => 69.2797, 'label' => 'Tashkent'],
        ['lat' => 41.3260, 'lng' => 69.2286, 'label' => 'Chorsu', 'color' => '#EA580C'],
    ];
}
{/script}
