<?php
// Link checker for the documentation (docs/*.md + mkdocs.yml). Run by CI (.github/workflows/docs.yml, ci.yml).
//
//   php tools/check-docs-links.php [--external] [--strict-nav] [docs-dir]
//
// Checks, offline:
//   - every page in the mkdocs.yml nav exists;
//   - every relative link and image in a page ([text](path), ![alt](path), [ref]: path, href="", src="")
//     points to an existing file inside docs/ (links leaving docs/ are not published and are reported);
//   - every #anchor (in the same page or in another page) matches a heading (mkdocs' toc slugs, explicit
//     {#id} attributes and HTML id="" attributes);
//   - pages that are not in the nav are listed as warnings (errors with --strict-nav).
// --external also requests every http(s) link (HEAD, then GET) and reports the ones that fail.
// Exit code: 0 when nothing is broken, 1 otherwise.

declare(strict_types=1);

$args = array_slice($argv, 1);
$external = in_array('--external', $args, true);
$strictNav = in_array('--strict-nav', $args, true);
$rest = array_values(array_filter($args, fn ($a) => !str_starts_with($a, '--')));
$root = dirname(__DIR__);
$docs = realpath($rest[0] ?? "$root/docs") ?: exit("docs directory not found\n");
$mkdocs = dirname($docs) . '/mkdocs.yml';

/** mkdocs' default toc slug (Python-Markdown toc.slugify) of a heading's rendered text */
function slugify(string $text): string
{
    if (class_exists('Normalizer')) {
        $text = (string)Normalizer::normalize($text, Normalizer::FORM_KD);
    }
    $text = (string)preg_replace('/[^\x00-\x7F]/', '', $text);
    $text = strtolower(trim((string)preg_replace('/[^\w\s-]/', '', $text)));
    return (string)preg_replace('/[-\s]+/', '-', $text);
}

/** Markdown with fenced code blocks and inline code removed (links inside code are not links) */
function stripCode(string $md, bool $inline = true): string
{
    $out = [];
    $fence = null;
    foreach (explode("\n", $md) as $line) {
        if ($fence === null && preg_match('/^\s*(`{3,}|~{3,})/', $line, $m)) {
            $fence = $m[1][0];
            $out[] = '';
            continue;
        }
        if ($fence !== null) {
            if (preg_match('/^\s*' . preg_quote($fence, '/') . '{3,}\s*$/', $line)) {
                $fence = null;
            }
            $out[] = '';
            continue;
        }
        $out[] = $inline ? preg_replace('/(`+)(?:(?!\1).)+?\1/', '``', $line) : $line;
    }
    return implode("\n", $out);
}

/** @return list<string> the anchors a page defines */
function anchors(string $md): array
{
    $ids = [];
    $seen = [];
    foreach (explode("\n", stripCode($md, false)) as $line) {
        if (preg_match('/^(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $m)) {
            $h = $m[2];
            if (preg_match('/\{[^}]*#([\w:.-]+)[^}]*\}\s*$/', $h, $a)) {
                $ids[] = $a[1];
                continue;
            }
            // rendered text: links -> their text, emphasis and html tags dropped
            $h = (string)preg_replace('/!?\[([^\]]*)\]\([^)]*\)/', '$1', $h);
            $h = (string)preg_replace('/<[^>]+>/', '', $h);
            $h = str_replace(['**', '__', '*', '`'], '', $h);
            $h = html_entity_decode($h, ENT_QUOTES | ENT_HTML5);
            $slug = slugify($h);
            if (isset($seen[$slug])) {
                $seen[$slug]++;
                $slug .= '_' . $seen[$slug];
            } else {
                $seen[$slug] = 0;
            }
            $ids[] = $slug;
        }
    }
    preg_match_all('/\b(?:id|name)=["\']([^"\']+)["\']/', $md, $m);
    return array_merge($ids, $m[1]);
}

/** @return list<array{0: string, 1: int}> link targets of a page with their line numbers */
function links(string $md): array
{
    $found = [];
    foreach (explode("\n", stripCode($md)) as $i => $line) {
        $n = $i + 1;
        // [text](target "title") and ![alt](target); nested brackets in the text are allowed one level deep
        preg_match_all('/!?\[(?:[^\[\]]|\[[^\]]*\])*\]\(\s*<?([^)\s>]+)>?(?:\s+["\'][^"\']*["\'])?\s*\)/', $line, $m);
        foreach ($m[1] as $t) {
            $found[] = [$t, $n];
        }
        if (preg_match('/^\s{0,3}\[[^\]]+\]:\s*<?(\S+?)>?(?:\s|$)/', $line, $r)) {
            $found[] = [$r[1], $n];
        }
        preg_match_all('/\b(?:href|src)=["\']([^"\']+)["\']/', $line, $m);
        foreach ($m[1] as $t) {
            $found[] = [$t, $n];
        }
    }
    return $found;
}

/** @return list<string> the page paths named in mkdocs.yml's nav */
function navPages(string $yml): array
{
    $pages = [];
    $inNav = false;
    foreach (explode("\n", $yml) as $line) {
        if (preg_match('/^nav:\s*$/', $line)) {
            $inNav = true;
            continue;
        }
        if ($inNav && preg_match('/^\S/', $line)) {
            break;
        }
        if ($inNav && preg_match('/^\s*-\s*(?:.*?:\s+)?([^\s:]+\.md)\s*$/', $line, $m)) {
            $pages[] = trim($m[1], '"\'');
        }
    }
    return $pages;
}

$errors = [];
$warnings = [];
$pages = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($docs, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && $f->getExtension() === 'md') {
        $rel = substr($f->getPathname(), strlen($docs) + 1);
        if (!str_starts_with($rel, 'screens/')) {   // restored from the `screenshots` branch in CI
            $pages[$rel] = (string)file_get_contents($f->getPathname());
        }
    }
}
ksort($pages);
$anchorCache = [];
$anchorsOf = function (string $rel) use (&$anchorCache, $pages): array {
    return $anchorCache[$rel] ??= array_flip(anchors($pages[$rel]));
};

