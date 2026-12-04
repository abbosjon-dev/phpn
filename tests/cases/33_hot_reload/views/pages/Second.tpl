{props $id}
{use Counter as $h}
{state $note = 'new'}
{scaffold}
    {appbar title="Second {$id}" back}
    {body}
        {button full click={$note = 'edited'}}Edit{/button}
        {button full click={echo "id=$id n={$h->n} history=" . implode('', $h->history) . " note=$note\n"}}Print{/button}
        {button full click={back()}}Back{/button}
    {/body}
{/scaffold}
