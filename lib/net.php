<?php
// phpn: PHP side of the socket functions (those with by-reference arguments). C side: runtime/net.c

function stream_socket_server(string $address, &$error_code = null, &$error_message = null, int $flags = 12, $context = null)
{
    $s = __sock_server($address, 128);
    $error_code = 0;
    $error_message = '';
    if ($s === false) {
        [$error_code, $error_message] = __sock_error();
        __warn_caller("stream_socket_server(): Unable to connect to $address ($error_message)");
    }
    return $s;
}

function stream_socket_accept($socket, ?float $timeout = null, &$peer_name = null)
{
    $c = __sock_accept($socket, $timeout ?? 60.0);
    if ($c === false) {
        [, $msg] = __sock_error();
        __warn_caller("stream_socket_accept(): $msg");
        return false;
    }
    $peer_name = stream_socket_get_name($c, true);
    return $c;
}

function stream_socket_client(string $address, &$error_code = null, &$error_message = null, ?float $timeout = null, int $flags = 4, $context = null)
{
    $c = __sock_client($address, $timeout ?? 60.0);
    $error_code = 0;
    $error_message = '';
    if ($c === false) {
        [$error_code, $error_message] = __sock_error();
        __warn_caller("stream_socket_client(): Unable to connect to $address ($error_message)");
    }
    return $c;
}

function fsockopen(string $hostname, int $port = -1, &$error_code = null, &$error_message = null, ?float $timeout = null)
{
    $addr = str_contains($hostname, '://') ? $hostname : 'tcp://' . $hostname;
    if ($port >= 0) {
        $addr .= ':' . $port;
    }
    $c = __sock_client($addr, $timeout ?? 60.0);
    if ($c === false) {
        [$error_code, $error_message] = __sock_error();
        __warn_caller("fsockopen(): Unable to connect to $hostname:$port ($error_message)");
    }
    return $c;
}

function stream_select(?array &$read, ?array &$write, ?array &$except, ?int $seconds, ?int $microseconds = null): int
{
    $t = $seconds === null ? -1.0 : $seconds + ($microseconds ?? 0) / 1e6;
    [$r, $w] = __sock_poll($read ?? [], $write ?? [], $t);
    if ($read !== null) {
        $read = array_intersect_key($read, array_flip($r));
    }
    if ($write !== null) {
        $write = array_intersect_key($write, array_flip($w));
    }
    $except = [];
    return count($r) + count($w);
}
