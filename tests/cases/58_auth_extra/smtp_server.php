<?php
// A fake SMTP server for the test (run with real PHP by tests/run.php: php smtp_server.php <port>).
// Accepts AUTH PLAIN / LOGIN (user "mailer", password "s3cret"), refuses RCPT to *@refused.test and STARTTLS;
// the custom command XDUMP answers with the last message's envelope and data (base64), so the test can check it.

$port = (int)($argv[1] ?? 2525);
$srv = stream_socket_server("tcp://127.0.0.1:$port", $en, $es);
if (!$srv) {
    fwrite(STDERR, "listen: $es\n");
    exit(1);
}
$last = ['from' => '', 'rcpt' => [], 'auth' => '', 'data' => ''];

while (true) {
    $c = @stream_socket_accept($srv, 3600);
    if (!$c) {
        continue;
    }
    stream_set_timeout($c, 10);
    $cur = ['from' => '', 'rcpt' => [], 'auth' => '', 'data' => ''];
    $say = function (string $s) use ($c): void {
        fwrite($c, $s . "\r\n");
    };
    $say('220 fake.test ESMTP ready');
    $authLogin = 0;
    $user = '';
    while (($line = fgets($c)) !== false) {
        $line = rtrim($line, "\r\n");
        if ($authLogin === 1) {
            $user = base64_decode($line);
            $authLogin = 2;
            $say('334 UGFzc3dvcmQ6');
            continue;
        }
        if ($authLogin === 2) {
            $authLogin = 0;
            $ok = $user === 'mailer' && base64_decode($line) === 's3cret';
            $cur['auth'] = "LOGIN $user";
            $say($ok ? '235 2.7.0 Authenticated' : '535 5.7.8 Bad credentials');
            continue;
        }
        $cmd = strtoupper(substr($line, 0, 4));
        if ($cmd === 'EHLO' || $cmd === 'HELO') {
            $say('250-fake.test greets ' . substr($line, 5));
            $say('250-SIZE 1000000');
            $say(str_contains($line, 'login-only') ? '250-AUTH LOGIN' : '250-AUTH PLAIN LOGIN');
            $say('250 8BITMIME');
        } elseif ($cmd === 'AUTH') {
            if (stripos($line, 'AUTH LOGIN') === 0) {
                $authLogin = 1;
                $say('334 VXNlcm5hbWU6');
                continue;
            }
            $parts = explode("\0", (string)base64_decode(substr($line, 11)));
            $ok = ($parts[1] ?? '') === 'mailer' && ($parts[2] ?? '') === 's3cret';
            $cur['auth'] = 'PLAIN ' . ($parts[1] ?? '');
            $say($ok ? '235 2.7.0 Authenticated' : '535 5.7.8 Bad credentials');
        } elseif ($cmd === 'STAR') {
            $say('454 4.7.0 TLS not available');
        } elseif ($cmd === 'MAIL') {
            $cur['from'] = substr($line, 10);
            $say('250 2.1.0 OK');
        } elseif ($cmd === 'RCPT') {
            $to = substr($line, 8);
            if (str_contains($to, '@refused.test')) {
                $say('550 5.1.1 No such user');
            } else {
                $cur['rcpt'][] = $to;
                $say('250 2.1.5 OK');
            }
        } elseif ($cmd === 'DATA') {
            $say('354 End data with <CR><LF>.<CR><LF>');
            $data = '';
            while (($l = fgets($c)) !== false && $l !== ".\r\n") {
                $data .= $l;
            }
            $cur['data'] = $data;
            $last = $cur;
            $say('250 2.0.0 queued as 42');
        } elseif ($cmd === 'XDUM') {
            $say('250 ' . base64_encode(json_encode($last)));
        } elseif ($cmd === 'QUIT') {
            $say('221 2.0.0 Bye');
            break;
        } else {
            $say('502 5.5.2 Command not recognized');
        }
    }
    fclose($c);
}
