<?php
// SplFileInfo, SplFileObject, SplTempFileObject, DirectoryIterator, FilesystemIterator, RecursiveDirectoryIterator,
// written in PHP over the stream functions. Added to a program (module 'spl_file' in src/Driver.php) when its source —
// or a package it uses — mentions one of these classes.

class SplFileInfo implements Stringable
{
    protected string $pathName;
    private string $fileClass = 'SplFileObject';
    private string $infoClass = 'SplFileInfo';

    public function __construct(string $filename)
    {
        $this->pathName = $filename;
    }

    public function getPath(): string
    {
        $p = rtrim($this->pathName, '/');
        $i = strrpos($p, '/');
        return $i === false ? '' : substr($p, 0, $i);
    }

    public function getFilename(): string
    {
        $p = $this->pathName;
        $path = $this->getPath();
        return $path === '' ? $p : substr($p, strlen($path) + 1);
    }

    public function getExtension(): string
    {
        $f = $this->getFilename();
        $i = strrpos($f, '.');
        return $i === false ? '' : substr($f, $i + 1);
    }

    public function getBasename(string $suffix = ''): string
    {
        return basename($this->pathName, $suffix);
    }

    public function getPathname(): string
    {
        return $this->pathName;
    }

    private function stat(string $what): int
    {
        $st = @stat($this->pathName);
        if ($st === false) {
            throw new RuntimeException("SplFileInfo::$what(): stat failed for {$this->pathName}");
        }
        return $st[match ($what) {
            'getPerms' => 'mode', 'getInode' => 'ino', 'getSize' => 'size', 'getOwner' => 'uid', 'getGroup' => 'gid',
            'getATime' => 'atime', 'getMTime' => 'mtime', default => 'ctime',
        }];
    }

    public function getPerms(): int|false
    {
        return $this->stat('getPerms');
    }

    public function getInode(): int|false
    {
        return $this->stat('getInode');
    }

    public function getSize(): int|false
    {
        return $this->stat('getSize');
    }

    public function getOwner(): int|false
    {
        return $this->stat('getOwner');
    }

    public function getGroup(): int|false
    {
        return $this->stat('getGroup');
    }

    public function getATime(): int|false
    {
        return $this->stat('getATime');
    }

    public function getMTime(): int|false
    {
        return $this->stat('getMTime');
    }

    public function getCTime(): int|false
    {
        return $this->stat('getCTime');
    }

    public function getType(): string|false
    {
        $t = @filetype($this->pathName);
        if ($t === false) {
            throw new RuntimeException("SplFileInfo::getType(): Lstat failed for {$this->pathName}");
        }
        return $t;
    }

    public function isWritable(): bool
    {
        return is_writable($this->pathName);
    }

    public function isReadable(): bool
    {
        return is_readable($this->pathName);
    }

    public function isExecutable(): bool
    {
        return is_executable($this->pathName);
    }

    public function isFile(): bool
    {
        return is_file($this->pathName);
    }

    public function isDir(): bool
    {
        return is_dir($this->pathName);
    }

    public function isLink(): bool
    {
        return is_link($this->pathName);
    }

    public function getLinkTarget(): string|false
    {
        $t = @readlink($this->pathName);
        if ($t === false) {
            throw new RuntimeException("Unable to read link {$this->pathName}, error: Invalid argument");
        }
        return $t;
    }

    public function getRealPath(): string|false
    {
        return realpath($this->pathName === '' ? '.' : $this->pathName);
    }

    public function getFileInfo(?string $class = null): SplFileInfo
    {
        $c = $class ?? $this->infoClass;
        return new $c($this->pathName);
    }

    public function getPathInfo(?string $class = null): ?SplFileInfo
    {
        $c = $class ?? $this->infoClass;
        $path = $this->getPath();
        return $path === '' ? null : new $c($path);
    }

    public function openFile(string $mode = 'r', bool $useIncludePath = false, $context = null): SplFileObject
    {
        $c = $this->fileClass;
        return new $c($this->pathName, $mode, $useIncludePath, $context);
    }

