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
        // PHPN_DB (deployments: an absolute path or a DSN in the environment file) wins over the db: in the code
        $db = getenv('PHPN_DB') ?: (Db::envDsn() ?? $db); // DATABASE_URL / DB_URL / DB_CONNECTION + DB_HOST ... also work
        if ($db !== null && !in_array('--health', __phpn_args(), true)) { // --health only asks the running server
            Db::connect($db);
        }
        Site::$server = $this;
    }

    /**
     * Health endpoint for load balancers, Docker HEALTHCHECK and `phpn deploy` (GET /up -> 200 {"status": "ok"}).
     * $check: extra readiness check (false or an exception -> 503); with a database, `SELECT 1` runs first.
     * `./server --health` asks a running server on this machine (exit code 0 = healthy) — no curl needed in images;
     * `./server --migrate` only runs the pending migrations and exits (used by `phpn deploy` before switching releases).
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
     * Built-in names: auth, auth:token, auth:session, guest, csrf, throttle:60,1, ability:x, cors, log, signed, verified, 2fa (lib/Auth.php)
     */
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

    /** route middleware: $s->get('/me', [MeController::class, 'show'], middleware: ['auth', 'throttle:60,1']) */
    public function get(string $pattern, callable|array $handler, string|array $middleware = []): static
    {
        return $this->route('GET', $pattern, $handler, $middleware);
    }

    public function post(string $pattern, callable|array $handler, string|array $middleware = []): static
    {
        return $this->route('POST', $pattern, $handler, $middleware);
    }

    public function put(string $pattern, callable|array $handler, string|array $middleware = []): static
    {
        return $this->route('PUT', $pattern, $handler, $middleware);
    }

    public function patch(string $pattern, callable|array $handler, string|array $middleware = []): static
    {
        return $this->route('PATCH', $pattern, $handler, $middleware);
    }

    public function delete(string $pattern, callable|array $handler, string|array $middleware = []): static
    {
        return $this->route('DELETE', $pattern, $handler, $middleware);
    }

    public function route(string $method, string $pattern, callable|array $handler, string|array $middleware = []): static
    {
        $h = $this->handler($handler);
        $core = fn (Request $r): mixed => \Phpn\Web\respond($r, $h($r));
        foreach (array_reverse(array_merge($this->groupMw, (array)$middleware)) as $m) {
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

    /** Cors::class, 'Cors', 'auth', 'throttle:60,1', App\Http\Admin::class or callable -> middleware */
    private static function mw(string|callable $m): callable
    {
        if (!is_string($m)) {
            return $m;
        }
        $m = ltrim($m, '\\');
        return match ($m) {
            'Phpn\Web\Cors', 'Cors' => fn (Request $r, callable $n) => Web\Cors::handle($r, $n),
            'Phpn\Web\Log', 'Log' => fn (Request $r, callable $n) => Web\Log::handle($r, $n),
            default => Site::$middleware[$m] ?? Middleware::resolve($m) ?? throw new \RuntimeException("middleware not found: $m"),
        };
    }

    /** every request: a fresh session / auth state; afterwards the session is saved and its cookie set */
    public function handle(Request $req): Http\Response
    {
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
        $args = __phpn_args();
        if (in_array('--health', $args, true)) {
            exit($this->probe((int)(getenv('PORT') ?: $this->port)));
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
