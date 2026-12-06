<?php

declare(strict_types=1);

namespace Phpn\Lsp;

use Phpn\CompileError;
use Phpn\Driver;

require_once __DIR__ . '/Scanner.php';
require_once __DIR__ . '/Index.php';
require_once __DIR__ . '/Analyzer.php';
require_once __DIR__ . '/Tpl.php';

/**
 * phpn lsp — Language Server Protocol 3.17 over stdio, for .php and .tpl files.
 *
 * Diagnostics: syntax errors from phpn's Lexer/Parser and "not available in phpn" warnings while typing; the full
 * compiler check (the same as `phpn check`, unsaved buffers included) on open, on save and after a pause in typing.
 * Hover, go to definition, completion, signature help, document/workspace symbols, references and rename.
 */
final class Server
{
    private const KIND = ['method' => 2, 'function' => 3, 'builtin' => 3, 'prop' => 10, 'var' => 6, 'class' => 7, 'interface' => 8,
        'trait' => 7, 'enum' => 13, 'const' => 21, 'case' => 20, 'keyword' => 14, 'tag' => 10, 'component' => 7, 'attr' => 5, 'file' => 17];
    private const SYMBOL = ['class' => 5, 'interface' => 11, 'trait' => 5, 'enum' => 10, 'method' => 6, 'prop' => 7, 'const' => 14,
        'case' => 22, 'function' => 12, 'var' => 13, 'route' => 24, 'file' => 1];

    private Index $index;
    private Analyzer $an;
    /** @var array<string, array{uri: string, path: string, text: string, version: int, lang: string}> */
    private array $docs = [];
    private string $inBuf = '';
    private bool $shutdown = false;
    private bool $exit = false;
    /** @var array<string, float> uri -> when to run the full check */
    private array $checkDue = [];
    /** @var array<string, list<string>> uri -> uris that got diagnostics from its last full check */
    private array $checkOwned = [];
    /** @var array<string, list<array>> uri -> quick diagnostics */
    private array $quick = [];
    /** @var array<string, list<array>> uri -> full check diagnostics */
    private array $full = [];
    private float $debounce = 1.0;
    /** @var resource */
    private $in;
    /** @var resource */
    private $out;

    public function __construct(private readonly string $root, $in = null, $out = null)
    {
        $this->in = $in ?? STDIN;
        $this->out = $out ?? STDOUT;
        $this->index = new Index($root);
        $this->an = new Analyzer($this->index);
        if (getenv('PHPN_LSP_DEBOUNCE') !== false) {
            $this->debounce = (float)getenv('PHPN_LSP_DEBOUNCE');
        }
    }

    public function run(): int
    {
        ini_set('display_errors', 'stderr');
        stream_set_blocking($this->in, false);
        while (!$this->exit) {
            $r = [$this->in];
            $w = $e = null;
            $timeout = $this->checkDue ? max(0, (int)((min($this->checkDue) - microtime(true)) * 1e6)) : 500000;
            $n = @stream_select($r, $w, $e, 0, min($timeout, 500000));
            if ($n === false) {
                break;
            }
            if ($n > 0) {
                $chunk = fread($this->in, 1 << 20);
                if (($chunk === '' || $chunk === false) && feof($this->in)) {
                    break;
                }
                $this->inBuf .= (string)$chunk;
                while (($msg = $this->nextMessage()) !== null) {
                    $this->handle($msg);
                }
                continue; // keep reading while the client is sending (typing)
            }
            foreach ($this->checkDue as $uri => $at) {
                if ($at <= microtime(true)) {
                    unset($this->checkDue[$uri]);
                    if (isset($this->docs[$uri])) {
                        $this->fullCheck($uri);
                    }
                }
            }
        }
        return $this->shutdown ? 0 : 1;
    }

    // ------------------------------------------------------------------ JSON-RPC

    private function nextMessage(): ?array
    {
        $p = strpos($this->inBuf, "\r\n\r\n");
        if ($p === false || !preg_match('/Content-Length:\s*(\d+)/i', substr($this->inBuf, 0, $p), $m)) {
            return null;
        }
        $len = (int)$m[1];
        if (strlen($this->inBuf) < $p + 4 + $len) {
            return null;
        }
        $body = substr($this->inBuf, $p + 4, $len);
        $this->inBuf = substr($this->inBuf, $p + 4 + $len);
        $msg = json_decode($body, true);
        return is_array($msg) ? $msg : ['jsonrpc' => '2.0', 'id' => null, 'method' => '$/invalid'];
    }

