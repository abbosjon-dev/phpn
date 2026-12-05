{extends "web/Layout"}

{block title}Forgot password{/block}

{block content}
  <h1>Forgot password</h1>
  {if $status}<p>{$status}</p>{/if}
  <form method="post" action="/forgot-password">
    {csrf}
    <p><input name="email" type="email" placeholder="Email" required></p>
    <p><button>Send reset link</button> <small><a href="/login">Back to sign in</a></small></p>
  </form>
{/block}
