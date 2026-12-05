<?php

namespace App\Models;

use App\Observers\ArticleObserver;
use Phpn\Model;
use Phpn\ModelQuery;

class Article extends Model
{
    const SOFT_DELETES = true;
    const OBSERVERS = [ArticleObserver::class];

    public static array $log = [];

    public string $title = '';
    public string $slug = '';
    public bool $hidden = false;
    public string $status = 'draft';
    public int $views = 0;
    public ?int $created_at = null;
    public ?int $updated_at = null;
    public ?int $deleted_at = null;

    protected static function booted(): void
    {
        static::creating(function (Article $a) {
            $a->slug = strtolower(str_replace(' ', '-', $a->title));
            self::$log[] = "creating $a->title";
        });
        static::saving(function (Article $a) {
            if ($a->title === 'forbidden') {
                self::$log[] = 'saving cancelled';
                return false;
            }
            return true;
        });
        static::updating(fn (Article $a) => self::$log[] = "updating $a->title");
        static::deleting(function (Article $a) {
            if ($a->status === 'locked') {
                self::$log[] = "delete refused $a->title";
                return false;
            }
            return true;
        });
        static::addGlobalScope('visible', fn (ModelQuery $q) => $q->where('hidden', false));
    }

    public function scopeStatus(ModelQuery $q, string $status): void
    {
        $q->where('status', $status);
    }

    public function scopePopular(ModelQuery $q): ModelQuery
    {
        return $q->where('views', '>=', 10);
    }
}
