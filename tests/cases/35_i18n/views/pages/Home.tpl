{scaffold}
    {appbar title=t('menu.home')}
    {body}
        {segmented bind=$app->locale options=['uz' => "O'zbek", 'en' => 'English', 'ru' => 'Русский']}
        {text}{t('hello', name: 'Ali')}{/text}
        {button full click=report}{'menu.settings'|t}{/button}
    {/body}
{/scaffold}
{script}
function report(): void
{
    $l = locale();
    echo "[$l] " . t('menu.home') . ' | ' . t('hello', name: 'Ali') . ' | ' . t('menu.settings');
    foreach ([1, 3, 5, 21] as $n) {
        echo ' | ' . t('task_count', n: $n);
    }
    echo ' | ' . __tpl_m_date('2026-12-03', 'long') . ' | ' . __tpl_m_date('2026-12-03 14:30', 'short_time');
    echo ' | ' . __tpl_m_number(1234567.891, 2) . "\n";
}
{/script}
