{props $id}
{use Hisob as $h}
{state $izoh = 'yangi'}
{scaffold}
    {appbar title="Ikki {$id}" back}
    {body}
        {button full click={$izoh = 'tahrirlangan'}}Tahrir{/button}
        {button full click={echo "id=$id n={$h->n} tarix=" . implode('', $h->tarix) . " izoh=$izoh\n"}}Chop{/button}
        {button full click={back()}}Orqaga{/button}
    {/body}
{/scaffold}
