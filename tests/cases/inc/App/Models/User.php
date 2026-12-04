<?php
declare(strict_types=1);

namespace App\Models;

use App\Contracts\HasName;
use InvalidArgumentException;

require_once __DIR__ . '/../Contracts.php';

class User implements HasName
{
    private static int $count = 0;

    public function __construct(private string $name, public readonly string $role = Role::Guest)
    {
        if ($name === '') {
            throw new InvalidArgumentException('Empty name');
        }
        self::$count++;
    }

    public function name(): string { return $this->name; }
    public static function count(): int { return static::$count; }
}

final class Role
{
    public const Guest = 'guest';
    public const Admin = 'admin';
}

function helper(): string { return __FUNCTION__ . ' @ ' . __NAMESPACE__; }
const VERSION = '1.0';
