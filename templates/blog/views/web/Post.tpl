{extends "web/Layout"}

{block content}
  <article>
    <h1>{$post->title}</h1>
    <div class="meta">{$post->date()|date_format:'M j, Y'}
      {foreach $post->tags as $tag} <a class="tag" href="/tags/{$tag->slug}">#{$tag->name}</a>{/foreach}
    </div>
    {$post->html() nofilter}
  </article>

  <section id="comments">
    <h2>{$comments|count|plural:'comment':'comments'}</h2>
    {foreach $comments as $c}
      <div class="comment">
        <strong>{$c->author}</strong> <span class="meta">· {$c->created_at|ago}</span>
        <div>{$c->body|nl2br nofilter}</div>
      </div>
    {/foreach}
    <h3>Leave a comment</h3>
    <form method="post" action="/posts/{$post->slug}/comments">
      <input type="text" name="author" placeholder="Your name" value="{$old.author}">
      {if $errors.author}<div class="error">{$errors.author}</div>{/if}
      <textarea name="body" placeholder="Your comment">{$old.body}</textarea>
      {if $errors.body}<div class="error">{$errors.body}</div>{/if}
      <button>Post comment</button>
    </form>
  </section>
{/block}
