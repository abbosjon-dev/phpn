<?php

namespace App\Http;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Pipeline;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/** a small HTTP kernel: global middleware around the router */
class Kernel
{
    /** @var list<class-string> */
    protected array $middleware = [Middleware\AddAppHeaders::class];

    /** @var array<string, class-string> */
    protected array $routeMiddleware = [
        'token' => Middleware\RequireToken::class,
        'bindings' => \Illuminate\Routing\Middleware\SubstituteBindings::class,
    ];

    public function __construct(private Container $app, private Router $router)
    {
        foreach ($this->routeMiddleware as $alias => $class) {
            $router->aliasMiddleware($alias, $class);
        }
        $router->middlewareGroup('web', ['bindings']);
        $router->middlewareGroup('api', ['bindings']);
    }

    public function handle(Request $request): Response
    {
        $this->app->instance('request', $request);
        return (new Pipeline($this->app))
            ->send($request)
            ->through($this->middleware)
            ->then(fn (Request $request) => $this->router->dispatch($request));
    }
}
