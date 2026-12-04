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
