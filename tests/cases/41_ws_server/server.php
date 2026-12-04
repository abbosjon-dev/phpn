<?php
// The WebSocket server for test.php, run by tests/run.php with real PHP: php server.php <port>.
// Every client gets {"type":"hello","id":N}; a text message is broadcast as {"from":N,"text":...};
// {"text":"restart"} makes tests/serve.php restart this server (the clients see the connection drop and reconnect).

$srv = stream_socket_server('tcp://127.0.0.1:' . (int)$argv[1], $en, $es);
$clients = []; // [socket, buffer, client id (0 — before the handshake)]
$conns = 0;
$next = 0;

function frame(string $s): string
{
    $n = strlen($s);
    return "\x81" . ($n < 126 ? chr($n) : ($n < 65536 ? chr(126) . pack('n', $n) : chr(127) . pack('J', $n))) . $s;
}

function broadcast(array &$clients, array $msg): void
{
    foreach ($clients as $c) {
        if ($c[2]) {
            @fwrite($c[0], frame(json_encode($msg, JSON_UNESCAPED_UNICODE)));
        }
    }
}

while (true) {
    $r = [$srv];
    foreach ($clients as $c) {
        $r[] = $c[0];
    }
    $w = $e = null;
    if (@stream_select($r, $w, $e, 1) < 1) {
        continue;
    }
    foreach ($r as $s) {
        if ($s === $srv) {
            $clients[++$conns] = [stream_socket_accept($srv), '', 0];
            continue;
        }
        $id = 0;
        foreach ($clients as $cid => $c) {
            if ($c[0] === $s) {
                $id = $cid;
            }
        }
        $chunk = fread($s, 65536);
        if ($chunk === '' || $chunk === false) {
            fclose($s);
            unset($clients[$id]);
            continue;
        }
        $clients[$id][1] .= $chunk;
        $b = &$clients[$id][1];
        if (!$clients[$id][2]) {
            if (($p = strpos($b, "\r\n\r\n")) === false) {
                continue;
            }
            preg_match('/Sec-WebSocket-Key:\s*(\S+)/i', $b, $m);
            $accept = base64_encode(sha1($m[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            fwrite($s, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: $accept\r\n\r\n");
            $b = substr($b, $p + 4);
            $clients[$id][2] = ++$next;
            fwrite($s, frame(json_encode(['type' => 'hello', 'id' => $next])));
        }
        while (strlen($b) >= 6) {
            $op = ord($b[0]) & 15;
            $len = ord($b[1]) & 127;
            $off = 2;
            if ($len === 126) {
                $len = unpack('n', substr($b, 2, 2))[1];
                $off = 4;
            } elseif ($len === 127) {
                $len = unpack('J', substr($b, 2, 8))[1];
                $off = 10;
            }
            if (strlen($b) < $off + 4 + $len) {
                break;
            }
            $mask = substr($b, $off, 4);
            $data = '';
            for ($i = 0; $i < $len; $i++) {
                $data .= $b[$off + 4 + $i] ^ $mask[$i % 4];
            }
            $b = (string)substr($b, $off + 4 + $len);
            if ($op === 8) {
                fclose($s);
                unset($clients[$id]);
                break;
            }
            if ($op === 1) {
                $text = (string)(json_decode($data, true)['text'] ?? $data);
                if ($text === 'restart') {
                    touch(getenv('PHPN_TEST_RESTART'));
                } else {
                    broadcast($clients, ['from' => $clients[$id][2], 'text' => $text]);
                }
            }
        }
        unset($b);
    }
}
