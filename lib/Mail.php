<?php
// phpn: sending e-mail (password reset links, e-mail verification, notifications).
//
//   Mail::to('ann@example.com', 'Ann')->subject('Welcome')->text('Hello Ann')->html('<p>Hello Ann</p>')->send();
//   Mail::send(new MailMessage(to: 'ann@example.com', subject: 'Hi', text: '...'));
//
// Drivers (MAIL_DRIVER): log (default — the message is written to storage/logs/mail.log or stderr),
// array (tests: Mail::fake(), Mail::sent()), smtp (MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_ENCRYPTION).
// MAIL_FROM: "App <no-reply@example.com>" or an address. Docs: docs/server/mail.md

namespace Phpn;

/** an e-mail message (fluent: Mail::to(...)->subject(...)->text(...)->send()) */
final class MailMessage
{
    /** @var list<array{0: string, 1: string}> [address, name] */
    public array $to = [];
    /** @var list<array{0: string, 1: string}> */
    public array $cc = [];
    /** @var list<array{0: string, 1: string}> */
    public array $bcc = [];
    /** @var ?array{0: string, 1: string} */
    public ?array $from = null;
    /** @var ?array{0: string, 1: string} */
    public ?array $replyTo = null;
    /** @var array<string, string> extra headers */
    public array $headers = [];

    public function __construct(
        string|array $to = [],
        public string $subject = '',
        public string $text = '',
        public ?string $html = null,
    ) {
        foreach ((array)$to as $k => $v) {
            is_string($k) ? $this->to($k, (string)$v) : $this->to((string)$v);
        }
    }

    public function to(string $address, string $name = ''): static
    {
        $this->to[] = Mail::address($address, $name);
        return $this;
    }

    public function cc(string $address, string $name = ''): static
    {
        $this->cc[] = Mail::address($address, $name);
        return $this;
    }

    public function bcc(string $address, string $name = ''): static
    {
        $this->bcc[] = Mail::address($address, $name);
        return $this;
    }

    public function from(string $address, string $name = ''): static
    {
        $this->from = Mail::address($address, $name);
        return $this;
    }

    public function replyTo(string $address, string $name = ''): static
    {
        $this->replyTo = Mail::address($address, $name);
        return $this;
    }

    public function subject(string $subject): static
    {
        $this->subject = $subject;
        return $this;
    }

    /** the plain text body */
    public function text(string $text): static
    {
        $this->text = $text;
        return $this;
    }

    /** the HTML body (sent as multipart/alternative together with the text) */
    public function html(string $html): static
    {
        $this->html = $html;
        return $this;
    }

    public function header(string $name, string $value): static
    {
        $this->headers[Mail::clean($name)] = Mail::clean($value);
        return $this;
    }

    /** sends with the configured driver; throws MailError when the server refuses it */
    public function send(): bool
    {
        return Mail::send($this);
    }

    /** whether $address is among the recipients (to, cc, bcc) */
    public function hasTo(string $address): bool
    {
        foreach (array_merge($this->to, $this->cc, $this->bcc) as $a) {
            if (strcasecmp($a[0], $address) === 0) {
                return true;
            }
        }
        return false;
    }

    /** every recipient address (to, cc, bcc) */
    public function recipients(): array
    {
        return array_values(array_unique(array_map(fn (array $a) => $a[0], array_merge($this->to, $this->cc, $this->bcc))));
    }

    /** the message in MIME format (RFC 5322); Bcc is left out */
    public function toMime(): string
    {
        $from = $this->from ?? Mail::from();
        $h = [
            'Date' => date('r', Mail::$now ?: time()),
            'From' => Mail::formatAddress($from),
            'To' => implode(', ', array_map(fn (array $a) => Mail::formatAddress($a), $this->to)),
        ];
        if ($this->cc) {
            $h['Cc'] = implode(', ', array_map(fn (array $a) => Mail::formatAddress($a), $this->cc));
        }
        if ($this->replyTo !== null) {
            $h['Reply-To'] = Mail::formatAddress($this->replyTo);
        }
        $h['Subject'] = Mail::encodeHeader(Mail::clean($this->subject));
        $domain = substr((string)strrchr($from[0], '@'), 1) ?: 'localhost';
        $h['Message-ID'] = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
        $h['MIME-Version'] = '1.0';
        foreach ($this->headers as $k => $v) {
            $h[$k] = $v;
        }
        if ($this->html === null) {
            $h['Content-Type'] = 'text/plain; charset=UTF-8';
            $h['Content-Transfer-Encoding'] = 'base64';
            $body = Mail::base64Body($this->text);
        } else {
            $b = 'phpn-' . bin2hex(random_bytes(8));
            $h['Content-Type'] = "multipart/alternative; boundary=\"$b\"";
            $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . Mail::base64Body($this->text)
                . "--$b\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . Mail::base64Body($this->html)
                . "--$b--\r\n";
        }
        $out = '';
        foreach ($h as $k => $v) {
            $out .= "$k: $v\r\n";
        }
        return $out . "\r\n" . $body;
    }
}

