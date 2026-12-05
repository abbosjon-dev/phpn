{state $name = '', $email = '', $pass = '', $count = 0, $agree = false}

{scaffold}
    {appbar title="Desktop input"}
    {body gap=8}
        {input bind=$name hint="Name" enter={echo "name: $value\n"}}
        {input bind=$email hint="Email" enter={echo "email: $value\n"}}
        {input bind=$pass hint="Password" password enter={echo "password: $value\n"}}
        {button primary click={$count++; echo "add: $count\n"}}Add{/button}
        {checkbox bind=$agree label="Agree" change={echo 'agree: ' . ($value ? 'yes' : 'no') . "\n"}}
        {foreach range(1, 24) as $i}
            {text}Row {$i}{/text}
        {/foreach}
        {button click={echo 'clipboard: ' . __ui_clipboard_get() . "\n"}}Show clipboard{/button}
    {/body}
{/scaffold}
