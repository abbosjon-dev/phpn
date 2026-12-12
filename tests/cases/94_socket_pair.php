<?php
// phpn-test: no-web (sockets are not available in WebAssembly)
// stream_socket_pair(): two connected streams
$p = stream_socket_pair(STREAM_PF_UNIX === 1 && PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
var_dump(count($p), get_resource_type($p[0]));
$m = stream_get_meta_data($p[0]);
var_dump($m['stream_type'], $m['mode'], $m['seekable']);
var_dump(fwrite($p[0], "ping\n"), fgets($p[1]));
var_dump(fwrite($p[1], "pong"), fread($p[0], 10));
fclose($p[0]);
var_dump(fread($p[1], 10), feof($p[1]));
fclose($p[1]);
