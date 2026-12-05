<?php
// phpn test — server.php in-process: the HTTP API and the WebSocket message handler

use App\Controllers\ChatController;
use App\Models\Message;
use App\Models\Room;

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

test('WebSocket frames: stored and answered, bad frames get an error', function () {
    $r = ChatController::receive(json_encode(['type' => 'message', 'room' => 1, 'author' => 'Bo', 'text' => 'over ws']));
    expect($r['type'])->toBe('message');
    expect($r['message']['text'])->toBe('over ws');
    expect(Message::where('author', 'Bo')->count())->toBe(1);
    expect(ChatController::receive('not json')['type'])->toBe('error');
    expect(ChatController::receive('{"type": "message", "room": 42, "author": "Bo", "text": "x"}')['error'])->toBe('no such room');
    expect(ChatController::receive('{"type": "message", "room": 1, "author": "", "text": "x"}')['errors'])
        ->toBe(['author' => 'author is required']);
});

test('the home page lists the rooms', function () {
    expect(get('/')->body)->toContain('#general')->toContain('ws://this-host/chat');
});