    public function setFileClass(string $class = 'SplFileObject'): void
    {
        $this->fileClass = $class;
    }

    public function setInfoClass(string $class = 'SplFileInfo'): void
    {
        $this->infoClass = $class;
    }

    public function __toString(): string
    {
        return $this->pathName;
    }

    public function __debugInfo(): array
    {
        return ['pathName' => $this->pathName, 'fileName' => $this->getFilename()];
    }
}

class SplFileObject extends SplFileInfo implements RecursiveIterator, SeekableIterator
{
    public const DROP_NEW_LINE = 1;
    public const READ_AHEAD = 2;
    public const SKIP_EMPTY = 4;
    public const READ_CSV = 8;

    /** @var resource */
    protected $fp;
    private int $flags = 0;
    private int $maxLineLen = 0;
    /** the current line (null: none read yet) and, with READ_CSV, the current row */
    private ?string $line = null;
    private ?array $row = null;
    private int $lineNum = 0;
    /** like PHP's stream EOF flag: set when a read reached the end of the file */
    private bool $atEof = false;
    private string $delimiter = ',';
    private string $enclosure = '"';
    private string $escape = '\\';
    private bool $memory;

    public function __construct(string $filename, string $mode = 'r', bool $useIncludePath = false, $context = null)
    {
        parent::__construct($filename);
        $fp = @fopen($filename, $mode);
        if ($fp === false) {
            throw new RuntimeException("SplFileObject::__construct($filename): Failed to open stream: " . (file_exists($filename) || str_contains($mode, 'w') ? 'Permission denied' : 'No such file or directory'));
        }
        $this->fp = $fp;
        $this->memory = str_starts_with($filename, 'php://memory') || str_starts_with($filename, 'php://temp');
    }

    private function freeLine(): void
    {
        $this->line = null;
        $this->row = null;
    }

    /** spl_filesystem_file_read(): one line into $this->line ("" at the end) */
    private function readRaw(bool $silent, int $lineAdd, bool $csv): bool
    {
        $this->freeLine();
        if ($this->atEof) {
            if (!$silent) {
                throw new RuntimeException("Cannot read from file {$this->pathName}");
            }
            return false;
        }
        $buf = $this->maxLineLen > 0 ? fgets($this->fp, $this->maxLineLen + 1) : fgets($this->fp);
        if ($buf === false) {
            // PHP 8.6: nothing left to read is a failure (8.3 returned an empty line)
            $this->atEof = true;
            if (!$silent) {
                throw new RuntimeException("Cannot read from file {$this->pathName}");
            }
            return false;
        } else {
            if ($this->memory) {
                $this->atEof = feof($this->fp); // php://memory, php://temp: at the end as soon as the data is read
            } elseif (!str_ends_with($buf, "\n")) {
                $this->atEof = $this->maxLineLen <= 0 || strlen($buf) < $this->maxLineLen;
            }
            if (!$csv && ($this->flags & self::DROP_NEW_LINE)) {
                if (str_ends_with($buf, "\n")) {
                    $buf = substr($buf, 0, -1);
                }
                if (str_ends_with($buf, "\r")) {
                    $buf = substr($buf, 0, -1);
                }
            }
            $this->line = $buf;
        }
        $this->lineNum += $lineAdd;
        return true;
    }

