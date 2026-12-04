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
 *       $s->get('/tasks', [TaskController::class, 'index']);
 *       $s->post('/tasks', [TaskController::class, 'store']);
 *   });
 *   $server->get('/', [PageController::class, 'home']);   // return view('web/Home', [...])
 *   $server->ws('/live');
 *   $server->run();
 *
 * Controller method parameters are filled by name: Request $r, a route parameter ({id}),
 * a query or JSON field (int $page = 1), array $data — the whole body. Return value:
 * array/object -> JSON (201 for POST), null -> 404, true -> 204, string -> HTML, Response — as is.
 */
class Server extends Http\Server
{
    private string $prefix = '';
    /** @var list<string|callable> middleware of the current group */
    private array $groupMw = [];

    public function __construct(
        public string $host = '0.0.0.0',
        public int $port = 8080,
        ?string $db = null,
        public int $workers = 1,
        public ?int $max = null,
        bool $log = true,
    ) {
        $this->log = $log;
        if ($db !== null) {
            Db::connect($db);
        }
        Site::$server = $this;
    }

    /** Middleware: middleware(Cors::class, Auth::class) or fn (Request $r, callable $next) */
    public function middleware(string|callable ...$mws): static
    {
        foreach ($mws as $m) {
            $this->use(self::mw($m));
        }
        return $this;
    }

    /** Route group: shared prefix and middleware */
    public function group(string $prefix, callable $routes, array $middleware = []): static
    {
        $oldP = $this->prefix;
        $oldM = $this->groupMw;
        $this->prefix .= $prefix;
        $this->groupMw = array_merge($this->groupMw, $middleware);
        try {
            $routes($this);
        } finally {
            $this->prefix = $oldP;
            $this->groupMw = $oldM;
        }
        return $this;
    }

    public function route(string $method, string $pattern, callable|array $handler): static
    {
        $h = $this->handler($handler);
        $core = fn (Request $r): mixed => \Phpn\Web\respond($r, $h($r));
        foreach (array_reverse($this->groupMw) as $m) {
            $mw = self::mw($m);
            $inner = $core;
            $core = fn (Request $r): mixed => $mw($r, fn (Request $x) => Http\Server::toResponse($inner($x)));
        }
        return parent::route($method, $this->prefix . $pattern, $core);
    }

    protected function handler(callable|array $h): callable
    {
        if (is_array($h) && count($h) === 2 && is_string($h[0])) {
            $key = ltrim($h[0], '\\') . '::' . $h[1];
            return Site::$handlers[$key] ?? throw new \RuntimeException("handler not found: $key");
        }
        return parent::handler($h);
    }

    /** Cors::class, 'Cors', App\Http\Auth::class or callable -> middleware */
    private static function mw(string|callable $m): callable
    {
        if (!is_string($m)) {
            return $m;
        }
        $m = ltrim($m, '\\');
        return match ($m) {
            'Phpn\Web\Cors', 'Cors' => fn (Request $r, callable $n) => Web\Cors::handle($r, $n),
            'Phpn\Web\Log', 'Log' => fn (Request $r, callable $n) => Web\Log::handle($r, $n),
            default => Site::$middleware[$m] ?? throw new \RuntimeException("middleware not found: $m"),
        };
    }

    /** Start the server (in tests — does not listen when Site::$testing = true or under `phpn test`, PHPN_TEST=1) */
    public function run(): void
    {
        Site::$server = $this;
        if (!Site::$testing && getenv('PHPN_TEST') !== '1') {
            $this->listen($this->host, (int)(getenv('PORT') ?: $this->port), $this->max, null, $this->workers);
        }
    }
}
