# Platform views

Most of a phpn app is drawn by phpn itself. A few things are better done by the operating system: a web page, a
video, a map. **Platform views** put a real OS view (a browser view, a video player) on top of the drawn surface, at
the place and size the layout gives the widget. Where the platform has no such view, the widget draws a
**fallback**: a placeholder with an action that opens the page or the file in the system browser or player.

```smarty
{webview url="https://example.com/" height=240 on_load={$loaded = $value}}
{webview html=$page height=160 on_message={$reply = $value}}
{video src="https://example.com/clip.mp4" poster="assets/poster.jpg" controls loop}
{map lat=41.3111 lng=69.2797 zoom=12 markers=$pins on_marker={go('/place/' . $value['id'])}}
```

<div class="phpn-shots" markdown>
![Web views and a video (the fallbacks drawn on Linux)](../screenshots/gallery-platform-views.png)
![The video and a map with two markers](../screenshots/gallery-platform-views-map.png)
![In the browser: a real iframe (the bridge's message arrived) and a video element](../screenshots/gallery-platform-views-web.png)
</div>

The first two are the fallbacks (Linux, Windows, tests); the third is the web build, where the web views and the
video are real browser elements placed over the canvas.

The gallery has a page with all three: Overlays tab → Tabs → More → *Web view, video, map*
(`examples/gallery/views/pages/Native.tpl`).

## Widgets

| Widget | Attributes | Events (`$value`) |
|---|---|---|
| `webview` | `url` (or the first bare value: `{webview "https://…"}`), `html` (a page from a string), `width`, `height` (320), `radius`, `label` | `on_load` (the URL), `on_message` (the text the page sent), `on_error` (the reason), `on_open` (the fallback opened the page) |
| `video` | `src` (a URL or a file path), `controls`, `autoplay`, `loop`, `muted`, `poster` (shown by the fallback; an `http(s)` poster is also passed to the native player), `width`, `height` (16:9 of the width), `radius`, `label` | `on_load`, `on_play`, `on_pause`, `on_ended`, `on_error` (the reason), `on_open` (the fallback handed the file to the system player) |
| `map` | `lat`, `lng`, `zoom` (0–19), `markers` (`[['lat' =>, 'lng' =>, 'label' =>, 'color' =>], …]`), `tiles` (URL template), `width`, `height` (260), `label` | `on_marker` (the tapped marker's array), `on_move` (`['lat' =>, 'lng' =>, 'zoom' =>]` after a pan or a zoom) |

A platform view fills the width it gets; set `height` (or `width`) like for an `image`.

### JavaScript → PHP

A page in a `webview` gets `window.phpn.postMessage(text)`. The text arrives as `on_message`:

```smarty
{webview html=page() height=150 on_message={$log = $value}}

{script}
function page(): string
{
    return '<button onclick="phpn.postMessage(JSON.stringify({ok: 1}))">Send</button>';
}
{/script}
```

On the web a page from another origin cannot see `window.phpn`; it can call
`parent.postMessage(text, '*')` instead, which arrives the same way. Send JSON for structured data and
`json_decode($value, true)` it in PHP. Nothing goes the other way yet: change `url` or `html` to show
something else (the view reloads).

### Map

On iOS and macOS the map is a native MapKit map (`MKMapView`, Apple Maps data): the system's gestures, the markers
as `MKMarkerAnnotationView`s (`label` as their title, `color` as their tint), and `on_move` / `on_marker` as below. A
map with its own `tiles=` stays drawn by phpn there too.

Everywhere else the map is drawn by phpn (Web Mercator, 256-pixel tiles): drag pans, the + / − buttons and a
pinch zoom, a tap on a marker fires `on_marker`. Tiles are images from a URL template
(`tiles="https://tile.example.com/{z}/{x}/{y}.png"`, the OpenStreetMap tile server by default):

- a template without `http(s)://` is read from the app's assets, e.g. `tiles="assets/tiles/{z}/{x}/{y}.png"` —
  pre-rendered tiles bundled with the app work offline;
- remote tiles are fetched by a loader the app sets once, so it decides about caching, headers and the tile
  server's usage policy:

```php
use Phpn\View\Map;

Map::$tiles = function (string $url, \Closure $done): void {
    $u = parse_url($url);
    http("{$u['scheme']}://{$u['host']}")->async()->request('GET', $u['path'])
        ->then(fn ($r) => $done($r->ok() ? $r->body : null))
        ->catch(fn () => $done(null));
};
```

Without a loader (and for tiles that fail) the map shows its grid, the markers and the coordinates, as in the
screenshot above. With OpenStreetMap tiles the map draws the attribution "© OpenStreetMap" in its corner; keep it when you
use OpenStreetMap data. On Android the map is drawn by phpn: Google Maps needs Play services and an API key.

The `zoom` of a native map means the same as for the drawn one (a 256-point tile at zoom 0 shows the world), so the
same attributes show the same area. A pan or a zoom by the user is reported with `on_move` and kept until the
attributes change.

## Platforms

| Platform | `webview` | `video` | `map` |
|---|---|---|---|
| Web | an `<iframe>` (`url` → `src`, `html` → `srcdoc` with the bridge) | a `<video>` element | drawn by phpn |
| Android | `android.webkit.WebView` (JavaScript and DOM storage on; the bridge through `addJavascriptInterface`) | `VideoView`, `MediaController` for `controls` | drawn by phpn |
| iOS | `WKWebView` (the bridge through a script message handler) | `AVPlayerViewController` | `MKMapView` |
| macOS | `WKWebView` | `AVPlayerView` | `MKMapView` |
| Linux (X11), Windows | fallback: an address bar, the host and *Open in browser* (`xdg-open`, `ShellExecute`) | fallback: the poster, a play button and the file name; play opens the file in the system player | drawn by phpn |
| headless (tests) | fallback, rectangles recorded (see [Testing](#testing)) | the same | drawn by phpn, recorded |

### What is verified

The CI runs `examples/pview` (a web view with HTML from PHP whose script calls `phpn.postMessage`, a video, a map) on
Android, iOS and macOS (`.github/workflows/ci.yml`):

| Platform | Status | Checked by the CI |
|---|---|---|
| Web | runs | checked in headless Chromium while it was written (not a CI job): positions, clipping while scrolling, `on_load`, `on_message` from the `html` bridge and from a page, `on_error` of a video |
| Android | runs (emulator, API 30, x86_64) | `tools/ci-android-pview.sh`: a `WebView` and a `VideoView` are shown, the page loads (`on_load`), its script reaches PHP (`on_message`), the page's color is in a screenshot where the web view is; a tap on the page's text field focuses the web view (the soft keyboard shows and is drawn, the UI shrinks above it, typed text comes back through `on_message`, `uiautomator dump` lists `android.webkit.WebView`), Back and a tap on the app give the focus back |
| iOS | runs (simulator, iPhone Pro) | the `ios` job: the Xcode project builds, the app runs in the simulator; a `WKWebView`, an `AVPlayerViewController`'s view and an `MKMapView` are placed, the page loads (`on_load`), its script reaches PHP (`on_message`), the video loads; a simulator screenshot |
| macOS | runs (GitHub macOS runner) | `tools/ci-macos-pview.sh`: a `WKWebView`, an `AVPlayerView` and an `MKMapView` are created and placed at the widgets' boxes, the page loads (`on_load`), its script reaches PHP (`on_message`), the video loads; a screenshot of the window (`screencapture -l`) |
| Linux, Windows | fallback | the fallbacks and the recorded rectangles: `tests/cases/78_platform_views` (headless) |

Not covered by the CI: the native map's gestures (a pan, a marker tap) on a device, playing a video to its end, a
physical device. Windows has no lightweight system web view that is always there (WebView2 is an optional runtime),
so it keeps the fallback.

<div class="phpn-shots" markdown>
![Android emulator: text typed in the page came back to PHP](../screenshots/android-platform-views.png)
![Android emulator: a tap on the page's field gives the web view the soft keyboard](../screenshots/android-platform-views-keyboard.png)
![iOS simulator: WKWebView, AVPlayerViewController, MKMapView](../screenshots/ios-platform-views.png)
![macOS: WKWebView, AVPlayerView, MKMapView in a Cocoa window](../screenshots/macos-platform-views.png)
</div>

## How it works

Each frame the widget reports its box and its attributes to the runtime (`runtime/ui_pview.c`). The runtime keeps
a table of views: it computes the visible part of the box from the clip in force (scroll areas, lists, sheets, page
transitions) and calls the backend only when something changed — create, update (box, visible part, attributes,
visibility) or destroy. A view not reported in a frame is destroyed: a page that is left, an `{if}` that turns
false, a row of a virtual list scrolled out of view.

- **Clipping**: the native view keeps its full size and is cut to the visible part, so scrolling moves it with the
  page and it never draws over the app bar.
- **Overlays**: a native view is always above everything phpn draws. While a dialog, sheet, menu or date picker is
  open, the views below it are hidden (the widget draws a backdrop in its place); views inside the overlay stay
  visible.
- **Input**: touches and clicks on a native view go to it (a web page scrolls itself). On Android a tap on a web
  view gives it the keyboard focus (a text field in the page gets the soft keyboard and the typed keys); a tap on the
  app's own UI or Back gives the focus back to the app (and hides the keyboard); the page stays. On iOS and
  macOS the system moves the focus between the views.
- **Events** from the views (`load`, `message`, `ended` …) are queued and handed to the app's event loop as
  `{type: "pview", id, event, data}`, which calls the widget's `on_*` callback.

## Testing

The headless backend draws the fallbacks and records every platform view with its rectangles. The UI script
command `dump pviews` prints them; `pview ID EVENT DATA` makes view `ID` report an event:

```
dump pviews
pview 1 load https://example.com/docs
pview 2 message {"hi":1}
```

```
pview #1 webview @16,76 328x200 visible @16,76 328x200 {"url":"https://example.com/docs"}
pview #2 webview @16,-22 328x120 visible @16,60 328x38 {"html":"<h1>Hello</h1><p>From PHP</p>"}
pview #3 video @16,108 328x150 visible @16,108 328x150 hidden {"src":"https://example.com/media/intro.mp4",…}
pview #4 map @16,268 328x200 clipped hidden {"lat":41.3111,"lng":69.2797,"zoom":12,"markers":[{"lat":41.3111,"lng":69.2797,"label":"Tashkent"}]}
```

Each line: the id, the kind, the box (`@x,y wxh`, logical pixels), the visible part (`clipped` when none is
visible), `hidden` (under an overlay or clipped away), `native` (the backend shows it natively) and the attributes
passed to the native view. Views are numbered in the order they were first drawn.

`PHPN_UI_PVIEW_NATIVE=webview,video,map` makes the headless backend claim native views of those kinds (nothing is
shown; the widget draws its backdrop instead of the fallback), to test an app's native path; `pview ID move
{"lat":…,"lng":…,"zoom":…}` and `pview ID marker INDEX` are what a native map reports. `__ui_pviews()`
returns the same records as arrays, and *Open in browser* prints `[ui] open url: …` instead of opening anything.
`tests/cases/78_platform_views` covers layout, scrolling, clipping inside a `{scroll}`, overlays, events and the map.

## Limitations

- Phpn draws nothing over a native view: toasts and the drag ghost of a reorderable list pass below it.
- At most 64 platform views at a time.
- A message from a page on the web is cut at 8 KB.
- The mouse wheel over a map inside a scrolling page scrolls the page; use the + / − buttons or a pinch.
