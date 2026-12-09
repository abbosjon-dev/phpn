<?php

declare(strict_types=1);

namespace Blog\Http;

/** Method + path pattern ("/posts/{slug}") -> handler. */
final class Router
{
    /** @var list<array{0: string, 1: string, 2: list<string>, 3: callable}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function put(string $pattern, callable $handler): void
    {
        $this->add('PUT', $pattern, $handler);
    }

    public function patch(string $pattern, callable $handler): void
    {
        $this->add('PATCH', $pattern, $handler);
    }

    public function delete(string $pattern, callable $handler): void
    {
        $this->add('DELETE', $pattern, $handler);
    }

    public function add(string $method, string $pattern, callable $handler): void
    {
        $names = [];
        $regex = preg_replace_callback('/\{(\w+)\}/', static function (array $m) use (&$names): string {
            $names[] = $m[1];
            return '([^/]+)';
        }, $pattern);
        $this->routes[] = [$method, '#^' . $regex . '$#', $names, $handler];
    }

    /**
     * @return array{0: ?callable, 1: array<string, string>, 2: list<string>} [handler, parameters, methods allowed
     *   for the path when the method did not match]
     */
    public function match(string $method, string $path): array
    {
        $allowed = [];
        foreach ($this->routes as [$m, $regex, $names, $handler]) {
            if (!preg_match($regex, $path, $found)) {
                continue;
            }
            if ($m !== $method && !($m === 'GET' && $method === 'HEAD')) {
                $allowed[] = $m;
                continue;
            }
            $params = [];
            foreach ($names as $i => $name) {
                $params[$name] = $found[$i + 1];
            }
            return [$handler, $params, []];
        }
        return [null, [], array_values(array_unique($allowed))];
    }
}
