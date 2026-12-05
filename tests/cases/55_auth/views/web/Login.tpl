<form method="post" action="/login">
  {csrf}
  {if $error}<p class="error">{$error}</p>{/if}
  <input name="email" value="{$email}">
  <input name="password" type="password">
</form>
