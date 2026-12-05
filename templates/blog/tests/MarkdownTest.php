<?php
// phpn test — the markdown renderer (app/Support/Markdown.php), shared by the server and the app

use App\Support\Markdown;

test('headings, paragraphs and inline markup', function () {
    expect(Markdown::toHtml("# Hello\n\nSome **bold** and *italic* text\nwith `a < b` code."))
        ->toBe("<h1>Hello</h1>\n<p>Some <strong>bold</strong> and <em>italic</em> text with <code>a &lt; b</code> code.</p>");
});

test('lists, quotes, rules and code blocks', function () {
    $html = Markdown::toHtml("- one\n- two\n\n1. first\n2. second\n\n> quoted\n\n---\n\n```php\necho '<b>';\n```");
    expect($html)->toBe("<ul><li>one</li><li>two</li></ul>\n<ol><li>first</li><li>second</li></ol>\n"
        . "<blockquote><p>quoted</p></blockquote>\n<hr>\n<pre><code class=\"language-php\">echo &#039;&lt;b&gt;&#039;;</code></pre>");
});

test('links and images; unsafe URLs and raw HTML are not rendered', function () {
    expect(Markdown::inline('[phpn](https://example.com) ![logo](/logo.png)'))
        ->toBe('<a href="https://example.com">phpn</a> <img src="/logo.png" alt="logo">');
    expect(Markdown::inline('[x](javascript:alert(1)) <script>'))->toBe('[x](javascript:alert(1)) &lt;script&gt;');
});

test('blocks for the app and plain-text excerpts', function () {
    $blocks = Markdown::blocks("## Title\n\nFirst *paragraph* with a [link](/x).\n\n- a\n- b");
    expect($blocks)->toHaveCount(3);
    expect($blocks[0]['type'])->toBe('heading');
    expect($blocks[0]['level'])->toBe(2);
    expect($blocks[2]['items'])->toBe(['a', 'b']);
    expect(Markdown::excerpt("# T\n\nFirst *paragraph* with a [link](/x).\n\nSecond."))->toBe('First paragraph with a link.');
    expect(Markdown::excerpt(str_repeat('word ', 50), 20))->toBe('word word word word…');
});
