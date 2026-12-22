<?php
// phpn standard classes. This file is written in PHP syntax and compiled together
// with every program (the runtime C code refers to them by their cls_* names).

interface Stringable {}
interface Traversable {}
interface Iterator extends Traversable {}
interface IteratorAggregate extends Traversable {}
interface ArrayAccess {}
interface Countable {}
interface JsonSerializable {}
interface Serializable {}
interface UnitEnum {}
interface BackedEnum extends UnitEnum {}
interface Throwable extends Stringable {}

class stdClass {}

class Exception implements Throwable
{
    protected $message = '';
    private string $string = '';
    protected $code = 0;
    protected string $file = '';
    protected int $line = 0;
    private array $trace = [];
    private ?Throwable $previous = null;

    public function __construct($message = '', $code = 0, $previous = null)
    {
        // string $message, int $code, ?Throwable $previous: checked and converted as an internal function does
        if (!is_string($message)) {
            if ($message === null) {
                trigger_error('Exception::__construct(): Passing null to parameter #1 ($message) of type string is deprecated', E_USER_DEPRECATED);
                $message = '';
            } elseif (is_scalar($message) || $message instanceof Stringable) {
                $message = (string)$message;
            } else {
                throw new TypeError('Exception::__construct(): Argument #1 ($message) must be of type string, ' . get_debug_type($message) . ' given');
            }
        }
        if (!is_int($code)) {
            if ($code === null) {
                trigger_error('Exception::__construct(): Passing null to parameter #2 ($code) of type int is deprecated', E_USER_DEPRECATED);
                $code = 0;
            } elseif (is_bool($code) || (is_float($code) && $code == (int)$code) || (is_string($code) && is_numeric($code) && (int)$code == $code)) {
                $code = (int)$code;
            } else {
                throw new TypeError('Exception::__construct(): Argument #2 ($code) must be of type int, ' . get_debug_type($code) . ' given');
            }
        }
        if ($previous !== null && !$previous instanceof Throwable) {
            throw new TypeError('Exception::__construct(): Argument #3 ($previous) must be of type ?Throwable, ' . get_debug_type($previous) . ' given');
        }
        $this->message = $message;
        $this->code = $code;
        $this->previous = $previous;
    }

    final public function getMessage() { return $this->message; }
    final public function getCode() { return $this->code; }
    final public function getPrevious() { return $this->previous; }
    final public function getFile() { return $this->file; }
    final public function getLine() { return $this->line; }
    final public function getTrace() { return $this->trace; }
    final public function getTraceAsString() { return __phpn_trace_string($this->trace); }

    public function __toString()
    {
        return __phpn_exception_string($this);
    }
}

class Error implements Throwable
{
    protected $message = '';
    private string $string = '';
    protected $code = 0;
    protected string $file = '';
    protected int $line = 0;
    private array $trace = [];
    private ?Throwable $previous = null;

    public function __construct($message = '', $code = 0, $previous = null)
    {
        // string $message, int $code, ?Throwable $previous: checked and converted as an internal function does
        if (!is_string($message)) {
            if ($message === null) {
                trigger_error('Error::__construct(): Passing null to parameter #1 ($message) of type string is deprecated', E_USER_DEPRECATED);
                $message = '';
            } elseif (is_scalar($message) || $message instanceof Stringable) {
                $message = (string)$message;
            } else {
                throw new TypeError('Error::__construct(): Argument #1 ($message) must be of type string, ' . get_debug_type($message) . ' given');
            }
        }
        if (!is_int($code)) {
            if ($code === null) {
                trigger_error('Error::__construct(): Passing null to parameter #2 ($code) of type int is deprecated', E_USER_DEPRECATED);
                $code = 0;
            } elseif (is_bool($code) || (is_float($code) && $code == (int)$code) || (is_string($code) && is_numeric($code) && (int)$code == $code)) {
                $code = (int)$code;
            } else {
                throw new TypeError('Error::__construct(): Argument #2 ($code) must be of type int, ' . get_debug_type($code) . ' given');
            }
        }
        if ($previous !== null && !$previous instanceof Throwable) {
            throw new TypeError('Error::__construct(): Argument #3 ($previous) must be of type ?Throwable, ' . get_debug_type($previous) . ' given');
        }
        $this->message = $message;
        $this->code = $code;
        $this->previous = $previous;
    }

