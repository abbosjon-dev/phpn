<?php

namespace App\Foundation;

use Illuminate\Container\Container;

/**
 * The application container. It is not laravel/framework's Application, only what the standalone components ask the
 * container for (Blade guesses component classes from the application namespace).
 */
class Application extends Container
{
    public function __construct(private string $basePath)
    {
    }

    public function getNamespace(): string
    {
        return 'App\\';
    }

    public function basePath(string $path = ''): string
    {
        return $this->basePath . ($path !== '' ? '/' . $path : '');
    }

    public function environment(...$environments)
    {
        return $environments ? in_array('production', $environments, true) : 'production';
    }
}
