<?php

namespace App\Observers;

use App\Models\Article;

class ArticleObserver
{
    public function created(Article $a): void
    {
        Article::$log[] = "observer created #$a->id $a->slug";
    }

    public function updated(Article $a): void
    {
        Article::$log[] = "observer updated #$a->id";
    }

    public function deleted(Article $a): void
    {
        Article::$log[] = "observer deleted #$a->id";
    }

    public function restored(Article $a): void
    {
        Article::$log[] = "observer restored #$a->id";
    }
}
