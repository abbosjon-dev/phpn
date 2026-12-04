<?php
// phpn-test: native-only (sockets are not available in WebAssembly)
// TCP: server and client in one process (the connection waits in the backlog)
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
var_dump(is_resource($server), $errno);
$addr = stream_socket_get_name($server, false);
var_dump((bool)preg_match('/^127\.0\.0\.1:\d+$/', $addr));

$client = stream_socket_client("tcp://$addr", $errno, $errstr, 2);
var_dump(is_resource($client));
fwrite($client, "HELLO world\nsecond line\n");

$conn = stream_socket_accept($server, 2, $peer);
var_dump(str_starts_with($peer, '127.0.0.1:'));
echo "server got: ", fgets($conn);
echo "server got: ", fgets($conn);

// stream_select: the client has no data yet
$r = [$client];
$w = $e = null;
var_dump(stream_select($r, $w, $e, 0, 0));

fwrite($conn, strtoupper("reply: ok\n"));
$r = ['client' => $client];
var_dump(stream_select($r, $w, $e, 1), array_keys($r));
echo "client got: ", fgets($client);

// fread: only the available bytes
fwrite($conn, "12345");
echo "fread: ", fread($client, 100), "\n";
fclose($conn);
var_dump(fread($client, 10), feof($client));
fclose($client);
fclose($server);

// a port that cannot be connected to
$bad = @stream_socket_client('tcp://127.0.0.1:1', $errno, $errstr, 1);
var_dump($bad, $errno > 0, $errstr !== '');
$fs = @fsockopen('127.0.0.1', 1, $en, $es, 1);
var_dump($fs);
