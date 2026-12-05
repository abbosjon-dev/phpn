<?php
// phpn-test: native-only (needs /bin/sh; Android has /system/bin/sh, Windows cmd.exe)

// shell_exec, exec, system, passthru (lib/shell.php on top of the runtime's __exec)
$out = shell_exec('echo hi');
var_dump($out);
$lines = ['keep'];
$last = exec('printf "one  \ntwo\n"', $lines, $code);
var_dump($last, $lines, $code);
exec('exit 3', $o, $code);
var_dump($code, $o);
$ret = system('echo sys', $code);
var_dump($ret, $code);
passthru('echo pass');
var_dump(escapeshellarg("it's a test"), escapeshellcmd("ls; rm -rf *"));