    /** spl_filesystem_file_read_csv(): the next line (empty ones skipped with SKIP_EMPTY) parsed by php_fgetcsv(), which
     * reads the following lines of a field whose enclosure stays open */
    private function readCsv(bool $silent, ?string $d = null, ?string $e = null, ?string $esc = null): bool
    {
        do {
            $pos = ftell($this->fp);
            if (!$this->readRaw($silent, $this->line !== null || $this->row !== null ? 1 : 0, true)) {
                return false;
            }
            $l = $this->line;
        } while (($l === '' || (($this->flags & self::READ_CSV) && ($this->flags & self::DROP_NEW_LINE) && ($l === "\n" || $l === "\r\n")))
            && ($this->flags & self::SKIP_EMPTY));
        $row = __csv_record($l, $this->fp, $d ?? $this->delimiter, $e ?? $this->enclosure, $esc ?? $this->escape);
        $end = ftell($this->fp);
        if (is_int($pos) && is_int($end) && $end - $pos > strlen($l)) { // the record went on over more lines
            if ($this->memory) {
                $this->atEof = feof($this->fp);
            } else {
                fseek($this->fp, $end - 1);
                $this->atEof = fgetc($this->fp) !== "\n";
                fseek($this->fp, $end);
            }
        }
        $this->row = $row;
        return true;
    }

    private function readLineEx(bool $silent): bool
    {
        if ($this->flags & self::READ_CSV) {
            return $this->readCsv($silent);
        }
        return $this->readRaw($silent, $this->line !== null ? 1 : 0, false);
    }

    private function isLineEmpty(): bool
    {
        if ($this->row !== null) {
            return ($this->flags & self::READ_CSV) && count($this->row) === 1 ? $this->row[array_key_first($this->row)] === '' : !$this->row;
        }
        $l = (string)$this->line;
        return $l === '' || (($this->flags & self::READ_AHEAD) && ($this->flags & self::DROP_NEW_LINE) && ($l === "\n" || $l === "\r\n"));
    }

    private function readLine(bool $silent): bool
    {
        $ok = $this->readLineEx($silent);
        while (($this->flags & self::SKIP_EMPTY) && $ok && $this->isLineEmpty()) {
            $this->freeLine();
            $ok = $this->readLineEx($silent);
        }
        return $ok;
    }

    public function rewind(): void
    {
        if (!rewind($this->fp)) {
            throw new RuntimeException("Cannot rewind file {$this->pathName}");
        }
        $this->atEof = false;
        $this->freeLine();
        $this->lineNum = 0;
        if ($this->flags & self::READ_AHEAD) {
            $this->readLine(true);
        }
    }

    public function eof(): bool
    {
        return $this->atEof;
    }

    public function valid(): bool
    {
        if ($this->flags & self::READ_AHEAD) {
            return $this->line !== null || $this->row !== null;
        }
        return !$this->atEof;
    }

    /** PHP 8.6: returns the line read ahead, if any; the line read is not kept for current() */
    public function fgets(): string
    {
        if ($this->line !== null) {
            $l = $this->line;
            $this->freeLine();
            $this->lineNum++;
            return $l;
        }
        if (!$this->readRaw(true, 1, false)) {
            if (feof($this->fp)) {
                return '';
            }
            throw new RuntimeException("Cannot read from file {$this->pathName}");
        }
        $l = $this->line;
        $this->freeLine();
        return $l;
    }

    public function current(): string|array|false
    {
        if ($this->line === null && $this->row === null) {
            $this->readLine(true);
        }
        if ($this->line !== null && (!($this->flags & self::READ_CSV) || $this->row === null)) {
            return $this->line;
        }
        return $this->row ?? false;
    }

    public function key(): int
    {
        return $this->lineNum;
    }

    public function next(): void
    {
        // PHP 8.6: without a line read by current(), next() reads one (and stops counting at the end)
        if ($this->line === null && $this->row === null && !$this->readLine(true)) {
            return;
        }
        $this->freeLine();
        if ($this->flags & self::READ_AHEAD) {
            $this->readLine(true);
        }
        $this->lineNum++;
    }

    public function seek(int $line): void
    {
        if ($line < 0) {
            throw new ValueError('SplFileObject::seek(): Argument #1 ($line) must be greater than or equal to 0');
        }
        $this->rewind();
        for ($i = 0; $i < $line; $i++) {
            if (!$this->readLine(true)) {
                break;
            }
        }
        if ($line > 0 && !($this->flags & self::READ_AHEAD)) {
            $this->lineNum++;
            $this->freeLine();
        }
    }

