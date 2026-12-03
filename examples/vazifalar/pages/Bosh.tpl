{use VazifaStore as $vs}
{state $f = form(matn: 'required|min:2|max:200', ustuvorlik: 'required|in:past,orta,yuqori', muddat: 'date')->fill(['ustuvorlik' => 'orta'])}
{state $ochiq = false}

{scaffold}
    {appbar title="Vazifalar"}
        {icon_button icon=settings click={go('/sozlamalar')}}
    {/appbar}

    {body}
        {segmented bind=$vs->filtr options=['hammasi' => 'Hammasi', 'faol' => 'Faol', 'tayyor' => 'Tayyor']}

        {row}
            {text muted size=13}{$vs->qolgan()|plural:'ta vazifa qoldi'}{/text}
            {spacer}
            {if $vs->qolgan() < count($vs->vazifalar)}
                {button ghost small click={$vs->tozala()}}Tayyorlarni tozalash{/button}
            {/if}
        {/row}
        {progress value=$vs->foiz()}

        {list $vs->korinadigan() as $v gap=10 animate}
            {VazifaKarta v=$v}
        {empty}
            {empty_state icon=check title="Hammasi bajarildi!" subtitle="+ tugmasi bilan yangi vazifa qo'shing"}
        {/list}
    {/body}

    {fab icon=plus click={$ochiq = true}}

    {sheet bind=$ochiq title="Yangi vazifa"}
        {input form=$f name=matn label="Vazifa" hint="Nima qilish kerak?" full}
        {row gap=10}
            {dropdown form=$f name=ustuvorlik label="Ustuvorlik" options=Vazifa::USTUVORLIK grow}
            {date_picker form=$f name=muddat label="Muddat" hint="Ixtiyoriy" grow}
        {/row}
        {button primary full icon=check click={$f->submit(saqla)}}Qo'shish{/button}
    {/sheet}
{/scaffold}

{script}
fn saqla(array $d) {
    $vs->qosh($d)
    $ochiq = false
    $f->reset(['ustuvorlik' => 'orta'])
    return false
}
{/script}
