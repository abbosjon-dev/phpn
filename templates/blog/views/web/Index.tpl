{extends "web/Layout"}

{block content}
  {if $heading}<h1>{$heading}</h1>{/if}
  {foreach $posts as $post}
    <article>
      <h2><a href="/posts/{$post->slug}">{$post->title}</a></h2>
      <div class="meta">{$post->date()|date_format:'M j, Y'} · {$post->comments_count|plural:'comment':'comments'}
        {foreach $post->tags as $tag} <a class="tag" href="/tags/{$tag->slug}">#{$tag->name}</a>{/foreach}
      </div>
      <p>{$post->excerpt()}</p>
      <a href="/posts/{$post->slug}">Read more →</a>
    </article>
  {foreachelse}
    <p>No posts yet. Write the first one in the <a href="/admin">admin area</a>.</p>
  {/foreach}
  <div class="pager">
    {$posts->links('← Newer', 'Older →') nofilter}
    <span class="meta">Page {$posts->page} of {$posts->lastPage}</span>
  </div>
{/block}
