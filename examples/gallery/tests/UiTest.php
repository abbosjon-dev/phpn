<?php
// phpn test  — the app itself, driven headlessly by a UI script (tap / swipe / text / wait, in dp of the 400x760 window).
// $app->run() returns when the script ends; then the stores, the page stack and the event log are checked.

use App\Stores\GalleryStore;

file_put_contents('ui.txt', <<<'UI'
# Basics: a button, then scroll the page body (no {scroll} around it)
wait 50
tap 77 451
swipe 200 600 200 150 300
wait 700
# Lists: pull to refresh, swipe the top row away, star the next one, open it
tap 350 728
wait 400
swipe 200 300 200 560 400
wait 900
swipe 300 215 40 215 250
wait 500
tap 337 202
wait 50
tap 200 202
wait 400
# Inputs: untick the checkbox, pick a size, drag the volume to the end, type a name
tap 150 728
wait 400
tap 50 346
tap 242 479
swipe 150 685 390 685 200
wait 50
tap 200 162
text Ada
wait 50
# Overlays: the long sheet scrolls; a drag down while scrolled scrolls back, from the top it closes the sheet
tap 250 728
wait 400
tap 200 305
wait 500
swipe 200 500 200 200 300
wait 900
swipe 200 300 200 700 300
wait 900
swipe 200 300 200 700 300
wait 600
# the short sheet: a button inside
tap 200 251
wait 400
tap 200 653
wait 400
# back to the Lists tab: its page stack (the opened item) is still there
tap 350 728
wait 400
UI);
putenv('PHPN_UI_SCRIPT=ui.txt');
require __DIR__ . '/../main.php';

$store = app()->store(GalleryStore::class);

test('every gesture reached its widget', function () use ($store) {
    expect($store->events)->toBe([
        'pressed: primary',
        'removed: Grape #1003',
        'agree: false',
        'size: "l"',
        'volume: 100',
        'terms: closed',
        'sort: by_name',
    ]);
});

test('pull to refresh and swipe changed the virtual list', function () use ($store) {
    expect($store->refreshed)->toBe(1);
    expect(count($store->items))->toBe(1002);
    expect($store->items[0]['name'])->toBe('Fig #1002');
    expect($store->items[0]['fav'])->toBeTrue();
});

test('route tabs keep their page stack', function () {
    expect(app()->path())->toBe('/lists/1002');
    expect(app()->tabStacks)->toHaveKey('/inputs');
});
