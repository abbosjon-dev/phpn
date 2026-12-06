{state $plan = 'team'}

{* styles.php: selectors with states (:hover, :pressed, :selected), @dark, breakpoints (@md) and utility classes;
   inline attributes still win. See docs/ui/styles.md. *}
{scaffold}
    {Bar title=t('styles.title') back}
    {body}
        {Section title=t('styles.states')}
            {text class="hint"}{'styles.states_help'|t}{/text}
            {row class="choices"}
                {foreach ['solo' => 'user', 'team' => 'grid', 'company' => 'home'] as $k => $ic}
                    {card class="choice" selected=($plan === $k) tap={$plan = $k}}
                        {icon name=$ic size=20}
                        {text}{t("styles.$k")}{/text}
                    {/card}
                {/foreach}
            {/row}
            {row gap=8}
                {button class="pill" icon=check}{'styles.continue'|t}{/button}
                {button class="pill" disabled}{'styles.disabled'|t}{/button}
            {/row}
        {/Section}

        {Section title=t('styles.responsive')}
            {text class="hint md:hidden"}{'styles.phone'|t}{/text}
            {text class="hint hidden md:flex"}{'styles.wide'|t}{/text}
            {row class="stats"}
                {card class="stat"}{text class="stat-value"}128{/text}{text class="stat-label"}{'styles.tasks'|t}{/text}{/card}
                {card class="stat"}{text class="stat-value"}24{/text}{text class="stat-label"}{'styles.projects'|t}{/text}{/card}
                {card class="stat"}{text class="stat-value"}9{/text}{text class="stat-label"}{'styles.people'|t}{/text}{/card}
            {/row}
        {/Section}

        {Section title=t('styles.utilities')}
            {row class="gap-2"}
                {text class="px-3 py-1 rounded-full bg-primary-soft text-primary text-xs font-bold"}{'styles.new'|t}{/text}
                {text class="px-3 py-1 rounded-full bg-danger-soft text-danger text-xs font-bold"}{'styles.late'|t}{/text}
                {text class="px-3 py-1 rounded-full border text-muted text-xs"}{'styles.draft'|t}{/text}
            {/row}
            {column class="banner"}
                {title}{'styles.banner'|t}{/title}
                {text class="opacity-80" wrap}{'styles.banner_text'|t}{/text}
            {/column}
            {text class="hint"}{'styles.inline'|t}{/text}
        {/Section}
    {/body}
{/scaffold}
