# Gestures

![Live updates and gestures](../screenshots/live.png)

```smarty
{list $items as $it gap=10 refresh=reload}
    {card tap={open($it.id)}
          hold={menu($it.id)}
          swipe={remove($it.id)} swipe_label="Delete" swipe_icon=trash}
        {text}{$it.name}{/text}
    {/card}
{/list}
```

| Gesture | Attribute | Where | Behavior |
|---|---|---|---|
| Tap | `tap` | `card`, `image_card`, `text` | — |
| Long press | `hold` | `card`, `image_card` | 0.5 s; `tap` does not fire afterwards; cancelled if scrolling starts |
| Swipe left | `swipe` | `card`, `image_card` | red background behind; fires past 35% of the width, otherwise snaps back |
| Pull to refresh | `refresh` | `list`, `scroll` | past 64 px: the indicator spins and the function runs |

Swipe background: `swipe_label`, `swipe_icon` (default `trash`), `swipe_color`.

Works with the mouse on desktop too (press and drag). Lists also scroll with the mouse wheel / trackpad
(including an iPad trackpad or mouse). Two-finger pinch reaches custom widgets as a `pinch` event
(iOS; see [Phpn\Ui events](phpn-ui.md)).

Scripted input (`PHPN_UI_SCRIPT`, headless and iOS simulator) can replay gestures: `swipe X1 Y1 X2 Y2 MS`,
`scroll X Y DY`, `pinch X Y SCALE`, or `down` / `move` … / `up` for a gesture held at a chosen point.