    /** setCsvControl() with an escape argument: the default escape is no longer used (no deprecation) */
    private bool $escapeDefault = true;

    /** the escape argument, or the object's (null: the default one, which is deprecated) */
    private function csvEscape(int $given, int $n, string $method, string $escape): ?string
    {
        if ($given >= $n) {
            if (strlen($escape) > 1) {
                throw new ValueError("SplFileObject::$method(): Argument #$n (\$escape) must be empty or a single character");
            }
            return $escape;
        }
        return $this->escapeDefault ? null : $this->escape;
    }

    private static function csvChar(string $c, int $n, string $method, string $what): void
    {
        if (strlen($c) !== 1) {
            throw new ValueError("SplFileObject::$method(): Argument #$n (\$$what) must be a single character");
        }
    }

    #[\Deprecated(since: '8.6')]
    public function fgetcsv(string $separator = ',', string $enclosure = '"', string $escape = '\\'): array|false
    {
        $n = func_num_args();
        if ($n >= 1) {
            self::csvChar($separator, 1, 'fgetcsv', 'separator');
        }
        if ($n >= 2) {
            self::csvChar($enclosure, 2, 'fgetcsv', 'enclosure');
        }
        $escape = $this->csvEscape($n, 3, 'fgetcsv', $escape);
        if ($escape === null) {
            __deprecated_caller('SplFileObject::fgetcsv(): the $escape parameter must be provided, as its default value will change, either explicitly or via SplFileObject::setCsvControl()');
            $escape = $this->escape;
        }
        if (!$this->readCsv(true, $n >= 1 ? $separator : null, $n >= 2 ? $enclosure : null, $escape)) {
            return false;
        }
        return $this->row;
    }

    #[\Deprecated(since: '8.6')]
    public function fputcsv(array $fields, string $separator = ',', string $enclosure = '"', string $escape = '\\', string $eol = "\n"): int|false
    {
        $n = func_num_args();
        if ($n >= 2) {
            self::csvChar($separator, 2, 'fputcsv', 'separator');
        } else {
            $separator = $this->delimiter;
        }
        if ($n >= 3) {
            self::csvChar($enclosure, 3, 'fputcsv', 'enclosure');
        } else {
            $enclosure = $this->enclosure;
        }
        $escape = $this->csvEscape($n, 4, 'fputcsv', $escape);
        if ($escape === null) {
            __deprecated_caller('SplFileObject::fputcsv(): the $escape parameter must be provided, as its default value will change, either explicitly or via SplFileObject::setCsvControl()');
            $escape = $this->escape;
        }
        return fputcsv($this->fp, $fields, $separator, $enclosure, $escape, $eol);
    }

    #[\Deprecated(since: '8.6')]
    public function setCsvControl(string $separator = ',', string $enclosure = '"', string $escape = '\\'): void
    {
        self::csvChar($separator, 1, 'setCsvControl', 'separator');
        self::csvChar($enclosure, 2, 'setCsvControl', 'enclosure');
        if (func_num_args() >= 3) {
            if (strlen($escape) > 1) {
                throw new ValueError('SplFileObject::setCsvControl(): Argument #3 ($escape) must be empty or a single character');
            }
            $this->escapeDefault = false;
        } else {
            __deprecated_caller('SplFileObject::setCsvControl(): the $escape parameter must be provided as its default value will change');
        }
        [$this->delimiter, $this->enclosure, $this->escape] = [$separator, $enclosure, $escape];
    }

    #[\Deprecated(since: '8.6')]
    public function getCsvControl(): array
    {
        return [$this->delimiter, $this->enclosure, $this->escape];
    }

    public function flock(int $operation, &$wouldBlock = null): bool
    {
        return flock($this->fp, $operation);
    }

    public function fflush(): bool
    {
        return fflush($this->fp);
    }

    public function ftell(): int|false
    {
        return ftell($this->fp);
    }

