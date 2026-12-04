<?php
// phpn test  — the Lists tab's store (a plain class, no UI)

use App\Stores\GalleryStore;

test('starts with a long list and every 7th item a favorite', function () {
    $s = new GalleryStore();
    expect($s->items)->toHaveCount(1000);
    expect($s->items[0])->toBe(['id' => 1, 'name' => 'Apple #1', 'color' => '#EF4444', 'fav' => false]);
    expect($s->favorites())->toBe(142);
});

test('filters favorites and toggles them', function () {
    $s = new GalleryStore(20);
    $s->filter = 'fav';
    expect(array_column($s->visible(), 'id'))->toBe([7, 14]);
    $s->toggle(7);
    $s->toggle(3);
    expect(array_column($s->visible(), 'id'))->toBe([3, 14]);
    $s->filter = 'all';
    expect($s->visible())->toHaveCount(20);
});

test('pull to refresh puts new items on top, swipe removes', function () {
    $s = new GalleryStore(5);
    expect($s->refresh())->toBe(3);
    expect(array_column($s->items, 'id'))->toBe([8, 7, 6, 1, 2, 3, 4, 5]);
    $s->remove(7);
    expect($s->find(7))->toBeNull();
    expect($s->find(8)['name'])->toBe('Kiwi #8');
    expect($s->refreshed)->toBe(1);
});

test('translations', function () {
    expect(t('lists.count', n: 1))->toBe('1 item');
    expect(t('lists.count', n: 3))->toBe('3 items');
    locale('uz');
    expect(t('tab.lists'))->toBe("Ro'yxatlar");
    locale('en');
});