$nav = is_file($mkdocs) ? navPages((string)file_get_contents($mkdocs)) : [];
foreach ($nav as $p) {
    if (!isset($pages[$p])) {
        $errors[] = "mkdocs.yml: nav entry '$p' does not exist";
    }
}
foreach (array_keys($pages) as $p) {
    if ($nav && !in_array($p, $nav, true)) {
        $msg = "docs/$p: not in the mkdocs.yml nav";
        $strictNav ? $errors[] = $msg : $warnings[] = $msg;
    }
}

$externalLinks = [];
foreach ($pages as $rel => $md) {
    $dir = dirname($rel) === '.' ? '' : dirname($rel) . '/';
    foreach (links($md) as [$target, $line]) {
        $where = "docs/$rel:$line";
        if (preg_match('#^(https?:)?//#i', $target)) {
            $externalLinks[$target][] = $where;
            continue;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $target)) {   // mailto:, data:, javascript: ...
            continue;
        }
        [$path, $frag] = array_pad(explode('#', $target, 2), 2, null);
        $path = rawurldecode((string)preg_replace('/\?.*$/', '', (string)$path));
        if ($path === '') {
            if ($frag !== null && $frag !== '' && !isset($anchorsOf($rel)[$frag])) {
                $errors[] = "$where: #$frag: no such heading in this page";
            }
            continue;
        }
        if (str_starts_with($path, '/')) {
            $errors[] = "$where: $target: absolute path (use a path relative to the page)";
            continue;
        }
        // normalize docs-relative
        $parts = [];
        $escaped = false;
        foreach (explode('/', $dir . $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if (!$parts) {
                    $escaped = true;
                    break;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }
        $resolved = implode('/', $parts);
        if ($escaped) {
            $errors[] = "$where: $target: points outside docs/ (not published; link to GitHub instead)";
            continue;
        }
        $abs = "$docs/$resolved";
        if (str_ends_with($path, '/')) {
            $abs .= 'index.md';
            $resolved .= ($resolved === '' ? '' : '/') . 'index.md';
        }
        if (!file_exists($abs)) {
            $errors[] = "$where: $target: file not found";
            continue;
        }
        if ($frag !== null && $frag !== '' && str_ends_with($resolved, '.md') && !isset($anchorsOf($resolved)[$frag])) {
            $errors[] = "$where: $target: no heading '#$frag' in docs/$resolved";
        }
    }
}

if ($external) {
    // curl when available: it follows the HTTP(S)_PROXY settings, PHP's streams do not
    $curl = trim((string)shell_exec('command -v curl 2>/dev/null'));
    foreach ($externalLinks as $url => $where) {
        $url = str_starts_with($url, '//') ? "https:$url" : $url;
        $status = 0;
        foreach (['HEAD', 'GET'] as $method) {
            if ($curl !== '') {
                $status = (int)shell_exec(escapeshellarg($curl) . ' -s -o /dev/null -L --max-time 20 -A docs-link-check -w "%{http_code}" '
                    . ($method === 'HEAD' ? '-I ' : '') . escapeshellarg($url));
            } else {
                $ctx = stream_context_create(['http' => ['method' => $method, 'timeout' => 15, 'ignore_errors' => true,
                    'header' => "User-Agent: docs-link-check\r\n", 'follow_location' => 1]]);
                foreach (@get_headers($url, false, $ctx) ?: [] as $line) {   // the last status line after redirects
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                        $status = (int)$m[1];
                    }
                }
            }
            if ($status >= 200 && $status < 400) {
                break;
            }
        }
        if ($status < 200 || $status >= 400) {
            $errors[] = "$where[0]: $url: " . ($status ? "HTTP $status" : 'unreachable');
        }
    }
}

foreach ($warnings as $w) {
    fwrite(STDERR, "warning: $w\n");
}
foreach ($errors as $e) {
    fwrite(STDERR, "error: $e\n");
}
$n = array_sum(array_map(fn ($md) => count(links($md)), $pages));
printf("%d pages, %d links checked%s: %d broken, %d warnings\n", count($pages), $n,
    $external ? ' (with ' . count($externalLinks) . ' external)' : '', count($errors), count($warnings));
exit($errors ? 1 : 0);
