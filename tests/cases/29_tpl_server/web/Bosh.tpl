{extends "web/Asos"}
{block title}{$sarlavha}{/block}
{block body}
<h1>{$sarlavha}</h1>
{$jami = count($kitoblar)}
<p>{$jami|plural:'ta kitob'}{if $jami > 2} — ko'p!{elseif $jami > 0} — oz{else} — yo'q{/if}</p>
<ul>
{foreach $kitoblar as $k}
<li{if $k@first} class="birinchi"{/if}>{$k@iteration}/{$k@total} {$k.nom|truncate:12} ({$k.muallif}, {$k.sahifa|number_format} b.){if $k.oqildi} ✓{/if}</li>
{foreachelse}
<li>bo'sh</li>
{/foreach}
</ul>
{literal}<style>p { color: red }</style>{/literal}
<script>let x = {$jami nofilter};</script>
{/block}
