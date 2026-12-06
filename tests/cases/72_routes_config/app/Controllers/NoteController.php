<?php

namespace App\Controllers;

/** an in-memory resource controller (no create/edit: apiResource only adds the JSON routes anyway) */
class NoteController
{
    /** @var array<int, string> */
    private static array $notes = [1 => 'first'];

    public function index(): array
    {
        return self::$notes;
    }

    public function store(string $text = ''): array
    {
        $id = count(self::$notes) + 1;
        self::$notes[$id] = $text;
        return ['id' => $id, 'url' => route('notes.show', ['note' => $id])];
    }

    public function show(int $note): ?array
    {
        return isset(self::$notes[$note]) ? ['id' => $note, 'text' => self::$notes[$note]] : null;
    }

    public function update(int $note, string $text = ''): array
    {
        self::$notes[$note] = $text;
        return ['id' => $note, 'text' => $text];
    }

    public function destroy(int $note): bool
    {
        unset(self::$notes[$note]);
        return true;
    }
}
