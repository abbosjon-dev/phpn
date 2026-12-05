{state $msg = '', $on = true}

{* dir="rtl": the page is laid out right to left (rows, alignment, the back arrow); Arabic and Hebrew sample
   text is reordered (bidi) and Arabic letters are joined. An app follows its locale (ar, he, fa, ur) by itself. *}
{scaffold dir="rtl"}
    {Bar title="العربية" back}
    {body}
        {Section title=t('rtl.sample')}
            {title}مرحبا بالعالم{/title}
            {text wrap}هذا نص عربي قصير مع كلمة English ورقم 2026.{/text}
            {text}שלום עולם{/text}
        {/Section}

        {Section title=t('rtl.layout')}
            {row gap=8}
                {icon name=arrow-right}
                {text}التالي{/text}
                {spacer}
                {button primary small}موافق{/button}
            {/row}
            {input bind=$msg hint="اكتب رسالة"}
            {toggle bind=$on label="الإشعارات"}
        {/Section}

        {Section title=t('rtl.mixed')}
            {row gap=8 dir="ltr"}
                {text}{'rtl.ltr_row'|t}{/text}
                {spacer}
                {icon name=arrow-right}
            {/row}
        {/Section}
    {/body}
{/scaffold}
