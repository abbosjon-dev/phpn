<?php
// phpn test — the chat app's store logic, and the app started headlessly without a server

use App\Stores\ChatStore;

putenv('CHAT_SERVER=http://127.0.0.1:9');
putenv('CHAT_NAME=Ann');
file_put_contents('ui.txt', "wait 400\n");
putenv('PHPN_UI_SCRIPT=ui.txt');
require __DIR__ . '/../main.php';

test('without a server the app shows the rooms page and an error', function () {
    $chat = app()->store(ChatStore::class);
    expect(app()->path())->toBe('/');
    expect($chat->name)->toBe('Ann');
    expect($chat->connected())->toBeFalse();
    expect($chat->error)->toContain('Cannot reach the chat server');
});

test('messages are merged by id, without duplicates', function () {
    $a = [['id' => 1, 'text' => 'a'], ['id' => 3, 'text' => 'c']];
    $b = [['id' => 2, 'text' => 'b'], ['id' => 3, 'text' => 'c']];
    expect(array_column(ChatStore::merge($a, $b), 'id'))->toBe([1, 2, 3]);
});

test('live messages are added only to the open room', function () {
    $chat = app()->store(ChatStore::class);
    $chat->room = 2;
    $chat->receive(['id' => 5, 'room_id' => 2, 'author' => 'Bo', 'text' => 'hi', 'created_at' => 0]);
    $chat->receive(['id' => 6, 'room_id' => 3, 'author' => 'Bo', 'text' => 'elsewhere', 'created_at' => 0]);
    expect($chat->messages)->toHaveCount(1);
    expect($chat->newestFirst()[0]['text'])->toBe('hi');
});

test('who is online: member infos to sorted names', function () {
    expect(ChatStore::names([['name' => 'Bo'], ['name' => 'Ann']]))->toBe(['Ann', 'Bo']);
});
