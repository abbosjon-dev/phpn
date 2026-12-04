{extends "web/Layout"}

{block title}Vazifalar ({$qolgan}){/block}

{block content}
  <h1>Vazifalar</h1>
  <small>{$qolgan|plural:'ta vazifa qoldi'} · jami {$vazifalar|count}</small>
  <ul>
  {foreach $vazifalar as $v}
    <li class="{if $v.tayyor}tayyor{/if}">
      {$v@iteration}. {$v.matn|truncate:60} <small>— {$v.yaratilgan|ago}</small>
    </li>
  {foreachelse}
    <li>Hozircha vazifa yo'q</li>
  {/foreach}
  </ul>
{/block}
