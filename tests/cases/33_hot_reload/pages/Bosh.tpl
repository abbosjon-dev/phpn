{use Hisob as $h}
{state $sana = 0}
{scaffold}
    {appbar title="Bosh"}
    {body}
        {button full click={$h->oshir(); $sana++}}Oshir{/button}
        {button full click={go('/ikki/7')}}Ikki{/button}
    {/body}
{/scaffold}