    private function send(array $msg): void
    {
        $msg = ['jsonrpc' => '2.0'] + $msg;
        $json = json_encode($msg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
        fwrite($this->out, 'Content-Length: ' . strlen($json) . "\r\n\r\n" . $json);
        fflush($this->out);
    }

    private function notify(string $method, array $params): void
    {
        $this->send(['method' => $method, 'params' => $params]);
    }

    private function handle(array $msg): void
    {
        $method = $msg['method'] ?? null;
        $id = $msg['id'] ?? null;
        $params = $msg['params'] ?? [];
        if ($method === null) {
            return; // a response to something we sent
        }
        try {
            $result = $this->dispatch($method, $params);
            if ($id !== null) {
                $this->send(['id' => $id, 'result' => $result]);
            }
        } catch (\Throwable $e) {
            if ($id !== null) {
                $this->send(['id' => $id, 'error' => ['code' => $e instanceof \InvalidArgumentException ? -32602 : -32603, 'message' => $e->getMessage()]]);
            } else {
                fwrite(STDERR, "phpn lsp: $method: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n");
            }
        }
    }

    private function dispatch(string $method, array $p): mixed
    {
        switch ($method) {
            case 'initialize':
                return $this->initialize($p);
            case 'initialized':
            case '$/cancelRequest':
            case '$/setTrace':
            case 'workspace/didChangeConfiguration':
            case 'workspace/didChangeWatchedFiles':
                return null;
            case 'shutdown':
                $this->shutdown = true;
                return null;
            case 'exit':
                $this->exit = true;
                return null;
            case 'textDocument/didOpen':
                $d = $p['textDocument'];
                $this->open($d['uri'], (string)$d['text'], (int)($d['version'] ?? 0));
                $this->checkDue[$d['uri']] = microtime(true);
                return null;
            case 'textDocument/didChange':
                $uri = $p['textDocument']['uri'];
                $text = $this->docs[$uri]['text'] ?? '';
                foreach ($p['contentChanges'] as $c) {
                    $text = isset($c['range']) ? $this->applyEdit($text, $c['range'], (string)$c['text']) : (string)$c['text'];
                }
                $this->open($uri, $text, (int)($p['textDocument']['version'] ?? 0));
                $this->checkDue[$uri] = microtime(true) + $this->debounce;
                return null;
            case 'textDocument/didSave':
                $uri = $p['textDocument']['uri'];
                if (isset($p['text'])) {
                    $this->open($uri, (string)$p['text'], $this->docs[$uri]['version'] ?? 0);
                }
                $this->checkDue[$uri] = microtime(true);
                return null;
            case 'textDocument/didClose':
                $uri = $p['textDocument']['uri'];
                $path = $this->docs[$uri]['path'] ?? null;
                unset($this->docs[$uri], $this->checkDue[$uri], $this->quick[$uri]);
                if ($path !== null && is_file($path) && str_ends_with($path, '.php')) {
                    $this->index->update($path, (string)file_get_contents($path));
                }
                foreach (array_merge([$uri], $this->checkOwned[$uri] ?? []) as $u) {
                    unset($this->full[$u]);
                    $this->publish($u);
                }
                return null;
            case 'textDocument/hover':
                return $this->hover($p['textDocument']['uri'], $p['position']);
            case 'textDocument/definition':
                return $this->definition($p['textDocument']['uri'], $p['position']);
            case 'textDocument/completion':
                return $this->completion($p['textDocument']['uri'], $p['position']);
            case 'textDocument/signatureHelp':
                return $this->signatureHelp($p['textDocument']['uri'], $p['position']);
            case 'textDocument/documentSymbol':
                return $this->documentSymbols($p['textDocument']['uri']);
            case 'workspace/symbol':
                return $this->workspaceSymbols((string)($p['query'] ?? ''));
            case 'textDocument/references':
                return $this->references($p['textDocument']['uri'], $p['position'], (bool)($p['context']['includeDeclaration'] ?? true));
            case 'textDocument/prepareRename':
                return $this->prepareRename($p['textDocument']['uri'], $p['position']);
            case 'textDocument/rename':
                return $this->rename($p['textDocument']['uri'], $p['position'], (string)$p['newName']);
        }
        if (str_starts_with($method, '$/')) {
            return null;
        }
        throw new \BadMethodCallException("method not found: $method");
    }

    private function initialize(array $p): array
    {
        $rootUri = $p['rootUri'] ?? ($p['workspaceFolders'][0]['uri'] ?? null);
        $this->index->indexLibrary();
        if ($rootUri !== null) {
            $root = self::uriToPath($rootUri);
            if (is_dir($root)) {
                $this->index->indexWorkspace($root);
            }
        }
        return [
            'capabilities' => [
                'positionEncoding' => 'utf-16',
                'textDocumentSync' => ['openClose' => true, 'change' => 1, 'save' => ['includeText' => true]],
                'hoverProvider' => true,
                'definitionProvider' => true,
                'referencesProvider' => true,
                'documentSymbolProvider' => true,
                'workspaceSymbolProvider' => true,
                'renameProvider' => ['prepareProvider' => true],
                'completionProvider' => ['triggerCharacters' => ['>', ':', '$', '{', ' ', '/', '\\'], 'resolveProvider' => false],
                'signatureHelpProvider' => ['triggerCharacters' => ['(', ','], 'retriggerCharacters' => [',']],
            ],
            'serverInfo' => ['name' => 'phpn', 'version' => '0.1'],
        ];
    }

    // ------------------------------------------------------------------ documents and positions

    public static function uriToPath(string $uri): string
    {
        if (str_starts_with($uri, 'file://')) {
            $p = rawurldecode(substr($uri, 7));
            return preg_match('#^/[A-Za-z]:#', $p) ? substr($p, 1) : $p;
        }
        return $uri;
    }

    public static function pathToUri(string $path): string
    {
        return 'file://' . implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private function open(string $uri, string $text, int $version): void
    {
        $path = self::uriToPath($uri);
        $lang = str_ends_with(strtolower($path), '.tpl') ? 'tpl' : 'php';
        $this->docs[$uri] = ['uri' => $uri, 'path' => $path, 'text' => $text, 'version' => $version, 'lang' => $lang];
        if ($lang === 'php') {
            $this->index->update($path, $text);
        }
        $this->quick[$uri] = $lang === 'php' ? $this->quickPhp($path, $text) : $this->quickTpl($path, $text);
        $this->publish($uri);
    }

    private function scanner(string $uri): Scanner
    {
        $d = $this->docs[$uri] ?? throw new \InvalidArgumentException("document not open: $uri");
        return $this->index->files[$d['path']] ?? $this->index->update($d['path'], $d['text']);
    }

    private function applyEdit(string $text, array $range, string $new): string
    {
        $a = $this->offsetIn($text, $range['start']);
        $b = $this->offsetIn($text, $range['end']);
        return substr($text, 0, $a) . $new . substr($text, $b);
    }

    /** byte offset of an LSP position (UTF-16 character) in $text */
    private function offsetIn(string $text, array $pos): int
    {
        $line = (int)$pos['line'];
        $off = 0;
        for ($i = 0; $i < $line; $i++) {
            $nl = strpos($text, "\n", $off);
            if ($nl === false) {
                return strlen($text);
            }
            $off = $nl + 1;
        }
        $end = strpos($text, "\n", $off);
        $lineText = substr($text, $off, $end === false ? null : $end - $off);
        return $off + self::byteCol($lineText, (int)$pos['character']);
    }

    private static function byteCol(string $line, int $utf16): int
    {
        if ($utf16 <= 0) {
            return 0;
        }
        if (!preg_match('/[\x80-\xff]/', $line)) {
            return min($utf16, strlen($line));
        }
        $units = 0;
        $len = strlen($line);
        for ($i = 0; $i < $len && $units < $utf16;) {
            $c = ord($line[$i]);
            $bytes = $c < 0x80 ? 1 : ($c < 0xE0 ? 2 : ($c < 0xF0 ? 3 : 4));
            $units += $bytes === 4 ? 2 : 1;
            $i += $bytes;
        }
        return $i;
    }

    private static function utf16Col(string $line, int $byte): int
    {
        $prefix = substr($line, 0, $byte);
        if (!preg_match('/[\x80-\xff]/', $prefix)) {
            return $byte;
        }
        return (int)(strlen((string)mb_convert_encoding($prefix, 'UTF-16LE', 'UTF-8')) / 2);
    }

    private function lineOf(string $path, int $line): string
    {
        foreach ($this->docs as $d) {
            if ($d['path'] === $path) {
                return explode("\n", $d['text'])[$line] ?? '';
            }
        }
        static $cache = [];
        $cache[$path] ??= is_file($path) ? file($path, FILE_IGNORE_NEW_LINES) : [];
        return $cache[$path][$line] ?? '';
    }

    /** LSP range for a 0-based line and byte columns */
    private function range(string $path, int $line, int $col, int $len): array
    {
        $text = $this->lineOf($path, $line);
        return ['start' => ['line' => $line, 'character' => self::utf16Col($text, $col)],
            'end' => ['line' => $line, 'character' => self::utf16Col($text, $col + $len)]];
    }

    private function location(array $sym): array
    {
        return ['uri' => self::pathToUri($sym['file']), 'range' => $this->range($sym['file'], $sym['line'], $sym['col'], $sym['len'] ?? 0)];
    }

    private function docOffset(string $uri, array $pos): int
    {
        return $this->offsetIn($this->docs[$uri]['text'] ?? '', $pos);
    }

    // ------------------------------------------------------------------ diagnostics

    private function diag(int $line, int $col, int $len, string $msg, int $severity, string $path, ?string $code = null): array
    {
        $d = ['range' => $this->range($path, max(0, $line), max(0, $col), max(1, $len)), 'severity' => $severity, 'source' => 'phpn', 'message' => $msg];
        if ($code !== null) {
            $d['code'] = $code;
        }
        return $d;
    }

    private function publish(string $uri): void
    {
        $all = array_merge($this->quick[$uri] ?? [], $this->full[$uri] ?? []);
        // the same message at the same place from both passes: keep one
        $seen = [];
        $out = [];
        foreach ($all as $d) {
            $k = $d['range']['start']['line'] . "\0" . $d['message'];
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $out[] = $d;
            }
        }
        $this->notify('textDocument/publishDiagnostics', ['uri' => $uri, 'diagnostics' => $out]
            + (isset($this->docs[$uri]) ? ['version' => $this->docs[$uri]['version']] : []));
    }

    /** while typing: syntax (phpn's lexer and parser) and features phpn does not compile */
    private function quickPhp(string $path, string $text): array
    {
        $out = [];
        try {
            $tokens = (new \Phpn\Lexer($text, $path))->tokenize();
            (new \Phpn\Parser($tokens, $path))->parseProgram();
        } catch (CompileError $e) {
            $line = max(1, $e->srcLine) - 1;
            $lineText = explode("\n", $text)[$line] ?? '';
            $col = $e->srcCol > 0 ? $e->srcCol - 1 : (strlen($lineText) - strlen(ltrim($lineText)));
            preg_match('/^(\$?\w+|\S)/', substr($lineText, $col), $m);
            $out[] = $this->diag($line, $col, strlen($m[1] ?? 'x'), $e->getMessage(), 1, $path, 'syntax');
        } catch (\Throwable $e) {
            // a parser crash must not take the server down
        }
        $errLines = array_flip(array_map(fn ($d) => $d['range']['start']['line'], $out));
        $s = $this->index->files[$path] ?? new Scanner($path, $text);
        $t = $s->toks;
        foreach ($t as $i => $tok) {
            $prev = $t[$i - 1] ?? null;
            $next = $t[$i + 1] ?? null;
            [$line, $col] = $s->lc($tok->pos);
            if (isset($errLines[$line])) {
                continue; // the parser already reports this line
            }
            if ($tok->id === T_EVAL) {
                $out[] = $this->diag($line, $col, 4, 'eval() is not supported: phpn compiles the program ahead of time', 2, $path, 'unsupported');
            } elseif ($tok->text === '$' && $next !== null && ($next->id === T_VARIABLE || $next->text === '{')) {
                $out[] = $this->diag($line, $col, 1 + strlen($next->text), 'variable variables ($$name) are not supported by phpn', 2, $path, 'unsupported');
            } elseif ($tok->id === T_GOTO) {
                $out[] = $this->diag($line, $col, 4, 'goto is not supported by phpn', 2, $path, 'unsupported');
            } elseif (in_array($tok->id, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
                for ($j = $i + 1; isset($t[$j]) && $t[$j]->text !== ';'; $j++) {
                    if ($t[$j]->id === T_VARIABLE) {
                        $out[] = $this->diag($line, $col, strlen($tok->text), 'dynamic include: phpn needs a path known at compile time (e.g. __DIR__ . \'/file.php\')', 2, $path, 'unsupported');
                        break;
                    }
                }
            } elseif ($tok->id === T_STRING && $next !== null && $next->text === '(' && ($prev === null || !in_array($prev->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST], true))) {
                $lc = strtolower($tok->text);
                if (in_array($lc, ['compact', 'extract', 'get_defined_vars', 'func_get_args', 'func_get_arg', 'func_num_args'], true)) {
                    $out[] = $this->diag($line, $col, strlen($tok->text), "$lc() makes phpn keep every local of this function as a generic Value (no native int/float locals)", 3, $path, 'performance');
                } elseif (function_exists($lc) && !$this->an->isKnownFunction($lc) && $this->index->func($tok->text, $s->nsAt($i), $s->useFns) === null) {
                    $out[] = $this->diag($line, $col, strlen($tok->text), "$lc() is a PHP function that phpn does not provide (see docs/language/limitations.md)", 2, $path, 'unsupported');
                }
            }
        }
        return $out;
    }

    private function quickTpl(string $path, string $text): array
    {
        $tpl = new Tpl($path, $text);
        try {
            $views = $tpl->viewsDir();
            $proj = new \Phpn\Dialect\Project($views);
            (new \Phpn\Dialect\TplCompiler($proj, $path, $text))->compile();
        } catch (CompileError $e) {
            return [$this->tplError($e, $path, $text)];
        } catch (\Throwable $e) {
            return [];
        }
        return [];
    }

    private function tplError(CompileError $e, string $path, string $text): array
    {
        $msg = $e->getMessage();
        $line = 0;
        if (preg_match('/^(.*?\.tpl):(\d+): (.*)$/s', $msg, $m)) {
            $line = (int)$m[2] - 1;
            $msg = $m[3];
        } elseif ($e->srcLine > 0) {
            $line = $e->srcLine - 1;
        }
        $lineText = explode("\n", $text)[$line] ?? '';
        $col = strlen($lineText) - strlen(ltrim($lineText));
        return $this->diag($line, $col, max(1, strlen(trim($lineText))), $msg, 1, $path, 'template');
    }

    /** the compiler itself (phpn check), with unsaved buffers of open documents */
    private function fullCheck(string $uri): void
    {
        $doc = $this->docs[$uri];
        $entry = $doc['path'];
        if ($doc['lang'] === 'tpl') {
            $root = Driver::projectRootFor($entry);
            $isWeb = str_contains($entry, '/views/web/');
            $entry = null;
            foreach ($isWeb ? ['server.php', 'main.php'] : ['main.php', 'server.php'] as $f) {
                if (is_file("$root/$f")) {
                    $entry = "$root/$f";
                    break;
                }
            }
            if ($entry === null) {
                return;
            }
        } elseif (!is_file($entry) && !isset($this->docs[$uri])) {
            return;
        }
        $driver = new Driver($this->root);
        $sources = [];
        foreach ($this->docs as $d) {
            $real = realpath($d['path']) ?: $d['path'];
            if ($d['lang'] === 'php') {
                $sources[$real] = $d['text'];
            }
        }
        try {
            $prop = new \ReflectionProperty(Driver::class, 'sources');
            $prop->setValue($driver, $sources);
        } catch (\ReflectionException) {
        }
        \Phpn\Dialect\Tpl::reset();
        $byUri = [];
        ob_start();
        try {
            if (!is_file($entry)) {
                // a new, never saved file: the compiler reads includes relative to it, so write nothing and skip
                throw new \RuntimeException('unsaved');
            }
            $driver->compileToC($entry);
        } catch (CompileError $e) {
            $file = $e->srcFile !== '' ? $e->srcFile : (preg_match('/^(.*?\.tpl):\d+:/', $e->getMessage(), $m) ? $m[1] : $doc['path']);
            $text = null;
            foreach ($this->docs as $d) {
                if ((realpath($d['path']) ?: $d['path']) === (realpath($file) ?: $file)) {
                    $text = $d['text'];
                    $file = $d['path'];
                }
            }
            $text ??= (string)@file_get_contents($file);
            if (str_ends_with($file, '.tpl')) {
                $diag = $this->tplError($e, $file, $text);
            } else {
                $line = max(1, $e->srcLine) - 1;
                $lineText = explode("\n", $text)[$line] ?? '';
                if ($e->srcCol > 0) {
                    $col = $e->srcCol - 1;
                    preg_match('/^(\$?[\w\\\\]+|\S)/', substr($lineText, $col), $mm);
                    $len = strlen($mm[1] ?? 'x');
                } else {
                    [$col, $len] = self::spanFromMessage($e->getMessage(), $lineText);
                }
                $diag = $this->diag($line, $col, $len, $e->getMessage() . ($e->hint !== '' ? "\n" . $e->hint : ''), 1, $file, 'compile');
            }
            $byUri[self::pathToUri($file)][] = $diag;
        } catch (\Throwable $e) {
            if ($e->getMessage() !== 'unsaved') {
                fwrite(STDERR, "phpn lsp: check failed: {$e->getMessage()}\n");
            }
        } finally {
            ob_end_clean();
        }
        $before = $this->checkOwned[$uri] ?? [];
        foreach ($before as $u) {
            unset($this->full[$u]);
        }
        unset($this->full[$uri]);
        $this->checkOwned[$uri] = array_keys($byUri);
        foreach ($byUri as $u => $list) {
            $this->full[$u] = $list;
        }
        foreach (array_unique(array_merge([$uri], $before, array_keys($byUri))) as $u) {
            $this->publish($u);
        }
    }

    /** the part of the line a compile error is about: "quoted", name(), $var from the message */
    private static function spanFromMessage(string $msg, string $line): array
    {
        if (preg_match_all('/"([^"]+)"|\b([A-Za-z_][\w\\\\]*)\(\)|(\$\w+)|([A-Za-z_]\w*::\w+)/', $msg, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $needle = $m[1] !== '' ? $m[1] : ($m[2] !== '' ? $m[2] : ($m[3] ?? '') . ($m[4] ?? ''));
                $short = ltrim((string)strrchr('\\' . $needle, '\\'), '\\');
                foreach ([$needle, $short, preg_replace('/^.*::/', '', $needle)] as $n) {
                    if ($n !== '' && ($p = stripos($line, $n)) !== false) {
                        return [$p, strlen($n)];
                    }
                }
            }
        }
        $indent = strlen($line) - strlen(ltrim($line));
        return [$indent, max(1, strlen(trim($line)))];
    }

    // ------------------------------------------------------------------ symbol at a position

    /**
     * What the token at the offset refers to: ['kind' => function|builtin|class|method|prop|const|var|view|component, 'sym' => ...,
     * 'name' => as written, 'tok' => token index, 'class' => owning class]
     */
    private function symbolAt(Scanner $s, int $offset, ?\Closure $vars = null): ?array
    {
        $i = $s->tokenAt($offset);
        if ($i === null) {
            return null;
        }
        $t = $s->toks[$i];
        $prev = $s->toks[$i - 1] ?? null;
        $next = $s->toks[$i + 1] ?? null;
        if ($t->id === T_VARIABLE) {
            $name = substr($t->text, 1);
            if ($name === 'this') {
                $cls = $this->an->classAt($s, $i) ?? ($vars !== null ? $vars('this', $i) : null);
                return ['kind' => 'var', 'name' => $name, 'tok' => $i, 'type' => $cls, 'sym' => null];
            }
            if ($prev !== null && $prev->id === T_DOUBLE_COLON) {
                $cls = $this->an->staticClass($s, $i - 2, $vars);
                $p = $cls !== null ? $this->index->prop($cls, $name) : null;
                return $p !== null ? ['kind' => 'prop', 'name' => $name, 'tok' => $i, 'sym' => $p, 'class' => $cls] : null;
            }
            // property declaration
            $cls = $this->an->classAt($s, $i);
            if ($cls !== null && $this->an->scopeAt($s, $i) === null) {
                $p = $this->index->prop($cls, $name);
                if ($p !== null && $p['file'] === $s->file) {
                    return ['kind' => 'prop', 'name' => $name, 'tok' => $i, 'sym' => $p, 'class' => $cls];
                }
            }
            $type = $vars !== null ? $vars($name, $i) : $this->an->varType($s, $name, $i);
            return ['kind' => 'var', 'name' => $name, 'tok' => $i, 'type' => $type, 'sym' => null];
        }
        if ($t->id === T_CONSTANT_ENCAPSED_STRING) {
            return $this->stringTarget($s, $i);
        }
        if (!in_array($t->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_STATIC, T_CLASS], true)) {
            return null;
        }
        $name = $t->text;
        if ($prev !== null && ($prev->id === T_OBJECT_OPERATOR || $prev->id === T_NULLSAFE_OBJECT_OPERATOR)) {
            $cls = $this->an->classOf($this->an->exprType($s, $i - 2, $vars), $this->an->classAt($s, $i));
            if ($cls === null) {
                return null;
            }
            if ($next !== null && $next->text === '(') {
                $m = $this->index->method($cls, $name);
                return $m !== null ? ['kind' => 'method', 'name' => $name, 'tok' => $i, 'sym' => $m, 'class' => $cls] : null;
            }
            $p = $this->index->prop($cls, $name);
            return $p !== null ? ['kind' => 'prop', 'name' => $name, 'tok' => $i, 'sym' => $p, 'class' => $cls] : null;
        }
        if ($prev !== null && $prev->id === T_DOUBLE_COLON) {
            $cls = $this->an->staticClass($s, $i - 2, $vars);
            if ($cls === null) {
                return null;
            }
            if ($next !== null && $next->text === '(') {
                $m = $this->index->method($cls, $name);
                return $m !== null ? ['kind' => 'method', 'name' => $name, 'tok' => $i, 'sym' => $m, 'class' => $cls] : null;
            }
            if (strtolower($name) === 'class') {
                $c = $this->an->findClass($cls);
                return $c !== null ? ['kind' => 'class', 'name' => $cls, 'tok' => $i, 'sym' => $c] : null;
            }
            $k = $this->index->constant($cls, $name);
            return $k !== null ? ['kind' => 'const', 'name' => $name, 'tok' => $i, 'sym' => $k, 'class' => $cls] : null;
        }
        if ($prev !== null && $prev->id === T_FUNCTION) {
            $cls = $this->an->classAt($s, $i);
            $sc = $this->an->scopeAt($s, $i + 2);
            if ($sc !== null && $sc['sym'] !== null && $sc['decl'] === $i - 1) {
                return ['kind' => $sc['kind'] === 'method' ? 'method' : 'function', 'name' => $name, 'tok' => $i, 'sym' => $sc['sym'], 'class' => $cls];
            }
            if ($cls !== null && ($m = $this->index->method($cls, $name)) !== null) {
                return ['kind' => 'method', 'name' => $name, 'tok' => $i, 'sym' => $m, 'class' => $cls];
            }
            $f = $this->index->func($name, $s->nsAt($i));
            return $f !== null ? ['kind' => 'function', 'name' => $name, 'tok' => $i, 'sym' => $f] : null;
        }
        if ($prev !== null && $prev->id === T_CONST) {
            $cls = $this->an->classAt($s, $i);
            $k = $cls !== null ? $this->index->constant($cls, $name) : null;
            return $k !== null ? ['kind' => 'const', 'name' => $name, 'tok' => $i, 'sym' => $k, 'class' => $cls] : null;
        }
        if ($prev !== null && $prev->id === T_CASE && $this->an->scopeAt($s, $i) === null) {
            $cls = $this->an->classAt($s, $i);
            $k = $cls !== null ? $this->index->constant($cls, $name) : null;
            if ($k !== null) {
                return ['kind' => 'const', 'name' => $name, 'tok' => $i, 'sym' => $k, 'class' => $cls];
            }
        }
        $isCall = $next !== null && $next->text === '(' && ($prev === null || $prev->id !== T_NEW);
        if ($isCall) {
            $f = $this->index->func($name, $s->nsAt($i), $s->useFns);
            if ($f !== null) {
                return ['kind' => 'function', 'name' => $name, 'tok' => $i, 'sym' => $f];
            }
            if (isset($this->an->builtins()[strtolower(ltrim($name, '\\'))])) {
                return ['kind' => 'builtin', 'name' => ltrim($name, '\\'), 'tok' => $i, 'sym' => $this->an->builtinSignature(ltrim($name, '\\'))];
            }
            if ($vars !== null) {
                return null;
            }
        }
        // class reference (declarations included)
        if (in_array(strtolower($name), ['self', 'static', 'parent'], true)) {
            $cls = $this->an->classAt($s, $i);
            if (strtolower($name) === 'parent' && $cls !== null) {
                $cls = $this->index->cls($cls)['parent'] ?? null;
            }
            $c = $this->an->findClass($cls);
            return $c !== null ? ['kind' => 'class', 'name' => $name, 'tok' => $i, 'sym' => $c] : null;
        }
        if ($prev !== null && in_array($prev->id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            $fqn = $s->nsAt($i) === '' ? $name : $s->nsAt($i) . '\\' . $name;
        } elseif ($prev !== null && $prev->id === T_USE && $this->an->scopeAt($s, $i) === null && $this->an->classAt($s, $i) === null) {
            $fqn = ltrim($name, '\\');
        } else {
            $fqn = $s->resolveClass($name, $i);
        }
        $c = $this->index->cls($fqn) ?? ($vars !== null || !str_contains($name, '\\') ? $this->index->byShort($name) : null);
        if ($c !== null && $vars !== null && $c['short'] !== ltrim((string)strrchr('\\' . $name, '\\'), '\\')) {
            $c = null; // templates: short class names are case-sensitive (`toggle` is a script function, not Toggle)
        }
        if ($c !== null) {
            return ['kind' => 'class', 'name' => $name, 'tok' => $i, 'sym' => $c];
        }
        return null;
    }

    /** strings that name things: 'pages/Home' (a template), [Foo::class, 'method'] (a route handler) */
    private function stringTarget(Scanner $s, int $i): ?array
    {
        $raw = $s->toks[$i]->text;
        $str = substr($raw, 1, -1);
        $prev = $s->toks[$i - 1] ?? null;
        // [Controller::class, 'method']
        if ($prev !== null && $prev->text === ',' && ($s->toks[$i - 2]->id ?? 0) === T_CLASS && ($s->toks[$i - 3]->id ?? 0) === T_DOUBLE_COLON) {
            $cls = $this->an->staticClass($s, $i - 4);
            $m = $cls !== null ? $this->index->method($cls, $str) : null;
            if ($m !== null) {
                return ['kind' => 'method', 'name' => $str, 'tok' => $i, 'sym' => $m, 'class' => $cls, 'string' => true];
            }
        }
        if (preg_match('#^[\w/.-]+$#', $str) && $str !== '') {
            $root = Driver::projectRootFor($s->file);
            $views = is_dir("$root/views") ? "$root/views" : $root;
            $file = Tpl::resolveView($views, $str);
            if ($file !== null) {
                return ['kind' => 'view', 'name' => $str, 'tok' => $i, 'sym' => ['file' => $file, 'line' => 0, 'col' => 0, 'len' => 0, 'name' => $str, 'doc' => null]];
            }
        }
        return null;
    }

    // ------------------------------------------------------------------ hover

    private function hover(string $uri, array $pos): ?array
    {
        $doc = $this->docs[$uri] ?? null;
        if ($doc === null) {
            return null;
        }
        $offset = $this->docOffset($uri, $pos);
        if ($doc['lang'] === 'tpl') {
            return $this->tplHover($doc, $offset);
        }
        $s = $this->scanner($uri);
        $target = $this->symbolAt($s, $offset);
        if ($target === null) {
            return null;
        }
        $md = $this->describe($target, $s);
        if ($md === '') {
            return null;
        }
        $t = $s->toks[$target['tok']];
        [$line, $col] = $s->lc($t->pos);
        return ['contents' => ['kind' => 'markdown', 'value' => $md], 'range' => $this->range($doc['path'], $line, $col, strlen($t->text))];
    }

    private function describe(array $target, ?Scanner $s): string
    {
        $sym = $target['sym'];
        $code = '';
        $notes = [];
        switch ($target['kind']) {
            case 'var':
                $type = $target['type'] ?? null;
                $code = ($type !== null ? self::shortType($type) . ' ' : '') . '$' . $target['name'];
                if ($s !== null && $target['name'] !== 'this') {
                    $sc = $this->an->scopeAt($s, $target['tok']);
                    if ($sc !== null && $sc['sym'] !== null) {
                        $kinds = $this->an->nativeKinds($s->text, $s->file, $sc['sym']['line'] + 1);
                        $k = $kinds[$target['name']] ?? null;
                        if ($k !== null) {
                            $notes[] = 'phpn: ' . ['i' => 'native `int64_t` local (never boxed, cannot overflow here)', 'f' => 'native `double` local',
                                'n' => 'int-or-float `Value` kept in a register (an overflowing int becomes a float, as in PHP)'][$k];
                        }
                    }
                }
                if ($type === null) {
                    $notes[] = 'type not known statically (a generic phpn `Value`)';
                }
                break;
            case 'function':
            case 'builtin':
            case 'method':
                $code = $this->signature($sym, $target['kind'] === 'method' ? ($target['class'] ?? null) : null);
                if ($target['kind'] === 'builtin') {
                    [$min, $max] = $this->an->builtins()[strtolower($sym['name'])] ?? [0, -1];
                    $notes[] = 'phpn builtin (C runtime), ' . ($max < 0 ? "at least $min argument" . ($min === 1 ? '' : 's') : ($min === $max ? "$min argument" . ($min === 1 ? '' : 's') : "{$min}–{$max} arguments"));
                }
                break;
            case 'prop':
                $code = ($sym['vis'] ?? 'public') . ($sym['static'] ? ' static' : '') . (!empty($sym['readonly']) ? ' readonly' : '')
                    . ($sym['type'] !== null ? ' ' . self::shortType($sym['type']) : '') . ' $' . $sym['name']
                    . ($sym['default'] !== null ? ' = ' . $sym['default'] : '');
                $code = self::shortName($sym['class']) . "\n" . $code;
                break;
            case 'const':
                $code = self::shortName($sym['class']) . "\n" . (!empty($sym['case']) ? 'case ' : 'const ') . $sym['name']
                    . ($sym['value'] !== null ? ' = ' . $sym['value'] : '');
                break;
            case 'class':
                $code = ($sym['abstract'] ? 'abstract ' : '') . $sym['kind'] . ' ' . $sym['name']
                    . ($sym['parent'] ? ' extends ' . $sym['parent'] : '')
                    . ($sym['interfaces'] ? ($sym['kind'] === 'interface' ? ' extends ' : ' implements ') . implode(', ', $sym['interfaces']) : '');
                break;
            case 'view':
                return '**template** `' . $target['name'] . '` → ' . $this->relPath($sym['file']);
            case 'component':
                return $this->componentDoc($target['name'], $sym);
            case 'tag':
                return $sym['md'];
        }
        $md = "```php\n$code\n```";
        $summary = Scanner::docSummary($sym['doc'] ?? null);
        if ($summary !== '') {
            $md .= "\n\n" . $summary;
        }
        if ($notes) {
            $md .= "\n\n" . implode("\n\n", $notes);
        }
        if (isset($sym['file']) && isset($this->index->library[$sym['file']])) {
            $md .= "\n\n*phpn library: " . $this->relPath($sym['file']) . '*';
        }
        return $md;
    }

    private function relPath(string $file): string
    {
        foreach ([$this->index->root, $this->root] as $r) {
            if ($r !== null && str_starts_with($file, $r . '/')) {
                return substr($file, strlen($r) + 1);
            }
        }
        return $file;
    }

    private static function shortName(string $fqn): string
    {
        return $fqn;
    }

    private static function shortType(string $t): string
    {
        return preg_replace_callback('/[A-Za-z_][\w]*(?:\\\\[A-Za-z_]\w*)+/', fn ($m) => substr(strrchr($m[0], '\\'), 1), $t);
    }

    private function signature(array $sym, ?string $class): string
    {
        $ret = $sym['returnType'] ?? null;
        $prefix = '';
        if (($sym['kind'] ?? '') === 'method') {
            $prefix = ($sym['vis'] ?? 'public') . ($sym['static'] ? ' static' : '') . ' function ';
            $owner = $sym['class'] ?? $class;
            return self::shortType((string)$owner) . "\n" . $prefix . $sym['name'] . $sym['paramsText'] . ($ret !== null ? ': ' . self::shortType($ret) : '');
        }
        return 'function ' . $sym['name'] . $sym['paramsText'] . ($ret !== null ? ': ' . self::shortType($ret) : '');
    }

    // ------------------------------------------------------------------ definition, references, rename

    private function definition(string $uri, array $pos): ?array
    {
        $doc = $this->docs[$uri] ?? null;
        if ($doc === null) {
            return null;
        }
        $offset = $this->docOffset($uri, $pos);
        if ($doc['lang'] === 'tpl') {
            return $this->tplDefinition($doc, $offset);
        }
        $s = $this->scanner($uri);
        $target = $this->symbolAt($s, $offset);
        if ($target === null) {
            return null;
        }
        if ($target['kind'] === 'var') {
            $decl = $this->varDecl($s, $target['name'], $target['tok']);
            return $decl === null ? null : ['uri' => $uri, 'range' => $this->range($doc['path'], $decl[0], $decl[1], strlen($target['name']) + 1)];
        }
        if ($target['kind'] === 'builtin') {
            return null;
        }
        return $this->location($target['sym']);
    }

    /** where $name is first bound in the scope of token $i: parameter, first assignment */
    private function varDecl(Scanner $s, string $name, int $i): ?array
    {
        if ($name === 'this') {
            return null;
        }
        $sc = $this->an->scopeAt($s, $i);
        if ($sc !== null) {
            foreach ($sc['params'] as $p) {
                if ($p['name'] === $name) {
                    return $s->lc($p['tok']->pos);
                }
            }
            if ($sc['kind'] === 'closure' && ($sc['arrow'] || in_array($name, $sc['uses'], true))) {
                return $this->varDecl($s, $name, $sc['decl']);
            }
        }
        foreach ($this->varTokens($s, $name, $i) as $j) {
            return $s->lc($s->toks[$j]->pos);
        }
        return null;
    }

    /** token indexes of $name in the same function scope as token $i (closures that capture it included) */
    private function varTokens(Scanner $s, string $name, int $i): array
    {
        $sc = $this->an->scopeAt($s, $i);
        while ($sc !== null && $sc['kind'] === 'closure' && ($sc['arrow'] || in_array($name, $sc['uses'], true))
            && !in_array($name, array_column($sc['params'], 'name'), true)) {
            $sc = $this->an->scopeAt($s, $sc['decl']); // captured: the variable lives in the enclosing scope
        }
        $start = $sc['start'] ?? -1;
        $end = $sc['end'] ?? count($s->toks) - 1;
        $out = [];
        if ($sc !== null) {
            foreach ($sc['params'] as $p) {
                if ($p['name'] === $name) {
                    foreach ($s->toks as $k => $t) {
                        if ($t === $p['tok']) {
                            $out[] = $k;
                        }
                    }
                }
            }
        }
        for ($j = $start + 1; $j <= $end; $j++) {
            $t = $s->toks[$j];
            if ($t->id !== T_VARIABLE || $t->text !== '$' . $name) {
                continue;
            }
            $inner = $this->an->scopeAt($s, $j);
            $ok = ($inner['start'] ?? -1) === $start;
            // a closure that captures it, or an arrow fn
            for ($x = $inner; !$ok && $x !== null && ($x['start'] ?? -1) !== $start; $x = $this->an->scopeAt($s, $x['decl'])) {
                if ($x['kind'] !== 'closure' || in_array($name, array_column($x['params'], 'name'), true)
                    || !($x['arrow'] || in_array($name, $x['uses'], true))) {
                    break;
                }
                $outer = $this->an->scopeAt($s, $x['decl']);
                if (($outer['start'] ?? -1) === $start) {
                    $ok = true;
                }
            }
            // closure `use ($name)` list itself belongs to the outer scope
            if (!$ok && $inner !== null) {
                foreach ($s->scopes as $c) {
                    if ($c['kind'] === 'closure' && $j > $c['decl'] && $j < $c['start'] && ($this->an->scopeAt($s, $c['decl'])['start'] ?? -1) === $start) {
                        $ok = true;
                    }
                }
            }
            if ($ok && !in_array($j, $out, true)) {
                $out[] = $j;
            }
        }
        sort($out);
        return $out;
    }

    private function references(string $uri, array $pos, bool $withDecl): array
    {
        $refs = $this->findReferences($uri, $pos);
        if ($refs === null) {
            return [];
        }
        return array_values(array_map(fn ($r) => ['uri' => $r[0], 'range' => $r[1]], array_filter($refs['locs'], fn ($r) => $withDecl || !$r[2])));
    }

    /** @return ?array{target: array, locs: list<array{0: string, 1: array, 2: bool}>} */
    private function findReferences(string $uri, array $pos): ?array
    {
        $doc = $this->docs[$uri] ?? null;
        if ($doc === null || $doc['lang'] !== 'php') {
            return null;
        }
        $s = $this->scanner($uri);
        $offset = $this->docOffset($uri, $pos);
        $target = $this->symbolAt($s, $offset);
        if ($target === null || in_array($target['kind'], ['builtin', 'view'], true)) {
            return null;
        }
        $locs = [];
        if ($target['kind'] === 'var') {
            if ($target['name'] === 'this') {
                return null;
            }
            foreach ($this->varTokens($s, $target['name'], $target['tok']) as $j) {
                [$line, $col] = $s->lc($s->toks[$j]->pos);
                $locs[] = [$uri, $this->range($doc['path'], $line, $col + 1, strlen($target['name'])), false];
            }
            return ['target' => $target, 'locs' => $locs];
        }
        $sym = $target['sym'];
        $declKey = ($sym['file'] ?? '') . ':' . ($sym['line'] ?? -1) . ':' . ($sym['col'] ?? -1);
        $short = $target['kind'] === 'class' ? $sym['short'] : ($target['kind'] === 'function' ? $sym['short'] : $sym['name']);
        foreach ($this->projectScanners() as $path => $fs) {
            $fileUri = self::pathToUri($path);
            foreach ($fs->toks as $k => $t) {
                $text = $t->id === T_VARIABLE ? substr($t->text, 1) : $t->text;
                if ($t->id === T_CONSTANT_ENCAPSED_STRING) {
                    $text = substr($t->text, 1, -1);
                }
                $base = ltrim((string)strrchr('\\' . $text, '\\'), '\\');
                if (strcasecmp($base, $short) !== 0 && strcasecmp($text, $short) !== 0) {
                    continue;
                }
                $other = $this->symbolAt($fs, $t->pos);
                if ($other === null || $other['kind'] !== $target['kind']) {
                    continue;
                }
                $os = $other['sym'];
                if ((($os['file'] ?? '') . ':' . ($os['line'] ?? -1) . ':' . ($os['col'] ?? -1)) !== $declKey) {
                    continue;
                }
                [$line, $col] = $fs->lc($t->pos);
                $len = strlen($t->text);
                if ($t->id === T_VARIABLE || $t->id === T_CONSTANT_ENCAPSED_STRING) {
                    $col++;
                    $len = strlen($short);
                } elseif ($text !== $base) {
                    $col += strlen($text) - strlen($base);
                    $len = strlen($base);
                }
                $isDecl = $path === ($sym['file'] ?? '') && $line === $sym['line'];
                $locs[] = [$fileUri, $this->range($path, $line, $col, $len), $isDecl];
            }
        }
        return ['target' => $target, 'locs' => $locs];
    }

    /** project files (not phpn's library), open buffers first */
    private function projectScanners(): array
    {
        $out = [];
        foreach ($this->index->files as $path => $s) {
            if (!isset($this->index->library[$path])) {
                $out[$path] = $s;
            }
        }
        return $out;
    }

    private function prepareRename(string $uri, array $pos): ?array
    {
        $doc = $this->docs[$uri] ?? null;
        if ($doc === null || $doc['lang'] !== 'php') {
            return null;
        }
        $s = $this->scanner($uri);
        $target = $this->symbolAt($s, $this->docOffset($uri, $pos));
        if ($target === null || in_array($target['kind'], ['builtin', 'view'], true) || ($target['kind'] === 'var' && $target['name'] === 'this')
            || isset($this->index->library[$target['sym']['file'] ?? ''])) {
            throw new \InvalidArgumentException('this symbol cannot be renamed');
        }
        $t = $s->toks[$target['tok']];
        [$line, $col] = $s->lc($t->pos);
        $text = $t->text;
        if ($t->id === T_VARIABLE) {
            return ['range' => $this->range($doc['path'], $line, $col + 1, strlen($text) - 1), 'placeholder' => substr($text, 1)];
        }
        if ($t->id === T_CONSTANT_ENCAPSED_STRING) {
            return ['range' => $this->range($doc['path'], $line, $col + 1, strlen($text) - 2), 'placeholder' => substr($text, 1, -1)];
        }
        $base = ltrim((string)strrchr('\\' . $text, '\\'), '\\');
        return ['range' => $this->range($doc['path'], $line, $col + strlen($text) - strlen($base), strlen($base)), 'placeholder' => $base];
    }

    private function rename(string $uri, array $pos, string $newName): ?array
    {
        $newName = ltrim($newName, '$');
        if (!preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff]*$/', $newName)) {
            throw new \InvalidArgumentException("not a valid name: $newName");
        }
        $this->prepareRename($uri, $pos);
        $refs = $this->findReferences($uri, $pos);
        if ($refs === null) {
            return null;
        }
        $changes = [];
        foreach ($refs['locs'] as [$u, $range]) {
            $changes[$u][] = ['range' => $range, 'newText' => $newName];
        }
        return ['changes' => $changes];
    }