    public function fseek(int $offset, int $whence = SEEK_SET): int
    {
        $this->freeLine();
        $this->atEof = false;
        return fseek($this->fp, $offset, $whence);
    }

    public function fgetc(): string|false
    {
        $this->freeLine();
        $c = fgetc($this->fp);
        if ($c === false) {
            $this->atEof = true;
        } elseif ($c === "\n") {
            $this->lineNum++;
        }
        return $c;
    }

    public function fpassthru(): int
    {
        $n = fpassthru($this->fp);
        $this->atEof = true;
        return $n;
    }

    public function fwrite(string $data, int $length = 0): int|false
    {
        if (func_num_args() > 1) {
            if ($length <= 0) {
                return 0;
            }
            $data = substr($data, 0, $length);
        }
        return fwrite($this->fp, $data);
    }

    public function fread(int $length): string|false
    {
        if ($length <= 0) {
            throw new ValueError('SplFileObject::fread(): Argument #1 ($length) must be greater than 0');
        }
        $this->freeLine();
        $s = fread($this->fp, $length);
        if ($s === false || strlen($s) < $length) {
            $this->atEof = true;
        }
        return $s;
    }

    public function fstat(): array
    {
        return fstat($this->fp);
    }

    public function ftruncate(int $size): bool
    {
        return ftruncate($this->fp, $size);
    }

    public function setFlags(int $flags): void
    {
        $this->flags = $flags;
    }

    public function getFlags(): int
    {
        return $this->flags;
    }

    public function setMaxLineLen(int $maxLength): void
    {
        if ($maxLength < 0) {
            throw new ValueError('SplFileObject::setMaxLineLen(): Argument #1 ($maxLength) must be greater than or equal to 0');
        }
        $this->maxLineLen = $maxLength;
    }

    public function getMaxLineLen(): int
    {
        return $this->maxLineLen;
    }

    public function hasChildren(): bool
    {
        return false;
    }

    public function getChildren(): ?RecursiveIterator
    {
        return null;
    }

    public function getCurrentLine(): string
    {
        return $this->fgets();
    }

    public function __toString(): string
    {
        $c = $this->current();
        return is_array($c) ? 'Array' : (string)$c;
    }
}

class SplTempFileObject extends SplFileObject
{
    public function __construct(int $maxMemory = 2 * 1024 * 1024)
    {
        $name = $maxMemory < 0 ? 'php://memory' : ($maxMemory === 2 * 1024 * 1024 ? 'php://temp' : "php://temp/maxmemory:$maxMemory");
        parent::__construct($maxMemory < 0 ? 'php://memory' : 'php://temp', 'wb');
        $this->pathName = $name;
    }

    public function getPath(): string
    {
        return '';
    }

    public function getFilename(): string
    {
        return $this->pathName;
    }
}

class DirectoryIterator extends SplFileInfo implements SeekableIterator
{
    /** @var list<string> */
    protected array $entries = [];
    protected int $pos = 0;
    protected string $dir;

    public function __construct(string $directory)
    {
        if ($directory === '') {
            throw new ValueError(static::class . '::__construct(): Argument #1 ($directory) must not be empty');
        }
        $list = is_dir($directory) ? @scandir($directory, SCANDIR_SORT_NONE) : false;
        if ($list === false) {
            throw new UnexpectedValueException(static::class . "::__construct($directory): Failed to open directory: No such file or directory");
        }
        $this->dir = rtrim($directory, '/');
        $this->entries = $this->filterEntries($list);
        parent::__construct($this->entryPath());
    }

    /** @param list<string> $list */
    protected function filterEntries(array $list): array
    {
        return $list;
    }

    protected function entryPath(): string
    {
        return isset($this->entries[$this->pos]) ? $this->dir . '/' . $this->entries[$this->pos] : '';
    }

    public function isDot(): bool
    {
        $f = $this->entries[$this->pos] ?? '';
        return $f === '.' || $f === '..';
    }

    public function getFilename(): string
    {
        return $this->entries[$this->pos] ?? '';
    }

