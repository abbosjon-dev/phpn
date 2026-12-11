<?php

declare(strict_types=1);

namespace Phpn;

/**
 * phpn new: argument parsing, the questions asked on a terminal, and the summary printed after scaffolding
 * (the files themselves come from Scaffold).
 *
 *   phpn new <dir> [--template <t>] [--lang en,uz] [--docker|--no-docker] [--platform native,web,...]
 *   phpn new blog <dir> [--name "Title"] [--lang en,uz] [--no-docker]
 *   phpn new                       on a terminal: asks for what is missing (directory, template, languages,
 *                                  Docker, platforms); --no-interaction (-n) or no terminal: fails as before
 *   phpn new --interactive (-i)    asks even when stdin is not a terminal (answers piped in)
 *   phpn new --list | --help
 *
 * The prompts read lines from stdin (number or name, Enter for the default), so they work the same in any console,
 * Windows included.
 */
final class NewCommand
{
    public const USAGE = <<<TXT
        Usage:
          phpn new                               On a terminal: asks for the directory, template, languages, Docker
                                                 and target platforms (Enter keeps the default shown in [brackets])
          phpn new <dir>                         App + server starter (main.php, server.php, routes/, app/, views/, lang/)
          phpn new <dir> --template <t>          Start from a template (phpn new --list)
          phpn new blog <dir>                    The blog in one native binary: posts, admin login and editor, SQLite,
                                                 layout templates, en + uz texts, Dockerfile, README and a test
                                                 (the same as --template blog)
        Options:
          -t, --template <t>                     blank (default), blog, blog-reader, api, chat, crud
              --name "My blog"                   the site title of the blog (default: from the directory name)
              --lang en,uz                       the languages to include (lang/*.json); the first is the default
              --docker / --no-docker             a Dockerfile + .dockerignore (default: only the blog has one)
              --platform native,web,android      the platforms to show build commands for (native, windows, web,
                                                 android, ios; what the template supports)
          -i, --interactive                      ask even when stdin is not a terminal (answers can be piped in)
          -n, --no-interaction                   never ask: what is missing is an error
              --list                             the templates, with descriptions
              --help                             this text

          phpn new blog my-blog && cd my-blog && phpn build && ./my-blog
          Tutorial: docs/tutorials/first-blog.md

        TXT;

    /** @var resource */
    private $in;
    /** @var resource */
    private $out;

    /** whether the terminal shows what is typed (stdin is a terminal) */
    private bool $echoed;

    /** @param ?resource $in @param ?resource $out */
    public function __construct($in = null, $out = null)
    {
        $this->in = $in ?? STDIN;
        $this->out = $out ?? STDOUT;
        $this->echoed = function_exists('stream_isatty') && @stream_isatty($this->in);
    }

    /** @param list<string> $args the arguments after `new` @return int exit code */
    public function run(array $args): int
    {
        $o = ['dir' => null, 'template' => null, 'name' => null, 'lang' => null, 'docker' => null, 'platform' => null];
        $interactive = null; // null: when stdin and stdout are a terminal and something is missing
        $positional = [];
        $legacyBlog = false;
        while ($args) {
            $a = array_shift($args);
            if ($a === '--help' || $a === '-h') {
                $this->say(self::USAGE);
                return 0;
            } elseif ($a === '--list') {
                $this->say($this->listing());
                return 0;
            } elseif ($a === '--interactive' || $a === '-i') {
                $interactive = true;
            } elseif ($a === '--no-interaction' || $a === '-n') {
                $interactive = false;
            } elseif ($a === '--docker' || $a === '--no-docker') {
                $o['docker'] = $a === '--docker';
            } elseif (in_array($a, ['--template', '-t', '--name', '--lang', '--platform'], true)) {
                $v = array_shift($args) ?? throw new CompileError("$a requires a value (phpn new --help)");
                $o[$a === '-t' ? 'template' : substr($a, 2)] = $v;
            } elseif (preg_match('/^--(template|name|lang|platform)=(.*)$/s', $a, $m)) {
                $o[$m[1]] = $m[2];
            } elseif (!str_starts_with($a, '-') && count($positional) < 2) {
                $positional[] = $a;
            } else {
                throw new CompileError("unknown argument: $a (phpn new --help)");
            }
        }
        if (count($positional) === 2) {
            // phpn new blog <dir>: the only two-word form
            if ($positional[0] !== Scaffold::BLOG) {
                throw new CompileError("unknown argument: {$positional[1]} (phpn new --help)");
            }
            if ($o['template'] !== null && Scaffold::canonical($o['template']) !== Scaffold::BLOG) {
                throw new CompileError("phpn new blog <dir> and --template {$o['template']}: choose one");
            }
            $o['template'] = Scaffold::BLOG;
            $o['dir'] = $positional[1];
            $legacyBlog = true;
        } else {
            $o['dir'] = $positional[0] ?? null;
        }
        if ($o['template'] !== null) {
            $given = $o['template'];
            $o['template'] = Scaffold::canonical($given);
            if (!$legacyBlog && ($note = self::renameNote($given)) !== null) {
                fwrite(STDERR, "note: $note\n");
            }
            if (!Scaffold::exists($o['template'])) {
                throw new CompileError("unknown template: $given (phpn new --list: " . implode(', ', array_keys(Scaffold::templates())) . ')');
            }
        }

        $bareBlog = $o['dir'] === Scaffold::BLOG && $o['template'] === null && !$legacyBlog;
        $interactive ??= ($o['dir'] === null || $bareBlog) && $this->isTerminal();
        if ($interactive) {
            if ($bareBlog) {
                // `phpn new blog` on a terminal: the blog, in a directory to choose
                $o['template'] = Scaffold::BLOG;
                $o['dir'] = null;
            }
            if (!$this->ask($o)) {
                $this->say("Cancelled: nothing was created.\n");
                return 1;
            }
        }
        if ($o['dir'] === null) {
            throw new CompileError('phpn new <dir> [--template ' . implode('|', array_keys(Scaffold::templates())) . ']   (phpn new --help; on a terminal, phpn new asks)');
        }
        if ($bareBlog && !$interactive) {
            fwrite(STDERR, "note: this makes a blank project in blog/; for the blog template: phpn new blog <dir>\n");
        }
        return $this->create($o);
    }

    /** the one-line notice for a template name whose meaning changed, or null */
    public static function renameNote(string $template): ?string
    {
        return match ($template) {
            'blog' => 'the blog template is now the blog in one native binary (as phpn new blog <dir>); '
                . 'the earlier blog with a reader app is --template blog-reader',
            'blog-starter' => 'blog-starter is now called blog (--template blog, or phpn new blog <dir>)',
            default => null,
        };
    }

    /** phpn new --list */
    public function listing(): string
    {
        $t = Scaffold::templates();
        $w = max(array_map('strlen', array_keys($t))) + 2;
        $s = "Templates (phpn new <dir> --template <name>):\n";
        foreach ($t as $name => $desc) {
            $s .= '  ' . str_pad($name, $w) . self::wrap($desc, 2 + $w) . "\n";
        }
        $aliases = array_map(fn ($old, $new) => "$old = $new", array_keys(Scaffold::ALIASES), Scaffold::ALIASES);
        return $s . "\nAlso: phpn new blog <dir> (the blog template). Old names: " . implode(', ', $aliases) . ".\n";
    }

    private function isTerminal(): bool
    {
        if (getenv('CI') !== false && getenv('CI') !== '' && getenv('CI') !== 'false') {
            return false;
        }
        return function_exists('stream_isatty') && @stream_isatty($this->in) && @stream_isatty($this->out);
    }

    // ---------------------------------------------------------------- questions

    /** asks for every option not given on the command line; false: cancelled (no input, or "no" at the end) */
    private function ask(array &$o): bool
    {
        $this->say("Create a new phpn project. Press Enter to keep the default in [brackets].\n");
        if ($o['dir'] === null) {
            $default = $o['template'] === null || $o['template'] === 'blank' ? 'my-app' : 'my-' . $o['template'];
            $dir = $this->prompt('Project directory', $default, function (string $v): ?string {
                $name = strtolower(basename(str_replace('\\', '/', $v)));
                if (!preg_match('/^[a-z0-9][a-z0-9._-]*$/', $name)) {
                    return null;
                }
                return file_exists($v) && (scandir($v) ?: []) !== ['.', '..'] ? null : $v;
            }, "a new or empty directory; its name (letters, digits, '.', '-', '_') names the program");
            if ($dir === null) {
                return false;
            }
            $o['dir'] = $dir;
        }
        if ($o['template'] === null) {
            $names = array_keys(Scaffold::templates());
            $this->say("\nTemplates:\n");
            $w = max(array_map('strlen', $names)) + 2;
            foreach (Scaffold::templates() as $name => $desc) {
                $n = array_search($name, $names, true) + 1;
                $this->say(sprintf('  %2d) ', $n) . str_pad($name, $w) . self::wrap($desc, 6 + $w) . "\n");
            }
            $t = $this->prompt('Template (number or name)', 'blank', function (string $v) use ($names): ?string {
                if (ctype_digit($v) && isset($names[(int)$v - 1])) {
                    return $names[(int)$v - 1];
                }
                return Scaffold::exists(strtolower($v)) ? Scaffold::canonical(strtolower($v)) : null;
            }, 'a number from 1 to ' . count($names) . ' or a template name');
            if ($t === null) {
                return false;
            }
            $o['template'] = $t;
        }
        $template = $o['template'];
        $langs = Scaffold::languages($template);
        if ($o['lang'] === null && $langs) {
            $l = $this->prompt('Languages (' . implode(', ', $langs) . '; comma-separated, the first is the default)', implode(',', $langs),
                function (string $v) use ($langs): ?string {
                    $pick = array_values(array_unique(array_filter(array_map(fn ($x) => strtolower(trim($x)), explode(',', $v)), 'strlen')));
                    return $pick && !array_diff($pick, $langs) ? implode(',', $pick) : null;
                }, 'some of: ' . implode(', ', $langs));
            if ($l === null) {
                return false;
            }
            $o['lang'] = $l;
        }
        if ($o['docker'] === null) {
            $def = (bool)(Scaffold::templateInfo($template)['docker'] ?? false);
            $d = $this->yesNo('Add a Dockerfile (container image of the server)?', $def);
            if ($d === null) {
                return false;
            }
            $o['docker'] = $d;
        }
        $platforms = Scaffold::platforms($template);
        if ($o['platform'] === null && count($platforms) > 1) {
            $this->say("\nTarget platforms:\n");
            foreach ($platforms as $i => $p) {
                $this->say(sprintf('  %2d) %-9s %s', $i + 1, $p, Scaffold::PLATFORMS[$p] ?? '') . "\n");
            }
            $p = $this->prompt('Platforms (numbers or names, comma-separated)', $platforms[0], function (string $v) use ($platforms): ?string {
                $pick = [];
                foreach (explode(',', $v) as $x) {
                    $x = strtolower(trim($x));
                    if ($x === '') {
                        continue;
                    }
                    $p = ctype_digit($x) ? ($platforms[(int)$x - 1] ?? null) : (in_array($x, $platforms, true) ? $x : null);
                    if ($p === null) {
                        return null;
                    }
                    $pick[] = $p;
                }
                return $pick ? implode(',', array_unique($pick)) : null;
            }, 'numbers from 1 to ' . count($platforms) . ' or names, e.g. 1,3');
            if ($p === null) {
                return false;
            }
            $o['platform'] = $p;
        }
        $this->say("\n  directory  {$o['dir']}\n  template   $template\n"
            . ($langs ? "  languages  {$o['lang']}\n" : '')
            . '  docker     ' . ($o['docker'] ? 'yes' : 'no') . "\n"
            . '  platforms  ' . ($o['platform'] ?? $platforms[0]) . "\n");
        return $this->yesNo('Create the project?', true) === true;
    }

    /**
     * one question; $check returns the accepted value or null (asked again, up to 5 times)
     * @param callable(string): ?string $check
     * @return ?string null: no input (end of stdin) or too many invalid answers
     */
    private function prompt(string $question, string $default, callable $check, string $hint): ?string
    {
        for ($try = 0; $try < 5; $try++) {
            $this->say("$question [$default]: ");
            $line = fgets($this->in);
            if ($line === false) {
                $this->say("\n");
                return null;
            }
            $v = trim($line);
            if (!$this->echoed) {
                $this->say("$v\n"); // piped answers: show them, as a terminal would
            }
            $v = $v === '' ? $default : $v;
            if (($r = $check($v)) !== null) {
                return $r;
            }
            $this->say("  Please enter $hint.\n");
        }
        return null;
    }

    private function yesNo(string $question, bool $default): ?bool
    {
        $hint = $default ? 'Y/n' : 'y/N';
        $r = $this->prompt($question, $hint, fn (string $v): ?string => match (strtolower($v)) {
            'y', 'yes' => 'y',
            'n', 'no' => 'n',
            strtolower($hint) => $default ? 'y' : 'n',
            default => null,
        }, 'y or n');
        return $r === null ? null : $r === 'y';
    }

    // ---------------------------------------------------------------- scaffolding and the summary

    private function create(array $o): int
    {
        $dir = $o['dir'];
        $template = $o['template'] ?? 'blank';
        $langs = $o['lang'] !== null ? explode(',', $o['lang']) : null;
        $platforms = Scaffold::platforms($template);
        $chosen = []; // build commands are shown for the platforms asked for (--platform, or the question)
        if ($o['platform'] !== null) {
            $chosen = array_values(array_unique(array_filter(array_map(fn ($x) => strtolower(trim($x)), explode(',', $o['platform'])), 'strlen')));
            if (!$chosen || array_diff($chosen, $platforms)) {
                throw new CompileError("--platform: the $template template builds for " . implode(', ', $platforms) . ' (got: ' . $o['platform'] . ')');
            }
        }
        if ($o['name'] !== null && $template !== Scaffold::BLOG) {
            throw new CompileError('--name: only the blog template takes a title (phpn new blog <dir> --name "My blog")');
        }
        $bin = strtolower(basename(str_replace('\\', '/', $dir)));
        if ($template === Scaffold::BLOG) {
            $docker = $o['docker'] ?? true;
            $files = Scaffold::blog($dir, $o['name'], $langs ?? Scaffold::blogLocales(), $docker);
            $this->say("Blog created: $dir\n");
            $this->files($dir, $files);
            $steps = ["cd $dir" => '', 'phpn build' => "compiles the blog into one binary: ./$bin",
                "./$bin" => 'http://127.0.0.1:8080 (the admin password is printed on the first start)',
                'phpn test' => 'runs tests/BlogTest.php'];
        } else {
            $docker = (bool)$o['docker'];
            $files = Scaffold::project($dir, $template, $langs, $docker);
            $this->say("Project created: $dir" . ($template !== 'blank' ? " (template: $template)" : '') . "\n");
            $this->files($dir, $files);
            $steps = ["cd $dir" => ''];
            foreach (Scaffold::templateInfo($template)['next'] ?? [] as $line) {
                [$c, $note] = array_pad(explode('#', strtr($line, ['__APP_NAME__' => $bin]), 2), 2, '');
                $steps[rtrim($c) !== '' ? rtrim($c) : ' '] = trim($note);
            }
        }
        $cmds = Scaffold::templateInfo($template)['platforms'] ?? [];
        foreach ($chosen as $p) {
            if ($p === 'native' && $template === Scaffold::BLOG) {
                continue; // phpn build is already a step
            }
            [$c, $note] = array_pad(explode('#', strtr($cmds[$p] ?? '', ['__APP_NAME__' => $bin]), 2), 2, '');
            $steps[rtrim($c)] = trim($note) !== '' ? trim($note) : (Scaffold::PLATFORMS[$p] ?? $p);
            if ($p !== 'native') {
                $steps["phpn doctor --target $p"] = 'checks the toolchain for ' . $p;
            }
        }
        if ($docker) {
            $steps["docker build -t $bin ."] = 'the container image';
        }
        // align the notes; a long command without a note (phpn make:crud ...) does not widen the column
        $w = max(array_map('strlen', array_keys(array_filter($steps, fn ($n) => $n !== '')))) + 2;
        $this->say("\nNext steps:\n");
        foreach ($steps as $cmdline => $note) {
            $this->say(rtrim('  ' . str_pad(trim((string)$cmdline) === '' ? '' : (string)$cmdline, $w) . ($note !== '' ? "# $note" : '')) . "\n");
        }
        if ($template === Scaffold::BLOG) {
            $this->say("\nTutorial: https://github.com/abbosjon-dev/phpn/blob/main/docs/tutorials/first-blog.md\n");
        }
        return 0;
    }

    /** @param list<string> $files */
    private function files(string $dir, array $files): void
    {
        foreach ($files as $f) {
            $this->say('  ' . substr($f, strlen($dir) + 1) . "\n");
        }
    }

    private function say(string $s): void
    {
        fwrite($this->out, $s);
    }

    /** wraps a description to the terminal width (80 columns), continuation lines indented by $indent */
    private static function wrap(string $text, int $indent): string
    {
        return wordwrap($text, max(30, 100 - $indent), "\n" . str_repeat(' ', $indent), true);
    }
}