/** the mail server refused the message, or could not be reached */
final class MailError extends \RuntimeException
{
}

/** the mail API: drivers log | array | smtp */
final class Mail
{
    /** null — MAIL_DRIVER from the environment, else 'log' */
    public static ?string $driver = null;
    /** log driver: the file ('' — storage/logs/mail.log when a storage/ folder exists, otherwise stderr) */
    public static string $logPath = '';
    /** SMTP settings; null — from the environment (MAIL_HOST, MAIL_PORT, MAIL_USERNAME, MAIL_PASSWORD, MAIL_ENCRYPTION) */
    public static ?array $smtp = null;
    /** tests: the time put in the Date header (0 — now) */
    public static int $now = 0;
    /** @var list<MailMessage> array driver: the messages sent so far */
    private static array $sent = [];
    /** @var ?\Closure custom driver: fn (MailMessage $m): void */
    private static ?\Closure $custom = null;

    /** a new message to $address: Mail::to('ann@example.com')->subject('Hi')->text('...')->send() */
    public static function to(string $address, string $name = ''): MailMessage
    {
        return (new MailMessage())->to($address, $name);
    }

    /** sends $m with the configured driver */
    public static function send(MailMessage $m): bool
    {
        if (!$m->to && !$m->cc && !$m->bcc) {
            throw new MailError('mail: no recipients');
        }
        if (self::$custom !== null) {
            (self::$custom)($m);
            return true;
        }
        $driver = self::driver();
        if ($driver === 'array') {
            self::$sent[] = $m;
            return true;
        }
        if ($driver === 'smtp') {
            $c = self::smtpConfig();
            (new SmtpClient($c['host'], (int)$c['port'], $c['encryption'], $c['username'], $c['password'], (float)$c['timeout']))->send($m);
            return true;
        }
        if ($driver !== 'log') {
            throw new MailError("mail: unknown driver '$driver' (log, array, smtp)");
        }
        $text = '[' . date('Y-m-d H:i:s', self::$now ?: time()) . '] mail to ' . implode(', ', $m->recipients()) . "\n" . $m->toMime() . "\n";
        $path = self::$logPath !== '' ? self::$logPath : (is_dir('storage') ? 'storage/logs/mail.log' : '');
        if ($path === '' || $path === 'stderr') {
            fwrite(STDERR, $text);
        } else {
            if (!is_dir(dirname($path))) {
                @mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $text, FILE_APPEND);
        }
        return true;
    }

    /** the driver in use: Mail::$driver, MAIL_DRIVER, or 'log' */
    public static function driver(): string
    {
        return strtolower(self::$driver ?? ((string)getenv('MAIL_DRIVER') ?: 'log'));
    }

    /** your own driver: Mail::extend(fn (MailMessage $m) => ...); null — back to the configured one */
    public static function extend(?\Closure $send): void
    {
        self::$custom = $send;
    }

    /** tests: keep messages in memory instead of sending them (the array driver) */
    public static function fake(): void
    {
        self::$driver = 'array';
        self::$custom = null;
        self::$sent = [];
    }

    /** @return list<MailMessage> the messages sent with the array driver (optionally only those to $address) */
    public static function sent(?string $address = null): array
    {
        if ($address === null) {
            return self::$sent;
        }
        return array_values(array_filter(self::$sent, fn (MailMessage $m) => $m->hasTo($address)));
    }

    /** the last message sent with the array driver (to $address), or null */
    public static function last(?string $address = null): ?MailMessage
    {
        $s = self::sent($address);
        return $s ? $s[count($s) - 1] : null;
    }

    /** forgets the messages of the array driver */
    public static function clear(): void
    {
        self::$sent = [];
    }