    public function getPath(): string
    {
        return $this->dir;
    }

    public function current(): mixed
    {
        return $this;
    }

    public function key(): mixed
    {
        return $this->pos;
    }

    public function next(): void
    {
        $this->pos++;
        $this->pathName = $this->entryPath();
    }

    public function rewind(): void
    {
        $this->pos = 0;
        $this->pathName = $this->entryPath();
    }

    public function valid(): bool
    {
        return $this->pos < count($this->entries);
    }

    public function seek(int $offset): void
    {
        $this->pos = $offset;
        $this->pathName = $this->entryPath();
    }

    public function __toString(): string
    {
        return $this->getFilename();
    }
}

class FilesystemIterator extends DirectoryIterator
{
    public const CURRENT_MODE_MASK = 240;
    public const CURRENT_AS_PATHNAME = 32;
    public const CURRENT_AS_FILEINFO = 0;
    public const CURRENT_AS_SELF = 16;
    public const KEY_MODE_MASK = 3840;
    public const KEY_AS_PATHNAME = 0;
    public const KEY_AS_FILENAME = 256;
    public const FOLLOW_SYMLINKS = 16384;
    public const NEW_CURRENT_AND_KEY = 256;
    public const OTHER_MODE_MASK = 28672;
    public const SKIP_DOTS = 4096;
    public const UNIX_PATHS = 8192;

    protected int $fsFlags;

    public function __construct(string $directory, int $flags = self::KEY_AS_PATHNAME | self::CURRENT_AS_FILEINFO | self::SKIP_DOTS)
    {
        $this->fsFlags = $flags | self::SKIP_DOTS;
        parent::__construct($directory);
    }

    protected function filterEntries(array $list): array
    {
        return array_values(array_filter($list, fn ($f) => $f !== '.' && $f !== '..'));
    }

    public function getFlags(): int
    {
        return $this->fsFlags & ~self::SKIP_DOTS | ($this->fsFlags & self::SKIP_DOTS);
    }

    public function setFlags(int $flags): void
    {
        $this->fsFlags = $flags;
    }

    public function current(): mixed
    {
        if ($this->fsFlags & self::CURRENT_AS_PATHNAME) {
            return $this->getPathname();
        }
        if ($this->fsFlags & self::CURRENT_AS_SELF) {
            return $this;
        }
        return new SplFileInfo($this->getPathname());
    }

    public function key(): mixed
    {
        return ($this->fsFlags & self::KEY_AS_FILENAME) ? $this->getFilename() : $this->getPathname();
    }

    public function __toString(): string
    {
        return $this->getPathname();
    }
}

class RecursiveDirectoryIterator extends FilesystemIterator implements RecursiveIterator
{
    private string $subPath = '';

    public function __construct(string $directory, int $flags = self::KEY_AS_PATHNAME | self::CURRENT_AS_FILEINFO)
    {
        $this->fsFlags = $flags;
        DirectoryIterator::__construct($directory);
    }

    protected function filterEntries(array $list): array
    {
        return ($this->fsFlags & self::SKIP_DOTS) ? array_values(array_filter($list, fn ($f) => $f !== '.' && $f !== '..')) : $list;
    }

    public function hasChildren(bool $allowLinks = false): bool
    {
        if ($this->isDot()) {
            return false;
        }
        $p = $this->getPathname();
        return is_dir($p) && ($allowLinks || ($this->fsFlags & self::FOLLOW_SYMLINKS) || !is_link($p));
    }

    public function getChildren(): RecursiveDirectoryIterator
    {
        $c = new static($this->getPathname(), $this->fsFlags);
        $c->subPath = ($this->subPath === '' ? '' : $this->subPath . '/') . $this->getFilename();
        return $c;
    }

    public function getSubPath(): string
    {
        return $this->subPath;
    }

    public function getSubPathname(): string
    {
        return ($this->subPath === '' ? '' : $this->subPath . '/') . $this->getFilename();
    }
}