    final public function getMessage() { return $this->message; }
    final public function getCode() { return $this->code; }
    final public function getPrevious() { return $this->previous; }
    final public function getFile() { return $this->file; }
    final public function getLine() { return $this->line; }
    final public function getTrace() { return $this->trace; }
    final public function getTraceAsString() { return __phpn_trace_string($this->trace); }

    public function __toString()
    {
        return __phpn_exception_string($this);
    }
}

class ErrorException extends Exception
{
    protected int $severity = E_ERROR;

    public function __construct($message = '', $code = 0, $severity = E_ERROR, $filename = null, $line = null, $previous = null)
    {
        // string $message, int $code, ?Throwable $previous: checked and converted as an internal function does
        if (!is_string($message)) {
            if ($message === null) {
                trigger_error('ErrorException::__construct(): Passing null to parameter #1 ($message) of type string is deprecated', E_USER_DEPRECATED);
                $message = '';
            } elseif (is_scalar($message) || $message instanceof Stringable) {
                $message = (string)$message;
            } else {
                throw new TypeError('ErrorException::__construct(): Argument #1 ($message) must be of type string, ' . get_debug_type($message) . ' given');
            }
        }
        if (!is_int($code)) {
            if ($code === null) {
                trigger_error('ErrorException::__construct(): Passing null to parameter #2 ($code) of type int is deprecated', E_USER_DEPRECATED);
                $code = 0;
            } elseif (is_bool($code) || (is_float($code) && $code == (int)$code) || (is_string($code) && is_numeric($code) && (int)$code == $code)) {
                $code = (int)$code;
            } else {
                throw new TypeError('ErrorException::__construct(): Argument #2 ($code) must be of type int, ' . get_debug_type($code) . ' given');
            }
        }
        if ($previous !== null && !$previous instanceof Throwable) {
            throw new TypeError('ErrorException::__construct(): Argument #6 ($previous) must be of type ?Throwable, ' . get_debug_type($previous) . ' given');
        }
        parent::__construct($message, $code, $previous);
        $this->severity = $severity;
        if ($filename !== null) {
            $this->file = $filename;
        }
        if ($line !== null) {
            $this->line = $line;
        }
    }

    final public function getSeverity(): int { return $this->severity; }
}
class LogicException extends Exception {}
class BadFunctionCallException extends LogicException {}
class BadMethodCallException extends BadFunctionCallException {}
class DomainException extends LogicException {}
class InvalidArgumentException extends LogicException {}
class LengthException extends LogicException {}
class OutOfRangeException extends LogicException {}
class RuntimeException extends Exception {}
class OutOfBoundsException extends RuntimeException {}
class OverflowException extends RuntimeException {}
class RangeException extends RuntimeException {}
class UnderflowException extends RuntimeException {}
class UnexpectedValueException extends RuntimeException {}
class JsonException extends Exception {}

class TypeError extends Error {}
class ValueError extends Error {}
class ArithmeticError extends Error {}
class DivisionByZeroError extends ArithmeticError {}
class ArgumentCountError extends TypeError {}
class AssertionError extends Error {}
class UnhandledMatchError extends Error {}
class CompileError extends Error {}
class ParseError extends CompileError {}

/** Generator — its methods work via __phpn_gen() in runtime/gen.c */
final class Generator implements Iterator
{
    private $h;
    public function current(): mixed { return __phpn_gen(0, $this->h); }
    public function key(): mixed { return __phpn_gen(1, $this->h); }
    public function next(): void { __phpn_gen(2, $this->h); }
    public function valid(): bool { return __phpn_gen(3, $this->h); }
    public function rewind(): void { __phpn_gen(4, $this->h); }
    public function send(mixed $value): mixed { return __phpn_gen(5, $this->h, $value); }
    public function getReturn(): mixed { return __phpn_gen(6, $this->h); }
    public function throw(Throwable $exception): mixed { return __phpn_gen(7, $this->h, $exception); }
}