    /** the sender: MAIL_FROM ("Name <address>" or an address), default no-reply@localhost */
    public static function from(): array
    {
        $f = trim((string)getenv('MAIL_FROM'));
        if ($f !== '' && preg_match('/^(.*)<([^>]+)>\s*$/', $f, $m)) {
            return self::address(trim($m[2]), trim(trim($m[1]), '"'));
        }
        return self::address($f !== '' ? $f : 'no-reply@localhost', (string)getenv('MAIL_FROM_NAME'));
    }

    /** @return array{host: string, port: int, encryption: string, username: string, password: string, timeout: float} */
    public static function smtpConfig(): array
    {
        $c = self::$smtp ?? [];
        $port = (int)($c['port'] ?? (getenv('MAIL_PORT') ?: 587));
        $enc = strtolower((string)($c['encryption'] ?? (getenv('MAIL_ENCRYPTION') ?: ($port === 465 ? 'ssl' : ($port === 587 ? 'tls' : '')))));
        return [
            'host' => (string)($c['host'] ?? (getenv('MAIL_HOST') ?: '127.0.0.1')),
            'port' => $port,
            'encryption' => in_array($enc, ['none', 'null', 'false', 'off'], true) ? '' : $enc,
            'username' => (string)($c['username'] ?? getenv('MAIL_USERNAME')),
            'password' => (string)($c['password'] ?? getenv('MAIL_PASSWORD')),
            'timeout' => (float)($c['timeout'] ?? 15),
        ];
    }

    /** @internal a checked [address, name] pair (CR/LF and invalid addresses are rejected) */
    public static function address(string $address, string $name = ''): array
    {
        $address = trim($address);
        if (!preg_match('/^[^@\s<>",;:]+@[^@\s<>",;:]+$/', $address)) {
            throw new MailError("mail: invalid address '" . self::clean($address) . "'");
        }
        return [$address, self::clean($name)];
    }

    /** @internal removes CR / LF (header injection) */
    public static function clean(string $s): string
    {
        return trim(str_replace(["\r", "\n", "\0"], ' ', $s));
    }

    /** @internal "Name <address>" (an encoded word for non-ASCII names) */
    public static function formatAddress(array $a): string
    {
        if ($a[1] === '') {
            return $a[0];
        }
        $name = preg_match('/^[\x20-\x7e]*$/', $a[1]) ? '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $a[1]) . '"' : self::encodeHeader($a[1]);
        return "$name <{$a[0]}>";
    }

    /** @internal RFC 2047 encoded word for non-ASCII header text */
    public static function encodeHeader(string $s): string
    {
        return preg_match('/^[\x20-\x7e]*$/', $s) ? $s : '=?UTF-8?B?' . base64_encode($s) . '?=';
    }

    /** @internal base64 in 76-character lines */
    public static function base64Body(string $s): string
    {
        $b = base64_encode($s);
        return $b === '' ? "\r\n" : implode("\r\n", str_split($b, 76)) . "\r\n";
    }
}

/**
 * A minimal SMTP client (RFC 5321): EHLO, STARTTLS / implicit TLS, AUTH PLAIN / LOGIN, MAIL FROM, RCPT TO, DATA.
 * TLS needs the mbedTLS transport (lib/mail_tls.php); without it only unencrypted SMTP works (see docs/server/mail.md).
 */
final class SmtpClient
{
    /** @var resource|null plain socket */
    private $sock = null;
    /** TLS connection id (mail_tls.php), 0 — none */
    private int $tls = 0;
    private string $buf = '';
    /** @var list<string> the conversation (tests, debugging); AUTH data is not recorded */
    public array $log = [];

    public function __construct(
        public string $host,
        public int $port = 587,
        /** '' (none), 'tls' (STARTTLS), 'ssl' (implicit TLS, port 465) */
        public string $encryption = 'tls',
        public string $username = '',
        public string $password = '',
        public float $timeout = 15.0,
        public string $helo = '',
    ) {
        if ($this->helo === '') {
            $this->helo = (string)(getenv('MAIL_EHLO_DOMAIN') ?: 'localhost');
        }
    }

