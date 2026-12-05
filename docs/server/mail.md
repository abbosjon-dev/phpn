# Mail

`Phpn\Mail` (`lib/Mail.php`) sends e-mail from a server: password reset links, e-mail verification and your own
notifications. It is linked with every server program; nothing to install.

```php
use Phpn\Mail;

Mail::to('ann@example.com', 'Ann')
    ->subject('Your report is ready')
    ->text("Hello Ann,\n\nthe report is attached to your account.")
    ->html('<p>Hello Ann,</p><p>the report is attached to your account.</p>')
    ->send();
```

| Call | Meaning |
|---|---|
| `Mail::to($address, $name = '')` | a new `MailMessage` |
| `->cc()`, `->bcc()`, `->from()`, `->replyTo()` | more addresses (`$address, $name = ''`) |
| `->subject()`, `->text()`, `->html()` | the content; with `html()` the message is `multipart/alternative` (text + HTML) |
| `->header($name, $value)` | an extra header |
| `->send()` / `Mail::send($message)` | send with the configured driver; `MailError` when it fails |
| `new MailMessage(to: 'a@b.c', subject: '…', text: '…', html: null)` | the same as a constructor (`to:` also takes `['a@b.c' => 'Name', …]`) |
| `$message->toMime()` | the message in MIME format (what SMTP sends) |

Messages are UTF-8; bodies are base64 encoded, non-ASCII subjects and names become RFC 2047 encoded words. CR / LF
are removed from header values (no header injection) and invalid addresses throw `MailError`.

## Drivers

| `MAIL_DRIVER` | |
|---|---|
| `log` (default) | the whole message is appended to `storage/logs/mail.log` when the program's directory has a `storage/` folder, otherwise written to stderr. `Mail::$logPath` sets the file (`'stderr'` — stderr). Good for development: copy the reset link from the log. |
| `array` | messages stay in memory — for tests (`Mail::fake()`) |
| `smtp` | an SMTP server (your provider, Postfix, Mailpit …) |

`Mail::$driver = 'smtp'` overrides the environment; `Mail::extend(fn (MailMessage $m) => …)` plugs in your own driver
(e.g. an HTTP API of a mail service via `http()`).

## SMTP

| Variable | Default | |
|---|---|---|
| `MAIL_HOST` | `127.0.0.1` | |
| `MAIL_PORT` | `587` | |
| `MAIL_ENCRYPTION` | `tls` on 587, `ssl` on 465, none otherwise | `tls` — STARTTLS, `ssl` — implicit TLS, `none` |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | empty — no AUTH | AUTH PLAIN (AUTH LOGIN when the server offers only that) |
| `MAIL_FROM` | `no-reply@localhost` | `"App <no-reply@example.com>"` or an address (`MAIL_FROM_NAME` for the name) |
| `MAIL_EHLO_DOMAIN` | `localhost` | the name sent with EHLO |

Or in code: `Mail::$smtp = ['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls', 'username' => '…', 'password' => '…', 'timeout' => 15];`.
`Phpn\SmtpClient` is the client itself (`(new SmtpClient($host, $port, $encryption, $user, $password))->send($message)`;
`$client->log` holds the conversation without the AUTH data). Bcc addresses get the message but are not in its headers.

### TLS

The SMTP client uses the same TLS implementation as the `http()` client on Android and Windows: mbedTLS
(`runtime/mod_tls.c`, built once per target with `tools/build-mbedtls.sh`). STARTTLS (port 587) and implicit TLS
(port 465) both verify the server certificate (the CA list as for `http()`: `PHPN_CA_FILE`, the system bundle, the
Windows store; `PHPN_TLS_INSECURE=1` turns verification off — local testing only).

| Target | TLS for SMTP |
|---|---|
| Linux / macOS (native) | when mbedTLS is built for `native` (`PHPN_TARGET=native tools/build-mbedtls.sh <src>`) and the program uses `Mail::`; otherwise only unencrypted SMTP |
| Windows, Android | when mbedTLS is built for the target (the same library `http()` uses for https://) |
| web (WebAssembly) | no SMTP (browsers have no sockets) |

Without mbedTLS, `MAIL_ENCRYPTION=tls`/`ssl` fails with `MailError` ("TLS is not available in this build") — the
message is never sent unencrypted by accident. Use `MAIL_ENCRYPTION=none` only for a relay on the same machine or a
private network (e.g. a local Postfix that forwards with TLS, or Mailpit in development).

## Tests

```php
use Phpn\Mail;

test('a reset link is mailed', function () {
    Mail::fake();
    post('/forgot-password', ['email' => 'ann@example.com']);
    expect(count(Mail::sent('ann@example.com')))->toBe(1);
    expect(Mail::last()->subject)->toBe('Reset your password');
});
```

`Mail::fake()` (the array driver, empty), `Mail::sent($address = null)` (a list of `MailMessage`), `Mail::last($address = null)`,
`Mail::clear()`. `Mail::$now` fixes the `Date` header for stable output.

## Notes

- `send()` waits for the SMTP server (usually 0.1–1 s). For requests where that matters, send from a background job.
- One connection per message; there is no connection pool, attachments or DKIM signing (let your relay sign).
- Password reset and e-mail verification send through `Mail` unless you set `Password::$sendUsing` /
  `EmailVerification::$sendUsing` (see [Authentication](auth.md)).
