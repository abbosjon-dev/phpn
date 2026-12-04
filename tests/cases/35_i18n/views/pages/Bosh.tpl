{scaffold}
    {appbar title=t('menu.bosh')}
    {body}
        {segmented bind=$app->locale options=['uz' => "O'zbek", 'en' => 'English', 'ru' => 'Русский']}
        {text}{t('salom', ism: 'Ali')}{/text}
        {button full click=chop}{'menu.sozlama'|t}{/button}
    {/body}
{/scaffold}
{script}
function chop(): void
{
    $l = locale();
    echo "[$l] " . t('menu.bosh') . ' | ' . t('salom', ism: 'Ali') . ' | ' . t('menu.sozlama');
    foreach ([1, 3, 5, 21] as $n) {
        echo ' | ' . t('vazifa_soni', n: $n);
    }
    echo ' | ' . __tpl_m_date('2026-12-03', 'long') . ' | ' . __tpl_m_date('2026-12-03 14:30', 'short_time');
    echo ' | ' . __tpl_m_number(1234567.891, 2) . "\n";
}
{/script}
