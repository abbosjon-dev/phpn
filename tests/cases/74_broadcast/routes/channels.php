<?php
// who may subscribe: private-orders.{id} — the order's owner (orders 1..9 belong to user 1, the rest to user 2);
// presence-room.{id} — any signed-in user, with their name as member info; presence-lobby — guests too

use App\Models\User;
use Phpn\Broadcast;

Broadcast::channel('orders.{id}', fn (User $user, $id) => ((int)$id < 10 ? 1 : 2) === $user->id);
Broadcast::channel('room.{id}', fn (User $user, $id) => ['id' => $user->id, 'name' => $user->name]);
Broadcast::channel('lobby', fn (?User $user) => ['name' => $user?->name ?? 'guest'], guests: true);
