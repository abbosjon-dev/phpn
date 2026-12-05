{extends "web/Layout"}

{block title}Choose a new password{/block}

{block content}
  <h1>New password</h1>
  {if $error}<p class="error">{$error}</p>{/if}
  <form method="post" action="/reset-password">
    {csrf}
    <input type="hidden" name="token" value="{$token}">
    <input type="hidden" name="email" value="{$email}">
    <p><input name="password" type="password" placeholder="New password (8+ characters)" minlength="8" maxlength="72" required></p>
    <p><button>Save password</button></p>
  </form>
{/block}
