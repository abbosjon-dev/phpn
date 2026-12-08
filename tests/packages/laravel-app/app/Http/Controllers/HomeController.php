<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Models\User;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class HomeController extends Controller
{
    public function __construct(private ViewFactory $views)
    {
    }

    public function index(Request $request)
    {
        $users = User::withCount('posts')->withSum('posts', 'views')->orderBy('name')->get();
        $latest = Post::published()->with('user')->latest('published_at')->take(3)->get();
        return $this->views->make('home', [
            'title' => 'Authors',
            'users' => $users,
            'latest' => $latest,
            'flash' => $request->query('flash'),
        ]);
    }

    public function post(Post $post)
    {
        $post->load(['user', 'comments' => fn ($q) => $q->orderBy('author')]);
        return $this->views->make('posts.show', ['post' => $post]);
    }
}
