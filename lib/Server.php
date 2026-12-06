<?php

declare(strict_types=1);

namespace Phpn;

use Phpn\Http\Request;
use Phpn\Web\Db;
use Phpn\Web\Site;

/**
 * Server (server.php):
 *
 *   $server = new Server(port: 8080, db: 'tasks.db');
 *   $server->middleware(Cors::class);
 *   $server->group('/api', function (Server $s) {
 *       $s->get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
 *       $s->post('/tasks', [TaskController::class, 'store']);
 *   });
 *   $server->get('/', [PageController::class, 'home']);   // return view('web/Home', [...])
 *   $server->ws('/live');
 *   $server->run();
 *
 * Routes can also live in routes/web.php and routes/api.php (Phpn\Route; included at compile time, added when the
 * server starts — routes/api.php under the /api prefix): see docs/server/routing.md.
 *
 * Controller method parameters are filled by name: Request $r, a route parameter ({id}),
 * a query or JSON field (int $page = 1), array $data — the whole body. Return value:
 * array/object -> JSON (201 for POST), null -> 404, true -> 204, string -> HTML, Response — as is.
 */
class Server extends Http\Server
{
    private string $prefix = '';
    private string $namePrefix = '';
    /** @var list<string|callable> middleware of the current group */
    private array $groupMw = [];
    /** the last route added (for ->name()) */
    private string $lastUri = '';
    private int $lastRow = -1;
    private bool $booted = false;

    public function __construct(
        public string $host = '0.0.0.0',
        public int $port = 8080,
        ?string $db = null,
        public int $workers = 1,
        public ?int $max = null,
        bool $log = true,
    ) {
        $this->log = $log;
        // PHPN_DB (deployments: an absolute path or a DSN in the environment file) wins over the db: in the code
        $db = getenv('PHPN_DB') ?: (Db::envDsn() ?? $db); // DATABASE_URL / DB_URL / DB_CONNECTION + DB_HOST ... also work
        $args = __phpn_args();
        // --health only asks the running server; --routes only prints the route table
        if ($db !== null && !in_array('--health', $args, true) && !in_array('--routes', $args, true)) {
            Db::connect($db);
        }
        Site::$server = $this;
    }

    /**
     * Health endpoint for load balancers, Docker HEALTHCHECK and `phpn deploy` (GET /up -> 200 {"status": "ok"}).
     * $check: extra readiness check (false or an exception -> 503); with a database, `SELECT 1` runs first.
     * `./server --health` asks a running server on this machine (exit code 0 = healthy) — no curl needed in images;
     * `./server --migrate` only runs the pending migrations and exits (used by `phpn deploy` before switching releases);
     * `./server --routes` prints the routes as JSON and exits (`phpn route:list`).
     */
    public function health(string $path = '/up', ?callable $check = null): static
    {
        $this->healthPath = $path;
        return $this->get($path, function () use ($check) {
            try {
                Db::$default?->sql('SELECT 1');
                if ($check !== null && $check() === false) {
                    return Http\Response::json(['status' => 'unavailable'], 503);
                }
            } catch (\Throwable $e) {
                return Http\Response::json(['status' => 'unavailable', 'error' => $e->getMessage()], 503);
            }
            return ['status' => 'ok'];
        });
    }

    private string $healthPath = '/up';

