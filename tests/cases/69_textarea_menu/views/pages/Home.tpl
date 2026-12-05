{state $f = form(notes: 'required|min:5|max:120'), $note = '', $name = '', $sent = 0}

{scaffold}
    {appbar title="Text area"}
    {body gap=8}
        {textarea form=$f name=notes label="Notes" rows=2 max_rows=4 maxlength=120 hint="Write something" submit={$f->submit(save)}}
        {input bind=$name hint="Name" enter={echo "name: " . json_encode($value) . "\n"}}
        {text tap={echo "row tapped\n"}}
            Right-click me
            {menu}
                {item icon="copy" tap={echo "menu: copy row\n"}}Copy row{/item}
                {item icon="trash" tap={echo "menu: delete row\n"}}Delete row{/item}
                {item disabled tap={echo "never\n"}}Archived{/item}
            {/menu}
        {/text}
        {textarea bind=$note rows=3 maxlength=40 hint="Plain" change={echo 'note: ' . json_encode($value) . "\n"}}
        {button click={echo 'clipboard: ' . json_encode(__ui_clipboard_get()) . "\n"}}Show clipboard{/button}
        {button click={echo 'errors: ' . json_encode($f->error('notes')) . "\n"}}Show error{/button}
    {/body}
{/scaffold}

{script}
function save(array $d): void
{
    echo 'saved: ' . json_encode($d['notes']) . "\n";
}
{/script}
