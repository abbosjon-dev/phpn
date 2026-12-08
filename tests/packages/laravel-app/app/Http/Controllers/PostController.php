<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Models\User;
use App\Rules\Uppercase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\Factory as ValidationFactory;
use Illuminate\Validation\Rule;

class PostController implements HasMiddleware
{
    public function __construct(private ValidationFactory $validation)
    {
    }

    /** controller middleware (Laravel 11 style) */
    public static function middleware(): array
    {
        return [new Middleware('token:secret', except: ['index'])];
    }

    public function index(Request $request)
    {
        $posts = Post::query()
            ->published()
            ->with('user:id,name')
            ->withCount('comments')
            ->when($request->query('min_views'), fn ($q, $min) => $q->where('views', '>=', (int)$min))
            ->orderByDesc('views')
            ->limit($request->integer('limit', 10))
            ->get();
        return $posts->map(fn (Post $p) => [
            'id' => $p->id,
            'title' => $p->title,
            'author' => $p->user->name,
            'views' => $p->views,
            'comments' => $p->comments_count,
            'published' => $p->published_at->format('M j, Y'),
            'tags' => $p->meta->get('tags'),
            'excerpt' => $p->excerpt,
        ]);
    }

    public function store(Request $request, User $user): JsonResponse
    {
        $data = $this->validation->make($request->all(), [
            'title' => ['required', 'string', 'max:60', new Uppercase(), function (string $attribute, mixed $value, \Closure $fail) {
                if (str_contains(strtolower((string)$value), 'spam')) {
                    $fail("The {$attribute} looks like spam.");
                }
            }],
            'body' => 'required|string|min:5',
            'status' => ['required', Rule::in(['draft', 'published'])],
            'published_at' => [Rule::requiredIf($request->input('status') === 'published'), 'nullable', 'date'],
            'tags' => 'sometimes|array',
            'tags.*' => 'string|distinct',
        ], [
            'body.min' => 'Write at least :min characters.',
            'status.in' => 'Status must be draft or published.',
        ])->validate();

        $post = $user->posts()->create([
            'title' => $data['title'],
            'body' => $data['body'],
            'published_at' => $data['published_at'] ?? null,
            'meta' => ['tags' => $data['tags'] ?? []],
        ]);
        return new JsonResponse(['created' => $post->only(['id', 'title', 'user_id']), 'author' => $user->name, 'posts' => $user->posts()->count()], 201);
    }

    public function update(Request $request, Post $post)
    {
        $post->increment('views', 5);
        $post->fill($request->only('title'))->save();
        return $post->fresh()->only(['id', 'title', 'views']);
    }

    public function destroy(Post $post): Response
    {
        $post->comments()->delete();
        $post->delete();
        return new Response('', 204);
    }
}