    public function send(MailMessage $m): void
    {
        $from = $m->from ?? Mail::from();
        $this->open();
        try {
            $ehlo = $this->command("EHLO {$this->helo}", 250);
            if ($this->username !== '') {
                $this->auth($ehlo);
            }
            $this->command("MAIL FROM:<{$from[0]}>", 250);
            foreach ($m->recipients() as $rcpt) {
                $this->command("RCPT TO:<$rcpt>", [250, 251]);
            }
            $this->command('DATA', 354);
            $data = preg_replace('/(?<!\r)\n/', "\r\n", $m->toMime());
            $data = preg_replace('/^\./m', '..', $data); // dot-stuffing
            $this->write(rtrim($data, "\r\n") . "\r\n.\r\n");
            $this->expect(250, 'DATA');
            $this->command('QUIT', [221, 250], false);
        } finally {
            $this->close();
        }
    }

    private function open(): void
    {
        if ($this->encryption === 'ssl' || $this->encryption === 'tls') {
            $r = \Phpn\Mail\__mail_tls_open($this->host, $this->port, $this->timeout, $this->encryption === 'tls' ? $this->helo : '');
            if (is_string($r)) {
                throw new MailError("SMTP: $r ({$this->host}:{$this->port})");
            }
            $this->tls = $r;
            if ($this->encryption === 'ssl') {
                $this->expect(220, 'greeting');
            }
            $this->log[] = $this->encryption === 'tls' ? '(STARTTLS)' : '(TLS)';
            return;
        }
        $s = @stream_socket_client("tcp://{$this->host}:{$this->port}", $en, $es, $this->timeout);
        if (!$s) {
            throw new MailError("SMTP: cannot connect to {$this->host}:{$this->port} ($es)");
        }
        stream_set_timeout($s, (int)ceil($this->timeout));
        $this->sock = $s;
        $this->expect(220, 'greeting');
    }

    private function auth(string $ehlo): void
    {
        if (preg_match('/^250[ -]AUTH[ =](.*)$/mi', $ehlo, $am) && !preg_match('/\bPLAIN\b/i', $am[1]) && preg_match('/\bLOGIN\b/i', $am[1])) {
            $this->command('AUTH LOGIN', 334);
            $this->command(base64_encode($this->username), 334, true, true);
            $this->command(base64_encode($this->password), 235, true, true);
            return;
        }
        $this->command('AUTH PLAIN ' . base64_encode("\0{$this->username}\0{$this->password}"), 235, true, true);
    }

    /** sends a line and checks the reply code; returns the reply */
    private function command(string $line, int|array $ok, bool $check = true, bool $secret = false): string
    {
        $this->log[] = 'C: ' . ($secret ? (str_starts_with($line, 'AUTH') ? 'AUTH ***' : '***') : $line);
        $this->write("$line\r\n");
        return $check ? $this->expect($ok, $secret ? 'AUTH' : explode(' ', $line)[0]) : $this->reply();
    }

    private function expect(int|array $ok, string $what): string
    {
        $r = $this->reply();
        if (!in_array((int)substr($r, 0, 3), (array)$ok, true)) {
            throw new MailError("SMTP $what: " . trim(str_replace("\r\n", ' ', $r)));
        }
        return $r;
    }

    /** a (multi-line) reply: "250-a\r\n250 b\r\n" */
    private function reply(): string
    {
        $out = '';
        while (true) {
            $line = $this->readLine();
            if ($line === null) {
                throw new MailError('SMTP: connection closed' . ($out !== '' ? " after: $out" : ''));
            }
            $out .= $line . "\r\n";
            $this->log[] = 'S: ' . $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                return $out;
            }
        }
    }

    private function readLine(): ?string
    {
        while (!str_contains($this->buf, "\n")) {
            if ($this->tls !== 0) {
                $chunk = \Phpn\Mail\__mail_tls_read($this->tls);
            } else {
                $chunk = $this->sock === null ? false : fread($this->sock, 8192);
            }
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $this->buf .= $chunk;
        }
        $p = strpos($this->buf, "\n");
        $line = substr($this->buf, 0, $p);
        $this->buf = substr($this->buf, $p + 1);
        return rtrim($line, "\r");
    }

    private function write(string $data): void
    {
        $ok = $this->tls !== 0 ? \Phpn\Mail\__mail_tls_write($this->tls, $data) : ($this->sock !== null && fwrite($this->sock, $data) !== false);
        if (!$ok) {
            throw new MailError('SMTP: write failed');
        }
    }

    private function close(): void
    {
        if ($this->tls !== 0) {
            \Phpn\Mail\__mail_tls_close($this->tls);
            $this->tls = 0;
        }
        if ($this->sock !== null) {
            fclose($this->sock);
            $this->sock = null;
        }
    }
}
