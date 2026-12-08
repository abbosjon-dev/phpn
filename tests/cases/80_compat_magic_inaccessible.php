<?php
// a protected or private method called from outside goes to __call / __callStatic when the class has one
// (Laravel: Route::prefix('api') reaches Router::__call although Router has a protected prefix())

class Router
{
    protected function prefix(string $uri): string
    {
        return "own prefix($uri)";
    }

    private function secret(): string
    {
        return 'secret';
    }

    public function __call($method, $parameters)
    {
        return "__call $method(" . implode(', ', $parameters) . ')';
    }

    public function inside(): string
    {
        return $this->prefix('in') . ' / ' . $this->secret();
    }

    protected static function make(): string
    {
        return 'own make';
    }

    public static function __callStatic($method, $parameters)
    {
        return "__callStatic $method(" . implode(', ', $parameters) . ')';
    }

    public static function viaStatic(): string
    {
        return static::make();
    }
}

class Facade
{
    public static function __callStatic($method, $args)
    {
        return (new Router())->$method(...$args);
    }
}

$r = new Router();
echo $r->prefix('api'), "\n";
echo $r->secret(), "\n";
echo $r->inside(), "\n";
$m = 'prefix';
echo $r->$m('dyn'), "\n";
echo Router::make(), "\n";
echo Router::viaStatic(), "\n";
echo Facade::prefix('facade'), "\n";
echo $r->prefix(uri: 'named'), "\n";

class Plain
{
    protected function hidden(): void
    {
    }
}
try {
    (new Plain())->hidden();
} catch (Error $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
