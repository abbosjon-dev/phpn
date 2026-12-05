{use TaskStore as $store}

{scaffold}
    {body}
        {foreach $store->tasks as $t}
            {TaskCard task=$t}
        {/foreach}
        {text}{$store->remaining()}{/text}
    {/body}
{/scaffold}