function __phpn_trace_string(array $trace): string
{
    $s = '';
    foreach ($trace as $i => $f) {
        $s .= '#' . $i . ' ' . (isset($f['file']) ? $f['file'] . '(' . $f['line'] . '): ' : '[internal function]: ')
            . (isset($f['class']) ? $f['class'] . $f['type'] : '') . $f['function']
            . '(' . (isset($f['args']) && is_array($f['args']) ? __phpn_trace_args($f['args']) : '') . ")\n";
    }
    return $s . '#' . count($trace) . ' {main}';
}

/** debug_print_backtrace(): the frames of debug_backtrace() as getTraceAsString() prints them, without {main} */
function debug_print_backtrace(int $options = 0, int $limit = 0): void
{
    $trace = debug_backtrace($options & DEBUG_BACKTRACE_IGNORE_ARGS, $limit > 0 ? $limit + 1 : 0);
    array_shift($trace);
    echo substr(__phpn_trace_string($trace), 0, -strlen('#' . count($trace) . ' {main}'));
}

/** the arguments of a stack trace frame as getTraceAsString() shows them */
function __phpn_trace_args(array $args): string
{
    $max = (int)ini_get('zend.exception_string_param_max_len');
    $out = [];
    foreach ($args as $k => $a) {
        $s = is_string($k) ? "$k: " : '';
        if ($a === null) {
            $s .= 'NULL';
        } elseif (is_bool($a)) {
            $s .= $a ? 'true' : 'false';
        } elseif (is_int($a)) {
            $s .= $a;
        } elseif (is_float($a)) {
            $f = (string)$a;
            $s .= is_finite($a) && !str_contains($f, '.') ? $f . '.0' : $f;
        } elseif (is_string($a)) {
            $t = strlen($a) > $max ? substr($a, 0, $max) : $a;
            $e = '';
            for ($j = 0, $n = strlen($t); $j < $n; $j++) {
                $c = ord($t[$j]);
                if ($c < 32 || $c === 92 || $c > 126) {
                    $e .= match ($c) { 10 => '\n', 13 => '\r', 9 => '\t', 12 => '\f', 11 => '\v', 92 => '\\\\', 27 => '\e',
                        default => '\x' . strtoupper(sprintf('%02x', $c)) };
                } else {
                    $e .= $t[$j];
                }
            }
            $s .= "'" . $e . (strlen($a) > $max ? "...'" : "'");
        } elseif (is_array($a)) {
            $s .= 'Array';
        } elseif ($a instanceof UnitEnum) {
            $s .= get_class($a) . '::' . $a->name;
        } elseif (is_object($a)) {
            $s .= 'Object(' . get_class($a) . ')';
        } else {
            $s .= 'Resource id #' . (int)$a;
        }
        $out[] = $s;
    }
    return implode(', ', $out);
}

function __phpn_exception_string(Throwable $e): string
{
    $chain = [];
    for ($x = $e; $x !== null; $x = $x->getPrevious()) {
        $chain[] = $x;
    }
    $s = '';
    foreach (array_reverse($chain) as $i => $x) {
        $m = $x->getMessage();
        if (in_array(get_class($x), ['TypeError', 'ArgumentCountError'], true) && str_contains($m, ', called in ')) {
            $m .= ' and defined';
        }
        $msg = $m === '' ? '' : ': ' . $m;
        $s .= ($i > 0 ? "\n\nNext " : '') . get_class($x) . $msg . ' in ' . $x->getFile() . ':' . $x->getLine()
            . "\nStack trace:\n" . $x->getTraceAsString();
    }
    return $s;
}

function pcntl_waitpid(int $process_id, &$status, int $flags = 0, &$resource_usage = []): int
{
    [$r, $status] = __waitpid($process_id, $flags);
    return $r;
}

function pcntl_wait(&$status, int $flags = 0, &$resource_usage = []): int
{
    [$r, $status] = __waitpid(-1, $flags);
    return $r;
}
