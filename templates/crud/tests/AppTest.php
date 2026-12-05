<?php
// phpn test — the admin app, driven headlessly by a UI script (no server runs: the list shows the error)

use App\Stores\ProductStore;

putenv('API_SERVER=http://127.0.0.1:9');
// open the products page, then the new-product form, and save it empty: the form's own validation stops it
file_put_contents('ui.txt', "wait 300\ntap 200 130\nwait 600\ntap 410 30\nwait 600\ntap 220 492\nwait 300\n");
putenv('PHPN_UI_SCRIPT=ui.txt');
require __DIR__ . '/../main.php';

test('the products page loads from the API and reports an unreachable server', function () {
    $products = app()->store(ProductStore::class);
    expect($products->loaded)->toBeTrue();
    expect($products->error)->toContain('Cannot reach http://127.0.0.1:9');
});

test('an empty form is not sent', function () {
    expect(app()->path())->toBe('/products/new');
});
