<?php

declare(strict_types=1);

/**
 * A fake SMTP server for tests/blog.php: never a real mail server, nothing leaves the machine. It listens on
 * 127.0.0.1, takes one connection at a time and writes every message it receives to <dir>/<n>.eml, with the
 * envelope and what the session looked like in <dir>/<n>.json (EHLO name, whether STARTTLS was used, the AUTH user,
 * MAIL FROM, RCPT TO).
 *
 *   php tests/blog-fake-smtp.php <dir> [--tls cert.pem key.pem] [--auth user:pass] [--fail N]
 *
 * --tls       offer STARTTLS and refuse MAIL FROM before it (530), so a client that skips it fails
 * --auth      require AUTH PLAIN / LOGIN with these test credentials (535 for others; only after STARTTLS with --tls)
 * --fail N    answer 451 to the first N DATA commands (a temporary failure, for retry tests)
 *
 * The chosen port is written to <dir>/port once the server listens.
 */

$args = array_slice($argv, 1);
$dir = $args[0] ?? '';
if ($dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "usage: php tests/blog-fake-smtp.php <dir> [--tls cert key] [--auth user:pass] [--fail N]\n");
    exit(2);
}
$opt = static function (string $name, int $n = 1) use ($args): ?array {
    $i = array_search("--$name", $args, true);
    return $i === false ? null : array_slice($args, $i + 1, $n);
};
$tls = $opt('tls', 2);
$auth = ($a = $opt('auth')) !== null ? $a[0] : null;
$failures = ($f = $opt('fail')) !== null ? (int)$f[0] : 0;

$context = stream_context_create($tls !== null ? ['ssl' => ['local_cert' => $tls[0], 'local_pk' => $tls[1], 'verify_peer' => false]] : []);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    fwrite(STDERR, "fake smtp: $errstr\n");
    exit(1);
}
$name = (string)stream_socket_get_name($server, false);
file_put_contents("$dir/port.tmp", substr($name, strrpos($name, ':') + 1));
rename("$dir/port.tmp", "$dir/port");

$count = 0;
while (true) {
    $conn = @stream_socket_accept($server, 3600);
    if ($conn === false) {
        continue;
    }
    stream_set_timeout($conn, 20);
    $session = ['ehlo' => null, 'tls' => false, 'auth' => null, 'from' => null, 'rcpt' => [], 'commands' => []];
    $say = static function (string $line) use (&$conn): void {
        fwrite($conn, $line . "\r\n");
    };
    $say('220 fake-smtp.test ESMTP ready (tests only)');
    while (($line = fgets($conn)) !== false) {
        $line = rtrim($line, "\r\n");
        $verb = strtoupper(explode(' ', $line, 2)[0]);
        $session['commands'][] = $verb === 'AUTH' ? 'AUTH ' . strtoupper(explode(' ', $line)[1] ?? '') : $line; // never the credentials
        switch ($verb) {
            case 'EHLO':
            case 'HELO':
                $session['ehlo'] = trim(substr($line, 5));
                $ext = ['fake-smtp.test', '8BITMIME', 'SIZE 10485760'];
                if ($tls !== null && !$session['tls']) {
                    $ext[] = 'STARTTLS';
                }
                if ($auth !== null && ($tls === null || $session['tls'])) {
                    $ext[] = 'AUTH PLAIN LOGIN';
                }
                foreach ($ext as $i => $e) {
                    $say(($i === count($ext) - 1 ? '250 ' : '250-') . $e);
                }
                break;
            case 'STARTTLS':
                if ($tls === null || $session['tls']) {
                    $say('502 not offered');
                    break;
                }
                $say('220 go ahead');
                stream_set_blocking($conn, true);
                if (!@stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER)) {
                    fwrite(STDERR, "fake smtp: TLS handshake failed\n");
                    break 2;
                }
                $session['tls'] = true;
                $session['ehlo'] = null; // the client must say EHLO again (RFC 3207)
                break;
            case 'AUTH':
                $parts = explode(' ', $line);
                $mech = strtoupper($parts[1] ?? '');
                if ($auth === null || ($tls !== null && !$session['tls'])) {
                    $say('503 no AUTH here');
                    break;
                }
                if ($mech === 'PLAIN') {
                    $data = $parts[2] ?? null;
                    if ($data === null) {
                        $say('334 ');
                        $data = rtrim((string)fgets($conn), "\r\n");
                    }
                    [, $user, $pass] = explode("\0", (string)base64_decode($data)) + [1 => '', 2 => ''];
                } elseif ($mech === 'LOGIN') {
                    $say('334 ' . base64_encode('Username:'));
                    $user = (string)base64_decode(rtrim((string)fgets($conn), "\r\n"));
                    $say('334 ' . base64_encode('Password:'));
                    $pass = (string)base64_decode(rtrim((string)fgets($conn), "\r\n"));
                } else {
                    $say('504 unknown mechanism');
                    break;
                }
                if ("$user:$pass" === $auth) {
                    $session['auth'] = $user;
                    $say('235 authenticated');
                } else {
                    $say('535 bad credentials');
                }
                break;
            case 'MAIL':
                if ($tls !== null && !$session['tls']) {
                    $say('530 must issue STARTTLS first');
                } elseif ($auth !== null && $session['auth'] === null) {
                    $say('530 authentication required');
                } elseif ($session['ehlo'] === null) {
                    $say('503 EHLO first');
                } else {
                    $session['from'] = preg_match('/<([^>]*)>/', $line, $m) ? $m[1] : '';
                    $session['rcpt'] = [];
                    $say('250 ok');
                }
                break;
            case 'RCPT':
                if ($session['from'] === null) {
                    $say('503 MAIL first');
                    break;
                }
                $session['rcpt'][] = preg_match('/<([^>]*)>/', $line, $m) ? $m[1] : '';
                $say('250 ok');
                break;
            case 'DATA':
                if ($session['rcpt'] === []) {
                    $say('503 RCPT first');
                    break;
                }
                $say('354 end with <CRLF>.<CRLF>');
                $data = '';
                while (($l = fgets($conn)) !== false && $l !== ".\r\n") {
                    $data .= str_starts_with($l, '..') ? substr($l, 1) : $l; // dot-unstuffing
                }
                if ($failures > 0) {
                    $failures--;
                    $say('451 try again later (test)');
                    break;
                }
                $count++;
                file_put_contents("$dir/$count.eml", $data);
                file_put_contents("$dir/$count.json", json_encode($session, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                $say("250 queued as test-$count");
                $session['from'] = null;
                $session['rcpt'] = [];
                break;
            case 'RSET':
                $session['from'] = null;
                $session['rcpt'] = [];
                $say('250 ok');
                break;
            case 'NOOP':
                $say('250 ok');
                break;
            case 'QUIT':
                $say('221 bye');
                break 2;
            default:
                $say('502 command not implemented');
        }
    }
    @fclose($conn);
}
