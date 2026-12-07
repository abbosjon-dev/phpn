<?php

use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory;
use Illuminate\View\FileViewFinder;

$cache = sys_get_temp_dir() . '/blade-cache-' . getmypid();
@mkdir($cache);
$files = new Filesystem();
$blade = new BladeCompiler($files, $cache);
$resolver = new EngineResolver();
$resolver->register('blade', fn () => new CompilerEngine($blade, $files));
$finder = new FileViewFinder($files, [__DIR__ . '/views']);
$factory = new Factory($resolver, $finder, new Dispatcher(new Container()));

$users = [
    ['name' => 'Ann', 'email' => 'ann@example.com', 'age' => 31, 'admin' => true],
    ['name' => 'Bob <b>', 'email' => 'bob@example.com', 'age' => 25, 'admin' => false],
    ['name' => 'Cy', 'email' => 'cy@example.com', 'age' => 40, 'admin' => false],
];
echo $factory->make('home', ['title' => 'Team & co', 'users' => $users, 'page' => 'home'])->render();
echo $factory->make('home', ['title' => 'Empty', 'users' => [], 'page' => 'about'])->render();
echo $blade->compileString('Hello {{ $name }}!'), "\n";
$files->deleteDirectory($cache);
