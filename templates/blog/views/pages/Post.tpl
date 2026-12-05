{props string $slug}
{use BlogStore as $blog}
{state $f = form(author: 'required|max:80', body: 'required|min:2|max:2000')}

{$post = $blog->post($slug)}
{scaffold}
    {appbar title="Post" back}
    {body gap=12}
        {if $post}
            {title size=24}{$post.title}{/title}
            {row gap=8}
                {text size=13 muted}{$post.date|date:'long'}{/text}
                {foreach $post.tags as $tag}
                    {text size=13 bold color=primary}#{$tag}{/text}
                {/foreach}
            {/row}
            {Prose blocks=Markdown::blocks($post['body'])}
            {divider}
            {text bold}{count($post['comments'])|plural:'comment':'comments'}{/text}
            {foreach $post.comments as $c}
                {card gap=4}
                    {text bold size=14}{$c.author}{/text}
                    {text wrap}{$c.body}{/text}
                {/card}
            {/foreach}
            {input form=$f name=author label="Your name" full}
            {input form=$f name=body label="Comment" full}
            {button primary full icon=check click={$f->submit(send)}}Post comment{/button}
        {elseif $blog->error}
            {empty_state icon=info title="Could not load the post" subtitle=$blog->error}
        {else}
            {center}{spinner}{/center}
        {/if}
    {/body}
{/scaffold}

{script}
function send(array $data): bool
{
    $blog->comment($slug, $data, $f);
    return false; // the store resets the form once the server accepted the comment
}
{/script}
