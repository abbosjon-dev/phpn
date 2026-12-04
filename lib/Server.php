<?php

declare(strict_types=1);

namespace Phpn;

use Phpn\Http\Request;
use Phpn\Web\Db;
use Phpn\Web\Site;

/**
 * Server (server.php):
 *
 *   $server = new Server(port: 8080, db: 'vazifalar.db');
 *   $server->middleware(Cors::class);
 *   $server->group('/api', function (Server $s) {
 *       $s->get('/vazifalar', [VazifaController::class, 'index']);
 *       $s->post('/vazifalar', [VazifaController::class, 'store']);
 *   });
 *   $server->get('/', [SahifaController::class, 'bosh']);   // return view('web/Bosh', [...])
 *   $server->ws('/jonli');
 *   $server->run();
 *
 * Kontroller metodlari parametrlari nomi bo'yicha to'ldiriladi: Request $r, yo'l parametri ({id}),
 * query yoki JSON maydoni (int $sahifa = 1), array $data — butun tana. Qaytgan qiymat:
 * massiv/obyekt -> JSON (POST'da 201), null -> 404, true -> 204, string -> HTML, Response — o'zi.
 */
class Server extends Http\Server
{
    private string $prefix = '';
    /** @var list<string|callable> joriy guruh oraliq qatlamlari */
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

    /** Oraliq qatlam(lar): middleware(Cors::class, Auth::class) yoki fn (Request $r, callable $next) */
    public function middleware(string|callable ...$mws): static
    {
        foreach ($mws as $m) {
            $this->use(self::mw($m));
        }
        return $this;
    }

    /** Marshrutlar guruhi: umumiy prefiks va oraliq qatlamlar */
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
            return Site::$handlers[$key] ?? throw new \RuntimeException("handler topilmadi: $key");
        }
        return parent::handler($h);
    }

    /** Cors::class, 'Cors', App\Http\Auth::class yoki callable -> oraliq qatlam */
    private static function mw(string|callable $m): callable
    {
        if (!is_string($m)) {
            return $m;
        }
        $m = ltrim($m, '\\');
        return match ($m) {
            'Phpn\Web\Cors', 'Cors' => fn (Request $r, callable $n) => Web\Cors::handle($r, $n),
            'Phpn\Web\Log', 'Log' => fn (Request $r, callable $n) => Web\Log::handle($r, $n),
            default => Site::$middleware[$m] ?? throw new \RuntimeException("middleware topilmadi: $m"),
        };
    }

    /** Ishga tushirish (testlarda — Site::$testing = true bo'lsa tinglamaydi) */
    public function run(): void
    {
        Site::$server = $this;
        if (!Site::$testing) {
            $this->listen($this->host, (int)(getenv('PORT') ?: $this->port), $this->max, null, $this->workers);
        }
    }
}
