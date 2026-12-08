<?php
// Boots the application: the container, events, config, the database (Eloquent on SQLite), Blade, validation and the
// router with the routes of routes/web.php. Returns the HTTP kernel.

use App\Exceptions\Handler;
use App\Http\Kernel;
use Illuminate\Config\Repository as Config;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Routing\CallableDispatcher;
use Illuminate\Routing\Contracts\CallableDispatcher as CallableDispatcherContract;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\Engines\CompilerEngine;
use Illuminate\View\Engines\EngineResolver;
use Illuminate\View\Factory as ViewFactory;
use Illuminate\View\FileViewFinder;

$base = dirname(__DIR__);
$compiled = sys_get_temp_dir() . '/laravel-app-views-' . getmypid();
@mkdir($compiled, 0777, true);
register_shutdown_function(static function () use ($compiled) {
    array_map('unlink', glob("$compiled/*.php") ?: []);
    @rmdir($compiled);
});

$app = new App\Foundation\Application($base);
Container::setInstance($app);
Facade::setFacadeApplication($app);
$app->instance('app', $app);
$app->instance(Container::class, $app);
$app->alias('app', \Illuminate\Contracts\Foundation\Application::class);
$app->alias('request', \Illuminate\Http\Request::class);
$app->instance('config', new Config([
    'app' => ['name' => 'phpn blog'],
    'view' => ['paths' => [$base . '/resources/views'], 'compiled' => $compiled],
]));
$events = new Dispatcher($app);
$app->instance('events', $events);
$app->alias('events', \Illuminate\Contracts\Events\Dispatcher::class);
$app->singleton(ExceptionHandler::class, Handler::class);
$app->singleton(CallableDispatcherContract::class, fn ($app) => new CallableDispatcher($app));

// database
$db = new Capsule($app);
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
$db->setEventDispatcher($events);
$db->setAsGlobal();
$db->bootEloquent();
$app->instance('db', $db->getDatabaseManager());
(require __DIR__ . '/../database/migrations.php')($db);

// views
$files = new Filesystem();
$blade = new BladeCompiler($files, $compiled);
$blade->component('stat', \App\View\Components\Stat::class);
$blade->directive('money', fn ($expr) => "<?php echo number_format($expr, 2); ?>");
$app->instance('blade.compiler', $blade);
$resolver = new EngineResolver();
$resolver->register('blade', fn () => new CompilerEngine($blade, $files));
$views = new ViewFactory($resolver, new FileViewFinder($files, [$base . '/resources/views']), $events);
$views->setContainer($app);
$views->share('appName', 'phpn blog');
$app->instance('view', $views);
$app->alias('view', \Illuminate\Contracts\View\Factory::class);
$app->alias('view', ViewFactory::class);
$blade->anonymousComponentPath($base . '/resources/views/components');

// validation
$loader = new ArrayLoader();
$loader->addMessages('en', 'validation', require __DIR__ . '/../resources/lang/validation.php');
$app->instance('translator', $translator = new Translator($loader, 'en'));
$app->instance(ValidationFactory::class, new ValidationFactory($translator, $app));

// routing
$router = new Router($events, $app);
$app->instance('router', $router);
$app->alias('router', Router::class);
$app->alias('router', \Illuminate\Contracts\Routing\Registrar::class);
$app->alias('router', \Illuminate\Contracts\Routing\BindingRegistrar::class);
$app->bind('url', fn ($app) => new \Illuminate\Routing\UrlGenerator($app['router']->getRoutes(), $app['request']));
$app->alias('url', \Illuminate\Routing\UrlGenerator::class);
$app->alias('url', \Illuminate\Contracts\Routing\UrlGenerator::class);
$kernel = new Kernel($app, $router);
require __DIR__ . '/../routes/web.php';
$router->getRoutes()->refreshNameLookups();

return $kernel;
