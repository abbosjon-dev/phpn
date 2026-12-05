{extends "web/Layout"}

{block content}
  {if $heading}<h1>{$heading}</h1>{/if}
  {foreach $posts->data as $post}
    <article>
      <h2><a href="/posts/{$post->slug}">{$post->title}</a></h2>
      <div class="meta">{$post->date()|date_format:'M j, Y'}
        {foreach $post->tags as $tag} <a class="tag" href="/tags/{$tag->slug}">#{$tag->name}</a>{/foreach}
      </div>
      <p>{$post->excerpt()}</p>
      <a href="/posts/{$post->slug}">Read more →</a>
    </article>
  {foreachelse}
    <p>No posts yet. Write the first one in the <a href="/admin">admin area</a>.</p>
  {/foreach}
  <nav class="pager">
    {if $posts->page > 1}<a href="{$base}?page={$posts->page - 1}">← Newer</a>{else}<span></span>{/if}
    <span class="meta">Page {$posts->page} of {$posts->lastPage}</span>
    {if $posts->hasMore()}<a href="{$base}?page={$posts->page + 1}">Older →</a>{else}<span></span>{/if}
  </nav>
{/block}
