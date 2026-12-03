{use VazifaStore as $vs}
{state $yangi = ''}

{scaffold}
    {appbar title="Vazifalar"}
        {icon_button icon=settings click={go('/sozlamalar')}}
    {/appbar}

    {body}
        {row gap=8}
            {input bind=$yangi hint="Yangi vazifa..." enter=qosh grow full}
            {button icon=plus primary click=qosh disabled=!$yangi}
        {/row}

        {segmented bind=$vs->filtr options=['hammasi' => 'Hammasi', 'faol' => 'Faol', 'tayyor' => 'Tayyor']}

        {row}
            {text muted size=13}{$vs->qolgan()|plural:'ta vazifa qoldi'}{/text}
            {spacer}
            {if $vs->qolgan() < count($vs->vazifalar)}
                {button ghost small click={$vs->tozala()}}Tayyorlarni tozalash{/button}
            {/if}
        {/row}
        {progress value=$vs->foiz()}

        {list $vs->korinadigan() as $v gap=10}
            {VazifaKarta v=$v}
        {empty}
            {empty_state icon=check title="Hammasi bajarildi!" subtitle="Yangi vazifa qo'shing"}
        {/list}
    {/body}
{/scaffold}

{script}
fn qosh() {
    $vs->qosh($yangi)
    $yangi = ''
}
{/script}
