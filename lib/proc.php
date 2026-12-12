<?php
// proc_open() and the process functions, written in PHP over runtime/mod_proc.c (__proc_spawn, __proc_wait,
// __proc_kill, __proc_close). Added to a program (module 'proc' in src/Driver.php) when its source mentions them.
// POSIX: fork + exec (a string command runs through /bin/sh -c, an array command without a shell); Windows:
// CreateProcess (a string command through cmd.exe /s /c, as PHP does); the web target has no processes: proc_open()
// warns and returns false.

function proc_open(array|string $command, array $descriptor_spec, mixed &$pipes, ?string $cwd = null, ?array $env_vars = null, ?array $options = null)
{
    if (is_array($command)) {
        if ($command === []) {
            throw new ValueError('proc_open(): Argument #1 ($command) must not be empty');
        }
        $argv = [];
        $n = 0;
        foreach ($command as $arg) {
            $n++;
            if (is_array($arg)) {
                __warn_caller('Array to string conversion');
                $arg = 'Array';
            }
            $s = (string)$arg;
            if (str_contains($s, "\0")) {
                throw new ValueError("Command array element $n contains a null byte");
            }
            if ($n === 1 && $s === '') {
                throw new ValueError('First element must contain a non-empty program name');
            }
            $argv[] = $s;
        }
        $command = $argv;
    }
    if ($cwd !== null && str_contains($cwd, "\0")) {
        throw new ValueError('proc_open(): Argument #4 ($cwd) must not contain any null bytes');
    }
    $specs = [];
    $seen = [];
    foreach ($descriptor_spec as $index => $item) {
        if (!is_int($index)) {
            throw new ValueError('proc_open(): Argument #2 ($descriptor_spec) must be an integer indexed array');
        }
        if (is_resource($item)) {
            if (get_resource_type($item) !== 'stream') {
                throw new TypeError('proc_open(): supplied resource is not a valid stream resource');
            }
            $specs[] = [$index, 'res', $item, null];
            $seen[$index] = true;
            continue;
        }
        if (!is_array($item)) {
            throw new ValueError('proc_open(): Argument #2 ($descriptor_spec) must only contain arrays and streams');
        }
        if (!array_key_exists(0, $item)) {
            throw new ValueError('Missing handle qualifier');
        }
        $type = (string)$item[0];
        switch ($type) {
            case 'pipe':
                if (!array_key_exists(1, $item)) {
                    throw new ValueError("Missing mode parameter for 'pipe'");
                }
                $specs[] = [$index, 'pipe', str_starts_with((string)$item[1], 'w') ? 'w' : 'r', null];
                break;
            case 'socket':
                $specs[] = [$index, 'socket', null, null];
                break;
            case 'file':
                if (!array_key_exists(1, $item)) {
                    throw new ValueError("Missing file name parameter for 'file'");
                }
                if (!array_key_exists(2, $item)) {
                    throw new ValueError("Missing mode parameter for 'file'");
                }
                $specs[] = [$index, 'file', (string)$item[1], (string)$item[2]];
                break;
            case 'redirect':
                if (!array_key_exists(1, $item)) {
                    throw new ValueError('Missing redirection target');
                }
                $target = $item[1];
                if (!is_int($target)) {
                    throw new ValueError('Redirection target must be of type int, ' . get_debug_type($target) . ' given');
                }
                if (!isset($seen[$target]) && ($target < 0 || $target > 2)) {
                    __warn_caller("proc_open(): Redirection target $target not found");
                    return false;
                }
                $specs[] = [$index, 'redirect', $target, null];
                break;
            case 'null':
                $specs[] = [$index, 'null', null, null];
                break;
            case 'pty':
                __warn_caller('proc_open(): PTY (pseudoterminal) not supported on this system');
                return false;
            default:
                __warn_caller("proc_open(): $type is not a valid descriptor spec/mode");
                return false;
        }
        $seen[$index] = true;
    }
    $env = null;
    if ($env_vars !== null) {
        $env = [];
        foreach ($env_vars as $k => $v) {
            $v = (string)$v;
            $env[] = is_string($k) ? "$k=$v" : $v;
        }
    }
    $bypass = is_array($command) || ((bool)($options['bypass_shell'] ?? false));
    $r = __proc_spawn($command, $specs, $cwd, $env, $bypass);
    if (is_string($r)) {
        __warn_caller("proc_open(): $r");
        return false;
    }
    [$proc, $newPipes] = $r;
    $pipes = $newPipes;
    return $proc;
}

function proc_close($process): int
{
    return __proc_close($process, 'proc_close');
}

/** @return array{command: string, pid: int, cached: bool, running: bool, signaled: bool, stopped: bool, exitcode: int, termsig: int, stopsig: int} */
function proc_get_status($process): array
{
    [$command, $pid, $cached, $running, $signaled, $stopped, $exitcode, $termsig, $stopsig] = __proc_wait($process, 'proc_get_status');
    return ['command' => $command, 'pid' => $pid, 'cached' => $cached, 'running' => $running, 'signaled' => $signaled,
        'stopped' => $stopped, 'exitcode' => $exitcode, 'termsig' => $termsig, 'stopsig' => $stopsig];
}

function proc_terminate($process, int $signal = 15): bool
{
    return __proc_kill($process, $signal, 'proc_terminate');
}

function proc_nice(int $priority): bool
{
    return __proc_nice($priority);
}
