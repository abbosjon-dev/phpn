<?php

declare(strict_types=1);

namespace Phpn;

/**
 * Ilova (main.php):
 *
 *   $app = new App(title: 'Vazifalar', theme: Theme(primary: '#7C3AED'));
 *   $app->provide(new VazifaStore());
 *   $app->route('/', 'pages/Bosh');
 *   $app->route('/vazifa/{id}', 'pages/Tafsilot');
 *   $app->run();
 *
 * Parametrlar: title, width, height, theme, darkTheme, version, locale, transition (slide | fade | none).
 * Bitta kod: Linux, Windows, macOS (oyna) va Android (to'liq ekran).
 */
class App extends View\Host
{
}

/**
 * Holat ombori: $app->provide(new VazifaStore()) bilan ilovaga beriladi,
 * shablonlarda {use VazifaStore as $vs}. Har hodisadan keyin ekran qayta quriladi, shuning uchun
 * odatda notify() chaqirish shart emas — faqat taymer yoki tarmoq javobidan keyin.
 */
abstract class Store
{
    public function notify(): void
    {
        \Phpn\Ui\App::$current?->invalidate();
    }
}
