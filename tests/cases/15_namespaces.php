<?php
declare(strict_types=1);

namespace Main;

use App\Models\User;
use App\Models\Role;
use App\Services\Greeter;

require_once __DIR__ . '/inc/App/Models/User.php';
require_once __DIR__ . '/inc/App/Services/Greeter.php';
require_once __DIR__ . '/inc/App/Contracts.php'; // ikkinchi marta yuklanmaydi

$u = new User('Ali', Role::Admin);
$g = Greeter::make();
echo $g->greet($u), "\n";
echo $g->greet(new User('Vali')), "\n";
echo User::count(), " ", User::class, " ", get_class($g), " ", __NAMESPACE__, "\n";
echo \strlen("abc"), " ", strlen("abcd"), " ", \App\Models\helper(), " ", \App\Models\VERSION, " ", \global_fn(), " ", PHP_EOL === "\n" ? 'eol' : '', "\n";
var_dump($u instanceof \App\Contracts\HasName, $u instanceof User);

try {
    new User('');
} catch (\InvalidArgumentException $e) {
    echo get_class($e), ": ", $e->getMessage(), " @ ", basename($e->getFile()), ":", $e->getLine(), "\n";
}

$debugFromCaller = true;
$config = require __DIR__ . '/inc/config.php';
echo json_encode($config), "\n";

function local_scope() {
    $counter = 10;
    $r = include __DIR__ . '/inc/counter.php';
    return [$counter, $r];
}
echo json_encode(local_scope()), "\n";
for ($i = 0; $i < 4; $i++) {
    $r = include __DIR__ . '/inc/counter.php';
}
var_dump($r, $counter);
echo json_encode(array_map(fn($x) => $x::class, [$u, $g])), "\n";
echo json_encode(array_map('App\Models\helper', [1])), " ", call_user_func([User::class, 'count']), "\n";
