<?php
// preg_* fast paths for simple patterns (literals, one character class with an optional +), /u subjects checked
// once per call, preg_match/preg_match_all without $matches, and the same patterns through PCRE2 for comparison.

function show($label, $v)
{
    echo $label, ': ', json_encode($v), "\n";
}

$subjects = ['', 'a', 'abc', 'a,b,,c', ',,', 'foo.php bar.php', "x\ty\n z\r\n", 'AbCaBc', "tab\x0bvt\x0cff",
    'a/b?c=d e', '[x]-^y\\z', "nul\0byte\0", 'héllo wörld', 'Straße KELVIN k', str_repeat('ab ', 50)];
$patterns = ['/,/', '/, /', '/foo\.php/', '/\//', '/\\\\/', '/a/', '/b/i', '/\s+/', '/\s/', '/\d+/', '/\w+/', '/\W/',
    '/[,;]/', '/[,;]+/', '/[\s\/?=]+/', '/[a-c]+/', '/[a-c]+/i', '/[^a-c]+/', '/[^a]/i', '/[]x]+/', '/[x-]+/',
    '/[\]\-^]+/', '/\t/', '/\n/', '/\./', '/ +/', '/[A-Z]/', '/[0-9a-f]+/', '/\0/', '/[\0]/', '/\S+/', '/\D+/',
    '/ö/u', '/[ab]+/u', '/[a-z]+/iu', '/[ks]/iu', '/\s+/u', '/wörld/u', '/[^ab]/u', '/./', '/a+/', '/k/i'];
foreach ($patterns as $p) {
    foreach ($subjects as $si => $s) {
        $r = [];
        $r[] = preg_match($p, $s, $m);
        $r[] = $m;
        $r[] = preg_match($p, $s, $m, PREG_OFFSET_CAPTURE, 2);
        $r[] = $m;
        $r[] = preg_match_all($p, $s, $m);
        $r[] = $m;
        $r[] = preg_match_all($p, $s, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $r[] = $m;
        $r[] = preg_match_all($p, $s);
        $r[] = preg_match($p, $s);
        $r[] = preg_split($p, $s);
        $r[] = preg_split($p, $s, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE);
        $r[] = preg_split($p, $s, 2);
        $r[] = preg_replace($p, '<$0>', $s);
        $r[] = preg_replace($p, '#', $s, 1, $count);
        $r[] = $count;
        $r[] = preg_replace_callback($p, fn ($x) => strtoupper($x[0]) . '|', $s);
        $r[] = preg_grep($p, [$s, 'zz', '1 2']);
        $r[] = preg_last_error();
        show("$p #$si", $r);
    }
}

// invalid UTF-8 with /u: errors as before
foreach (["ab\xffcd", "\xc3", "ok \xed\xa0\x80", "\xf4\x90\x80\x80", "\xe0\x80\x80", "é"] as $bad) {
    show('bad', [preg_match('/b/u', $bad, $m), preg_last_error(), $m, preg_match_all('/\w/u', $bad, $m), preg_last_error(),
        preg_split('/c/u', $bad), preg_replace('/a/u', 'x', $bad), preg_last_error_msg()]);
}
// an offset inside a UTF-8 character
show('offset', [preg_match('/./u', 'é', $m, 0, 1), preg_last_error(), preg_match('/l/u', 'héllo', $m, 0, 2), preg_last_error()]);
show('offset2', [preg_match('/l/u', 'héllo', $m, PREG_OFFSET_CAPTURE, 3), $m, preg_last_error()]);

// a long /u subject: many matches (used to re-check the whole rest of the subject for every match)
$u = str_repeat('héllo wörld ünïcode ', 20000);
show('long', [preg_match_all('/\w+/u', $u, $m), count($m[0]), $m[0][59999], strlen(preg_replace('/ö/u', 'o', $u)),
    count(preg_split('/\s+/u', $u)), preg_match_all('/(?<w>ü\w+)/u', $u, $m), $m['w'][5]]);
$big = str_repeat('item,', 100000);
show('big', [count(preg_split('/,/', $big)), preg_match_all('/item/', $big), strlen(preg_replace('/[,]/', ';;', $big))]);
