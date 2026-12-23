<?php
// Io\Poll (PHP 8.6, ext/standard/io_poll.c): readiness polling of streams. The epoll backend (Linux) and the poll
// backend run on the primitives __io_epoll(), __io_epoll_wait() and __io_poll() of runtime/net.c; one-shot watchers
// of the poll backend are disarmed here. Module 'iopoll' in src/Driver.php.

namespace Io {
    class IoException extends \Exception {}
}

namespace Io\Poll {

    enum Backend
    {
        case Auto;
        case Poll;
        case Epoll;
        case Kqueue;
        case EventPorts;
        case WSAPoll;

        /** @return list<Backend> */
        public static function getAvailableBackends(): array
        {
            $out = [];
            foreach ([self::Poll, self::Epoll, self::Kqueue, self::EventPorts, self::WSAPoll] as $b) {
                if ($b->isAvailable()) {
                    $out[] = $b;
                }
            }
            return $out;
        }

        public function isAvailable(): bool
        {
            return match ($this) {
                self::Auto => true,
                self::Poll => PHP_OS_FAMILY !== 'Windows',
                self::WSAPoll => PHP_OS_FAMILY === 'Windows',
                self::Epoll => PHP_OS_FAMILY === 'Linux' && Context::__phpnEpollAvailable(),
                default => false,
            };
        }

        public function supportsEdgeTriggering(): bool
        {
            return $this === self::Epoll || $this === self::Kqueue || ($this === self::Auto && self::Epoll->isAvailable());
        }
    }

    enum Event
    {
        case Read;
        case Write;
        case Error;
        case HangUp;
        case ReadHangUp;
        case OneShot;
        case EdgeTriggered;

        /** @internal the event's bit (1 << its position, as PHP numbers them) */
        public function __phpnBit(): int
        {
            return match ($this) {
                self::Read => 1, self::Write => 2, self::Error => 4, self::HangUp => 8, self::ReadHangUp => 16,
                self::OneShot => 32, self::EdgeTriggered => 64,
            };
        }

        /** @internal @return list<Event> */
        public static function __phpnList(int $bits): array
        {
            $out = [];
            foreach (self::cases() as $e) {
                if ($bits & $e->__phpnBit()) {
                    $out[] = $e;
                }
            }
            return $out;
        }

        /** @internal the bits of an array of events, 0 if it holds anything else */
        public static function __phpnBits(array $events): int
        {
            $bits = 0;
            foreach ($events as $e) {
                if (!$e instanceof Event) {
                    return 0;
                }
                $bits |= $e->__phpnBit();
            }
            return $bits;
        }
    }

    interface Handle
    {
    }

    final class Watcher
    {
        private Handle $handle;
        private int $watched = 0;
        private int $triggered = 0;
        private mixed $data = null;
        private bool $active = false;
        private bool $closed = false;
        private bool $disarmed = false;
        private ?Context $context = null;
        private int $fd = -1;

        private static bool $making = false;

        private function __construct()
        {
            if (!self::$making) {
                throw new \Error('Cannot directly construct Watcher, use Context::add');
            }
        }

        public function __clone()
        {
            throw new \Error('Trying to clone an uncloneable object of class Io\\Poll\\Watcher');
        }

        /** (an internal object: var_dump() shows no properties) */
        public function __debugInfo(): array
        {
            return [];
        }

        /** @internal made by Context::add() */
        public static function __phpnMake(Context $ctx, Handle $handle, int $fd, int $events, mixed $data): Watcher
        {
            self::$making = true;
            try {
                $w = new self();
            } finally {
                self::$making = false;
            }
            $w->context = $ctx;
            $w->handle = $handle;
            $w->fd = $fd;
            $w->watched = $events;
            $w->data = $data;
            $w->active = true;
            return $w;
        }

        public function getHandle(): Handle
        {
            return $this->handle;
        }

        /** @return list<Event> */
        public function getWatchedEvents(): array
        {
            return Event::__phpnList($this->watched);
        }

        /** @return list<Event> */
        public function getTriggeredEvents(): array
        {
            return Event::__phpnList($this->triggered);
        }

        public function getData(): mixed
        {
            return $this->data;
        }

