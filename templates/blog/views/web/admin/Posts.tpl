{extends "web/Layout"}

{block content}
  <h1>Posts</h1>
  <p><a class="button" href="/admin/posts/new">New post</a></p>
  <table>
    <tr><th>Title</th><th>Status</th><th>Tags</th><th>Comments</th><th></th></tr>
    {foreach $posts as $post}
      <tr>
        <td><a href="/admin/posts/{$post->id}/edit">{$post->title}</a></td>
        <td class="meta">{if $post->published}Published {$post->date()|date_format:'M j'}{else}Draft{/if}</td>
        <td>{foreach $post->tags as $tag}<span class="tag">{$tag->name}</span>{/foreach}</td>
        <td class="meta">{$post->comments_count}</td>
        <td>
          <form method="post" action="/admin/posts/{$post->id}/delete" onsubmit="return confirm('Delete this post?')">
            <button class="danger">Delete</button>
          </form>
        </td>
      </tr>
    {foreachelse}
      <tr><td colspan="5">No posts yet.</td></tr>
    {/foreach}
  </table>
{/block}
