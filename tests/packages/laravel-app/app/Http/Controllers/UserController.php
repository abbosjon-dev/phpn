<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Routing\Controller;

class UserController extends Controller
{
    /** a model returned from a route becomes JSON (hidden, casts, appends) */
    public function show(User $user)
    {
        return $user->load(['posts' => fn ($q) => $q->select('id', 'user_id', 'title', 'views')->orderBy('id')]);
    }

    /** the query builder: join, aggregates, group by */
    public function stats()
    {
        $rows = DB::table('posts')
            ->join('users', 'users.id', '=', 'posts.user_id')
            ->selectRaw('users.name as author, count(*) as posts, sum(posts.views) as views, max(posts.views) as best')
            ->groupBy('users.name')
            ->having('posts', '>', 0)
            ->orderByDesc('views')
            ->get();
        return [
            'authors' => $rows,
            'total_views' => (int)DB::table('posts')->sum('views'),
            'admins' => User::where('is_admin', true)->pluck('name'),
            'cities' => User::query()->whereIn('city', ['London', 'Wilmslow'])->orderBy('city')->pluck('city', 'name'),
            'exists' => DB::table('comments')->where('author', 'critic')->exists(),
        ];
    }
}
