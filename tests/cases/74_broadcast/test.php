<?php
// phpn-test: phpn-server server.php
// phpn-test: no-web (the server needs raw sockets)
// Broadcasting end to end against a phpn server with three worker processes: EchoClient (the app side) over the
// Pusher protocol, private channel authorization, presence join/leave with member info, whispers, toOthers(), and
// fan-out between the workers.

use Phpn\EchoConnection;
use Phpn\Net\Client;

$base = getenv('PHPN_TEST_SERVER');

/**
 * runs the event loop until $done(); $done reads variables by reference (function () use (&$x)). There are no fixed
 * sleeps: every step waits for a condition, and the timeout only bounds a hang (a loaded CI machine can be slow).
 */
function waitFor(callable $done, float $max = 60.0): bool
{
    $t = microtime(true);
    while (!$done() && microtime(true) - $t < $max) {
        if (!PhpnLoop::run()) {
            PhpnLoop::sleep(5);
        }
    }
    return $done();
}

function post(string $path, array $data = [], array $headers = []): int
{
    global $base;
    $r = (new Client($base, $headers))->request('POST', $path, $data);
    return $r->status;
}

$ann = new EchoConnection($base, headers: ['X-User' => '1']);
$bob = new EchoConnection($base, headers: ['X-User' => '2']);
$guest = new EchoConnection($base);
waitFor(fn () => $ann->socketId && $bob->socketId && $guest->socketId);
echo 'connected: ', json_encode([$ann->connected(), $bob->connected(), $guest->connected()]), "\n";
echo 'socket id format: ', json_encode((bool)preg_match('/^\d+\.\d+$/', (string)$ann->socketId)), "\n";

echo "== private channels\n";
$log = [];
$errors = [];
$annOrders = $ann->private('orders.3')->listen('OrderShipped', function (array $e) use (&$log) {
    $log[] = "ann: order {$e['order']} {$e['status']}";
});
$bob->private('orders.3')->error(function (string $m) use (&$errors) { $errors[] = "bob: $m"; });
$guest->private('orders.3')->error(function (string $m) use (&$errors) { $errors[] = "guest: $m"; });
$bobOrders = $bob->private('orders.12')->listen('.App\Events\OrderShipped', function (array $e) use (&$log) {
    $log[] = "bob: order {$e['order']} {$e['status']}";
});
waitFor(function () use ($annOrders, $bobOrders, &$errors) { return $annOrders->subscribed && $bobOrders->subscribed && count($errors) === 2; });
sort($errors);
echo 'subscribed: ann=', json_encode($annOrders->subscribed), ' bob(12)=', json_encode($bobOrders->subscribed), "\n";
echo 'refused: ', implode(' | ', $errors), "\n";

echo "== toOthers\n";
echo 'ship 3 from ann\'s socket -> ', post('/orders/3/ship', [], ['X-Socket-ID' => (string)$ann->socketId]), "\n";
echo 'ship 12 from ann\'s socket -> ', post('/orders/12/ship', [], ['X-Socket-ID' => (string)$ann->socketId]), "\n";
waitFor(function () use (&$log) { return count($log) >= 1; });
// had toOthers() let ann's own event through, it would show here or, arriving late, in the next "got"
echo 'got: ', json_encode($log), "\n";
$log = [];
echo 'ship 3 from the server -> ', post('/orders/3/ship'), "\n";
waitFor(function () use (&$log) { return count($log) >= 1; });
echo 'got: ', json_encode($log), "\n";

echo "== presence\n";
$log = [];
$annRoom = $ann->join('room.1')
    ->here(function (array $users) use (&$log) { $log[] = 'ann here: ' . implode(',', array_column($users, 'name')); })
    ->joining(function (array $u) use (&$log) { $log[] = "ann sees {$u['name']} join"; })
    ->leaving(function (array $u) use (&$log) { $log[] = "ann sees {$u['name']} leave"; })
    ->listen('.chat.message', function (array $e) use (&$log) { $log[] = "ann <- {$e['from']}: {$e['text']}"; })
    ->listenForWhisper('typing', function (array $e) use (&$log) { $log[] = "ann <- {$e['name']} is typing"; });
waitFor(fn () => $annRoom->subscribed);
$bobRoom = $bob->join('room.1')->here(function (array $users) use (&$log) {
    $names = array_column($users, 'name');
    sort($names);
    $log[] = 'bob here: ' . implode(',', $names);
});
waitFor(function () use (&$log) { return count($log) >= 3; });
sort($log); // two sockets: the order between them is not fixed
echo implode("\n", $log), "\n";
echo 'members: ', json_encode($annRoom->members), "\n";
$log = [];
$bobRoom->whisper('typing', ['name' => 'Bob']);
waitFor(function () use (&$log) { return count($log) >= 1; });
echo 'message -> ', post('/rooms/1/messages', ['text' => 'hello', 'from' => 'Bob']), "\n";
waitFor(function () use (&$log) { return count($log) >= 2; });
// the same user twice (a second tab): no second "join"; the user leaves when the last of them does
$bob2 = new EchoConnection($base, headers: ['X-User' => '2']);
$bob2Room = $bob2->join('room.1');
$synced = false;
$annSync = $ann->join('room.2')->joining(function () use (&$synced) { $synced = true; });
waitFor(fn () => $bob2Room->subscribed && $annSync->subscribed);
// a sync point instead of a sleep: bob's socket leaves room.1, then joins room.2. The server handles one socket's
// messages in order and fans out in order, so once ann sees bob join room.2, a (wrong) leave of room.1 would be here
$bob->leave('room.1');
$bob->join('room.2');
waitFor(function () use (&$synced) { return $synced; });
$log[] = 'after bob left in one tab: ' . count($annRoom->members) . ' members';
$bob2->disconnect();
waitFor(function () use (&$log) { return count($log) >= 4; });
echo implode("\n", $log), "\n";

echo "== guests in a presence channel\n";
$lobby = $guest->join('lobby');
$annLobby = $ann->join('lobby');
waitFor(fn () => $lobby->subscribed && $annLobby->subscribed && count($lobby->members) === 2);
$names = array_column(array_values($lobby->members), 'name');
sort($names);
echo 'lobby: ', implode(',', $names), "\n";

echo "== fan-out between workers\n";
// many connections: the kernel spreads them over the workers; one event reaches every one of them
$conns = [];
$got = 0;
for ($i = 0; $i < 9; $i++) {
    $c = new EchoConnection($base);
    $c->channel('news')->listen('.Published', function (array $e) use (&$got) { $got++; });
    $conns[] = $c;
}
waitFor(function () use ($conns) {
    foreach ($conns as $c) {
        if (!($c->channels['news']->subscribed ?? false)) {
            return false;
        }
    }
    return true;
});
$pids = [];
foreach ($conns as $c) {
    $pids[explode('.', (string)$c->socketId)[0]] = true;
}
echo 'news -> ', post('/news', ['title' => 'Hello']), "\n";
waitFor(function () use (&$got) { return $got >= 9; });
echo "received: $got/9\n";
// Windows has one process (no fork): there the workers check is trivially true. macOS does not balance
// accept() on a shared socket, so one idle worker may take every connection: only Linux checks the spread.
$forked = json_decode((new Client($base))->request('GET', '/forked')->body, true)['forked'] ?? true;
echo 'spread over several workers: ', json_encode(count($pids) > 1 || !$forked || PHP_OS_FAMILY !== 'Linux'), "\n";
