<?php
// phpn-test: broadcasting in-process — /broadcasting/auth (private, presence, refused, guests), broadcast()->toOthers(),
// event() / Event::listen() / ::dispatch(), broadcastWhen(), anonymous events, model broadcasting (BroadcastsEvents)

use App\Events\TaskAssigned;
use App\Models\Task;
use App\Models\User;
use Phpn\Broadcast;
use Phpn\Event;
use Phpn\Http\Response;
use Phpn\Web\Site;

Site::$testing = true;
require 'server.php';

function channelAuth(string $channel, ?string $token, string $socket = '123.456'): Response
{
    return Site::request('POST', '/broadcasting/auth', ['socket_id' => $socket, 'channel_name' => $channel],
        $token !== null ? ['Authorization' => "Bearer $token"] : []);
}

function show(string $label, Response $r): void
{
    echo "$label -> {$r->status} ", rtrim($r->body), "\n";
}

function recorded(): void
{
    foreach (Broadcast::broadcasted() as $b) {
        echo '  ', $b['event'], ' ', json_encode($b['channels']), ' ', json_encode($b['data']), $b['except'] !== null ? " except {$b['except']}" : '', "\n";
    }
}

$ann = User::create(['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'x']);
$bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'x']);
$annToken = auth()->createToken($ann);
$bobToken = auth()->createToken($bob);

echo "== /broadcasting/auth\n";
$r = channelAuth('private-tasks.1', $annToken);
echo 'private-tasks.1 (ann) -> ', $r->status, ' signed: ',
    json_encode(json_decode($r->body, true)['auth'] === Broadcast::signature('123.456', 'private-tasks.1')), "\n";
echo 'signature: ', json_encode((bool)preg_match('/^phpn:[0-9a-f]{64}$/', Broadcast::signature('1.2', 'private-x'))), "\n";
show('private-tasks.1 (bob)', channelAuth('private-tasks.1', $bobToken));
show('private-tasks.1 (guest)', channelAuth('private-tasks.1', null));
$r = channelAuth('presence-team.red', $annToken);
echo 'presence-team.red (ann) -> ', $r->status, ' channel_data: ', json_decode($r->body, true)['channel_data'], "\n";
$data = json_decode($r->body, true);
echo 'presence signed: ', json_encode($data['auth'] === Broadcast::signature('123.456', 'presence-team.red', $data['channel_data'])), "\n";
show('presence-team.blue (ann)', channelAuth('presence-team.blue', $annToken));
show('private-nothing.1 (ann)', channelAuth('private-nothing.1', $annToken));
show('news (public)', channelAuth('news', $annToken));
show('bad socket id', channelAuth('private-tasks.1', $annToken, 'abc'));

echo "== model broadcasting\n";
Broadcast::fake();
$r = Site::request('POST', '/api/tasks', ['title' => 'Write docs'], ['Authorization' => "Bearer $annToken", 'X-Socket-ID' => '5.6']);
echo 'create -> ', $r->status, "\n";
recorded();
$r = channelAuth('private-App.Models.Task.1', $annToken);
echo 'private-App.Models.Task.1 (ann) -> ', $r->status, ' signed: ',
    json_encode(json_decode($r->body, true)['auth'] === Broadcast::signature('123.456', 'private-App.Models.Task.1')), "\n";
show('private-App.Models.Task.1 (bob)', channelAuth('private-App.Models.Task.1', $bobToken));
Broadcast::fake();
$task = Task::find(1);
$task->update(['done' => true]);
$task->delete();
recorded();

echo "== broadcast()->toOthers()\n";
Broadcast::fake();
$task = Task::create(['user_id' => 1, 'title' => 'Review']);
Broadcast::fake(); // without TaskCreated
$r = Site::request('POST', "/api/tasks/{$task->id}/assign", [], ['Authorization' => "Bearer $bobToken", 'X-Socket-ID' => '7.8']);
echo 'assign -> ', $r->status, "\n";
recorded();

echo "== events\n";
Broadcast::fake();
Event::listen(TaskAssigned::class, function (TaskAssigned $e) {
    echo "  listener: {$e->task->title} by {$e->by}\n";
});
event(new TaskAssigned($task, 'Cy'));
TaskAssigned::dispatch($task, 'Dee');
$quiet = Task::create(['user_id' => 2, 'title' => 'quiet']);
event(new TaskAssigned($quiet, 'Eve')); // broadcastWhen() false: listeners only
recorded();
echo 'TaskAssigned broadcasts: ', count(Broadcast::broadcasted('TaskAssigned')), "\n";

echo "== anonymous events\n";
Broadcast::fake();
Broadcast::on('news', 'private-staff')->as('Published')->with(['title' => 'Hello'])->send();
Broadcast::on($task)->as('Pinged')->send();
recorded();

echo "== Event::fake()\n";
Event::fake();
Broadcast::fake();
TaskAssigned::dispatch($task, 'Fay');
echo 'dispatched: ', count(Event::dispatched(TaskAssigned::class)), ', broadcast: ', count(Broadcast::broadcasted()), "\n";
