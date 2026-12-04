{use GalleryStore as $store}
{state $view = 'list'}

{scaffold}
    {Bar title=t('lists.title')}
    {body}
        {segmented bind=$store->filter options=['all' => t('lists.all'), 'fav' => t('lists.fav')]}
        {row}
            {text muted size=13}{t('lists.count', n: count($store->visible()))}{/text}
            {spacer}
            {icon_button icon=($view == 'list' ? 'grid' : 'list') ghost size=32 click={$view = $view == 'list' ? 'grid' : 'list'}}
        {/row}
        {if $view == 'list'}
            {* virtual list: 1000 rows, only the visible ones are built; pull down to refresh, swipe a row left to delete *}
            {list $store->visible() as $it gap=8 animate refresh=refresh}
                {card row gap=12 pad=12 tap={go("/lists/{$it['id']}")} swipe={remove($it)} swipe_label=t('basics.delete')}
                    {column width=36 height=36 radius=18 bg=$it['color']}{/column}
                    {column grow gap=2}
                        {text bold}{$it['name']}{/text}
                        {text size=12 muted}{'lists.hint'|t}{/text}
                    {/column}
                    {icon_button icon=star ghost=(!$it['fav']) primary=$it['fav'] size=34 click={$store->toggle($it['id'])}}
                {/card}
            {empty}
                {empty_state icon=star title=t('lists.empty') text=t('lists.empty_text')}
            {/list}
        {else}
            {grid min=150 gap=10}
                {foreach array_slice($store->visible(), 0, 12) as $it}
                    {image_card $it['name'] color=$it['color'] subtitle=($it['fav'] ? '★' : '') ratio=0.5 tap={go("/lists/{$it['id']}")}}
                {/foreach}
            {/grid}
        {/if}
    {/body}
    {TabBar}
{/scaffold}

{script}
function refresh(): void
{
    toast(t('lists.refreshed', n: $store->refresh()));
}

function remove(array $it): void
{
    $store->remove($it['id']);
    $store->event("removed: {$it['name']}");
    toast(t('lists.removed', name: $it['name']));
}
{/script}
