{extends "web/Layout"}

{block content}
  <h1>{if $post->id}Edit post{else}New post{/if}</h1>
  <form method="post" action="{$action}">
    <label>Title <input type="text" name="title" value="{$old.title}"></label>
    {if $errors.title}<div class="error">{$errors.title}</div>{/if}
    <label>Body (Markdown) <textarea name="body" rows="16">{$old.body}</textarea></label>
    {if $errors.body}<div class="error">{$errors.body}</div>{/if}
    <label>Tags (comma separated) <input type="text" name="tags" value="{$old.tags}"></label>
    <label><input type="checkbox" name="published" value="1"{if $old.published} checked{/if}> Published</label>
    <button>Save</button>
  </form>
  {if $post->id && $post->published}<p><a href="/posts/{$post->slug}">View the post →</a></p>{/if}
{/block}
