{extends "web/Layout"}

{block title}Sign in{/block}

{block content}
  <h1>Sign in</h1>
  {if $error}<p class="error">{$error}</p>{/if}
  <form method="post" action="/login">
    {csrf}
    <p><input name="email" type="email" placeholder="Email" value="{$email}" required></p>
    <p><input name="password" type="password" placeholder="Password" required></p>
    <p><button>Sign in</button> <small>No account? Register in the app (Settings → Account).</small></p>
    <p><small><a href="/forgot-password">Forgot your password?</a></small></p>
  </form>
{/block}
