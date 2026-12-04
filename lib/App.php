<?php

declare(strict_types=1);

namespace Phpn;

/**
 * Application (main.php):
 *
 *   $app = new App(title: 'Tasks', theme: Theme(primary: '#7C3AED'));
 *   $app->provide(new TaskStore());
 *   $app->route('/', 'pages/Home');
 *   $app->route('/task/{id}', 'pages/Detail');
 *   $app->run();
 *
 * Parameters: title, width, height, theme, darkTheme, version, locale, transition (slide | fade | none).
 * One codebase: Linux, Windows, macOS (windowed) and Android (full screen).
 */
class App extends View\Host
{
}

/**
 * State store: registered with the app via $app->provide(new TaskStore()),
 * used in templates as {use TaskStore as $ts}. The screen is rebuilt after every event, so
 * calling notify() is usually unnecessary — only after a timer or a network response.
 */
abstract class Store
{
    public function notify(): void
    {
        \Phpn\Ui\App::$current?->invalidate();
    }
}