    /** --health: GET http://127.0.0.1:PORT/up -> exit code 0 (200) or 1 */
    private function probe(int $port): int
    {
        $c = @stream_socket_client("tcp://127.0.0.1:$port", $en, $es, 3);
        if (!$c) {
            fwrite(STDERR, "unhealthy: cannot connect to 127.0.0.1:$port\n");
            return 1;
        }
        stream_set_timeout($c, 5);
        fwrite($c, "GET {$this->healthPath} HTTP/1.0\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        $line = (string)fgets($c);
        fclose($c);
        $ok = (bool)preg_match('#^HTTP/\S+ 2\d\d#', $line);
        fwrite($ok ? STDOUT : STDERR, ($ok ? 'healthy: ' : 'unhealthy: ') . trim($line) . "\n");
        return $ok ? 0 : 1;
    }

    /**
     * Global middleware (every request): middleware(Cors::class, 'csrf') or fn (Request $r, callable $next).
     * Built-in names: auth, auth:token, auth:session, guest, csrf, throttle:60,1, ability:x, cors, log, signed, verified, 2fa (lib/Auth.php);
     * your own: a class with a static handle(Request $r, callable $next) method (phpn make:middleware), or an alias()
     */
    public function middleware(string|callable ...$mws): static
    {
        foreach ($mws as $m) {
            foreach (Route::expand([$m]) as $one) {
                $this->use(self::mw($one));
            }
        }
        return $this;
    }

    /**
     * A short name for a middleware: $server->alias('admin', EnsureAdmin::class) — then middleware: 'admin', or
     * 'admin:a,b' (the arguments go to handle($r, $next, 'a', 'b'))
     */
    public function alias(string $name, string|callable $mw): static
    {
        Middleware::alias($name, is_string($mw) ? self::mw($mw) : $mw);
        return $this;
    }

    /**
     * A named list of middleware: $server->middlewareGroup('web', ['csrf']). Every route of routes/web.php is in the
     * 'web' group, every route of routes/api.php in the 'api' group (both empty until set); a group name can be used
     * like any middleware name.
     */
    public function middlewareGroup(string $name, array $middleware): static
    {
        Route::$groups[$name] = $middleware;
        return $this;
    }

    /** Route group: shared prefix, middleware and route name prefix ($name: 'admin.' -> 'admin.users') */
    public function group(string $prefix, callable $routes, array $middleware = [], string $name = ''): static
    {
        $oldP = $this->prefix;
        $oldM = $this->groupMw;
        $oldN = $this->namePrefix;
        $this->prefix .= $prefix;
        $this->groupMw = array_merge($this->groupMw, $middleware);
        $this->namePrefix .= $name;
        try {
            $routes($this);
        } finally {
            $this->prefix = $oldP;
            $this->groupMw = $oldM;
            $this->namePrefix = $oldN;
        }
        return $this;
    }

    /** route middleware: $s->get('/me', [MeController::class, 'show'], middleware: ['auth', 'throttle:60,1'], name: 'me') */
    public function get(string $pattern, callable|array $handler, string|array $middleware = [], ?string $name = null): static
    {
        return $this->route('GET', $pattern, $handler, $middleware, $name);
    }

    public function post(string $pattern, callable|array $handler, string|array $middleware = [], ?string $name = null): static
    {
        return $this->route('POST', $pattern, $handler, $middleware, $name);
    }

    public function put(string $pattern, callable|array $handler, string|array $middleware = [], ?string $name = null): static
    {
        return $this->route('PUT', $pattern, $handler, $middleware, $name);
    }

    public function patch(string $pattern, callable|array $handler, string|array $middleware = [], ?string $name = null): static
    {
        return $this->route('PATCH', $pattern, $handler, $middleware, $name);
    }

    public function delete(string $pattern, callable|array $handler, string|array $middleware = [], ?string $name = null): static
    {
        return $this->route('DELETE', $pattern, $handler, $middleware, $name);
    }

    public function route(string $method, string $pattern, callable|array $handler, string|array $middleware = [], ?string $name = null): static
    {
        $h = $this->handler($handler);
        $core = fn (Request $r): mixed => \Phpn\Web\respond($r, $h($r));
        $mws = Route::expand(array_merge($this->groupMw, (array)$middleware));
        foreach (array_reverse($mws) as $m) {
            $mw = self::mw($m);
            $inner = $core;
            $core = fn (Request $r): mixed => $mw($r, fn (Request $x) => Http\Server::toResponse($inner($x)));
        }
        $uri = $this->prefix . $pattern;
        $labels = [];
        foreach ($mws as $m) {
            $labels[] = is_string($m) ? $m : 'Closure';
        }
        $action = is_array($handler) && count($handler) === 2 && is_string($handler[0]) ? ltrim($handler[0], '\\') . '@' . $handler[1] : 'Closure';
        Route::$list[] = ['method' => strtoupper($method), 'uri' => $uri, 'name' => null, 'action' => $action, 'middleware' => $labels];
        $this->lastRow = count(Route::$list) - 1;
        $this->lastUri = $uri;
        if ($name !== null) {
            $this->name($name);
        }
        return parent::route($method, $uri, $core);
    }

    /** name the route added last: $server->get('/tasks/{task}', [...])->name('tasks.show'); route('tasks.show', ['task' => 5]) */
    public function name(string $name): static
    {
        if ($this->lastRow < 0) {
            throw new \LogicException("name('$name'): no route to name yet");
        }
        $full = $this->namePrefix . $name;
        Route::$names[$full] = $this->lastUri;
        Route::$list[$this->lastRow]['name'] = $full;
        return $this;
    }

    /** WebSocket route (listed by `phpn route:list` as WS) */
    public function ws(string $path, ?callable $onMessage = null, ?callable $onOpen = null, ?callable $onClose = null): static
    {
        Route::$list[] = ['method' => 'WS', 'uri' => $path, 'name' => null, 'action' => 'WebSocket', 'middleware' => []];
        return parent::ws($path, $onMessage, $onOpen, $onClose);
    }

    /** @var list<callable(Server): void> run by boot() (e.g. Phpn\Broadcast adds its routes); each must be idempotent */
    public static array $booting = [];

    /** adds the routes declared with Phpn\Route (routes/web.php, routes/api.php ...) — done by run() and handle() */
    public function boot(): static
    {
        $this->booted = true;
        foreach (self::$booting as $fn) {
            $fn($this);
        }
        Route::flush($this);
        return $this;
    }

    public function isBooted(): bool
    {
        return $this->booted;
    }

    protected function handler(callable|array $h): callable
    {
        if (is_array($h) && count($h) === 2 && is_string($h[0])) {
            $key = ltrim($h[0], '\\') . '::' . $h[1];
            return Site::$handlers[$key] ?? throw new \RuntimeException("handler not found: $key");
        }
        return parent::handler($h);
    }

    /** Cors::class, 'Cors', 'auth', 'throttle:60,1', App\Http\Middleware\Admin::class, 'Admin::class:arg' or callable -> middleware */
    private static function mw(string|callable $m): callable
    {
        if (!is_string($m)) {
            return $m;
        }
        $m = ltrim($m, '\\');
        if (isset(Site::$middleware[$m])) {
            return Site::$middleware[$m];
        }
        // a middleware class with arguments: App\Http\Middleware\Role::class . ':admin,editor'
        if (($p = strpos($m, ':')) !== false && isset(Site::$middleware[substr($m, 0, $p)])) {
            $f = Site::$middleware[substr($m, 0, $p)];
            $args = explode(',', substr($m, $p + 1));
            return fn (Request $r, callable $n): mixed => $f($r, $n, ...$args);
        }
        return match ($m) {
            'Phpn\Web\Cors', 'Cors' => fn (Request $r, callable $n) => Web\Cors::handle($r, $n),
            'Phpn\Web\Log', 'Log' => fn (Request $r, callable $n) => Web\Log::handle($r, $n),
            default => Middleware::resolve($m) ?? throw new \RuntimeException("middleware not found: $m"
                . (str_contains($m, '\\') ? ' (a class with a static handle(Request $r, callable $next) method, referenced as X::class)' : '')),
        };
    }

    /** every request: a fresh session / auth state; afterwards the session is saved and its cookie set */
    public function handle(Request $req): Http\Response
    {
        if (!$this->booted || Route::pending()) {
            $this->boot();
        }
        $prev = RequestContext::$request;
        RequestContext::begin($req);
        try {
            $res = parent::handle($req);
            try {
                $res = Session::finish($res);
            } catch (\Throwable $e) {
                fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
                $res = Http\Response::json(['error' => 'Internal server error'], 500);
            }
            return $res;
        } finally {
            RequestContext::$request = $prev;
            Db::$default?->afterRequest(); // the worker's connection serves the next request: no transaction left open
        }
    }

    /** Start the server (in tests — does not listen when Site::$testing = true or under `phpn test`, PHPN_TEST=1) */
    public function run(): void
    {
        Site::$server = $this;
        $this->boot();
        $args = __phpn_args();
        if (in_array('--health', $args, true)) {
            exit($this->probe((int)(getenv('PORT') ?: $this->port)));
        }
        if (in_array('--routes', $args, true)) {
            fwrite(STDOUT, json_encode(Route::$list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            exit(0);
        }
        if (in_array('--migrate', $args, true)) {
            // `phpn deploy`: run the new release's pending migrations (new Server(db: ...) / PHPN_DB) before it takes traffic
            fwrite(STDOUT, Db::$default !== null ? "migrations: up to date\n" : "migrations: no database configured\n");
            exit(0);
        }
        if (!Site::$testing && getenv('PHPN_TEST') !== '1') {
            $this->listen($this->host, (int)(getenv('PORT') ?: $this->port), $this->max, null,
                (int)(getenv('PHPN_WORKERS') ?: $this->workers));
        }
    }
}

/**
 * Routes outside server.php — routes/web.php, routes/api.php (included at compile time; routes/api.php gets the /api
 * prefix and the 'api' middleware group, routes/web.php the 'web' group). They are added when the server starts.
 *
 *   use Phpn\Route;
 *
 *   Route::get('/', [PageController::class, 'home'])->name('home');
 *   Route::post('/tasks', [TaskController::class, 'store'])->middleware('auth');
 *   Route::prefix('/admin')->middleware('auth')->name('admin.')->group(function () {
 *       Route::get('/users', [AdminController::class, 'users'])->name('users');      // admin.users
 *   });
 *   Route::apiResource('tasks', TaskController::class);   // index, store, show, update, destroy: tasks.index ...
 *   Route::view('/about', 'web/About');  Route::redirect('/old', '/new', 301);
 *
 *   route('admin.users')                  // "/admin/users"
 *   route('tasks.show', ['task' => 5])    // "/api/tasks/5" (extra parameters become the query string)
 */
final class Route
{
    /** @var array<int, array{methods: list<string>, uri: string, handler: callable|array, middleware: list<string|callable>, name: ?string, namePrefix: string, action: ?string}> @internal */
    public static array $pending = [];
    /** @var array<int, string> added routes: id -> uri (a ->name() that comes after the server started) */
    private static array $added = [];
    private static int $nextId = 1;
    /** @var list<array{prefix: string, middleware: list<string|callable>, name: string}> open groups */
    private static array $stack = [];
    /** @var array<string, string> route name -> uri pattern ('tasks.show' => '/api/tasks/{task}') */
    public static array $names = [];
    /** @var list<array{method: string, uri: string, name: ?string, action: string, middleware: list<string>}> every route, for `phpn route:list` */
    public static array $list = [];
    /** @var array<string, list<string|callable>> middleware groups: Server::middlewareGroup() */
    public static array $groups = ['web' => [], 'api' => []];

    public static function get(string $uri, callable|array $handler): PendingRoute
    {
        return self::match(['GET'], $uri, $handler);
    }

    public static function post(string $uri, callable|array $handler): PendingRoute
    {
        return self::match(['POST'], $uri, $handler);
    }

    public static function put(string $uri, callable|array $handler): PendingRoute
    {
        return self::match(['PUT'], $uri, $handler);
    }

    public static function patch(string $uri, callable|array $handler): PendingRoute
    {
        return self::match(['PATCH'], $uri, $handler);
    }

    public static function delete(string $uri, callable|array $handler): PendingRoute
    {
        return self::match(['DELETE'], $uri, $handler);
    }

    public static function any(string $uri, callable|array $handler): PendingRoute
    {
        return self::match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $uri, $handler);
    }

    /** Route::match(['GET', 'POST'], '/contact', [ContactController::class, 'form']) */
    public static function match(array $methods, string $uri, callable|array $handler, ?string $action = null): PendingRoute
    {
        $prefix = '';
        $mw = [];
        $np = '';
        foreach (self::$stack as $g) {
            $prefix .= $g['prefix'];
            $mw = array_merge($mw, $g['middleware']);
            $np .= $g['name'];
        }
        $id = self::$nextId++;
        $m = [];
        foreach ($methods as $x) {
            $m[] = strtoupper((string)$x);
        }
        self::$pending[$id] = ['methods' => $m, 'uri' => $prefix . $uri, 'handler' => $handler, 'middleware' => $mw,
            'name' => null, 'namePrefix' => $np, 'action' => $action];
        return new PendingRoute($id);
    }

    /** Route::redirect('/old', '/new') — 302 (301 for permanentRedirect) */
    public static function redirect(string $from, string $to, int $status = 302): PendingRoute
    {
        return self::match(['GET'], $from, fn (): Http\Response => Http\Response::redirect($to, $status), "redirect $to");
    }

    public static function permanentRedirect(string $from, string $to): PendingRoute
    {
        return self::redirect($from, $to, 301);
    }

    /** Route::view('/about', 'web/About', ['title' => 'About']) — an HTML template without a controller */
    public static function view(string $uri, string $view, array $data = []): PendingRoute
    {
        return self::match(['GET'], $uri, fn (): Http\Response => Http\Response::html(Site::view($view, $data)), "view $view");
    }

    /**
     * JSON resource routes for a controller: GET /tasks (index), POST /tasks (store), GET /tasks/{task} (show),
     * PUT|PATCH /tasks/{task} (update), DELETE /tasks/{task} (destroy); named tasks.index ... Only the methods the
     * controller has are added (known at compile time); $only limits them further.
     */
    public static function apiResource(string $name, string $controller, array $only = []): void
    {
        self::resourceRoutes($name, $controller, $only, false);
    }

    /** like apiResource(), plus the HTML form pages: GET /tasks/create (create) and GET /tasks/{task}/edit (edit) */
    public static function resource(string $name, string $controller, array $only = []): void
    {
        self::resourceRoutes($name, $controller, $only, true);
    }

    private static function resourceRoutes(string $name, string $controller, array $only, bool $forms): void
    {
        $name = trim($name, '/');
        $last = (string)substr($name, (int)strrpos('/' . $name, '/'));
        $param = '{' . self::singular(str_replace('-', '_', $last)) . '}';
        $base = '/' . $name;
        $controller = ltrim($controller, '\\');
        $actions = $forms
            ? ['index' => [['GET'], ''], 'create' => [['GET'], '/create'], 'store' => [['POST'], ''], 'show' => [['GET'], "/$param"],
                'edit' => [['GET'], "/$param/edit"], 'update' => [['PUT', 'PATCH'], "/$param"], 'destroy' => [['DELETE'], "/$param"]]
            : ['index' => [['GET'], ''], 'store' => [['POST'], ''], 'show' => [['GET'], "/$param"],
                'update' => [['PUT', 'PATCH'], "/$param"], 'destroy' => [['DELETE'], "/$param"]];
        foreach ($actions as $action => [$methods, $suffix]) {
            if (($only && !in_array($action, $only, true)) || !isset(Site::$handlers["$controller::$action"])) {
                continue;
            }
            self::match($methods, $base . $suffix, [$controller, $action])->name(str_replace('/', '.', $name) . ".$action");
        }
    }

    /** tasks -> task, categories -> category, boxes -> box */
    private static function singular(string $w): string
    {
        return match (true) {
            str_ends_with($w, 'ies') => substr($w, 0, -3) . 'y',
            (bool)preg_match('/(ss|x|ch|sh)es$/', $w) => substr($w, 0, -2),
            str_ends_with($w, 's') && !str_ends_with($w, 'ss') => substr($w, 0, -1),
            default => $w,
        };
    }

    public static function prefix(string $prefix): RouteGroup
    {
        return (new RouteGroup())->prefix($prefix);
    }

    public static function middleware(string|array|\Closure $middleware): RouteGroup
    {
        return (new RouteGroup())->middleware($middleware);
    }

    public static function name(string $prefix): RouteGroup
    {
        return (new RouteGroup())->name($prefix);
    }

    /** Route::group(function () { ... }) — or with attributes: Route::prefix('/x')->middleware('auth')->group(...) */
    public static function group(callable $routes): void
    {
        (new RouteGroup())->group($routes);
    }

    /** @internal RouteGroup::group() */
    public static function open(string $prefix, array $middleware, string $name): void
    {
        self::$stack[] = ['prefix' => $prefix, 'middleware' => $middleware, 'name' => $name];
    }

    /** @internal */
    public static function close(): void
    {
        array_pop(self::$stack);
    }

    /** @internal PendingRoute::name() */
    public static function setName(int $id, string $name): void
    {
        if (isset(self::$pending[$id])) {
            self::$pending[$id]['name'] = $name;
        } elseif (isset(self::$added[$id])) {
            self::$names[$name] = self::$added[$id];
        }
    }

    /** @internal PendingRoute::middleware() */
    public static function addMiddleware(int $id, array $middleware): void
    {
        if (!isset(self::$pending[$id])) {
            throw new \LogicException('->middleware() after the server started: declare the route before $server->run()');
        }
        self::$pending[$id]['middleware'] = array_merge(self::$pending[$id]['middleware'], $middleware);
    }

    public static function pending(): bool
    {
        return self::$pending !== [];
    }

    /** @internal Server::boot(): the declared routes are added to the server */
    public static function flush(Server $s): void
    {
        $todo = self::$pending;
        self::$pending = [];
        foreach ($todo as $id => $r) {
            $name = $r['name'] !== null ? $r['namePrefix'] . $r['name'] : null;
            foreach ($r['methods'] as $method) {
                $s->route($method, $r['uri'], $r['handler'], $r['middleware'], $name);
                if ($r['action'] !== null) {
                    self::$list[count(self::$list) - 1]['action'] = $r['action'];
                }
            }
            self::$added[$id] = $r['uri'];
        }
    }

    /** middleware group names -> their middleware (nested groups too) */
    public static function expand(array $middleware, int $depth = 0): array
    {
        $out = [];
        foreach ($middleware as $m) {
            if (is_string($m) && isset(self::$groups[$m]) && $depth < 8) {
                foreach (self::expand(self::$groups[$m], $depth + 1) as $x) {
                    $out[] = $x;
                }
            } else {
                $out[] = $m;
            }
        }
        return $out;
    }

    public static function has(string $name): bool
    {
        self::bootServer();
        return isset(self::$names[$name]);
    }

    private static function bootServer(): void
    {
        $s = Site::$server;
        if (self::$pending !== [] && $s instanceof Server) {
            $s->boot();
        }
    }

    /**
     * URL of a named route: {param} placeholders are filled from $params by name (or in order), the rest become the
     * query string. A model fills a placeholder with its id. $absolute: prefixed with APP_URL (default http://localhost).
     */
    public static function url(string $name, mixed $params = [], bool $absolute = false): string
    {
        self::bootServer();
        $uri = self::$names[$name] ?? throw new \InvalidArgumentException("route not defined: $name");
        $params = is_array($params) ? $params : [$params];
        $path = '';
        $pos = 0;
        preg_match_all('/\{(\w+)\}/', $uri, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($m as $hit) {
            $key = $hit[1][0];
            if (array_key_exists($key, $params)) {
                $v = $params[$key];
                unset($params[$key]);
            } else {
                $v = null;
                $found = false;
                foreach ($params as $k => $pv) {
                    if (is_int($k)) {
                        $v = $pv;
                        unset($params[$k]);
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    throw new \InvalidArgumentException("route $name: missing parameter {{$key}} ($uri)");
                }
            }
            if ($v instanceof Model) {
                $v = $v->id;
            }
            $path .= substr($uri, $pos, $hit[0][1] - $pos) . rawurlencode(is_bool($v) ? ($v ? '1' : '0') : (string)$v);
            $pos = $hit[0][1] + strlen($hit[0][0]);
        }
        $path .= substr($uri, $pos);
        if ($path === '') {
            $path = '/';
        }
        if ($params) {
            $path .= '?' . http_build_query($params);
        }
        if ($absolute) {
            $path = rtrim((string)(getenv('APP_URL') ?: 'http://localhost'), '/') . $path;
        }
        return $path;
    }
}

/** Route::get(...) returns this: ->name('tasks.index'), ->middleware('auth') */
final class PendingRoute
{
    public function __construct(private int $id)
    {
    }

    public function name(string $name): static
    {
        Route::setName($this->id, $name);
        return $this;
    }

    public function middleware(string|array|\Closure ...$middleware): static
    {
        $all = [];
        foreach ($middleware as $m) {
            foreach (is_array($m) ? $m : [$m] as $x) {
                $all[] = $x;
            }
        }
        Route::addMiddleware($this->id, $all);
        return $this;
    }
}

/** Route::prefix('/admin')->middleware('auth')->name('admin.')->group(function () { ... }) */
final class RouteGroup
{
    private string $prefix = '';
    /** @var list<string|callable> */
    private array $middleware = [];
    private string $name = '';

    public function prefix(string $prefix): static
    {
        $this->prefix .= '/' . trim($prefix, '/');
        if ($this->prefix === '/') {
            $this->prefix = '';
        }
        return $this;
    }

    public function middleware(string|array|\Closure $middleware): static
    {
        foreach (is_array($middleware) ? $middleware : [$middleware] as $m) {
            $this->middleware[] = $m;
        }
        return $this;
    }

    public function name(string $prefix): static
    {
        $this->name .= $prefix;
        return $this;
    }

    public function group(callable $routes): void
    {
        Route::open($this->prefix, $this->middleware, $this->name);
        try {
            $routes();
        } finally {
            Route::close();
        }
    }
}


/**
 * Form request: validation (and authorization) of one endpoint's input, in its own class (phpn make:request StoreTaskRequest).
 *
 *   class StoreTaskRequest extends FormRequest
 *   {
 *       public function rules(): array { return ['title' => 'required|max:200', 'priority' => 'in:low,normal,high']; }
 *       public function authorize(): bool { return bearer($this->request) !== null; }    // optional: false -> 403
 *       public function messages(): array { return ['title.required' => 'Give the task a title']; }  // optional
 *   }
 *
 *   public function store(StoreTaskRequest $req): Task { return Task::create($req->validated()); }
 *
 * A controller parameter typed with a FormRequest subclass is built and validated before the method is called:
 * authorize() false -> 403 {"error": "Forbidden"}; invalid -> 422 {"error": "Validation failed", "errors": {...}}.
 * Rules use the validate_rules() syntax ($r->validate(), form(), Model::RULES).
 */
abstract class FormRequest
{
    public Request $request;
    /** @var array<string, mixed> cleaned values of the fields in rules() */
    protected array $validatedData = [];
    /** @var array<string, string> */
    protected array $failures = [];

    /** field -> rules ('required|max:200') */
    abstract public function rules(): array;

    /** false -> 403 Forbidden */
    public function authorize(): bool
    {
        return true;
    }

    /** custom messages: 'title.required' => '...' (one rule) or 'title' => '...' (any rule of the field) */
    public function messages(): array
    {
        return [];
    }

    /** the data that is validated (default: query + form/JSON body); override to adjust input first */
    public function data(): array
    {
        return $this->request->all();
    }

    /** @internal called by the generated controller binding: build from the request, authorize, validate */
    public function resolve(Request $r): static
    {
        $this->request = $r;
        if (!$this->authorize()) {
            throw new Http\HttpError('Forbidden', 403);
        }
        if (!$this->check()) {
            throw Http\HttpError::validation($this->failures);
        }
        return $this;
    }

    /** validates without throwing; errors() has the messages */
    public function check(): bool
    {
        [$out, $errors, $failed] = validate_rules($this->data(), $this->rules());
        $custom = $this->messages();
        foreach ($errors as $field => $msg) {
            $errors[$field] = $custom[$field . '.' . ($failed[$field] ?? '')] ?? $custom[$field] ?? $msg;
        }
        $this->validatedData = $out;
        $this->failures = $errors;
        return !$errors;
    }

    /** cleaned values of the fields in rules() (cast: int, float, bool); absent optional fields are left out */
    public function validated(): array
    {
        return $this->validatedData;
    }

    /** @return array<string, string> field -> message */
    public function errors(): array
    {
        return $this->failures;
    }

    /** one validated value */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->validatedData[$key] ?? $default;
    }

    /** raw input (not only the validated fields) */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->request->input($key, $default);
    }

    public function all(): array
    {
        return $this->request->all();
    }
}