        public function hasTriggered(Event $event): bool
        {
            return ($this->triggered & $event->__phpnBit()) !== 0;
        }

        public function isActive(): bool
        {
            $this->__phpnCheckClosed();
            return $this->active;
        }

        public function modify(array $events, mixed $data = null): void
        {
            $bits = Event::__phpnBits($events);
            if (!$bits) {
                throw new \TypeError('Io\\Poll\\Watcher::modify(): Argument #1 ($events) must be array of Event enums');
            }
            $this->__phpnModify($bits);
            if (func_num_args() > 1) {
                $this->data = $data;
            }
        }

        public function modifyEvents(array $events): void
        {
            $bits = Event::__phpnBits($events);
            if (!$bits) {
                throw new \TypeError('Io\\Poll\\Watcher::modifyEvents(): Argument #1 ($events) must be array of Event enums');
            }
            $this->__phpnModify($bits);
        }

        public function modifyData(mixed $data): void
        {
            $this->__phpnCheckClosed();
            if (!$this->active) {
                throw new InactiveWatcherException('Cannot modify inactive watcher');
            }
            $this->data = $data;
        }

        public function remove(): void
        {
            $this->__phpnCheckClosed();
            if (!$this->active || !$this->context) {
                if ($this->closed) {
                    return; // closing the stream removed it already
                }
                throw new InactiveWatcherException('Cannot remove inactive watcher');
            }
            $this->context->__phpnRetire($this, true);
        }

        private function __phpnModify(int $bits): void
        {
            $this->__phpnCheckClosed();
            if (!$this->active || !$this->context) {
                throw new InactiveWatcherException('Cannot modify inactive watcher');
            }
            $this->context->__phpnModify($this->fd, $bits);
            $this->watched = $bits;
            $this->disarmed = false;
        }

        /** @internal a watcher whose stream was closed is retired: it is no longer active */
        public function __phpnCheckClosed(): void
        {
            if ($this->active && $this->handle instanceof \StreamPollHandle && !$this->handle->isValid()) {
                $this->closed = true;
                $this->context?->__phpnRetire($this, false);
            }
        }

        /** @internal */
        public function __phpnState(): array
        {
            return [$this->fd, $this->watched, $this->disarmed];
        }

        /** @internal */
        public function __phpnSet(?int $triggered = null, ?bool $disarmed = null, ?bool $active = null): void
        {
            if ($triggered !== null) {
                $this->triggered = $triggered;
            }
            if ($disarmed !== null) {
                $this->disarmed = $disarmed;
            }
            if ($active === false) {
                $this->active = false;
                $this->context = null;
                $this->fd = -1;
            }
        }
    }

    final class Context
    {
        private ?Backend $backend = null;
        private int $epfd = -1;
        /** @var array<int, Watcher> by descriptor */
        private array $watchers = [];

        public function __construct(Backend $backend = Backend::Auto)
        {
            if ($this->backend !== null) {
                throw new \Error('Io\\Poll\\Context object is already constructed');
            }
            if ($backend === Backend::Auto) {
                $backend = Backend::Epoll->isAvailable() ? Backend::Epoll : (PHP_OS_FAMILY === 'Windows' ? Backend::WSAPoll : Backend::Poll);
            }
            if (!$backend->isAvailable()) {
                throw new BackendUnavailableException("Backend {$backend->name} not available");
            }
            if ($backend === Backend::Epoll) {
                $this->epfd = __io_epoll(0, -1, -1, 0);
                if ($this->epfd < 0) {
                    throw new FailedContextInitializationException('Failed to initialize polling context', FailedPollOperationException::ERROR_SYSTEM);
                }
            }
            $this->backend = $backend;
        }

        public function __destruct()
        {
            foreach ($this->watchers as $w) {
                $w->__phpnSet(active: false);
            }
            $this->watchers = [];
            if ($this->epfd >= 0) {
                __io_epoll(4, $this->epfd, -1, 0);
                $this->epfd = -1;
            }
        }

        public function __clone()
        {
            throw new \Error('Trying to clone an uncloneable object of class Io\\Poll\\Context');
        }

        /** (an internal object: var_dump() shows no properties) */
        public function __debugInfo(): array
        {
            return [];
        }

