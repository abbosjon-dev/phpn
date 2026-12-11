{props array $post}

{card gap=6 tap={go('/post/' . $post['slug'])}}
    {title size=18}{$post.title}{/title}
    {text size=12 muted}{$post.date|date:'long'}{/text}
    {text wrap}{$post.excerpt}{/text}
    {row gap=8}
        {foreach $post.tags as $tag}
            {text size=12 bold color=primary}#{$tag}{/text}
        {/foreach}
    {/row}
{/card}
