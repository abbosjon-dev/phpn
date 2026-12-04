{use GalleryStore as $store}
{state $progress = 0.62}

{scaffold}
    {Bar title=t('basics.title')}
    {body}
        {Section title=t('basics.text')}
            {title}Widget gallery{/title}
            {title size=18}{'basics.title'|t} · 18 px{/title}
            {text}{'basics.regular'|t}{/text}
            {row gap=14}
                {text bold}{'basics.bold'|t}{/text}
                {text muted}{'basics.muted'|t}{/text}
                {text strike}{'basics.strike'|t}{/text}
            {/row}
            {row gap=14}
                {text color=primary bold}primary{/text}
                {text color=success bold}success{/text}
                {text color=danger bold}danger{/text}
                {text color="#D97706" bold}#D97706{/text}
            {/row}
            {text wrap muted}{'basics.wrap'|t}{/text}
        {/Section}

        {Section title=t('basics.buttons')}
            {row gap=8}
                {button primary click={pressed('primary')}}{'basics.primary'|t}{/button}
                {button click={pressed('default')}}{'basics.default'|t}{/button}
                {button ghost click={pressed('ghost')}}{'basics.ghost'|t}{/button}
            {/row}
            {row gap=8}
                {button danger icon=trash click={pressed('danger')}}{'basics.delete'|t}{/button}
                {button small icon=plus click={pressed('small')}}{'basics.small'|t}{/button}
                {button disabled click={pressed('disabled')}}{'basics.disabled'|t}{/button}
            {/row}
            {button primary full icon=check click={pressed('full')}}{'basics.full'|t}{/button}
            {row gap=8}
                {icon_button icon=heart primary click={pressed('heart')}}
                {icon_button icon=star click={pressed('star')}}
                {icon_button icon=settings ghost click={pressed('settings')}}
                {icon_button icon=search ghost click={pressed('search')}}
            {/row}
        {/Section}

        {Section title=t('basics.icons')}
            {grid min=72 gap=6}
                {foreach icons() as $name}
                    {column gap=4 align=center pad=6 radius=10 bg=bg}
                        {icon name=$name size=22 color=primary}
                        {text size=10 muted}{$name}{/text}
                    {/column}
                {/foreach}
            {/grid}
        {/Section}

        {Section title=t('basics.status')}
            {progress value=$progress}
            {row gap=8}
                {button small icon=chevron-left click={$progress = max(0, $progress - 0.1)}}−10%{/button}
                {text bold}{$progress|percent}{/text}
                {button small icon=chevron-right click={$progress = min(1, $progress + 0.1)}}+10%{/button}
                {spacer}
                {spinner size=24}
            {/row}
        {/Section}

        {Section title=t('basics.images')}
            {image src="assets/mountains.jpg" height=150 radius=12}
            {grid cols=2 gap=10}
                {image_card t('basics.photo') src="assets/sunset.jpg" subtitle="sunset.jpg" badge=t('basics.new') tap={pressed('sunset')}}
                {image_card t('basics.photo') src="assets/ocean.jpg" subtitle="ocean.jpg" tap={pressed('ocean')}}
                {image_card "Forest" src="assets/forest.jpg" subtitle="forest.jpg" tap={pressed('forest')}}
                {image_card "Placeholder" subtitle="no src" tap={pressed('placeholder')}}
            {/grid}
        {/Section}

        {Section title=t('basics.empty')}
            {empty_state icon=star title=t('basics.empty_title') text=t('basics.empty_text')}
        {/Section}

        {Section title=t('basics.look')}
            {toggle label=t('basics.dark') bind=$app->dark}
            {divider}
            {text size=13 muted bold}{'basics.language'|t}{/text}
            {segmented bind=$app->locale options=['en' => 'English', 'uz' => "O'zbekcha"]}
        {/Section}
    {/body}
    {TabBar}
{/scaffold}

{script}
function icons(): array
{
    return ['plus', 'close', 'check', 'back', 'chevron-left', 'chevron-right', 'chevron-up', 'chevron-down', 'menu',
        'search', 'trash', 'settings', 'edit', 'moon', 'sun', 'user', 'list', 'info', 'home', 'calendar', 'grid', 'star',
        'heart', 'more'];
}

function pressed(string $name): void
{
    $store->event("pressed: $name");
    toast(t('basics.pressed', name: $name));
}
{/script}
