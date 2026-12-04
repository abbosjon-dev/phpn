{extends "web/Base"}
{block title}{$title}{/block}
{block body}
<h1>{$title}</h1>
{$total = count($books)}
<p>{$total|plural:'book':'books'}{if $total > 2} — many!{elseif $total > 0} — a few{else} — none{/if}</p>
<ul>
{foreach $books as $b}
<li{if $b@first} class="first"{/if}>{$b@iteration}/{$b@total} {$b.title|truncate:12} ({$b.author}, {$b.pages|number_format} p.){if $b.finished} ✓{/if}</li>
{foreachelse}
<li>empty</li>
{/foreach}
</ul>
{literal}<style>p { color: red }</style>{/literal}
<script>let x = {$total nofilter};</script>
{/block}
