<?php
// Uri\Rfc3986\Uri (ext/uri): parsing, normalization, withers, resolution, equality
use Uri\Rfc3986\Uri;

$list = [
    'https://user:pa%73s@Example.COM:8080/a/./b/../c%7e%41?q=1&r=%2f#Frag',
    'HTTP://example.com',
    'http://example.com:/x',
    'mailto:John.Doe@example.com',
    'urn:oasis:names:specification:docbook:dtd:xml:4.1.2',
    '//host/path',
    '/abs/path?x',
    'rel/path#f',
    '',
    '?q',
    '#f',
    'http://[::1]:80/',
    'http://[v1.fe]/',
    'http://192.168.0.1/',
    'http://a b/',
    'http://exa%41mple.com/',
    'file:///etc/passwd',
    'http://user@host',
    'http://:pw@host',
    'foo://info.example.com?fred',
    'http://example.com/%7Euser/../x/./y/',
    'HTTP://ExAmPle.CoM/%7euser',
    'http://ex.com/a%2Fb',
    'a:b:c',
    '1http://x',
    'http://[::1',
    'http://ex.com/ä',
    'http://ex.com:99999',
    'http://ex.com:0080',
    './a:b',
    'http://ex.com/../../a',
];
foreach ($list as $s) {
    echo "== ", var_export($s, true), "\n";
    $u = Uri::parse($s);
    if ($u === null) { echo "null\n"; continue; }
    echo 'type=', $u->getUriType()?->name, ' hosttype=', $u->getHostType()?->name, "\n";
    foreach (['Scheme', 'UserInfo', 'Username', 'Password', 'Host', 'Path', 'Query', 'Fragment'] as $g) {
        $raw = 'getRaw' . $g; $n = 'get' . $g;
        echo "  $g: ", var_export($u->$raw(), true), ' / ', var_export($u->$n(), true), "\n";
    }
    echo '  port: ', var_export($u->getPort(), true), "\n";
    echo '  raw: ', $u->toRawString(), "\n  str: ", $u->toString(), "\n";
}
try { new Uri('http://[::1'); } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
$base = new Uri('http://a/b/c/d;p?q');
foreach (['g:h', 'g', './g', 'g/', '/g', '//g', '?y', 'g?y', '#s', 'g#s', 'g?y#s', ';x', 'g;x', 'g;x?y#s', '', '.', './', '..', '../', '../g', '../..', '../../', '../../g', '../../../g', '../../../../g', '/./g', '/../g', 'g.', '.g', 'g..', '..g', './../g', './g/.', 'g/./h', 'g/../h', 'g;x=1/./y', 'g;x=1/../y', 'g?y/./x', 'g?y/../x', 'g#s/./x', 'g#s/../x', 'http:g'] as $r) {
    echo $r, ' -> ', $base->resolve($r)->toString(), "\n";
}
$u = new Uri('https://example.com/path?q#f');
echo $u->withScheme('HTTP')->toRawString(), "\n";
echo $u->withHost('other.org')->toRawString(), "\n";
echo $u->withPort(81)->toRawString(), "\n";
echo $u->withPath('/new')->toRawString(), "\n";
echo $u->withQuery(null)->toRawString(), "\n";
try { echo $u->withFragment('x y')->toRawString(), "\n"; } catch (Throwable $e) { echo $e->getMessage(), "\n"; }
echo $u->withUserInfo('a:b')->toRawString(), "\n";
foreach ([fn() => $u->withScheme('1x'), fn() => $u->withHost('a b'), fn() => $u->withPath('nope'), fn() => $u->withFragment('#'), fn() => $u->withQuery('a#b'), fn() => $u->withPort(-1)] as $f) {
    try { echo $f()->toRawString(), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
var_dump($u->equals(new Uri('HTTPS://EXAMPLE.com/path?q#g')));
var_dump($u->equals(new Uri('HTTPS://EXAMPLE.com/path?q#g'), \Uri\UriComparisonMode::IncludeFragment));
var_dump($u->equals(new Uri('https://example.com/%70ath?q')));
print_r($u); echo "\n";
echo serialize($u), "\n";
print_r(unserialize(serialize($u)));
foreach (['/a/../b', 'a/./b/../c', '../x', 'http://h/a/%2e%2E/b', 'HTTP://H/%7e%7E%3a%3A?%7e%3a#%7e%3a', 'http://[::A:b]/', 'http://[1:2:3:4:5:6:7:8]/', 'http://[::ffff:1.2.3.4]/', 'http://[V7.X]/', 'http://u%7e:p%3a@h', 'http://h:/', 'http://h:00/', 'x://h/%c3%a4', 'http://a/b?c?d/e', 'http://a/b#c?d/e', 'http://h//a', '//', '///a', 'http:', 'http:/a', 'http:a/../b', 'mailto:%7e', 'http://%41/', 'HtTp://h', 'http://1.2.3.256/', 'http://01.2.3.4/', 'http://h/a b', "http://h/\x7f", 'http://h/[x]', 'http://h?[x]', 'http://h#[x]', 'http://h/%zz', 'http://h/%4', 'http://a@b@c/', 'http://h:a/', 'http://[::1]x/', 'a/b:c', ':a', 'http://h/a;b=c,d'] as $s) {
    $u = Uri::parse($s);
    if (!$u) { echo var_export($s, true), " null\n"; continue; }
    echo var_export($s, true), ' raw=', $u->toRawString(), ' str=', $u->toString(), ' host=', var_export($u->getHost(), true), '/', var_export($u->getRawHost(), true), ' ht=', $u->getHostType()?->name, ' port=', var_export($u->getPort(), true), ' user=', var_export($u->getUsername(), true), ' pass=', var_export($u->getPassword(), true), ' path=', var_export($u->getPath(), true), "\n";
}
print_r(new Uri('HTTP://A%41/%7e?%7e#%7e')); echo "\n";
$b = new Uri('HTTP://H/a/b?q');
foreach (['../%7e', 'C', '//X/./y', 'z:./a/../b'] as $r) { $x = $b->resolve($r); echo $x->toRawString(), ' | ', $x->toString(), "\n"; }
echo (new Uri('c/d', new Uri('http://h/a/b')))->toRawString(), "\n";
var_dump(Uri::parse('x', new Uri('/rel')));
try { new Uri('x', new Uri('rel')); } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
$u = new Uri('http://h/p');
foreach ([fn() => $u->withScheme(null), fn() => $u->withHost(null), fn() => $u->withHost(''), fn() => $u->withUserInfo(null), fn() => $u->withPort(null), fn() => $u->withUserInfo('a@b'), fn() => $u->withHost('[::1]'), fn() => $u->withHost('A%41'), fn() => $u->withPath(''), fn() => $u->withPath('//x'), fn() => (new Uri('a/b'))->withScheme('h'), fn() => (new Uri('/p'))->withPort(8), fn() => (new Uri('/p'))->withUserInfo('u'), fn() => (new Uri('x:p'))->withHost('h'), fn() => (new Uri('/p'))->withPath('a:b'), fn() => $u->withQuery('?a/b'), fn() => $u->withPort(65536)] as $f) {
    try { $x = $f(); echo $x->toRawString(), ' | ', $x->toString(), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}

$b = new \Uri\Rfc3986\UriBuilder();
echo $b->setScheme('https')->setUserInfo('u:p')->setHost('Ex.com')->setPort(8080)->setPath('/a/b')->setQuery('x=1')->setFragment('f')->build()->toRawString(), "\n";
echo $b->reset()->setPath('c')->build(new Uri('http://h/a/b'))->toString(), "\n";
foreach ([fn() => $b->setPath('/a b'), fn() => $b->setScheme('1'), fn() => $b->reset()->setPort(1)->build()] as $f) {
    try { $f(); echo "ok\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