    // ------------------------------------------------------------------ completion

    private function completion(string $uri, array $pos): array
    {
        $doc = $this->docs[$uri] ?? null;
        if ($doc === null) {
            return ['isIncomplete' => false, 'items' => []];
        }
        $offset = $this->docOffset($uri, $pos);
        if ($doc['lang'] === 'tpl') {
            return ['isIncomplete' => false, 'items' => $this->tplCompletion($doc, $offset)];
        }
        $before = substr($doc['text'], max(0, $offset - 300), min(300, $offset));
        if (basename($doc['path']) === 'styles.php' || basename(dirname($doc['path'])) === 'styles') {
            $items = $this->styleSheetCompletion($before);
            if ($items !== null) {
                return ['isIncomplete' => false, 'items' => $items];
            }
        }
        $s = $this->scanner($uri);
        return ['isIncomplete' => false, 'items' => $this->phpCompletion($s, $offset, $before, null, true)];
    }

    /**
     * @param string $before text before the cursor (current statement)
     * @param ?\Closure $vars template variable resolver
     */
    private function phpCompletion(Scanner $s, int $offset, string $before, ?\Closure $vars, bool $imports, array $extraVars = []): array
    {
        preg_match('/(\$?)([\w\\\\]*)$/', $before, $m);
        $prefix = $m[2] ?? '';
        $isVar = ($m[1] ?? '') === '$';
        $head = substr($before, 0, strlen($before) - strlen($m[0] ?? ''));
        $items = [];
        // members after -> / ?-> / ::
        if (preg_match('/(\?->|->|::)\s*$/', $head, $op)) {
            $opPos = $offset - strlen($m[0]) - (strlen($head) - strlen(rtrim($head))) - strlen($op[1]);
            $i = $s->tokenAt($opPos);
            if ($i === null || !in_array($s->toks[$i]->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) {
                $i = $s->tokenBefore($opPos + 1);
            }
            if ($i === null) {
                return [];
            }
            $static = $op[1] === '::';
            $cls = $static ? $this->an->staticClass($s, $i - 1, $vars) : $this->an->classOf($this->an->exprType($s, $i - 1, $vars), $this->an->classAt($s, $i));
            if ($cls === null || $this->index->cls($cls) === null) {
                return [];
            }
            [$methods, $props, $consts] = $this->index->members($cls);
            $inside = $this->an->classAt($s, $i);
            $self = $s->toks[$i - 1]->text ?? '';
            $parentCall = in_array(strtolower($self), ['parent', 'self', 'static'], true);
            foreach ($methods as $mm) {
                if (($static && !$mm['static'] && !$parentCall) || (!$static && $mm['static'] && false)) {
                    continue;
                }
                if (!$this->visible($mm, $inside) || str_starts_with($mm['name'], '__') && $mm['name'] !== '__construct') {
                    continue;
                }
                $items[] = $this->item($mm['name'], 'method', $this->signatureLine($mm), $mm['doc'], $mm['name'] . '($0)', true);
            }
            foreach ($props as $p) {
                if ($static !== $p['static'] || !$this->visible($p, $inside)) {
                    continue;
                }
                $items[] = $this->item(($static ? '$' : '') . $p['name'], 'prop', $p['type'] !== null ? self::shortType($p['type']) : '', $p['doc']);
            }
            if ($static) {
                foreach ($consts as $k) {
                    $items[] = $this->item($k['name'], !empty($k['case']) ? 'case' : 'const', $k['value'] ?? '', $k['doc']);
                }
                $items[] = $this->item('class', 'keyword', 'string: the fully qualified class name', null);
            }
            return self::filter($items, $prefix);
        }
        // variables
        if ($isVar) {
            $i = $s->tokenBefore($offset - strlen($m[0]) + 1) ?? 0;
            $vs = $vars !== null ? $extraVars : $this->an->variablesAt($s, $i + 1);
            foreach ($vs as $name => $type) {
                if ($name === $prefix) {
                    continue;
                }
                $items[] = $this->item('$' . $name, 'var', $type !== null ? self::shortType((string)$type) : '', null, $name);
            }
            foreach (['_GET', '_POST', '_SERVER', '_ENV', 'argv', 'argc'] as $g) {
                if ($vars === null) {
                    $items[] = $this->item('$' . $g, 'var', 'superglobal', null, $g);
                }
            }
            return self::filter($items, $prefix);
        }
        $afterNew = (bool)preg_match('/\bnew\s+$/i', $head);
        $typePos = (bool)preg_match('/(\b(extends|implements|instanceof|catch\s*\()|[(,]\s*\??)\s*$/i', $head);
        $i = $s->tokenBefore($offset);
        $ns = $i !== null ? $s->nsAt($i) : $s->ns;
        // classes
        foreach ($this->index->classes as $c) {
            if (($afterNew && ($c['kind'] !== 'class' || $c['abstract'])) || ($prefix === '' && !$afterNew)) {
                continue;
            }
            $label = $c['short'];
            if (stripos($label, $prefix) !== 0 && stripos($c['name'], $prefix) !== 0) {
                continue;
            }
            $it = $this->item($label, $c['kind'], $c['name'], $c['doc'], $afterNew ? $label . '($0)' : null, $afterNew);
            if ($imports && $vars === null && str_contains($c['name'], '\\')) {
                $edit = $this->importEdit($s, $c['name'], $ns);
                if ($edit !== null) {
                    $it['additionalTextEdits'] = [$edit];
                }
            }
            $items[] = $it;
        }
        if ($afterNew) {
            return self::filter($items, $prefix);
        }
        // functions: project and phpn library, then builtins
        foreach ($this->index->functions as $f) {
            if (str_starts_with($f['short'], '__') || ($prefix === '' && !$typePos && count($items) > 400)) {
                continue;
            }
            $items[] = $this->item($f['short'], 'function', $this->signatureLine($f), $f['doc'], $f['short'] . '($0)', true);
        }
        foreach ($this->an->builtins() as $name => $_) {
            if ($prefix !== '' && stripos((string)$name, $prefix) !== 0) {
                continue;
            }
            $sig = $this->an->builtinSignature((string)$name);
            $items[] = $this->item((string)$name, 'builtin', $this->signatureLine($sig), 'phpn builtin', $name . '($0)', true);
        }
        foreach (['function', 'class', 'interface', 'enum', 'trait', 'public', 'private', 'protected', 'static', 'return', 'foreach',
            'match', 'fn', 'new', 'namespace', 'use', 'readonly', 'abstract', 'final', 'const'] as $kw) {
            $items[] = $this->item($kw, 'keyword', '', null);
        }
        return self::filter($items, $prefix);
    }

    private function visible(array $member, ?string $inside): bool
    {
        $vis = $member['vis'] ?? 'public';
        if ($vis === 'public') {
            return true;
        }
        if ($inside === null) {
            return false;
        }
        if ($vis === 'private') {
            return strcasecmp($inside, (string)$member['class']) === 0;
        }
        foreach ($this->index->lineage($inside) as $c) {
            if (strcasecmp($c['name'], (string)$member['class']) === 0) {
                return true;
            }
        }
        return true;
    }

    private function importEdit(Scanner $s, string $fqn, string $ns): ?array
    {
        $lcShort = strtolower(substr(strrchr('\\' . $fqn, '\\'), 1));
        if (isset($s->uses[$lcShort]) || strcasecmp($ns, (string)substr($fqn, 0, (int)strrpos($fqn, '\\'))) === 0) {
            return null;
        }
        // after the last top-level `use`, else after `namespace`, else after `<?php`
        $line = null;
        foreach ($s->toks as $k => $t) {
            if ($t->id === T_USE && $this->an->scopeAt($s, $k) === null && $this->an->classAt($s, $k) === null) {
                $line = $s->lc($t->pos)[0];
            }
            if ($t->id === T_CLASS || $t->id === T_FUNCTION) {
                break;
            }
        }
        if ($line === null) {
            foreach ($s->toks as $t) {
                if ($t->id === T_NAMESPACE) {
                    $line = $s->lc($t->pos)[0];
                    break;
                }
            }
        }
        $line ??= 0;
        $at = ['line' => $line + 1, 'character' => 0];
        return ['range' => ['start' => $at, 'end' => $at], 'newText' => ($line === 0 && !isset($s->uses[$lcShort]) && $s->ns !== '' ? "\n" : '') . "use $fqn;\n"];
    }

    private function signatureLine(array $sym): string
    {
        return $sym['paramsText'] . (($sym['returnType'] ?? null) !== null ? ': ' . self::shortType($sym['returnType']) : '');
    }

    private function item(string $label, string $kind, string $detail, ?string $doc, ?string $snippet = null, bool $isSnippet = false): array
    {
        $it = ['label' => $label, 'kind' => self::KIND[$kind] ?? 1];
        if ($detail !== '') {
            $it['detail'] = $detail;
        }
        $summary = $doc !== null && str_starts_with($doc, '/**') ? Scanner::docSummary($doc) : (string)$doc;
        if ($summary !== '') {
            $it['documentation'] = ['kind' => 'markdown', 'value' => $summary];
        }
        if ($snippet !== null) {
            $it['insertText'] = $snippet;
            $it['insertTextFormat'] = $isSnippet ? 2 : 1;
        }
        return $it;
    }

    private static function filter(array $items, string $prefix): array
    {
        $out = [];
        $seen = [];
        foreach ($items as $it) {
            $label = ltrim($it['label'], '$');
            if ($prefix !== '' && stripos($label, ltrim($prefix, '\\')) !== 0 && stripos($it['detail'] ?? '', $prefix) !== 0) {
                continue;
            }
            $key = $it['label'] . '|' . $it['kind'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $it;
        }
        return array_slice($out, 0, 500);
    }

    // ------------------------------------------------------------------ signature help

    private function signatureHelp(string $uri, array $pos): ?array
    {
        $doc = $this->docs[$uri] ?? null;
        if ($doc === null) {
            return null;
        }
        $offset = $this->docOffset($uri, $pos);
        $vars = null;
        if ($doc['lang'] === 'tpl') {
            $tpl = new Tpl($doc['path'], $doc['text']);
            $ctx = $tpl->context($offset);
            if ($tpl->inScript($offset)) {
                $s = $tpl->script;
                $offset -= $tpl->scriptStart;
                $vars = $this->tplVars($tpl, $s);
            } elseif (isset($ctx['code'])) {
                $s = new Scanner($doc['path'], $ctx['code'], true);
                $offset = strlen($ctx['code']);
                $vars = $this->tplVars($tpl, $s);
            } else {
                return null;
            }
        } else {
            $s = $this->scanner($uri);
        }
        $i = $s->tokenBefore($offset);
        if ($i === null) {
            return null;
        }
        $depth = 0;
        $commas = 0;
        for ($j = $i; $j >= 0; $j--) {
            $tx = $s->toks[$j]->text;
            if (in_array($tx, [')', ']', '}'], true)) {
                $depth++;
            } elseif (in_array($tx, ['(', '[', '{'], true) || $s->toks[$j]->id === T_CURLY_OPEN) {
                if ($depth === 0) {
                    if ($tx !== '(') {
                        return null;
                    }
                    break;
                }
                $depth--;
            } elseif ($tx === ',' && $depth === 0) {
                $commas++;
            } elseif ($tx === ';' && $depth === 0) {
                return null;
            }
        }
        if ($j < 1) {
            return null;
        }
        $callee = $s->toks[$j - 1];
        $sym = null;
        if (($s->toks[$j - 2]->id ?? 0) === T_NEW) {
            $c = $this->an->findClass($this->an->staticClass($s, $j - 1, $vars));
            $sym = $c !== null ? $this->index->method($c['name'], '__construct') : null;
        } else {
            $target = $this->symbolAt($s, $callee->pos, $vars);
            if ($target !== null && in_array($target['kind'], ['function', 'builtin', 'method'], true)) {
                $sym = $target['sym'];
            }
        }
        if ($sym === null) {
            return null;
        }
        $label = $sym['name'] . $sym['paramsText'] . (($sym['returnType'] ?? null) !== null ? ': ' . self::shortType($sym['returnType']) : '');
        $params = [];
        $at = strlen($sym['name']) + 1;
        foreach ($sym['params'] as $p) {
            $start = strpos($label, $p['text'], $at);
            if ($start === false) {
                $params[] = ['label' => $p['text']];
                continue;
            }
            $params[] = ['label' => [self::utf16Col($label, $start), self::utf16Col($label, $start + strlen($p['text']))]];
            $at = $start + strlen($p['text']);
        }
        $active = $commas;
        $last = end($sym['params']);
        if ($last !== false && !empty($last['variadic']) && $active >= count($sym['params'])) {
            $active = count($sym['params']) - 1;
        }
        $summary = Scanner::docSummary($sym['doc'] ?? null);
        $sig = ['label' => $label, 'parameters' => $params];
        if ($summary !== '') {
            $sig['documentation'] = ['kind' => 'markdown', 'value' => $summary];
        }
        return ['signatures' => [$sig], 'activeSignature' => 0, 'activeParameter' => $active];
    }

    // ------------------------------------------------------------------ symbols

    private function documentSymbols(string $uri): array
    {
        $doc = $this->docs[$uri] ?? null;
        if ($doc === null) {
            return [];
        }
        if ($doc['lang'] === 'tpl') {
            return $this->tplSymbols($doc);
        }
        $s = $this->scanner($uri);
        $path = $doc['path'];
        $out = [];
        foreach ($s->classes as $c) {
            $children = [];
            foreach ($c['consts'] as $k) {
                $children[] = $this->docSymbol($k['name'], !empty($k['case']) ? 'case' : 'const', $path, $k, $k['value'] ?? null);
            }
            foreach ($c['props'] as $p) {
                $children[] = $this->docSymbol('$' . $p['name'], 'prop', $path, $p, $p['type'] !== null ? self::shortType($p['type']) : null);
            }
            foreach ($c['methods'] as $m) {
                $children[] = $this->docSymbol($m['name'], 'method', $path, $m, $this->signatureLine($m), $this->bodyEnd($s, $m['line']));
            }
            $out[] = $this->docSymbol($c['short'], $c['kind'], $path, $c, $c['parent'] !== null ? 'extends ' . self::shortType($c['parent']) : null, $c['endLine'], $children);
        }
        foreach ($s->functions as $f) {
            $out[] = $this->docSymbol($f['short'], 'function', $path, $f, $this->signatureLine($f), $this->bodyEnd($s, $f['line']));
        }
        foreach ($this->routes($s) as $r) {
            $out[] = $this->docSymbol($r['name'], 'route', $path, $r, $r['detail']);
        }
        return $out;
    }

    private function bodyEnd(Scanner $s, int $declLine): ?int
    {
        foreach ($s->scopes as $sc) {
            if ($sc['sym'] !== null && $sc['sym']['line'] === $declLine) {
                return $s->lc($s->toks[$sc['end']]->pos)[0];
            }
        }
        return null;
    }

    private function docSymbol(string $name, string $kind, string $path, array $at, ?string $detail = null, ?int $endLine = null, array $children = []): array
    {
        $sel = $this->range($path, $at['line'], $at['col'], $at['len'] ?? strlen($name));
        $range = $sel;
        if ($endLine !== null && $endLine > $at['line']) {
            $range = ['start' => ['line' => $at['line'], 'character' => 0], 'end' => ['line' => $endLine, 'character' => strlen($this->lineOf($path, $endLine))]];
        }
        $sym = ['name' => $name, 'kind' => self::SYMBOL[$kind] ?? 13, 'range' => $range, 'selectionRange' => $sel];
        if ($detail !== null && $detail !== '') {
            $sym['detail'] = $detail;
        }
        if ($children) {
            $sym['children'] = $children;
        }
        return $sym;
    }

    /** routes in main.php / server.php: ->route('/x', 'pages/Home'), ->get('/x', [Controller::class, 'm']) */
    private function routes(Scanner $s): array
    {
        $out = [];
        $verbs = ['route', 'get', 'post', 'put', 'patch', 'delete', 'any', 'ws', 'group', 'resource', 'view'];
        foreach ($s->toks as $k => $t) {
            if (!in_array($t->id, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                continue;
            }
            $name = $s->toks[$k + 1] ?? null;
            if ($name === null || !in_array(strtolower($name->text), $verbs, true) || ($s->toks[$k + 2]->text ?? '') !== '('
                || ($s->toks[$k + 3]->id ?? 0) !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $url = substr($s->toks[$k + 3]->text, 1, -1);
            if ($url !== '' && $url[0] !== '/' && strtolower($name->text) !== 'group') {
                continue;
            }
            $detail = null;
            $arg = $s->toks[$k + 5] ?? null;
            if ($arg !== null && $arg->id === T_CONSTANT_ENCAPSED_STRING) {
                $detail = substr($arg->text, 1, -1);
            } elseif ($arg !== null && $arg->text === '[' && ($s->toks[$k + 9]->id ?? 0) === T_CONSTANT_ENCAPSED_STRING) {
                $detail = $s->toks[$k + 6]->text . '@' . substr($s->toks[$k + 10]->text ?? "''", 1, -1);
                $detail = $s->toks[$k + 6]->text . '@' . substr($s->toks[$k + 9]->text, 1, -1);
            }
            [$line, $col] = $s->lc($s->toks[$k + 3]->pos);
            $verb = strtolower($name->text);
            $out[] = ['name' => ($verb === 'route' ? '' : strtoupper($verb) . ' ') . ($url === '' ? '/' : $url), 'line' => $line, 'col' => $col,
                'len' => strlen($s->toks[$k + 3]->text), 'detail' => $detail];
        }
        return $out;
    }

    private function workspaceSymbols(string $query): array
    {
        $q = strtolower($query);
        $out = [];
        $match = fn (string $name) => $q === '' || str_contains(strtolower($name), $q);
        foreach ($this->index->classes as $c) {
            if (isset($this->index->library[$c['file']]) && $q === '') {
                continue;
            }
            if ($match($c['name'])) {
                $out[] = ['name' => $c['short'], 'kind' => self::SYMBOL[$c['kind']], 'location' => $this->location($c), 'containerName' => (string)substr($c['name'], 0, max(0, (int)strrpos($c['name'], '\\')))];
            }
            foreach ($c['methods'] as $m) {
                if ($q !== '' && $match($m['name'])) {
                    $out[] = ['name' => $m['name'], 'kind' => 6, 'location' => $this->location($m), 'containerName' => $c['short']];
                }
            }
        }
        foreach ($this->index->functions as $f) {
            if ($match($f['name']) && !($q === '' && isset($this->index->library[$f['file']]))) {
                $out[] = ['name' => $f['short'], 'kind' => 12, 'location' => $this->location($f)];
            }
        }
        if ($this->index->root !== null) {
            $views = is_dir($this->index->root . '/views') ? $this->index->root . '/views' : null;
            foreach ($views !== null ? \Phpn\Dialect\Project::scan($views, 'tpl') : [] as $f) {
                $rel = substr($f, strlen($views) + 1, -4);
                if ($match($rel)) {
                    $out[] = ['name' => $rel . '.tpl', 'kind' => 1, 'location' => ['uri' => self::pathToUri($f), 'range' => $this->range($f, 0, 0, 0)]];
                }
            }
        }
        return array_slice($out, 0, 300);
    }

    // ------------------------------------------------------------------ templates

    /** variable resolver for template expressions */
    private function tplVars(Tpl $tpl, Scanner $frag): \Closure
    {
        return function (string $name, int $i) use ($tpl, $frag): ?string {
            $v = $tpl->vars[$name] ?? null;
            if ($v === null) {
                return $this->an->varType($frag, $name, $i); // a local of a {script} function
            }
            if ($v['type'] !== null) {
                $c = $this->an->findClass($v['type']);
                return $c['name'] ?? $v['type'];
            }
            $code = $v['kind'] === 'loop' ? ($v['over'] ?? '') : ($v['expr'] ?? '');
            if ($code === '' || $code === null) {
                return null;
            }
            static $depth = 0;
            if ($depth > 4) {
                return null;
            }
            $depth++;
            try {
                $s = new Scanner($tpl->path, $code, true);
                $type = $this->an->exprType($s, count($s->toks) - 1, $this->tplVars($tpl, $s));
            } finally {
                $depth--;
            }
            return $v['kind'] === 'loop' ? Analyzer::elementType($type) : $type;
        };
    }

    private function tplCompletion(array $doc, int $offset): array
    {
        $tpl = new Tpl($doc['path'], $doc['text']);
        if ($tpl->inScript($offset) && $tpl->script !== null) {
            $s = $tpl->script;
            $local = $offset - $tpl->scriptStart;
            $before = substr($s->text, max(0, $local - 300), min(300, $local));
            $vars = $this->tplVars($tpl, $s);
            $extra = array_map(fn ($v) => $v['type'], $tpl->vars) + $this->an->variablesAt($s, ($s->tokenBefore($local) ?? 0) + 1);
            if (preg_match('/\$\w*$/', $before)) {
                return $this->phpCompletion($s, $local, $before, $vars, false, $extra);
            }
            return $this->phpCompletion($s, $local, $before, preg_match('/(->|::)\s*\w*$/', $before) ? $vars : null, false);
        }
        $views = $tpl->viewsDir();
        // inside class="...": stylesheet classes and utility classes
        $before = substr($doc['text'], max(0, $offset - 300), min(300, $offset));
        if (preg_match('/\{[A-Za-z_]\w*[^{}]*\bclass=(["\'])([^"\'{}]*)$/', $before, $cm)) {
            preg_match('/[\w:.\-]*$/', $cm[2], $pm);
            return self::filter($this->styleClassItems(dirname($views)), $pm[0]);
        }
        $ctx = $tpl->context($offset);
        $items = [];
        switch ($ctx['kind']) {
            case 'tag':
                foreach (Tpl::widgets() as $tag => $cls) {
                    $items[] = $this->item($tag, 'tag', $cls, $this->index->cls($cls)['doc'] ?? null);
                }
                foreach (Tpl::components($views) as $name => $c) {
                    $sig = implode(', ', array_map(fn ($p) => trim($p['type'] . ' $' . $p['name']), $c['props']));
                    $items[] = $this->item($name, 'component', "component ($sig)", $c['rel'] . '.tpl');
                }
                foreach (Tpl::CONTROL as $kw) {
                    $items[] = $this->item($kw, 'keyword', 'template tag', null);
                }
                return self::filter($items, $ctx['prefix']);
            case 'close':
                foreach ($tpl->openTags($offset) as $i => $name) {
                    $it = $this->item($name, 'tag', 'close {' . $name . '}', null, $name . '}');
                    $it['sortText'] = sprintf('%03d', $i);
                    $items[] = $it;
                }
                return self::filter($items, $ctx['prefix']);
            case 'attr':
                $tag = $ctx['tag'];
                if (ctype_upper($tag[0])) {
                    $c = Tpl::components($views)[$tag] ?? null;
                    foreach ($c['props'] ?? [] as $p) {
                        $items[] = $this->item($p['name'], 'attr', trim($p['type'] . ' $' . $p['name'] . ($p['def'] !== null ? ' = ' . $p['def'] : '')), null, $p['name'] . '=');
                    }
                } elseif (isset(Tpl::widgets()[$tag])) {
                    foreach (Tpl::widgetAttrs($this->index, Tpl::widgets()[$tag]) as $a) {
                        $items[] = $this->item($a, 'attr', in_array($a, Tpl::EVENTS, true) ? 'event: {action} or a {script} function name' : 'attribute', null);
                    }
                }
                return self::filter($items, $ctx['prefix']);
            case 'expr':
                $code = $ctx['code'];
                $s = new Scanner($doc['path'], $code, true);
                $vars = $this->tplVars($tpl, $s);
                $extra = array_map(fn ($v) => $v['type'], $tpl->vars);
                $items = $this->phpCompletion($s, strlen($code), $code, $vars, false, $extra);
                if (!preg_match('/(\$|->|::)\s*\w*$/', $code) && $tpl->script !== null) {
                    foreach ($tpl->script->functions as $f) {
                        $items[] = $this->item($f['short'], 'method', $this->signatureLine($f), $f['doc'], $f['short'] . '($0)', true);
                    }
                }
                return $items;
        }
        return [];
    }

    /** the stylesheet of the project at $base (null: none, or it does not compile) */
    private function stylesheet(string $base): ?array
    {
        try {
            return \Phpn\Dialect\Styles::compile($base);
        } catch (\Throwable) {
            return null;
        }
    }

    /** completion items for class="...": the project's classes (with their rules) and a sample of utility classes */
    private function styleClassItems(string $base): array
    {
        $items = [];
        $sheet = $this->stylesheet($base);
        foreach (array_keys($sheet['classes'] ?? []) as $c) {
            $items[] = $this->item((string)$c, 'const', 'class (styles.php)', $this->classDoc($base, (string)$c));
        }
        foreach (self::UTILITIES as $u => $what) {
            $items[] = $this->item($u, 'keyword', "utility: $what", null);
        }
        return $items;
    }

    /** utility classes offered by completion (the full set: docs/ui/styles.md) */
    private const UTILITIES = ['p-4' => 'padding 16', 'px-4' => 'padding left/right 16', 'py-2' => 'padding top/bottom 8',
        'm-2' => 'margin 8', 'mt-2' => 'margin top 8', 'mb-2' => 'margin bottom 8', 'gap-2' => 'gap 8', 'gap-4' => 'gap 16',
        'w-24' => 'width 96', 'h-12' => 'height 48', 'max-w-96' => 'max width 384',
        'rounded' => 'radius 8', 'rounded-lg' => 'radius 12', 'rounded-xl' => 'radius 16', 'rounded-full' => 'pill',
        'shadow' => 'elevation 2', 'shadow-md' => 'elevation 3', 'shadow-none' => 'no shadow', 'border' => 'border',
        'bg-surface' => 'background', 'bg-primary' => 'background', 'bg-primary-soft' => 'background', 'text-muted' => 'text color',
        'text-primary' => 'text color', 'text-danger' => 'text color', 'text-xs' => 'size 12', 'text-sm' => 'size 13',
        'text-lg' => 'size 16', 'text-xl' => 'size 20', 'text-2xl' => 'size 24', 'text-center' => 'text alignment',
        'font-medium' => 'weight 500', 'font-semibold' => 'weight 600', 'font-bold' => 'weight 700',
        'opacity-50' => 'opacity 0.5', 'hidden' => 'hidden', 'flex' => 'shown', 'flex-row' => 'direction row',
        'flex-col' => 'direction column', 'grow' => 'grow', 'items-center' => 'align center', 'justify-between' => 'justify',
        'leading-relaxed' => 'line height 1.65', 'tracking-wide' => 'letter spacing 0.5',
        'sm:' => 'from 640 dp', 'md:' => 'from 768 dp', 'lg:' => 'from 1024 dp', 'dark:' => 'dark mode', 'hover:' => 'mouse over',
        'pressed:' => 'pointer down'];

    /** markdown: the rules of the stylesheet that name class $c */
    private function classDoc(string $base, string $c): ?string
    {
        $sheet = $this->stylesheet($base);
        $out = [];
        foreach ($sheet['rules'] ?? [] as [$sel, $conds, $decls]) {
            $names = [];
            foreach ($sel as [, $cls]) {
                $names = array_merge($names, $cls);
            }
            if (!in_array($c, $names, true)) {
                continue;
            }
            $text = implode('', array_map(fn ($p) => ($p[2] === '>' ? ' > ' : ($p[2] === ' ' ? ' ' : '')) . $p[0] . ($p[1] ? '.' . implode('.', $p[1]) : ''), $sel));
            foreach ($conds as $k => $v) {
                $text .= $k === 'bp' ? " @$v" : ($k === 'dark' ? ' @dark' : " :$k");
            }
            $out[] = '`' . $text . '` ' . implode(', ', array_map(fn ($k, $v) => "$k: " . var_export($v, true), array_keys($decls), $decls));
        }
        if (!$out) {
            $u = \Phpn\View\StyleRules::utility($c, $sheet['colors'] ?? []);
            if ($u === null) {
                return null;
            }
            return 'utility class: ' . implode(', ', array_map(fn ($k, $v) => "$k: " . var_export($v, true), array_keys($u[1]), $u[1]))
                . ($u[0] ? ' (' . implode(', ', array_map(fn ($k, $v) => $k === 'bp' ? "@$v" : $k, array_keys($u[0]), $u[0])) . ')' : '');
        }
        return implode("\n\n", $out);
    }

    /** styles.php / styles/*.php: properties, states and breakpoints as array keys */
    private function styleSheetCompletion(string $before): ?array
    {
        if (!preg_match('/[\'"]([\w:@]*)$/', $before, $m)) {
            return null;
        }
        $items = [];
        foreach (\Phpn\View\StyleRules::PROPS as $prop => $type) {
            $items[] = $this->item($prop, 'prop', "style property: $type", null);
        }
        foreach (\Phpn\View\StyleRules::STATES as $st) {
            $items[] = $this->item(":$st", 'keyword', 'state variant', null);
        }
        foreach (\Phpn\View\StyleRules::BREAKPOINTS as $bp => $w) {
            $items[] = $this->item("@$bp", 'keyword', "breakpoint: from $w dp", null);
        }
        $items[] = $this->item('@dark', 'keyword', 'dark mode variant', null);
        $items[] = $this->item('@tokens', 'keyword', 'custom colors: name => #RRGGBB or [light, dark]', null);
        $out = [];
        foreach ($items as $it) {
            if ($m[1] === '' || str_starts_with($it['label'], $m[1])) {
                $out[] = $it;
            }
        }
        return $out;
    }

    private function tplWordAt(string $text, int $offset): array
    {
        $s = $offset;
        while ($s > 0 && preg_match('/[\w$]/', $text[$s - 1])) {
            $s--;
        }
        $e = $offset;
        while ($e < strlen($text) && preg_match('/\w/', $text[$e])) {
            $e++;
        }
        return [substr($text, $s, $e - $s), $s];
    }

    /** symbol under the cursor in a template */
    private function tplTarget(array $doc, int $offset): ?array
    {
        $tpl = new Tpl($doc['path'], $doc['text']);
        $text = $doc['text'];
        [$word, $start] = $this->tplWordAt($text, $offset);
        if ($word === '') {
            return null;
        }
        $views = $tpl->viewsDir();
        if ($tpl->inScript($offset) && $tpl->script !== null) {
            $s = $tpl->script;
            $local = $offset - $tpl->scriptStart;
            $vars = $this->tplVars($tpl, $s);
            $i = $s->tokenAt($local);
            // a template variable or a script function called as name()
            if ($i !== null && $s->toks[$i]->id === T_VARIABLE && isset($tpl->vars[substr($s->toks[$i]->text, 1)])) {
                return $this->tplVarTarget($tpl, substr($s->toks[$i]->text, 1), $start);
            }
            $t = $i !== null ? $this->symbolAt($s, $local, $vars) : null;
            if ($t !== null) {
                return $t + ['scanner' => $s];
            }
            foreach ($s->functions as $f) {
                if ($f['short'] === $word) {
                    return ['kind' => 'function', 'name' => $word, 'sym' => ['file' => $doc['path'], 'line' => $tpl->lc($tpl->scriptStart)[0] + $f['line'], 'col' => $f['col'] + ($f['line'] === 0 ? $tpl->lc($tpl->scriptStart)[1] : 0), 'len' => strlen($word)] + $f];
                }
            }
            return null;
        }
        $before = substr($text, max(0, $start - 2), min(2, $start));
        // component / widget tag name
        if (!str_starts_with($word, '$') && (preg_match('/\{\/?$/', $before) || substr($before, -1) === '{')) {
            if (ctype_upper($word[0])) {
                $c = Tpl::components($views)[$word] ?? null;
                return $c !== null ? ['kind' => 'component', 'name' => $word, 'start' => $start, 'sym' => ['file' => $c['path'], 'line' => 0, 'col' => 0, 'len' => 0, 'name' => $word, 'doc' => null, 'props' => $c['props'], 'rel' => $c['rel']]] : null;
            }
            $cls = Tpl::widgets()[$word] ?? null;
            if ($cls !== null) {
                $c = $this->index->cls($cls);
                $attrs = Tpl::widgetAttrs($this->index, $cls);
                $md = "```smarty\n{" . $word . "}\n```\nwidget `$cls`" . ($c !== null && Scanner::docSummary($c['doc']) !== '' ? "\n\n" . Scanner::docSummary($c['doc']) : '')
                    . "\n\nattributes: " . implode(', ', array_map(fn ($a) => "`$a`", $attrs));
                return ['kind' => 'tag', 'name' => $word, 'start' => $start, 'sym' => ($c ?? ['file' => '', 'line' => 0, 'col' => 0, 'doc' => null]) + ['md' => $md]];
            }
            return null;
        }
        // {use Store as $x}, {props Type $x}: class names
        if (ctype_upper($word[0]) && ($c = $this->index->byShort($word)) !== null && !str_starts_with($word, '$')) {
            $lineStart = strrpos(substr($text, 0, $start), "\n");
            $lineText = substr($text, $lineStart === false ? 0 : $lineStart + 1, 200);
            if (preg_match('/\{(use|props)\b/', $lineText) || preg_match('/\b' . preg_quote($word, '/') . '::/', substr($text, $start, strlen($word) + 2))) {
                return ['kind' => 'class', 'name' => $word, 'start' => $start, 'sym' => $c];
            }
        }
        // view name in a string: {include 'web/Layout'}
        if (preg_match('/[\'"]([\w\/.-]+)[\'"]/', substr($text, max(0, $start - 60), 120), $m) && str_contains($m[1], $word)) {
            $f = Tpl::resolveView($views, $m[1]);
            if ($f !== null && str_contains($m[1], '/')) {
                return ['kind' => 'view', 'name' => $m[1], 'start' => $start, 'sym' => ['file' => $f, 'line' => 0, 'col' => 0, 'len' => 0, 'name' => $m[1], 'doc' => null]];
            }
        }
        // expressions: $var, $var->member, func()
        $ctx = $tpl->context($offset);
        $code = $ctx['code'] ?? null;
        if ($code !== null) {
            // extend the expression to the end of the word under the cursor
            $full = $code . substr($text, $offset, strlen($word) - ($offset - $start));
            if (($text[$start + strlen($word)] ?? '') === '(') {
                $full .= '()'; // a call: method, not property
            }
            if (preg_match('/^\w+$/', $word) && $tpl->script !== null && !preg_match('/(->|::)\w*$/', $full)) {
                foreach ($tpl->script->functions as $f) {
                    if ($f['short'] === $word) {
                        $base = $tpl->lc($tpl->scriptStart);
                        return ['kind' => 'function', 'name' => $word, 'start' => $start, 'sym' => ['file' => $doc['path'], 'line' => $base[0] + $f['line'], 'col' => $f['col'] + ($f['line'] === 0 ? $base[1] : 0), 'len' => strlen($word)] + $f];
                    }
                }
            }
            if (str_starts_with($word, '$') && preg_match('/\$\w+$/', $full) && isset($tpl->vars[substr($word, 1)])) {
                return $this->tplVarTarget($tpl, substr($word, 1), $start);
            }
            $s = new Scanner($doc['path'], $full, true);
            $vars = $this->tplVars($tpl, $s);
            $i = count($s->toks) - 1;
            if (str_ends_with($full, '()')) {
                $i -= 2;
            }
            if ($i >= 0) {
                $t = $this->symbolAt($s, $s->toks[$i]->pos, $vars);
                if ($t !== null) {
                    return $t + ['start' => $start];
                }
                if ($tpl->script !== null) {
                    foreach ($tpl->script->functions as $f) {
                        if ($f['short'] === $word) {
                            $base = $tpl->lc($tpl->scriptStart);
                            return ['kind' => 'function', 'name' => $word, 'start' => $start, 'sym' => ['file' => $doc['path'], 'line' => $base[0] + $f['line'], 'col' => $f['col'] + ($f['line'] === 0 ? $base[1] : 0), 'len' => strlen($word)] + $f];
                        }
                    }
                }
            }
        }
        if (str_starts_with($word, '$') && isset($tpl->vars[substr($word, 1)])) {
            return $this->tplVarTarget($tpl, substr($word, 1), $start);
        }
        return null;
    }

    private function tplVarTarget(Tpl $tpl, string $name, int $start): array
    {
        $v = $tpl->vars[$name];
        $s = new Scanner($tpl->path, '$' . $name, true);
        $type = $this->tplVars($tpl, $s)($name, 0);
        return ['kind' => 'var', 'name' => $name, 'start' => $start, 'type' => $type, 'tplKind' => $v['kind'],
            'sym' => ['file' => $tpl->path, 'line' => $v['line'], 'col' => $v['col'], 'len' => strlen($name) + 1, 'doc' => null]];
    }

    private function tplHover(array $doc, int $offset): ?array
    {
        // a class name inside class="...": its rules
        $text = $doc['text'];
        $before = substr($text, max(0, $offset - 300), min(300, $offset));
        if (preg_match('/\{[A-Za-z_]\w*[^{}]*\bclass=(["\'])([^"\'{}]*)$/', $before) && preg_match('/[\w:.\-]*$/', $before, $a)
            && preg_match('/^[\w:.\-]*/', substr($text, $offset), $b) && ($cls = $a[0] . $b[0]) !== '') {
            $md = $this->classDoc(dirname((new Tpl($doc['path'], $text))->viewsDir()), $cls);
            return $md === null ? null : ['contents' => ['kind' => 'markdown', 'value' => "class `$cls`\n\n" . $md]];
        }
        $t = $this->tplTarget($doc, $offset);
        if ($t === null) {
            return null;
        }
        if ($t['kind'] === 'var') {
            $md = "```php\n" . ($t['type'] !== null ? self::shortType($t['type']) . ' ' : '') . '$' . $t['name'] . "\n```\n" . ($t['tplKind'] ?? 'variable');
        } else {
            $md = $this->describe($t, null);
        }
        return $md === '' ? null : ['contents' => ['kind' => 'markdown', 'value' => $md]];
    }

    private function componentDoc(string $name, array $sym): string
    {
        $props = implode(', ', array_map(fn ($p) => trim($p['type'] . ' $' . $p['name'] . ($p['def'] !== null ? ' = ' . $p['def'] : '')), $sym['props'] ?? []));
        return "```smarty\n{" . $name . ($props !== '' ? ' ' . implode(' ', array_map(fn ($p) => $p['name'] . '=…', $sym['props'])) : '') . "}\n```\ncomponent `" . ($sym['rel'] ?? $name) . ".tpl`" . ($props !== '' ? "\n\nprops: `$props`" : '');
    }

    private function tplDefinition(array $doc, int $offset): ?array
    {
        $t = $this->tplTarget($doc, $offset);
        if ($t === null || $t['kind'] === 'builtin' || ($t['sym']['file'] ?? '') === '') {
            return null;
        }
        return $this->location($t['sym']);
    }

    private function tplSymbols(array $doc): array
    {
        $tpl = new Tpl($doc['path'], $doc['text']);
        $out = [];
        foreach ($tpl->vars as $name => $v) {
            if (in_array($v['kind'], ['prop', 'state', 'store'], true)) {
                $out[] = $this->docSymbol('$' . $name, 'var', $doc['path'], ['line' => $v['line'], 'col' => $v['col'], 'len' => strlen($name) + 1],
                    $v['kind'] . ($v['type'] !== null ? ': ' . $v['type'] : ''));
            }
        }
        if ($tpl->script !== null) {
            $base = $tpl->lc($tpl->scriptStart);
            foreach ($tpl->script->functions as $f) {
                $out[] = $this->docSymbol($f['short'], 'method', $doc['path'], ['line' => $base[0] + $f['line'], 'col' => $f['col'] + ($f['line'] === 0 ? $base[1] : 0), 'len' => strlen($f['short'])], $this->signatureLine($f));
            }
        }
        return $out;
    }
}
