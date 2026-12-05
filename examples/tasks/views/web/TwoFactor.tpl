{extends "web/Layout"}

{block title}Two-factor authentication{/block}

{block content}
  <h1>Enter your code</h1>
  {if $error}<p class="error">{$error}</p>{/if}
  <form method="post" action="/two-factor">
    {csrf}
    <p><input name="code" inputmode="numeric" autocomplete="one-time-code" placeholder="123456 or a recovery code" required autofocus></p>
    <p><button>Verify</button> <small>The 6-digit code from your authenticator app, or one of your recovery codes.</small></p>
  </form>
{/block}
