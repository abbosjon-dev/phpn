{state $msg = ''}

{scaffold dir="rtl"}
    {appbar title="مرحبا بالعالم" back}
    {body gap=8}
        {title}שלום עולם{/title}
        {text}هذا نص عربي مع English و 123 أرقام.{/text}
        {row gap=8}
            {icon name="arrow-right"}
            {text}التالي{/text}
            {spacer}
            {button primary click={echo "rtl ok\n"}}موافق{/button}
        {/row}
        {input bind=$msg hint="اكتب رسالة" enter={echo 'msg: ' . json_encode($value, JSON_UNESCAPED_UNICODE) . "\n"}}
        {row gap=8 dir="ltr"}
            {text}Left to right inside{/text}
            {spacer}
            {text}(LTR){/text}
        {/row}
    {/body}
{/scaffold}
