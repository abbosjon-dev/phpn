<?php
// Widget gallery — every UI widget, on four tabs.  phpn run  |  phpn build --target web -o gallery/index.html

use App\Stores\GalleryStore;
use Phpn\App;

$app = new App(
    title: 'Widget gallery',
    width: 400,
    height: 760,
    locale: 'en',
    theme: Theme(primary: '#0F766E', radius: 14),
);

$app->provide(new GalleryStore());

// route tabs (bottom_nav nav_item to=...): each tab keeps its own page stack and scroll position
$app->route('/', 'pages/Basics');
$app->route('/inputs', 'pages/Inputs');
$app->route('/overlays', 'pages/Overlays');
$app->route('/lists', 'pages/Lists');
$app->route('/lists/{id}', 'pages/Item');
// opened from the Overlays tab (Tabs > More): text areas and context menus, drag and drop, right to left, styles,
// platform views (web view, video, map)
$app->route('/overlays/text', 'pages/Text');
$app->route('/overlays/reorder', 'pages/Reorder');
$app->route('/overlays/rtl', 'pages/Rtl');
$app->route('/overlays/styles', 'pages/Styles');
$app->route('/overlays/native', 'pages/Native');

$app->run();