        /** @internal */
        public static function __phpnEpollAvailable(): bool
        {
            static $ok = null;
            if ($ok === null) {
                $fd = __io_epoll(0, -1, -1, 0);
                $ok = $fd >= 0;
                if ($ok) {
                    __io_epoll(4, $fd, -1, 0);
                }
            }
            return $ok;
        }

        public function add(Handle $handle, array $events, mixed $data = null): Watcher
        {
            $bits = Event::__phpnBits($events);
            if (!$bits) {
                throw new \TypeError('Io\\Poll\\Context::add(): Argument #2 ($events) must be array of Event enums');
            }
            $fd = $handle instanceof \StreamPollHandle ? $handle->__phpnFd() : -1;
            if ($fd < 0) {
                throw new InvalidHandleException('Invalid handle for polling');
            }
            if (isset($this->watchers[$fd])) {
                $old = $this->watchers[$fd];
                $old->__phpnCheckClosed();
                if (isset($this->watchers[$fd])) {
                    throw new HandleAlreadyWatchedException('Handle already added');
                }
            }
            if ($this->epfd >= 0) {
                $rc = __io_epoll(1, $this->epfd, $fd, $bits);
                if ($rc === -FailedPollOperationException::ERROR_EXISTS) {
                    throw new HandleAlreadyWatchedException('Handle already added');
                }
                if ($rc < 0) {
                    throw new FailedHandleAddException('Failed to add handle', -$rc);
                }
            }
            $w = Watcher::__phpnMake($this, $handle, $fd, $bits, $data);
            $this->watchers[$fd] = $w;
            return $w;
        }

        /** @return list<Watcher> */
        public function wait(?\Time\Duration $timeout = null, ?int $maxEvents = null): array
        {
            $ms = -1;
            if ($timeout !== null) {
                if ($timeout->negative) {
                    throw new \ValueError('Io\\Poll\\Context::wait(): Argument #1 ($timeout) must not be negative');
                }
                $ms = min($timeout->seconds * 1000 + intdiv($timeout->nanoseconds + 999999, 1000000), 2147483647);
            }
            if ($maxEvents !== null) {
                if ($maxEvents <= 0) {
                    throw new \ValueError('Io\\Poll\\Context::wait(): Argument #2 ($maxEvents) must be greater than 0');
                }
                if ($maxEvents > 2147483647) {
                    throw new \ValueError('Io\\Poll\\Context::wait(): Argument #2 ($maxEvents) must be less than or equal to 2147483647');
                }
            }
            foreach ($this->watchers as $w) {
                $w->__phpnCheckClosed();
            }
            $max = $maxEvents ?? max(1, count($this->watchers));
            // buffered data of level-triggered readers first: the descriptor does not show it
            $out = $reported = [];
            foreach ($this->watchers as $fd => $w) {
                [, $bits, $disarmed] = $w->__phpnState();
                if ($disarmed || !($bits & 1) || ($bits & 64) || count($out) >= $max
                    || !__io_buffered($w->getHandle()->getStream())) {
                    continue;
                }
                $w->__phpnSet(triggered: 1);
                $out[] = $w;
                $reported[$fd] = true;
            }
            $events = [];
            if (count($out) < $max) {
                $wait = $out ? 0 : $ms;
                if ($this->epfd >= 0) {
                    $events = __io_epoll_wait($this->epfd, $max - count($out), $wait);
                } else {
                    $fds = [];
                    foreach ($this->watchers as $fd => $w) {
                        [, $bits, $disarmed] = $w->__phpnState();
                        if (!$disarmed) {
                            $fds[$fd] = $bits;
                        }
                    }
                    if (!$fds) {
                        if ($wait > 0) {
                            usleep($wait * 1000);
                        }
                        $events = [];
                    } else {
                        $events = __io_poll($fds, $wait);
                        if (is_array($events)) {
                            $events = array_slice($events, 0, $max - count($out));
                        }
                    }
                }
                if (is_int($events)) {
                    if (!$out || $events !== -FailedPollOperationException::ERROR_INTERRUPTED) {
                        throw new FailedPollWaitException('Poll wait failed', -$events);
                    }
                    $events = [];
                }
            }
            foreach ($events as [$fd, $rev]) {
                $w = $this->watchers[$fd] ?? null;
                if ($w === null) {
                    continue;
                }
                [, $bits] = $w->__phpnState();
                if ($bits & 32) {
                    $w->__phpnSet(disarmed: true);
                }
                if (isset($reported[$fd])) {
                    $w->__phpnSet(triggered: 1 | $rev);
                    continue;
                }
                $w->__phpnSet(triggered: $rev);
                $out[] = $w;
            }
            // a one-shot reported from its buffer only is disarmed too
            foreach ($reported as $fd => $_) {
                $w = $this->watchers[$fd];
                [, $bits, $disarmed] = $w->__phpnState();
                if (($bits & 32) && !$disarmed) {
                    $w->__phpnSet(disarmed: true);
                    if ($this->epfd >= 0) {
                        __io_epoll(3, $this->epfd, $fd, 0);
                    }
                }
            }
            return $out;
        }

