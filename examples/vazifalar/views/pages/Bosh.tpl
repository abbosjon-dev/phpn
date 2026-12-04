{use VazifaStore as $vs}
{state $f = form(matn: 'required|min:2|max:200', ustuvorlik: 'required|in:past,orta,yuqori', muddat: 'date')->fill(['ustuvorlik' => 'orta'])}
{state $ochiq = false}

{scaffold}
    {appbar title=t('ilova')}
        {icon_button icon=settings click={go('/sozlamalar')}}
    {/appbar}

    {body}
        {segmented bind=$vs->filtr options=['hammasi' => t('filtr.hammasi'), 'faol' => t('filtr.faol'), 'tayyor' => t('filtr.tayyor')]}

        {row}
            {text muted size=13}{t('qoldi', n: $vs->qolgan())}{/text}
            {spacer}
            {if $vs->qolgan() < count($vs->vazifalar)}
                {button ghost small click={$vs->tozala()}}{'tozalash'|t}{/button}
            {/if}
        {/row}
        {progress value=$vs->foiz()}

        {* tortib yangilash — server bilan sinxronlash; kartani chapga surish — o'chirish *}
        {list $vs->korinadigan() as $v gap=10 animate refresh=yangila}
            {VazifaKarta v=$v}
        {empty}
            {empty_state icon=check title=t('bosh.sarlavha') subtitle=t('bosh.izoh')}
        {/list}
    {/body}

    {fab icon=plus click={$ochiq = true}}

    {sheet bind=$ochiq title=t('yangi')}
        {input form=$f name=matn label=t('vazifa') hint=t('nima') full}
        {row gap=10}
            {dropdown form=$f name=ustuvorlik label=t('ustuvorlik') options=Vazifa::USTUVORLIK grow}
            {date_picker form=$f name=muddat label=t('muddat') hint=t('ixtiyoriy') grow}
        {/row}
        {button primary full icon=check click={$f->submit(saqla)}}{'qoshish'|t}{/button}
    {/sheet}
{/scaffold}

{script}
function saqla(array $d): bool
{
    $vs->qosh($d);
    $ochiq = false;
    $f->reset(['ustuvorlik' => 'orta']);
    return false;
}

function yangila(): void
{
    try {
        toast($vs->sinxron());
    } catch (FetchError $e) {
        toast("Server: {$e->getMessage()}");
    }
}
{/script}
