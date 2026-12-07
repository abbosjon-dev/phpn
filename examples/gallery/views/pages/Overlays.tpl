{use GalleryStore as $store}
{state $confirm = false, $short = false, $long = false, $rows = false, $pick = false, $day = '', $tab = 0}

{scaffold}
    {Bar title=t('overlays.title')}
    {body}
        {Section title=t('overlays.dialog')}
            {button full icon=trash click={$confirm = true}}{'overlays.open_dialog'|t}{/button}
        {/Section}

        {Section title=t('overlays.sheets')}
            {button full click={$short = true}}{'overlays.short'|t}{/button}
            {button full click={$long = true}}{'overlays.long'|t}{/button}
            {button full click={$rows = true}}{'overlays.list'|t}{/button}
            {button full icon=calendar click={$pick = true}}{dayLabel()}{/button}
        {/Section}

        {Section title=t('overlays.toast')}
            {button primary full click={toast(t('overlays.toast_text'))}}{'overlays.show_toast'|t}{/button}
        {/Section}

        {Section title=t('overlays.tabs')}
            {tabs bind=$tab height=260}
                {tab text=t('overlays.about') icon=info}
                    {text wrap}{'overlays.about_text'|t}{/text}
                    {image src="assets/ocean.jpg" height=120 radius=10}
                {/tab}
                {tab text=t('overlays.news') badge=20}
                    {foreach range(1, 20) as $n}
                        {text}{t('overlays.news_line', n: $n)}{/text}
                    {/foreach}
                {/tab}
                {tab text=t('overlays.more')}
                    {text muted wrap}{'overlays.more_text'|t}{/text}
                    {button full icon=edit click={go('/overlays/text')}}{'text.open'|t}{/button}
                    {button full icon=list click={go('/overlays/reorder')}}{'reorder.open'|t}{/button}
                    {button full icon=forward click={go('/overlays/rtl')}}{'rtl.open'|t}{/button}
                    {button full icon=star click={go('/overlays/styles')}}{'styles.open'|t}{/button}
                    {button full icon=globe click={go('/overlays/native')}}{'native.open'|t}{/button}
                {/tab}
            {/tabs}
        {/Section}
    {/body}
    {TabBar}

    {dialog bind=$confirm title=t('overlays.confirm')}
        {text muted}{'overlays.confirm_text'|t}{/text}
        {row gap=8}
            {spacer}
            {button ghost click={$confirm = false}}{'overlays.cancel'|t}{/button}
            {button danger click={$confirm = false; toast(t('overlays.deleted'))}}{'basics.delete'|t}{/button}
        {/row}
    {/dialog}

    {sheet bind=$short title=t('overlays.sort') close={$store->event('sheet: dismissed')}}
        {button full click={sortBy('by_name')}}{'overlays.by_name'|t}{/button}
        {button full click={sortBy('by_date')}}{'overlays.by_date'|t}{/button}
    {/sheet}

    {* taller than the screen: scrolls inside, drag down from the top closes it *}
    {sheet bind=$long title=t('overlays.terms') close={$store->event('terms: closed')}}
        {foreach range(1, 16) as $n}
            {text wrap}{t('overlays.terms_line', n: $n)}{/text}
        {/foreach}
        {button primary full click={$long = false}}{'overlays.done'|t}{/button}
    {/sheet}

    {* a virtual list fills the sheet: only the visible rows are built *}
    {sheet bind=$rows title=t('overlays.list') height=0.7}
        {list range(1, 500) as $n gap=0 row_height=44}
            {row gap=10}
                {icon name=list size=18 muted}
                {text}{t('overlays.row', n: $n)}{/text}
            {/row}
        {/list}
    {/sheet}

    {sheet bind=$pick title=t('overlays.pick')}
        {date_picker inline bind=$day}
        {button primary full icon=check click={$pick = false}}{'overlays.done'|t}{/button}
    {/sheet}
{/scaffold}

{script}
function dayLabel(): string
{
    return $day ? \Phpn\I18n::date((int)strtotime($day), 'long') : t('overlays.pick');
}

function sortBy(string $by): void
{
    $short = false;
    $store->event("sort: $by");
    toast(t('overlays.sorted', by: t("overlays.$by")));
}
{/script}
