<?php
// phpn test — server.php in-process: the HTTP API, broadcasting (Broadcast::fake()) and channel authorization

use App\Models\Message;
use App\Models\Room;
use Phpn\Broadcast;

require __DIR__ . '/../server.php';

test('creates rooms; names are validated and unique', function () {
    expect(post('/api/rooms', ['name' => 'general']))->toHaveStatus(201)->toHaveJson(['id' => 1, 'name' => 'general']);
    expect(post('/api/rooms', ['name' => 'general']))->toHaveStatus(422)->toHaveJson(['errors' => ['name' => 'this room already exists']]);
    expect(post('/api/rooms', ['name' => 'x']))->toHaveStatus(422);
    expect(post('/api/rooms', ['name' => 'no/slashes']))->toHaveStatus(422);
    post('/api/rooms', ['name' => 'abc']);
    expect(get('/api/rooms'))->toHaveJson([['name' => 'abc'], ['name' => 'general']]);
});

test('posts and lists messages', function () {
    expect(post('/api/rooms/1/messages', ['author' => 'Ann', 'text' => ' Hi all ']))
        ->toHaveStatus(201)->toHaveJson(['room_id' => 1, 'author' => 'Ann', 'text' => 'Hi all']);
    expect(post('/api/rooms/1/messages', ['author' => 'Ann', 'text' => '']))
        ->toHaveStatus(422)->toHaveJson(['errors' => ['text' => 'text is required']]);
    expect(post('/api/rooms/99/messages', ['author' => 'Ann', 'text' => 'x']))->toHaveStatus(404);
    expect(get('/api/rooms/1/messages'))->toHaveJson([['author' => 'Ann', 'text' => 'Hi all']]);
});

test('the newest 50 messages, oldest first; "after" returns only newer ones', function () {
    $room = Room::create(['name' => 'busy']);
    fake()->seed(3);
    Message::factory()->count(60)->create(['room_id' => $room->id]);
    $list = json_decode(get("/api/rooms/{$room->id}/messages")->body, true);
    expect($list)->toHaveCount(50);
    expect($list[0]['id'] < $list[49]['id'])->toBeTrue();
    $after = json_decode(get("/api/rooms/{$room->id}/messages?after={$list[47]['id']}")->body, true);
    expect($after)->toHaveCount(2);
});

test('new messages and rooms are broadcast; the sender is left out (toOthers)', function () {
    Broadcast::fake();
    post('/api/rooms', ['name' => 'live']);
    expect(post('/api/rooms/1/messages', ['author' => 'Ann', 'text' => 'hello'], ['X-Socket-ID' => '12.34']))->toHaveStatus(201);
    $sent = Broadcast::broadcasted();
    expect(array_column($sent, 'event'))->toBe(['App\\Events\\RoomCreated', 'App\\Events\\MessageSent']);
    expect($sent[0]['channels'])->toBe(['rooms']);
    expect($sent[1]['channels'])->toBe(['presence-chat.1']);
    expect($sent[1]['data']['message']['text'])->toBe('hello');
    expect($sent[1]['except'])->toBe('12.34');
});

test("anyone may join a room's presence channel under their name", function () {
    post('/api/rooms', ['name' => 'general']);
    $r = post('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => 'presence-chat.1', 'name' => 'Ann']);
    expect($r)->toHaveStatus(200);
    expect(json_decode(json_decode($r->body, true)['channel_data'], true))->toBe(['user_id' => '1.2', 'user_info' => ['name' => 'Ann']]);
    expect(post('/broadcasting/auth', ['socket_id' => '1.2', 'channel_name' => 'presence-chat.99']))->toHaveStatus(403);
});

test('the home page lists the rooms', function () {
    expect(get('/')->body)->toContain('#general')->toContain('/broadcasting/echo.js');
});
