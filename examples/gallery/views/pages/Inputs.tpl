{use GalleryStore as $store}
{state $name = '', $password = '', $agree = true, $notify = false, $wifi = true, $size = 'm', $fruit = 'mango'}
{state $volume = 40, $brightness = 0.7, $due = ''}
{state $f = form(name: 'required|min:2', email: 'required|email')}

{scaffold}
    {Bar title=t('inputs.title')}
    {body}
        {Section title=t('inputs.text')}
            {input bind=$name label=t('inputs.name') hint=t('inputs.name_hint') full}
            {input bind=$password label=t('inputs.password') password full}
            {if $name}
                {text color=primary bold}{t('inputs.hello', name: $name)}{/text}
            {/if}
        {/Section}

        {Section title=t('inputs.choice')}
            {checkbox bind=$agree label=t('inputs.agree') change={log('agree', $value)}}
            {toggle bind=$notify label=t('inputs.notify') change={log('notify', $value)}}
            {toggle bind=$wifi label=t('inputs.wifi') disabled}
            {segmented bind=$size options=['s' => t('inputs.s'), 'm' => t('inputs.m'), 'l' => t('inputs.l'), 'xl' => t('inputs.xl')] change={log('size', $value)}}
            {dropdown bind=$fruit label=t('inputs.fruit') hint=t('inputs.fruit_hint') options=['apple' => 'Apple', 'mango' => 'Mango', 'kiwi' => 'Kiwi', 'pear' => 'Pear'] change={log('fruit', $value)}}
        {/Section}

        {Section title=t('inputs.sliders')}
            {slider bind=$volume min=0 max=100 step=5 label=t('inputs.volume') change={log('volume', $value)}}
            {slider bind=$brightness label=t('inputs.brightness')}
            {progress value=$brightness}
        {/Section}

        {Section title=t('inputs.date')}
            {date_picker bind=$due label=t('inputs.due') hint=t('inputs.optional') min=today clearable change={log('due', $value)}}
        {/Section}

        {Section title=t('inputs.form')}
            {input form=$f name=name label=t('inputs.name') full}
            {input form=$f name=email label=t('inputs.email') hint="name@example.com" full}
            {button primary full icon=check click={$f->submit(signUp)}}{'inputs.submit'|t}{/button}
        {/Section}
    {/body}
    {TabBar}
{/scaffold}

{script}
function log(string $what, mixed $value): void
{
    $store->event("$what: " . json_encode($value));
}

function signUp(array $data): void
{
    $store->event('signed up: ' . json_encode($data));
    toast(t('inputs.signed', email: $data['email']));
}
{/script}
