{use Counter as $h}
{state $taps = 0}
{scaffold}
    {appbar title="Home"}
    {body}
        {button full click={$h->increment(); $taps++}}Increment{/button}
        {button full click={go('/second/7')}}Second{/button}
    {/body}
{/scaffold}
