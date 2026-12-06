<?php

namespace App\Models;

use App\Support\Markdown;
use Phpn\Model;
use Phpn\ModelQuery;

/** A blog post: markdown body, tags (post_tag), comments; drafts (published = false) are only seen in /admin */
class Post extends Model
{
    const RULES = ['title' => 'required|string|max:200', 'body' => 'required|string', 'slug' => 'required|max:220'];
    const FILLABLE = ['title', 'body', 'published'];
    const PER_PAGE = 5;

    public string $title = '';
    public string $slug = '';
    public string $body = '';
    public bool $published = false;
    public ?int $published_at = null;
    public ?int $created_at = null;
    public ?int $updated_at = null;

    public function tags(): ModelQuery
    {
        return $this->belongsToMany(Tag::class)->orderBy('name');
    }

    public function comments(): ModelQuery
    {
        return $this->hasMany(Comment::class)->oldest();
    }

    /** local scope — published posts, newest first: Post::live(), $tag->posts()->live() */
    public function scopeLive(ModelQuery $q): void
    {
        $q->where('published', true)->latest('published_at');
    }

    /** a published post by its slug, or null */
    public static function bySlug(string $slug): ?Post
    {
        return Post::where('slug', $slug)->where('published', true)->with('tags')->first();
    }

    public function html(): string
    {
        return Markdown::toHtml($this->body);
    }

    public function excerpt(int $max = 160): string
    {
        return Markdown::excerpt($this->body, $max);
    }

    /** the date shown with the post (unix seconds) */
    public function date(): int
    {
        return $this->published_at ?? $this->created_at ?? 0;
    }

    /** "Hello, World!" -> "hello-world"; "-2", "-3" … when another post has it */
    public static function uniqueSlug(string $title, int $exceptId = 0): string
    {
        $base = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');
        $base = $base !== '' ? substr($base, 0, 200) : 'post';
        $slug = $base;
        for ($n = 2; Post::where('slug', $slug)->where('id', '!=', $exceptId)->exists(); $n++) {
            $slug = "$base-$n";
        }
        return $slug;
    }

    /** "php, Native apps" -> tags php and native-apps (created when missing), linked to this post */
    public function syncTags(string $list): void
    {
        $ids = [];
        foreach (explode(',', $list) as $name) {
            $name = trim($name);
            if ($name !== '') {
                $ids[] = Tag::named($name)->id;
            }
        }
        $this->tags()->sync(array_values(array_unique($ids)));
    }

    /** the tag names as the admin form shows them: "native, php" */
    public function tagList(): string
    {
        return $this->tags()->get()->pluck('name')->implode(', ');
    }

    /** JSON for lists (/api/posts): no body */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'excerpt' => $this->excerpt(),
            'date' => $this->date(),
            'tags' => $this->tags->pluck('name')->all(),
            // withCount('comments') loaded it for a whole page at once; otherwise one COUNT query
            'commentCount' => $this->relationLoaded('comments_count') ? $this->comments_count : $this->comments()->count(),
        ];
    }
}
