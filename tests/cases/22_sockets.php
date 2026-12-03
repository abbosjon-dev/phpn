<?php
// TCP: server va mijoz bitta jarayonda (ulanish backlog'da kutib turadi)
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
var_dump(is_resource($server), $errno);
$addr = stream_socket_get_name($server, false);
var_dump((bool)preg_match('/^127\.0\.0\.1:\d+$/', $addr));

$client = stream_socket_client("tcp://$addr", $errno, $errstr, 2);
var_dump(is_resource($client));
fwrite($client, "SALOM dunyo\nikkinchi qator\n");

$conn = stream_socket_accept($server, 2, $peer);
var_dump(str_starts_with($peer, '127.0.0.1:'));
echo "server oldi: ", fgets($conn);
echo "server oldi: ", fgets($conn);

// stream_select: mijozda hali ma'lumot yo'q
$r = [$client];
$w = $e = null;
var_dump(stream_select($r, $w, $e, 0, 0));

fwrite($conn, strtoupper("javob: ok\n"));
$r = ['mijoz' => $client];
var_dump(stream_select($r, $w, $e, 1), array_keys($r));
echo "mijoz oldi: ", fgets($client);

// fread: faqat mavjud baytlar
fwrite($conn, "12345");
echo "fread: ", fread($client, 100), "\n";
fclose($conn);
var_dump(fread($client, 10), feof($client));
fclose($client);
fclose($server);

// ulanib bo'lmaydigan port
$bad = @stream_socket_client('tcp://127.0.0.1:1', $errno, $errstr, 1);
var_dump($bad, $errno > 0, $errstr !== '');
$fs = @fsockopen('127.0.0.1', 1, $en, $es, 1);
var_dump($fs);
