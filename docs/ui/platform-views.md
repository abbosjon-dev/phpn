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
| `webview` | `url` (or the first bare value: `{webview "https://…"}`), `html` (a page from a string), `eval` (a script run in the page after each load and whenever it changes), `width`, `height` (320), `radius`, `label` | `on_load` (the URL), `on_message` (the text the page sent), `on_result` (the `eval` script's value as JSON), `on_error` (the reason), `on_open` (the fallback opened the page) |
| `video` | `src` (a URL or a file path), `controls`, `autoplay`, `loop`, `muted`, `poster` (shown by the fallback; an `http(s)` poster is also passed to the native player), `width`, `height` (16:9 of the width), `radius`, `label` | `on_load`, `on_play`, `on_pause`, `on_ended`, `on_error` (the reason), `on_open` (the fallback handed the file to the system player) |
| `map` | `lat`, `lng`, `zoom` (0–19), `markers` (`[['lat' =>, 'lng' =>, 'label' =>, 'color' =>], …]`), `tiles` (URL template), `width`, `height` (260), `label` | `on_marker` (the tapped marker's array), `on_move` (`['lat' =>, 'lng' =>, 'zoom' =>]` after a pan or a zoom), `on_load` (the number of tiles, once all the visible tiles are drawn; the drawn map only) |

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
`json_decode($value, true)` it in PHP.

### PHP → JavaScript

`eval` runs a script in the page once it has loaded, and again whenever its text changes (changing only `eval`
does not reload the page). The script's value comes back as JSON in `on_result`; an exception, as `on_error`:

```smarty
{webview html=page() height=150 eval="document.title = 'phpn'; 6 * 7" on_result={$answer = json_decode($value)}}
```

The page reloads only when `url` or `html` changes. On the web `eval` needs a page of the app's own origin (an
`html` page or a same-origin `url`).

### Map

On iOS and macOS the map is a native MapKit map (`MKMapView`, Apple Maps data): the system's gestures, the markers
as `MKMarkerAnnotationView`s (`label` as their title, `color` as their tint), and `on_move` / `on_marker` as below. A
map with its own `tiles=` stays drawn by phpn there too.

Everywhere else (Android, Linux, Windows, the web) the map is drawn by phpn from OpenStreetMap raster tiles (Web
Mercator, 256-pixel tiles): drag pans, the + / − buttons and a pinch zoom, a tap on a marker fires `on_marker`.

![The map drawn by phpn with OpenStreetMap tiles, at a phone's density (2.625; rendered on Linux)](../screenshots/android-osm-map.png){ width=320 }

Tiles come from a URL template: `tiles=` on the widget, else `"tiles"` in phpn.json's `"map"`, else
`https://tile.openstreetmap.org/{z}/{x}/{y}.png`.

- **Fetching**: the runtime fetches remote tiles on worker threads (`runtime/ui_tiles.c`), at most four at a time,
  with the platform's own HTTP client, so nothing is added to the app: libcurl loaded at run time on Linux (no
  libcurl: no tiles), WinHTTP on Windows, `HttpURLConnection` on Android (`PlatformViews.fetch`, the system's TLS),
  `NSURLSession` on iOS and macOS, `fetch()` on the web. A tile that is no longer drawn (the map moved on) is not
  requested.
- **Caching**: decoded tiles stay in memory (the 192 drawn last); fetched ones are stored on disk (`phpn-tiles/` in
  the user's cache directory — `$XDG_CACHE_HOME` or `~/.cache`, `%LOCALAPPDATA%`, `~/Library/Caches`, the app's
  temporary directory on Android and iOS; the browser's HTTP cache on the web) until the server's `Cache-Control`
  / `Expires` time (at least an hour; a week when it sends neither); an expired tile is shown and fetched again.
  The cache keeps at most about 4000 tiles. A tile that got no answer is retried after 15 seconds; a 404 (any 4xx
  but 429) is not.
- **While a tile loads** the map scales up the tile one level up when it has it, so zooming never shows an empty grid.
  At a density of 1.5 or more the map draws the tiles of the next zoom level (four per tile), so text stays sharp.
- **Tile usage policy**: requests identify themselves with `User-Agent: phpn-map/1.0 (+https://github.com/abbosjon-dev/phpn)`
  (an app can put its own name in front of it; on the web the browser sends its own), tiles are cached as above, and the map draws
  "© OpenStreetMap contributors" in its corner whenever it shows OpenStreetMap tiles. The public OpenStreetMap
  servers are for light use: an app with many users should use its own tile server or a commercial provider.
- **Tests and scripted runs** (`PHPN_UI_SCRIPT`, the headless backend) fetch nothing, so screenshots do not
  depend on the network; `PHPN_UI_TILES=1` turns fetching on there, `PHPN_UI_TILES=0` turns it off everywhere.
  Tiles already in the disk cache are drawn either way.

phpn.json:

```json
{
    "map": {
        "tiles": "https://tiles.example.com/{z}/{x}/{y}.png",
        "attribution": "© Example Maps, © OpenStreetMap contributors",
        "user_agent": "my-app/2.1",
        "cache": false
    }
}
```

`tiles` must contain `{z}`, `{x}` and `{y}`; `attribution` is drawn over the tiles of that template; `user_agent` is
put before phpn's; `cache` is a directory, or `false` for no disk cache. The build checks these.

Other sources:

- a template without `http(s)://` is read from the app's assets, e.g. `tiles="assets/tiles/{z}/{x}/{y}.png"` —
  pre-rendered tiles bundled with the app work offline;
- an app that wants its own fetching (headers, a key, a proxy) sets a loader once; the runtime's fetcher and the
  disk cache are then not used:

```php
use Phpn\View\Map;

Map::$tiles = function (string $url, \Closure $done): void {
    $u = parse_url($url);
    http("{$u['scheme']}://{$u['host']}")->async()->request('GET', $u['path'])
        ->then(fn ($r) => $done($r->ok() ? $r->body : null))
        ->catch(fn () => $done(null));
};
```

Offline, before the first tile arrives and for tiles that fail, the map shows its grid, the markers and the
coordinates, as in the gallery screenshot at the top. On Android the map is drawn by phpn: Google Maps needs Play
services and an API key, and the tile fetcher adds nothing to the APK (Java's `HttpURLConnection`).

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
| Windows | Microsoft Edge WebView2 when its runtime is installed (see below); else the fallback | fallback (as on Linux) | drawn by phpn |
| Linux (X11) | fallback: an address bar, the host and *Open in browser* (`xdg-open`, `ShellExecute` on Windows) | fallback: the poster, a play button and the file name; play opens the file in the system player | drawn by phpn |
| headless (tests) | fallback, rectangles recorded (see [Testing](#testing)) | the same | drawn by phpn, recorded |

### Windows: WebView2

On Windows a `webview` is a Microsoft Edge WebView2 view (Chromium) when the WebView2 Runtime is installed — it comes
with Windows 11 and current Windows 10. The app does not link against WebView2: `runtime/ui_webview2.c` loads
`WebView2Loader.dll` at run time and talks to the runtime's COM interfaces from C. `phpn build --target windows-x64`
copies the loader (about 160 KB) next to the `.exe` of an app that uses `{webview}`, from `PHPN_WEBVIEW2_LOADER_DLL`
or from phpn's cache, where `tools/fetch-webview2.sh` puts it (it downloads the `Microsoft.Web.WebView2` NuGet
package; ship its `LICENSE.txt` with the app).

- `url`, `html`, `eval`, `on_load`, `on_message` (the page's `phpn.postMessage`, built on `chrome.webview.postMessage`),
  `on_result` and `on_error` work as on the other platforms; the view follows the layout, clipping and overlays.
- The view lives in a child window of the app's window; a click on it gives it the keyboard focus, a click on the
  app's own UI takes it back.
- Browser data (cookies, local storage) goes to `%LOCALAPPDATA%\phpn\<app>.WebView2`.
- **Fallback**: without the loader DLL, without the runtime, or when creating a view fails, the web view is drawn
  as the fallback above (`PHPN_UI_TRACE=1` prints why: `WebView2: WebView2Loader.dll not found`, `WebView2: no
  WebView2 Runtime installed`). `PHPN_WEBVIEW2=0` forces the fallback; scripted runs (`PHPN_UI_SCRIPT`) use the
  fallback unless `PHPN_WEBVIEW2=1`, so test screenshots stay the same on every machine.

### What is verified

The CI runs `examples/pview` (a web view with HTML from PHP whose script calls `phpn.postMessage` and whose `eval`
returns 42, a video, a map) on Android, iOS, macOS and Windows (`.github/workflows/ci.yml`):

| Platform | Status | Checked by the CI |
|---|---|---|
| Web | runs | checked in headless Chromium while it was written (not a CI job): positions, clipping while scrolling, `on_load`, `on_message` from the `html` bridge and from a page, `eval` (`on_result` 42), the map's tiles through `fetch()` (`on_load`), `on_error` of a video |
| Android | runs (emulator, API 30, x86_64) | `tools/ci-android-pview.sh`: a `WebView` and a `VideoView` are shown, the page loads (`on_load`), its script reaches PHP (`on_message`), `eval` returns 42 (`on_result`), the map's OpenStreetMap tiles load (`on_load`; a warning without the network), the page's color is in a screenshot where the web view is; a tap on the page's text field focuses the web view (the soft keyboard shows and is drawn, the UI shrinks above it, typed text comes back through `on_message`, `uiautomator dump` lists `android.webkit.WebView`), Back and a tap on the app give the focus back |
| iOS | runs (simulator, iPhone Pro) | the `ios` job: the Xcode project builds, the app runs in the simulator; a `WKWebView`, an `AVPlayerViewController`'s view and an `MKMapView` are placed, the page loads (`on_load`), its script reaches PHP (`on_message`), `eval` returns 42, the video loads; text typed into the page's `<input>` by the UI script (`pview-tap`, `pview-type`) comes back through `on_message`; simulator screenshots |
| macOS | runs (GitHub macOS runner) | `tools/ci-macos-pview.sh`: a `WKWebView`, an `AVPlayerView` and an `MKMapView` are created and placed at the widgets' boxes, the page loads (`on_load`), its script reaches PHP (`on_message`), `eval` returns 42, the video loads; a click and typed keys (AppKit events) put text into the page's `<input>`, which comes back through `on_message`; screenshots of the window (`screencapture -l`) |
| Windows | WebView2 (new: the CI job may fail without failing the run) | the `windows` job (Linux, mingw) builds `examples/pview` with `WebView2Loader.dll` and runs it under wine, where there is no WebView2 Runtime: the web view falls back; the `windows-webview2` job runs that `.exe` on `windows-latest` (`tools/ci-windows-pview.ps1`): WebView2 is placed, the page loads, its script reaches PHP, `eval` returns 42, the map's tiles load (WinHTTP), a click and typed keys (`SendInput`) reach the page (a warning only); screenshots in the `windows-pview` artifact |
| Linux | fallback; the map with tiles | the fallbacks and the recorded rectangles: `tests/cases/78_platform_views` (headless); the map's tiles fetched through libcurl under Xvfb while it was written (the screenshot above) |

Not covered by the CI: the native map's gestures (a pan, a marker tap) on a device, playing a video to its end, a
physical device, the drawn map's pinch zoom on a touch screen.

<div class="phpn-shots" markdown>
![Android emulator: text typed in the page came back to PHP](../screenshots/android-platform-views.png)
![Android emulator: a tap on the page's field gives the web view the soft keyboard](../screenshots/android-platform-views-keyboard.png)
![iOS simulator: WKWebView, AVPlayerViewController, MKMapView](../screenshots/ios-platform-views.png)
![macOS: WKWebView, AVPlayerView, MKMapView in a Cocoa window](../screenshots/macos-platform-views.png)
</div>

A Windows screenshot (`docs/screenshots/windows-webview2.png`) is pending: it comes from the `windows-pview` artifact
of the first `windows-webview2` run.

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

Two script commands drive a real native view (macOS, iOS, Windows; nothing elsewhere): `pview-tap ID X Y` taps
view `ID` at a point of its box (logical pixels), `pview-type ID TEXT` types the text into it (macOS: AppKit mouse
and key events; Windows: `SendInput`; iOS: the page's focused element gets the text through the web view's text
input). `tools/pview-input.txt` taps the field of `examples/pview`'s page and types "hello web".

## Limitations

- Phpn draws nothing over a native view: toasts and the drag ghost of a reorderable list pass below it.
- At most 64 platform views at a time.
- A message from a page on the web is cut at 8 KB.
- The mouse wheel over a map inside a scrolling page scrolls the page; use the + / − buttons or a pinch.
