<?php
// Uri\WhatWg\Url (ext/uri): the WHATWG URL parser, hosts, validation errors, withers, resolution
use Uri\WhatWg\Url;
$list = [
    'https://user:pa ss@EXAMPLE.com:443/a/./b/../c d?q=1 2&x=ä#frag ment',
    'HTTP://example.com:80',
    'http://example.com:8080/',
    'https://example.com/%7e/%2e%2E/x',
    'http://[::1]:8080/',
    'http://[0:0:0:0:0:0:0:1]/',
    'http://[1:0:0:2:0:0:0:3]/',
    'http://[::ffff:192.168.1.1]/',
    'http://192.168.0.1/',
    'http://0x7f.1/',
    'http://3232235777/',
    'http://1.2.3.4.5/',
    'http://999999999999/',
    'http://BÜCHER.de/',
    'http://xn--bcher-kva.de/',
    'http://例え.テスト/',
    'file:///C:/x/../y',
    'file://localhost/etc',
    'file:c:\\x\\y',
    'mailto:Joe@Example.com',
    'javascript:alert(1)',
    'data:text/plain,hi there',
    'foo://Host/p a?q#f',
    'foo:/x/../y',
    'blob:https://a.b/c',
    "  http://ex.com/\t\nx  ",
    'http:\\\\ex.com\\a\\b',
    'http:ex.com/x',
    'https:/ex.com',
    'http://user@/x',
    'http:///x',
    'ws://ex.com:80/',
    'wss://ex.com:443/',
    'ftp://ex.com:21/',
    'http://ex.com:65536/',
    'http://ex.com:/',
    'http://ex.com:0099/',
    'http://ex com/',
    'http://ex%20com/',
    'http://%41.com/',
    'http://a.b/?a=\'"<>`',
    'non-special://a/b?c\'d#e`f',
    'http://ex.com/#a b<>`"',
    'http://ex.com/p?#',
    'http://ex.com/../../x/.',
    'http://ex.com/a/%2e/b',
    'relative/path',
    '',
    'http://[::1',
    'http://a:b@c:d/',
    'sc://ñ.com/',
    'http://ex.com./',
    'http://-x.com/',
    'http://a..b/',
];
foreach ($list as $s) {
    $errs = [];
    $u = Url::parse($s, null, $errs);
    echo "== ", json_encode($s), "\n";
    foreach ($errs as $e) echo "  err: ", $e->type->name, ' ', json_encode($e->context), ' ', var_export($e->failure, true), "\n";
    if ($u === null) { echo "  null\n"; continue; }
    echo '  ', $u->toAsciiString(), ' | ', $u->toUnicodeString(), "\n";
    echo '  scheme=', $u->getScheme(), ' special=', var_export($u->isSpecialScheme(), true), ' user=', var_export($u->getUsername(), true), ' pass=', var_export($u->getPassword(), true),
        ' host=', var_export($u->getAsciiHost(), true), '/', var_export($u->getUnicodeHost(), true), ' ht=', $u->getHostType()?->name, ' port=', var_export($u->getPort(), true),
        ' path=', var_export($u->getPath(), true), ' query=', var_export($u->getQuery(), true), ' frag=', var_export($u->getFragment(), true), "\n";
}
try { new Url('http://ex com/'); } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), ' ', count($e->errors), ' ', $e->errors[0]->type->name, "\n"; }
$soft = [];
$u = new Url('http://user:pw@EX.com:8080/a b?q#f', null, $soft);
echo count($soft), "\n";
print_r($u); echo "\n";
echo serialize($u), "\n";
print_r(unserialize(serialize($u)));
foreach ([fn() => $u->withScheme('https'), fn() => $u->withScheme('foo'), fn() => $u->withScheme('1x'), fn() => $u->withUsername('a b'), fn() => $u->withUsername(null), fn() => $u->withPassword('p@ss'), fn() => $u->withPassword(null), fn() => $u->withHost('Other.ORG'), fn() => $u->withHost('a b'), fn() => $u->withHost(null), fn() => $u->withPort(80), fn() => $u->withPort(null), fn() => $u->withPort(70000), fn() => $u->withPath('x/../y z'), fn() => $u->withPath(''), fn() => $u->withQuery('a b#c'), fn() => $u->withQuery('?x'), fn() => $u->withQuery(null), fn() => $u->withFragment('#x y'), fn() => $u->withFragment(null), fn() => $u->withHost('[::1]')] as $f) {
    try { echo $f()->toAsciiString(), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
$b = new Url('http://a/b/c/d;p?q');
foreach (['g:h', 'g', './g', '/g', '//g', '?y', '#s', '../../../g', 'http:g', 'https:g', '\\x', '', ' x '] as $r) {
    try { echo json_encode($r), ' -> ', $b->resolve($r)->toAsciiString(), "\n"; } catch (Throwable $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
}
echo (new Url('../x', new Url('http://h/a/b/')))->toAsciiString(), "\n";
var_dump($u->equals(new Url('http://user:pw@ex.com:8080/a%20b?q#g')));
var_dump($u->equals(new Url('http://user:pw@ex.com:8080/a%20b?q#g'), \Uri\UriComparisonMode::IncludeFragment));
var_dump((new Url('http://h/p^x{y}|z'))->getPath(), (new Url('http://u^|:p{x}@h'))->getUsername(), (new Url('http://u^|:p{x}@h'))->getPassword());
var_dump((new Url('x://u^|:p{x}@h'))->toAsciiString());
var_dump(Url::parse('http://%C3%A4.com/')?->getAsciiHost());
var_dump(Url::parse('http://XN--BCHER-KVA.de/')?->getUnicodeHost());
var_dump(Url::parse('http://Straße.de/')?->getAsciiHost());
var_dump(Url::parse('http://ÉCOLE.fr/')?->getAsciiHost());
var_dump(Url::parse('http://xn--a.com/')?->getAsciiHost());
var_dump(Url::parse('foo://a%C3/')?->getUnicodeHost());
var_dump(Url::parse('foo://a<b/'));
var_dump(Url::parse('foo:///x')?->toAsciiString(), Url::parse('foo:/.//x')?->toAsciiString(), Url::parse('foo:/..//x')?->getPath());
var_dump(Url::parse('file:///C|/x')?->toAsciiString(), Url::parse('file://host/C:/x/../../..')?->toAsciiString(), Url::parse('file:/C:/../x')?->toAsciiString());
var_dump(Url::parse('http://0x100.0/')?->toAsciiString(), Url::parse('http://1.2.3/')?->toAsciiString(), Url::parse('http://08/')?->toAsciiString(), Url::parse('http://09.x/')?->toAsciiString());
var_dump(Url::parse('http://1.2.3.4./')?->toAsciiString(), Url::parse('http://[::1.2.3.4]/')?->toAsciiString(), Url::parse('http://[1::]/')?->toAsciiString(), Url::parse('http://[1:2::3:4]/')?->toAsciiString());
print_r(Url::parse('HTTPS://ex.com?a=\'b')); print_r(Url::parse('sc:\\../')); echo "\n";

$b = new Uri\WhatWg\UrlBuilder();
echo $b->setScheme('https')->setUsername('u')->setPassword('p w')->setHost('Ex.com')->setPort(8080)->setPath('/a b')->setQuery('x=1')->setFragment('f')->build()->toAsciiString(), "\n";

// relative to a base, special ports, IPv4/IPv6 hosts, file URLs, opaque paths
$base = new Uri\WhatWg\Url('http://example.org/foo/bar');
$in = ['http://example.com/././foo', 'http://example.com/foo/../../..', '/a/b/../c', 'a/./b', '//x/y', '\\\\x\\y', '?', '#', 'http://f:21/ b ? d # e ', 'http://f:00000000000000/c', 'http://f:b/c', 'http://f: /c', 'http://f:0/c', 'http://[1:0::]', 'http://[0:1:2:3:4:5:6:7:8]', 'http://[1::2::3]', 'http://[::127.0.0.1.1]', 'http://[::1.2.3.]', 'http://[1:2:3:4:5:6:7::]', 'http://[::%31]', 'http://example.com/foo%2', 'http://example.com/foo%2zbar', 'http://example.com/%7Ffp3>q<', 'http://www/foo%2Ehtml', 'http://user:pass@/', 'http://%25DOMAIN:foobar@foodomain.com/', 'http:\\\\www.google.com\\foo', 'http://foo:80/', 'http://foo:81/', 'httpa://foo:80/', 'http://foo:-80/', 'https://foo:443/', 'https://foo:80/', 'ftp://foo:21/', 'ftp://foo:80/', 'gopher://foo:70/', 'ws://foo:80/', 'ws://foo:443/', 'file://foo:80/', 'file:///../../x', 'file:..', 'file:a', 'file://localhost', 'file://C|/x', 'file:///C|', 'file:///c:', '//C|/x', 'test:test', 'test:/test', 'test://test', 'a:\t foo.com', 'http://a:b@c\\', 'ws:', 'ws:/', 'wss:a', 'https://\u{FFFD}', 'https://x/\u{0000}y', 'http://ex.com/?q=\u{1F600}', 'http://1.0x10.077.1', 'http://0x.0x.0', 'http://4294967295', 'http://4294967296', 'http://1.2.3.09', 'http://foo.09', 'http://foo.0x4', 'http://®.com', 'non-spec:/.//p', 'non-spec:/..//p', 'non-spec:/a/..//p', 'non-spec:/a/../p', 'non-spec:/p/./', 'sc://@/', 'sc://te@s:t@/', 'sc://:/', 'sc://:12/', 'sc://[/', 'sc://\\/', 'sc://]/', 'sc:/../x', 'x:\\x', 'http://example.com/\\foo\\bar', 'http://ExAmPlE.CoM', 'https://faß.ExAmPlE/', 'http://Go.com', 'data:,a b#c d', 'javascript:a b?c d#e f'];
foreach ($in as $s) {
    $e = [];
    $u = Uri\WhatWg\Url::parse($s, $base, $e);
    echo json_encode($s), ' => ', $u ? $u->toAsciiString() . ' | ' . $u->toUnicodeString() . ' ' . $u->getHostType()?->name : 'null', ' [', implode(',', array_map(fn($x) => $x->type->name . ($x->failure ? '!' : ''), $e)), "]\n";
}
