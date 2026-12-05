<?php

namespace App\Models;

use Phpn\Model;

class Order extends Model
{
    const TIMESTAMPS = false;
    const CASTS = [
        'total' => 'decimal:2',
        'paid' => 'bool',
        'meta' => 'array',
        'qty' => 'int',
        'placed_at' => 'datetime',
        'shipped_on' => 'date',
        'seen' => 'timestamp',
    ];

    public int $member_id = 0;
    public mixed $total = '0.00';
    public mixed $paid = false;
    public mixed $meta = null;
    public mixed $qty = 0;
    public mixed $placed_at = null;
    public mixed $shipped_on = null;
    public mixed $seen = null;
}
