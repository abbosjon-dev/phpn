{extends "web/Layout"}

{block title}Tasks ({$remaining}){/block}

{block content}
  <h1>Tasks</h1>
  <small>{$remaining} left · {$tasks|count} total</small>
  <ul>
  {foreach $tasks as $t}
    <li class="{if $t->done}done{/if}">
      {$t@iteration}. {$t->title|truncate:60} <small>— {$t->created|ago}</small>
    </li>
  {foreachelse}
    <li>No tasks yet</li>
  {/foreach}
  </ul>
{/block}
