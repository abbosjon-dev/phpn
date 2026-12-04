{props int $id}
{use GalleryStore as $store}

{$it = $store->find($id)}
{scaffold}
    {Bar title=t('lists.item') back}
    {body}
        {if $it}
            {card gap=12}
                {row gap=12}
                    {column width=56 height=56 radius=28 bg=$it['color']}{/column}
                    {column gap=2 grow}
                        {title size=20}{$it['name']}{/title}
                        {text muted size=13}id {$it['id']}{/text}
                    {/column}
                {/row}
                {divider}
                {toggle label=t('lists.favorite') value=$it['fav'] change={$store->toggle($id)}}
            {/card}
            {button full icon=back click={back()}}{'lists.back'|t}{/button}
        {else}
            {empty_state icon=info title="#{$id}"}
        {/if}
    {/body}
    {TabBar}
{/scaffold}