        public function getBackend(): Backend
        {
            return $this->backend;
        }

        /** @internal */
        public function __phpnModify(int $fd, int $bits): void
        {
            if ($this->epfd < 0) {
                return;
            }
            $rc = __io_epoll(2, $this->epfd, $fd, $bits);
            if ($rc === -FailedPollOperationException::ERROR_NOTFOUND) {
                $rc = __io_epoll(1, $this->epfd, $fd, $bits); // a buffer-only one-shot was removed
            }
            if ($rc < 0) {
                throw new FailedWatcherModificationException('Failed to modify watcher in polling system', -$rc);
            }
        }

        /** @internal */
        public function __phpnRetire(Watcher $w, bool $unregister): void
        {
            [$fd] = $w->__phpnState();
            if (($this->watchers[$fd] ?? null) === $w) {
                unset($this->watchers[$fd]);
                if ($unregister && $this->epfd >= 0) {
                    __io_epoll(3, $this->epfd, $fd, 0);
                }
            }
            $w->__phpnSet(active: false);
        }
    }

    class PollException extends \Io\IoException {}

    abstract class FailedPollOperationException extends PollException
    {
        public const int ERROR_NONE = 0;
        public const int ERROR_SYSTEM = 1;
        public const int ERROR_NOMEM = 2;
        public const int ERROR_INVALID = 3;
        public const int ERROR_EXISTS = 4;
        public const int ERROR_NOTFOUND = 5;
        public const int ERROR_TIMEOUT = 6;
        public const int ERROR_INTERRUPTED = 7;
        public const int ERROR_PERMISSION = 8;
        public const int ERROR_TOOBIG = 9;
        public const int ERROR_AGAIN = 10;
        public const int ERROR_NOSUPPORT = 11;
    }

    class FailedContextInitializationException extends FailedPollOperationException {}

    class FailedHandleAddException extends FailedPollOperationException {}

    class FailedWatcherModificationException extends FailedPollOperationException {}

    class FailedPollWaitException extends FailedPollOperationException {}

    class BackendUnavailableException extends PollException {}

    class InactiveWatcherException extends PollException {}

    class HandleAlreadyWatchedException extends PollException {}

    class InvalidHandleException extends PollException {}
}

namespace {
    final class StreamPollHandle implements Io\Poll\Handle
    {
        /** @var resource|null */
        private $stream = null;

        /** @param resource $stream */
        public function __construct($stream)
        {
            if ($this->stream !== null) {
                throw new \Error('StreamPollHandle object is already constructed');
            }
            if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
                throw new \TypeError('StreamPollHandle::__construct(): Argument #1 ($stream) must be of type resource, ' . get_debug_type($stream) . ' given');
            }
            $this->stream = $stream;
        }

        public function __clone()
        {
            throw new \Error('Trying to clone an uncloneable object of class StreamPollHandle');
        }

        /** (an internal object: var_dump() shows no properties) */
        public function __debugInfo(): array
        {
            return [];
        }

        /** @return resource */
        public function getStream()
        {
            return $this->stream;
        }

        public function isValid(): bool
        {
            return __io_fd($this->stream) >= 0;
        }

        /** @internal */
        public function __phpnFd(): int
        {
            return __io_fd($this->stream);
        }
    }
}
