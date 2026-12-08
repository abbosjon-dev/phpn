<?php
// ext/uri (PHP 8.5+): Uri\Rfc3986\Uri (RFC 3986 URI references) and Uri\WhatWg\Url (the WHATWG URL Standard), with
// their builders, written in PHP. Module 'uri' in src/Driver.php. What differs from PHP: docs/language/limitations.md.

namespace Uri
{
    class UriException extends \Exception {}

    class UriError extends \Error {}

    class InvalidUriException extends UriException {}

    enum UriComparisonMode
    {
        case IncludeFragment;
        case ExcludeFragment;
    }
}

namespace Uri\Rfc3986
{
    use Uri\InvalidUriException;
    use Uri\UriComparisonMode;

    enum UriType
    {
        case AbsolutePathReference;
        case RelativePathReference;
        case NetworkPathReference;
        case Uri;
    }

    enum UriHostType
    {
        case IpV4;
        case IpV6;
        case IpVFuture;
        case RegisteredName;
    }

    /** @internal RFC 3986 grammar and normalization */
    final class Rfc
    {
        const PCT = '%[0-9A-Fa-f]{2}';
        const SCHEME = '/^[A-Za-z][A-Za-z0-9+.\-]*$/';
        const USERINFO = '/^(?:[A-Za-z0-9\-._~!$&\'()*+,;=:]|%[0-9A-Fa-f]{2})*$/';
        const REGNAME = '/^(?:[A-Za-z0-9\-._~!$&\'()*+,;=]|%[0-9A-Fa-f]{2})*$/';
        const PATH = '/^(?:[A-Za-z0-9\-._~!$&\'()*+,;=:@\/]|%[0-9A-Fa-f]{2})*$/';
        const QUERY = '/^(?:[A-Za-z0-9\-._~!$&\'()*+,;=:@\/?]|%[0-9A-Fa-f]{2})*$/';

        public static function ipv4(string $h): bool
        {
            return (bool)preg_match('/^(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)$/', $h);
        }

        /** the 8 pieces of an IPv6 address, or null */
        public static function ipv6(string $s): ?array
        {
            $tail = [];
            if (preg_match('/^(.*:)(\d+\.\d+\.\d+\.\d+)$/', $s, $m)) {
                if (!self::ipv4($m[2])) {
                    return null;
                }
                $o = array_map('intval', explode('.', $m[2]));
                $tail = [($o[0] << 8) | $o[1], ($o[2] << 8) | $o[3]];
                $s = $m[1];
                if (!str_ends_with($s, '::')) {
                    $s = substr($s, 0, -1);
                    if ($s === '') {
                        return null;
                    }
                }
            }
            $parts = explode('::', $s);
            if (count($parts) > 2) {
                return null;
            }
            $conv = function (string $x): ?array {
                if ($x === '') {
                    return [];
                }
                $r = [];
                foreach (explode(':', $x) as $h) {
                    if (!preg_match('/^[0-9A-Fa-f]{1,4}$/', $h)) {
                        return null;
                    }
                    $r[] = hexdec($h);
                }
                return $r;
            };
            $head = $conv($parts[0]);
            if ($head === null) {
                return null;
            }
            if (count($parts) === 2) {
                $rest = $conv($parts[1]);
                if ($rest === null) {
                    return null;
                }
                $rest = array_merge($rest, $tail);
                $n = 8 - count($head) - count($rest);
                if ($n < 1) {
                    return null;
                }
                return array_merge($head, array_fill(0, $n, 0), $rest);
            }
            $all = array_merge($head, $tail);
            return count($all) === 8 ? $all : null;
        }

        /** the host type of a valid host */
        public static function hostType(string $h): UriHostType
        {
            if (str_starts_with($h, '[')) {
                return ($h[1] ?? '') === 'v' || ($h[1] ?? '') === 'V' ? UriHostType::IpVFuture : UriHostType::IpV6;
            }
            return self::ipv4($h) ? UriHostType::IpV4 : UriHostType::RegisteredName;
        }

        public static function validHost(string $h): bool
        {
            if (str_starts_with($h, '[')) {
                if (!str_ends_with($h, ']')) {
                    return false;
                }
                $in = substr($h, 1, -1);
                if ($in !== '' && ($in[0] === 'v' || $in[0] === 'V')) {
                    return (bool)preg_match('/^[vV][0-9A-Fa-f]+\.[A-Za-z0-9\-._~!$&\'()*+,;=:]+$/', $in);
                }
                return self::ipv6($in) !== null;
            }
            return (bool)preg_match(self::REGNAME, $h);
        }

        /** the host as it is serialized: IPv6 addresses in full */
        public static function hostOut(string $h): string
        {
            if (str_starts_with($h, '[') && ($h[1] ?? '') !== 'v' && ($h[1] ?? '') !== 'V') {
                $p = self::ipv6(substr($h, 1, -1));
                return '[' . implode(':', array_map(fn($x) => sprintf('%04x', $x), $p)) . ']';
            }
            return $h;
        }

        /** percent-encodings of unreserved characters decoded, the others in upper case */
        public static function pct(?string $s): ?string
        {
            if ($s === null || !str_contains($s, '%')) {
                return $s;
            }
            return preg_replace_callback('/%([0-9A-Fa-f]{2})/', function ($m) {
                $c = chr(hexdec($m[1]));
                return preg_match('/[A-Za-z0-9\-._~]/', $c) ? $c : '%' . strtoupper($m[1]);
            }, $s);
        }

        /** dot segments removed; $keep: leading ".." of a relative path stay */
        public static function dots(string $path, bool $keep): string
        {
            if ($path === '' || (!str_contains($path, '.'))) {
                return $path;
            }
            $abs = $path[0] === '/';
            $segs = explode('/', $abs ? substr($path, 1) : $path);
            $out = [];
            $n = count($segs);
            $trail = false;
            foreach ($segs as $i => $s) {
                $last = $i === $n - 1;
                if ($s === '.') {
                    $trail = $last;
                    continue;
                }
                if ($s === '..') {
                    if ($out && end($out) !== '..') {
                        array_pop($out);
                    } elseif ($keep && !$abs) {
                        $out[] = '..';
                    }
                    $trail = $last;
                    continue;
                }
                $out[] = $s;
                $trail = false;
            }
            $r = implode('/', $out);
            if ($trail && $r !== '') {
                $r .= '/';
            }
            return $abs ? '/' . $r : $r;
        }
    }

    final class Uri
    {
        private ?string $scheme = null;
        private ?string $userinfo = null;
        private ?string $host = null;
        private ?string $port = null;
        private string $path = '';
        private ?string $query = null;
        private ?string $fragment = null;

        public function __construct(string $uri, ?Uri $baseUrl = null)
        {
            if (!$this->init($uri, $baseUrl, true)) {
                throw new InvalidUriException('The specified URI is malformed');
            }
        }

        public static function parse(string $uri, ?Uri $baseUrl = null): ?static
        {
            try {
                return new Uri($uri, $baseUrl);
            } catch (InvalidUriException) {
                return null;
            }
        }

        private function init(string $uri, ?Uri $base, bool $throw): bool
        {
            if ($base !== null && $base->scheme === null) {
                if ($throw) {
                    throw new InvalidUriException('The specified base URI must be absolute');
                }
                return false;
            }
            $r = self::split($uri);
            if ($r === null) {
                return false;
            }
            if ($base !== null) {
                $r = self::resolveParts($base->parts(), $r);
            }
            [$this->scheme, $this->userinfo, $this->host, $this->port, $this->path, $this->query, $this->fragment] = $r;
            return true;
        }

        /** the raw components of a URI reference, or null */
        private static function split(string $s): ?array
        {
            if (!preg_match('/^(?:([^:\/?#]+):)?(?:\/\/([^\/?#]*))?([^?#]*)(?:\?([^#]*))?(?:#(.*))?$/s', $s, $m, PREG_UNMATCHED_AS_NULL)) {
                return null;
            }
            $scheme = $m[1];
            if ($scheme !== null && !preg_match(Rfc::SCHEME, $scheme)) {
                return null;
            }
            if ($scheme === null && str_starts_with($s, ':')) {
                return null;
            }
            $userinfo = $host = $port = null;
            if ($m[2] !== null) {
                $a = $m[2];
                $at = strpos($a, '@');
                if ($at !== false) {
                    $userinfo = substr($a, 0, $at);
                    $a = substr($a, $at + 1);
                    if (!preg_match(Rfc::USERINFO, $userinfo)) {
                        return null;
                    }
                }
                if (str_starts_with($a, '[')) {
                    $e = strpos($a, ']');
                    if ($e === false) {
                        return null;
                    }
                    $host = substr($a, 0, $e + 1);
                    $rest = substr($a, $e + 1);
                    if ($rest !== '') {
                        if ($rest[0] !== ':') {
                            return null;
                        }
                        $port = substr($rest, 1);
                    }
                } else {
                    $c = strpos($a, ':');
                    $host = $c === false ? $a : substr($a, 0, $c);
                    $port = $c === false ? null : substr($a, $c + 1);
                }
                if (!Rfc::validHost($host) || ($port !== null && !preg_match('/^\d*$/', $port))) {
                    return null;
                }
            }
            $path = $m[3] ?? '';
            if (!preg_match(Rfc::PATH, $path) || ($m[4] !== null && !preg_match(Rfc::QUERY, $m[4]))
                || ($m[5] !== null && !preg_match(Rfc::QUERY, $m[5]))) {
                return null;
            }
            if ($scheme === null && $m[2] === null) {
                $first = explode('/', $path, 2)[0];
                if (str_contains($first, ':')) {
                    return null;
                }
            }
            return [$scheme, $userinfo, $host, $port, $path, $m[4], $m[5]];
        }

        private function parts(): array
        {
            return [$this->scheme, $this->userinfo, $this->host, $this->port, $this->path, $this->query, $this->fragment];
        }

        /** RFC 3986 section 5.2.2 */
        private static function resolveParts(array $b, array $r): array
        {
            [$rs, $ru, $rh, $rp, $rpath, $rq, $rf] = $r;
            if ($rs !== null) {
                return [$rs, $ru, $rh, $rp, Rfc::dots($rpath, false), $rq, $rf];
            }
            if ($rh !== null) {
                return [$b[0], $ru, $rh, $rp, Rfc::dots($rpath, false), $rq, $rf];
            }
            if ($rpath === '') {
                $path = $b[4];
                $q = $rq ?? $b[5];
            } else {
                if ($rpath[0] === '/') {
                    $path = Rfc::dots($rpath, false);
                } else {
                    if ($b[2] !== null && $b[4] === '') {
                        $merged = '/' . $rpath;
                    } else {
                        $i = strrpos($b[4], '/');
                        $merged = ($i === false ? '' : substr($b[4], 0, $i + 1)) . $rpath;
                    }
                    $path = Rfc::dots($merged, false);
                }
                $q = $rq;
            }
            return [$b[0], $b[1], $b[2], $b[3], $path, $q, $rf];
        }

        public function getUriType(): ?UriType
        {
            return match (true) {
                $this->scheme !== null => UriType::Uri,
                $this->host !== null => UriType::NetworkPathReference,
                str_starts_with($this->path, '/') => UriType::AbsolutePathReference,
                default => UriType::RelativePathReference,
            };
        }

        public function getScheme(): ?string
        {
            return $this->scheme === null ? null : strtolower($this->scheme);
        }

        public function getRawScheme(): ?string
        {
            return $this->scheme;
        }

        public function withScheme(?string $scheme): static
        {
            if ($scheme !== null && !preg_match(Rfc::SCHEME, $scheme)) {
                throw new InvalidUriException('The specified scheme is malformed');
            }
            $c = clone $this;
            $c->scheme = $scheme;
            return $c;
        }

        public function getUserInfo(): ?string
        {
            return Rfc::pct($this->userinfo);
        }

        public function getRawUserInfo(): ?string
        {
            return $this->userinfo;
        }

        public function withUserInfo(?string $userinfo): static
        {
            if ($userinfo !== null && !preg_match(Rfc::USERINFO, $userinfo)) {
                throw new InvalidUriException('The specified userinfo is malformed');
            }
            if ($userinfo !== null && $this->host === null) {
                throw new InvalidUriException('Cannot set a userinfo without having a host');
            }
            $c = clone $this;
            $c->userinfo = $userinfo;
            return $c;
        }

        public function getUsername(): ?string
        {
            return Rfc::pct($this->getRawUsername());
        }

        public function getRawUsername(): ?string
        {
            return $this->userinfo === null ? null : explode(':', $this->userinfo, 2)[0];
        }

        public function getPassword(): ?string
        {
            return Rfc::pct($this->getRawPassword());
        }

        public function getRawPassword(): ?string
        {
            return $this->userinfo === null ? null : (explode(':', $this->userinfo, 2)[1] ?? '');
        }

        public function getHost(): ?string
        {
            if ($this->host === null) {
                return null;
            }
            return strtolower(str_starts_with($this->host, '[') ? $this->host : Rfc::pct($this->host));
        }

        public function getRawHost(): ?string
        {
            return $this->host;
        }

        public function getHostType(): ?UriHostType
        {
            return $this->host === null ? null : Rfc::hostType($this->host);
        }

        public function withHost(?string $host): static
        {
            if ($host !== null && !Rfc::validHost($host)) {
                throw new InvalidUriException('The specified host is malformed');
            }
            $c = clone $this;
            $c->host = $host;
            if ($host !== null && $c->path !== '' && $c->path[0] !== '/') {
                $c->path = '/' . $c->path;
            }
            return $c;
        }

        public function getPort(): ?int
        {
            return $this->port === null || $this->port === '' ? null : (int)$this->port;
        }

        public function withPort(?int $port): static
        {
            if ($port !== null && $port < 0) {
                throw new InvalidUriException('The specified port is malformed');
            }
            if ($port !== null && $this->host === null) {
                throw new InvalidUriException('Cannot set a port without having a host');
            }
            $c = clone $this;
            if ($port !== null || $c->port !== '') {
                $c->port = $port === null ? null : (string)$port;
            }
            return $c;
        }

        public function getPath(): string
        {
            $p = Rfc::dots(Rfc::pct($this->path), $this->scheme === null);
            if ($this->scheme === null && $this->host === null && str_contains(explode('/', $p, 2)[0], ':')) {
                $p = './' . $p; // a first segment with ":" would read as a scheme
            }
            return $p;
        }

        public function getRawPath(): string
        {
            return $this->path;
        }

        public function withPath(string $path): static
        {
            if (!preg_match(Rfc::PATH, $path)
                || ($this->host !== null && $path !== '' && $path[0] !== '/')
                || ($this->host === null && str_starts_with($path, '//'))) {
                throw new InvalidUriException('The specified path is malformed');
            }
            $c = clone $this;
            if ($this->scheme === null && $this->host === null && str_contains(explode('/', $path, 2)[0], ':')) {
                $path = './' . $path;
            }
            $c->path = $path;
            return $c;
        }

        public function getQuery(): ?string
        {
            return Rfc::pct($this->query);
        }

        public function getRawQuery(): ?string
        {
            return $this->query;
        }

        public function withQuery(?string $query): static
        {
            if ($query !== null && !preg_match(Rfc::QUERY, $query)) {
                throw new InvalidUriException('The specified query is malformed');
            }
            $c = clone $this;
            $c->query = $query;
            return $c;
        }

        public function getFragment(): ?string
        {
            return Rfc::pct($this->fragment);
        }

        public function getRawFragment(): ?string
        {
            return $this->fragment;
        }

        public function withFragment(?string $fragment): static
        {
            if ($fragment !== null && !preg_match(Rfc::QUERY, $fragment)) {
                throw new InvalidUriException('The specified fragment is malformed');
            }
            $c = clone $this;
            $c->fragment = $fragment;
            return $c;
        }

        public function equals(Uri $uri, UriComparisonMode $comparisonMode = UriComparisonMode::ExcludeFragment): bool
        {
            return $this->build(true, $comparisonMode === UriComparisonMode::IncludeFragment)
                === $uri->build(true, $comparisonMode === UriComparisonMode::IncludeFragment);
        }

        private function build(bool $norm, bool $fragment = true): string
        {
            $s = '';
            if ($this->scheme !== null) {
                $s .= ($norm ? strtolower($this->scheme) : $this->scheme) . ':';
            }
            if ($this->host !== null) {
                $s .= '//';
                if ($this->userinfo !== null) {
                    $s .= ($norm ? Rfc::pct($this->userinfo) : $this->userinfo) . '@';
                }
                $s .= Rfc::hostOut($norm ? $this->getHost() : $this->host);
                if ($this->port !== null) {
                    $s .= ':' . ($norm && $this->port !== '' ? (ltrim($this->port, '0') ?: '0') : $this->port);
                }
            }
            $s .= $norm ? $this->getPath() : $this->path;
            if ($this->query !== null) {
                $s .= '?' . ($norm ? Rfc::pct($this->query) : $this->query);
            }
            if ($fragment && $this->fragment !== null) {
                $s .= '#' . ($norm ? Rfc::pct($this->fragment) : $this->fragment);
            }
            return $s;
        }

        public function toString(): string
        {
            return $this->build(true);
        }

        public function toRawString(): string
        {
            return $this->build(false);
        }

        public function resolve(string $uri): static
        {
            $r = self::split($uri);
            if ($r === null) {
                throw new InvalidUriException('The specified URI is malformed');
            }
            $c = clone $this;
            [$c->scheme, $c->userinfo, $c->host, $c->port, $c->path, $c->query, $c->fragment] = self::resolveParts($this->parts(), $r);
            return $c;
        }

        public function __serialize(): array
        {
            return [['uri' => $this->toRawString()], []];
        }

        public function __unserialize(array $data): void
        {
            $uri = $data[0]['uri'] ?? null;
            if (count($data) !== 2 || !is_array($data[0]) || count($data[0]) !== 1 || !is_string($uri) || !is_array($data[1]) || $data[1] !== []
                || ($r = self::split($uri)) === null) {
                throw new \Exception('Invalid serialization data for Uri\\Rfc3986\\Uri object');
            }
            [$this->scheme, $this->userinfo, $this->host, $this->port, $this->path, $this->query, $this->fragment] = $r;
        }

        public function __debugInfo(): array
        {
            return ['scheme' => $this->scheme, 'username' => $this->getRawUsername(), 'password' => $this->userinfo === null ? null : $this->getRawPassword(),
                'host' => $this->host, 'port' => $this->getPort(), 'path' => $this->path, 'query' => $this->query, 'fragment' => $this->fragment];
        }
    }

    final class UriBuilder
    {
        private ?string $scheme = null;
        private ?string $userinfo = null;
        private ?string $host = null;
        private ?int $port = null;
        private string $path = '';
        private ?string $query = null;
        private ?string $fragment = null;

        public function reset(): static
        {
            $this->scheme = $this->userinfo = $this->host = $this->query = $this->fragment = null;
            $this->port = null;
            $this->path = '';
            return $this;
        }

        public function setScheme(?string $scheme): static
        {
            if ($scheme !== null && !preg_match(Rfc::SCHEME, $scheme)) {
                throw new InvalidUriException('The specified scheme is malformed');
            }
            $this->scheme = $scheme;
            return $this;
        }

        public function setUserInfo(?string $userInfo): static
        {
            if ($userInfo !== null && !preg_match(Rfc::USERINFO, $userInfo)) {
                throw new InvalidUriException('The specified userinfo is malformed');
            }
            $this->userinfo = $userInfo;
            return $this;
        }

        public function setHost(?string $host): static
        {
            if ($host !== null && !Rfc::validHost($host)) {
                throw new InvalidUriException('The specified host is malformed');
            }
            $this->host = $host;
            return $this;
        }

        public function setPort(?int $port): static
        {
            if ($port !== null && $port < 0) {
                throw new InvalidUriException('The specified port is malformed');
            }
            $this->port = $port;
            return $this;
        }

        public function setPath(string $path): static
        {
            if (!preg_match(Rfc::PATH, $path)) {
                throw new InvalidUriException('The specified path is malformed');
            }
            $this->path = $path;
            return $this;
        }

        public function setQuery(?string $query): static
        {
            if ($query !== null && !preg_match(Rfc::QUERY, $query)) {
                throw new InvalidUriException('The specified query is malformed');
            }
            $this->query = $query;
            return $this;
        }

        public function setFragment(?string $fragment): static
        {
            if ($fragment !== null && !preg_match(Rfc::QUERY, $fragment)) {
                throw new InvalidUriException('The specified fragment is malformed');
            }
            $this->fragment = $fragment;
            return $this;
        }

        public function build(?Uri $baseUrl = null): Uri
        {
            if ($this->host === null && ($this->userinfo !== null || $this->port !== null)) {
                throw new InvalidUriException($this->userinfo !== null ? 'Cannot set a userinfo without having a host' : 'Cannot set a port without having a host');
            }
            $s = ($this->scheme !== null ? $this->scheme . ':' : '');
            if ($this->host !== null) {
                $s .= '//' . ($this->userinfo !== null ? $this->userinfo . '@' : '') . $this->host . ($this->port !== null ? ':' . $this->port : '');
            }
            $s .= $this->path . ($this->query !== null ? '?' . $this->query : '') . ($this->fragment !== null ? '#' . $this->fragment : '');
            return new Uri($s, $baseUrl);
        }
    }
}

namespace Uri\WhatWg
{
    use Uri\InvalidUriException;
    use Uri\UriComparisonMode;

    class InvalidUrlException extends InvalidUriException
    {
        public readonly array $errors;

        public function __construct(string $message = '', array $errors = [], int $code = 0, ?\Throwable $previous = null)
        {
            parent::__construct($message, $code, $previous);
            $this->errors = $errors;
        }
    }

    enum UrlHostType
    {
        case IpV4;
        case IpV6;
        case Domain;
        case Opaque;
        case Empty;
    }

    enum UrlPercentEncodingMode
    {
        case Username;
        case Password;
        case OpaqueHost;
        case Path;
        case OpaquePath;
        case PathSegment;
        case Query;
        case SpecialQuery;
        case FormQuery;
        case Fragment;
    }

    enum UrlValidationErrorType
    {
        case DomainToAscii;
        case DomainToUnicode;
        case DomainInvalidCodePoint;
        case HostInvalidCodePoint;
        case Ipv4EmptyPart;
        case Ipv4TooManyParts;
        case Ipv4NonNumericPart;
        case Ipv4NonDecimalPart;
        case Ipv4OutOfRangePart;
        case Ipv6Unclosed;
        case Ipv6InvalidCompression;
        case Ipv6TooManyPieces;
        case Ipv6MultipleCompression;
        case Ipv6InvalidCodePoint;
        case Ipv6TooFewPieces;
        case Ipv4InIpv6TooManyPieces;
        case Ipv4InIpv6InvalidCodePoint;
        case Ipv4InIpv6OutOfRangePart;
        case Ipv4InIpv6TooFewParts;
        case InvalidUrlUnit;
        case SpecialSchemeMissingFollowingSolidus;
        case MissingSchemeNonRelativeUrl;
        case InvalidReverseSoldius;
        case InvalidCredentials;
        case HostMissing;
        case PortOutOfRange;
        case PortInvalid;
        case FileInvalidWindowsDriveLetter;
        case FileInvalidWindowsDriveLetterHost;
    }

    final readonly class UrlValidationError
    {
        public function __construct(public string $context, public UrlValidationErrorType $type, public bool $failure) {}
    }

    /** @internal the URL record and the basic URL parser of the WHATWG URL Standard */
    final class Rec
    {
        const SPECIAL = ['ftp' => 21, 'file' => null, 'http' => 80, 'https' => 443, 'ws' => 80, 'wss' => 443];
        // percent-encode sets beyond the C0 control set (c < 0x20 || c > 0x7e)
        const FRAGMENT = " \"<>`";
        const QUERY = " \"#<>";
        const SPECIAL_QUERY = " \"#<>'";
        const PATH = " \"#<>?^`{}";
        const USERINFO = " \"#<>?^`{}/:;=@[\\]|";

        public string $scheme = '';
        public string $username = '';
        public string $password = '';
        public ?string $host = null;
        public ?int $port = null;
        /** @var string[]|string segments, or the opaque path */
        public array|string $path = [];
        public ?string $query = null;
        public ?string $fragment = null;
        public ?UrlHostType $hostType = null;
        /** @var UrlValidationError[] */
        public array $errors = [];
        private string $in = '';
        private int $p = 0;

        public function special(): bool
        {
            return array_key_exists($this->scheme, self::SPECIAL);
        }

        public static function enc(string $s, string $set): string
        {
            $r = '';
            $n = strlen($s);
            for ($i = 0; $i < $n; $i++) {
                $c = $s[$i];
                $o = ord($c);
                $r .= ($o < 0x20 || $o > 0x7e || str_contains($set, $c)) ? sprintf('%%%02X', $o) : $c;
            }
            return $r;
        }

        private function err(UrlValidationErrorType $t, bool $failure = false, int|string|null $at = null): void
        {
            $this->errors[] = new UrlValidationError(is_string($at) ? $at : substr($this->in, $at ?? $this->p), $t, $failure);
        }

        /** a validation error for a code point that is not a URL unit (or a bad percent sign) at $p */
        private function unit(): void
        {
            $c = $this->in[$this->p];
            if ($c === '%') {
                if (!ctype_xdigit(substr($this->in, $this->p + 1, 2)) || strlen(substr($this->in, $this->p + 1, 2)) < 2) {
                    $this->err(UrlValidationErrorType::InvalidUrlUnit);
                }
                return;
            }
            $o = ord($c);
            if ($o < 0x80 && !ctype_alnum($c) && !str_contains("!$&'()*+,-./:;=?@_~", $c)) {
                $this->err(UrlValidationErrorType::InvalidUrlUnit);
            }
        }

        private static function winLetter(string $s, bool $normalized): bool
        {
            return strlen($s) === 2 && ctype_alpha($s[0]) && ($s[1] === ':' || (!$normalized && $s[1] === '|'));
        }

        private static function startsWinLetter(string $s): bool
        {
            return strlen($s) >= 2 && self::winLetter(substr($s, 0, 2), false)
                && (strlen($s) === 2 || str_contains("/\\?#", $s[2]));
        }

        public function shorten(): void
        {
            if ($this->scheme === 'file' && count($this->path) === 1 && self::winLetter($this->path[0], true)) {
                return;
            }
            array_pop($this->path);
        }

        private static function single(string $s): bool
        {
            return $s === '.' || strtolower($s) === '%2e';
        }

        private static function double(string $s): bool
        {
            $s = strtolower($s);
            return $s === '..' || $s === '.%2e' || $s === '%2e.' || $s === '%2e%2e';
        }

        /** the basic URL parser; false on failure. $state: a state override (the setters) */
        public function parse(string $input, ?Rec $base = null, ?string $state = null): bool
        {
            $this->p = 0;
            $orig = $input;
            if ($state === null) {
                $ws = implode('', array_map('chr', range(0, 32)));
                $lead = strspn($input, $ws);
                $t = rtrim(substr($input, $lead), $ws);
                if ($lead > 0) {
                    $this->err(UrlValidationErrorType::InvalidUrlUnit, false, $input);
                }
                if ($lead + strlen($t) < strlen($input)) {
                    $this->err(UrlValidationErrorType::InvalidUrlUnit, false, substr($input, $lead + strlen($t)));
                }
                $input = $t;
            }
            if (strpbrk($input, "\t\n\r") !== false) {
                $this->err(UrlValidationErrorType::InvalidUrlUnit, false, substr($orig, strcspn($orig, "\t\n\r")));
                $input = str_replace(["\t", "\n", "\r"], '', $input);
            }
            $this->in = $input;
            $s = $input;
            $n = strlen($s);
            $override = $state !== null;
            $state ??= 'scheme start';
            $buf = '';
            $at = $pwd = $brackets = false;
            for ($this->p = 0; $this->p <= $n; $this->p++) {
                $p = $this->p;
                $c = $p < $n ? $s[$p] : null; // null: end of input
                switch ($state) {
                    case 'scheme start':
                        if ($c !== null && ctype_alpha($c)) {
                            $buf .= strtolower($c);
                            $state = 'scheme';
                        } elseif (!$override) {
                            $state = 'no scheme';
                            $this->p--;
                        } else {
                            return false;
                        }
                        break;
                    case 'scheme':
                        if ($c !== null && (ctype_alnum($c) || $c === '+' || $c === '-' || $c === '.')) {
                            $buf .= strtolower($c);
                        } elseif ($c === ':' || ($override && $c === null)) {
                            if ($override) {
                                $sp = array_key_exists($buf, self::SPECIAL);
                                if ($this->special() !== $sp
                                    || ($buf === 'file' && ($this->username !== '' || $this->password !== '' || $this->port !== null))
                                    || ($this->scheme === 'file' && $this->host === '')) {
                                    return true;
                                }
                            }
                            $this->scheme = $buf;
                            if ($override) {
                                if ($this->port !== null && $this->port === (self::SPECIAL[$this->scheme] ?? -1)) {
                                    $this->port = null;
                                }
                                return true;
                            }
                            $buf = '';
                            if ($this->scheme === 'file') {
                                if (substr($s, $p + 1, 2) !== '//') {
                                    $this->p++;
                                    $this->err(UrlValidationErrorType::SpecialSchemeMissingFollowingSolidus);
                                    $this->p--;
                                }
                                $state = 'file';
                            } elseif ($this->special() && $base !== null && $base->scheme === $this->scheme) {
                                $state = 'special relative or authority';
                            } elseif ($this->special()) {
                                $state = 'special authority slashes';
                            } elseif (($s[$p + 1] ?? '') === '/') {
                                $state = 'path or authority';
                                $this->p++;
                            } else {
                                $this->path = '';
                                $state = 'opaque path';
                            }
                        } elseif (!$override) {
                            $buf = '';
                            $state = 'no scheme';
                            $this->p = -1;
                        } else {
                            return false;
                        }
                        break;
                    case 'no scheme':
                        if ($base === null || (is_string($base->path) && $c !== '#')) {
                            $this->err(UrlValidationErrorType::MissingSchemeNonRelativeUrl, true);
                            return false;
                        }
                        if (is_string($base->path) && $c === '#') {
                            $this->scheme = $base->scheme;
                            $this->path = $base->path;
                            $this->query = $base->query;
                            $this->fragment = '';
                            $state = 'fragment';
                        } elseif ($base->scheme !== 'file') {
                            $state = 'relative';
                            $this->p--;
                        } else {
                            $state = 'file';
                            $this->p--;
                        }
                        break;
                    case 'special relative or authority':
                        if ($c === '/' && ($s[$p + 1] ?? '') === '/') {
                            $state = 'special authority ignore slashes';
                            $this->p++;
                        } else {
                            $this->err(UrlValidationErrorType::SpecialSchemeMissingFollowingSolidus);
                            $state = 'relative';
                            $this->p--;
                        }
                        break;
                    case 'path or authority':
                        if ($c === '/') {
                            $state = 'authority';
                        } else {
                            $state = 'path';
                            $this->p--;
                        }
                        break;
                    case 'relative':
                        $this->scheme = $base->scheme;
                        if ($c === '/') {
                            $state = 'relative slash';
                        } elseif ($this->special() && $c === '\\') {
                            $this->err(UrlValidationErrorType::InvalidReverseSoldius);
                            $state = 'relative slash';
                        } else {
                            $this->username = $base->username;
                            $this->password = $base->password;
                            $this->host = $base->host;
                            $this->hostType = $base->hostType;
                            $this->port = $base->port;
                            $this->path = $base->path;
                            $this->query = $base->query;
                            if ($c === '?') {
                                $this->query = '';
                                $state = 'query';
                            } elseif ($c === '#') {
                                $this->fragment = '';
                                $state = 'fragment';
                            } elseif ($c !== null) {
                                $this->query = null;
                                $this->shorten();
                                $state = 'path';
                                $this->p--;
                            }
                        }
                        break;
                    case 'relative slash':
                        if ($this->special() && ($c === '/' || $c === '\\')) {
                            if ($c === '\\') {
                                $this->err(UrlValidationErrorType::InvalidReverseSoldius);
                            }
                            $state = 'special authority ignore slashes';
                        } elseif ($c === '/') {
                            $state = 'authority';
                        } else {
                            $this->username = $base->username;
                            $this->password = $base->password;
                            $this->host = $base->host;
                            $this->hostType = $base->hostType;
                            $this->port = $base->port;
                            $state = 'path';
                            $this->p--;
                        }
                        break;
                    case 'special authority slashes':
                        if ($c === '/' && ($s[$p + 1] ?? '') === '/') {
                            $state = 'special authority ignore slashes';
                            $this->p++;
                        } else {
                            $this->err(UrlValidationErrorType::SpecialSchemeMissingFollowingSolidus);
                            $state = 'special authority ignore slashes';
                            $this->p--;
                        }
                        break;
                    case 'special authority ignore slashes':
                        if ($c !== '/' && $c !== '\\') {
                            $state = 'authority';
                            $this->p--;
                        } else {
                            $this->err(UrlValidationErrorType::SpecialSchemeMissingFollowingSolidus);
                        }
                        break;
                    case 'authority':
                        if ($c === '@') {
                            $this->err(UrlValidationErrorType::InvalidCredentials);
                            if ($at) {
                                $buf = '%40' . $buf;
                            }
                            $at = true;
                            $bl = strlen($buf);
                            for ($i = 0; $i < $bl; $i++) {
                                if ($buf[$i] === ':' && !$pwd) {
                                    $pwd = true;
                                    continue;
                                }
                                $e = self::enc($buf[$i], self::USERINFO);
                                if ($pwd) {
                                    $this->password .= $e;
                                } else {
                                    $this->username .= $e;
                                }
                            }
                            $buf = '';
                        } elseif ($c === null || $c === '/' || $c === '?' || $c === '#' || ($this->special() && $c === '\\')) {
                            if ($at && $buf === '') {
                                $this->err(UrlValidationErrorType::HostMissing, true);
                                return false;
                            }
                            $this->p -= strlen($buf) + 1;
                            $buf = '';
                            $state = 'host';
                        } else {
                            $buf .= $c;
                        }
                        break;
                    case 'host':
                        if ($override && $this->scheme === 'file') {
                            $this->p--;
                            $state = 'file host';
                        } elseif ($c === ':' && !$brackets) {
                            if ($buf === '') {
                                $this->err(UrlValidationErrorType::HostMissing, true);
                                return false;
                            }
                            if (!$this->host($buf, $p - strlen($buf))) {
                                return false;
                            }
                            $buf = '';
                            $state = 'port';
                        } elseif ($c === null || $c === '/' || $c === '?' || $c === '#' || ($this->special() && $c === '\\')) {
                            $this->p--;
                            if ($this->special() && $buf === '') {
                                $this->err(UrlValidationErrorType::HostMissing, true);
                                return false;
                            }
                            if (!$this->host($buf, $p - strlen($buf))) {
                                return false;
                            }
                            $buf = '';
                            $state = 'path start';
                            if ($override) {
                                return true;
                            }
                        } else {
                            if ($c === '[') {
                                $brackets = true;
                            } elseif ($c === ']') {
                                $brackets = false;
                            }
                            $buf .= $c;
                        }
                        break;
                    case 'port':
                        if ($c !== null && ctype_digit($c)) {
                            $buf .= $c;
                        } elseif ($c === null || $c === '/' || $c === '?' || $c === '#' || ($this->special() && $c === '\\') || $override) {
                            if ($buf !== '') {
                                $v = strlen(ltrim($buf, '0')) > 5 ? 65536 : (int)$buf;
                                if ($v > 65535) {
                                    $this->err(UrlValidationErrorType::PortOutOfRange, true);
                                    return false;
                                }
                                $this->port = $v === (self::SPECIAL[$this->scheme] ?? -1) ? null : $v;
                                $buf = '';
                            }
                            if ($override) {
                                return true;
                            }
                            $state = 'path start';
                            $this->p--;
                        } else {
                            $this->err(UrlValidationErrorType::PortInvalid, true);
                            return false;
                        }
                        break;
                    case 'file':
                        $this->scheme = 'file';
                        $this->host = '';
                        $this->hostType = UrlHostType::Empty;
                        if ($c === '/' || $c === '\\') {
                            if ($c === '\\') {
                                $this->err(UrlValidationErrorType::InvalidReverseSoldius);
                            }
                            $state = 'file slash';
                        } elseif ($base !== null && $base->scheme === 'file') {
                            $this->host = $base->host;
                            $this->hostType = $base->hostType;
                            $this->path = $base->path;
                            $this->query = $base->query;
                            if ($c === '?') {
                                $this->query = '';
                                $state = 'query';
                            } elseif ($c === '#') {
                                $this->fragment = '';
                                $state = 'fragment';
                            } elseif ($c !== null) {
                                $this->query = null;
                                if (!self::startsWinLetter(substr($s, $p))) {
                                    $this->shorten();
                                } else {
                                    $this->err(UrlValidationErrorType::FileInvalidWindowsDriveLetter);
                                    $this->path = [];
                                }
                                $state = 'path';
                                $this->p--;
                            }
                        } else {
                            $state = 'path';
                            $this->p--;
                        }
                        break;
                    case 'file slash':
                        if ($c === '/' || $c === '\\') {
                            if ($c === '\\') {
                                $this->err(UrlValidationErrorType::InvalidReverseSoldius);
                            }
                            $state = 'file host';
                        } else {
                            if ($base !== null && $base->scheme === 'file') {
                                $this->host = $base->host;
                                $this->hostType = $base->hostType;
                                if (!self::startsWinLetter(substr($s, $p)) && is_array($base->path) && isset($base->path[0])
                                    && self::winLetter($base->path[0], true)) {
                                    $this->path[] = $base->path[0];
                                }
                            }
                            $state = 'path';
                            $this->p--;
                        }
                        break;
                    case 'file host':
                        if ($c === null || $c === '/' || $c === '\\' || $c === '?' || $c === '#') {
                            $this->p--;
                            if (!$override && self::winLetter($buf, false)) {
                                // read again as a path (the drive letter's "|" is then reported too)
                                $this->err(UrlValidationErrorType::FileInvalidWindowsDriveLetterHost, false, $p - strlen($buf));
                                $this->p = $p - strlen($buf) - 1;
                                $buf = '';
                                $state = 'path';
                            } elseif ($buf === '') {
                                $this->host = '';
                                $this->hostType = UrlHostType::Empty;
                                if ($override) {
                                    return true;
                                }
                                $state = 'path start';
                            } else {
                                if (!$this->host($buf, $p - strlen($buf))) {
                                    return false;
                                }
                                if ($this->host === 'localhost') {
                                    $this->host = '';
                                    $this->hostType = UrlHostType::Empty;
                                }
                                if ($override) {
                                    return true;
                                }
                                $buf = '';
                                $state = 'path start';
                            }
                        } else {
                            $buf .= $c;
                        }
                        break;
                    case 'path start':
                        if ($this->special()) {
                            if ($c === '\\') {
                                $this->err(UrlValidationErrorType::InvalidReverseSoldius);
                            }
                            $state = 'path';
                            if ($c !== '/' && $c !== '\\') {
                                $this->p--;
                            }
                        } elseif (!$override && $c === '?') {
                            $this->query = '';
                            $state = 'query';
                        } elseif (!$override && $c === '#') {
                            $this->fragment = '';
                            $state = 'fragment';
                        } elseif ($c !== null) {
                            $state = 'path';
                            if ($c !== '/') {
                                $this->p--;
                            }
                        } elseif ($override && $this->host === null) {
                            $this->path[] = '';
                        }
                        break;
                    case 'path':
                        $sl = $c === '/' || ($this->special() && $c === '\\');
                        if ($c === null || $sl || (!$override && ($c === '?' || $c === '#'))) {
                            if ($this->special() && $c === '\\') {
                                $this->err(UrlValidationErrorType::InvalidReverseSoldius);
                            }
                            if (self::double($buf)) {
                                $this->shorten();
                                if (!$sl) {
                                    $this->path[] = '';
                                }
                            } elseif (self::single($buf) && !$sl) {
                                $this->path[] = '';
                            } elseif (!self::single($buf)) {
                                if ($this->scheme === 'file' && $this->path === [] && self::winLetter($buf, false)) {
                                    $buf[1] = ':';
                                }
                                $this->path[] = $buf;
                            }
                            $buf = '';
                            if ($c === '?') {
                                $this->query = '';
                                $state = 'query';
                            } elseif ($c === '#') {
                                $this->fragment = '';
                                $state = 'fragment';
                            }
                        } else {
                            $this->unit();
                            $buf .= self::enc($c, self::PATH);
                        }
                        break;
                    case 'opaque path':
                        if ($c === '?') {
                            $this->query = '';
                            $state = 'query';
                        } elseif ($c === '#') {
                            $this->fragment = '';
                            $state = 'fragment';
                        } elseif ($c === ' ') {
                            $nx = $s[$p + 1] ?? '';
                            $this->path .= ($nx === '?' || $nx === '#') ? '%20' : ' ';
                            $this->err(UrlValidationErrorType::InvalidUrlUnit);
                        } elseif ($c !== null) {
                            $this->unit();
                            $this->path .= self::enc($c, '');
                        }
                        break;
                    case 'query':
                        if ((!$override && $c === '#') || $c === null) {
                            $this->query .= self::enc($buf, $this->special() ? self::SPECIAL_QUERY : self::QUERY);
                            $buf = '';
                            if ($c === '#') {
                                $this->fragment = '';
                                $state = 'fragment';
                            }
                        } else {
                            $this->unit();
                            $buf .= $c;
                        }
                        break;
                    case 'fragment':
                        if ($c !== null) {
                            $this->unit();
                            $this->fragment .= self::enc($c, self::FRAGMENT);
                        }
                        break;
                }
            }
            return true;
        }

        /** the host parser; false on failure. $at: where the host starts in the input */
        private function host(string $h, int $at): bool
        {
            if (str_starts_with($h, '[')) {
                if (!str_ends_with($h, ']')) {
                    $this->err(UrlValidationErrorType::Ipv6Unclosed, true, $at + strlen($h) - 1);
                    return false;
                }
                $a = self::ipv6(substr($h, 1, -1));
                if (!is_array($a)) {
                    $this->err($a, true, $at + 1);
                    return false;
                }
                $this->host = '[' . self::ipv6Out($a) . ']';
                $this->hostType = UrlHostType::IpV6;
                return true;
            }
            if (!$this->special()) {
                $bad = strcspn($h, "\0\t\n\r #/:<>?@[\\]^|");
                if ($bad < strlen($h)) {
                    $this->err(UrlValidationErrorType::HostInvalidCodePoint, true, $at + $bad);
                    return false;
                }
                $this->host = self::enc($h, '');
                $this->hostType = $this->host === '' ? UrlHostType::Empty : UrlHostType::Opaque;
                return true;
            }
            $d = rawurldecode(strtolower($h));
            $ascii = Idna::toAscii($d);
            if ($ascii === null) {
                $this->err(UrlValidationErrorType::DomainToAscii, true, $at);
                return false;
            }
            $bad = strcspn($ascii, "\0\t\n\r #/:<>?@[\\]^|%\x7f" . implode('', array_map('chr', range(1, 31))));
            if ($bad < strlen($ascii)) {
                $this->err(UrlValidationErrorType::DomainInvalidCodePoint, true, substr($ascii, $bad));
                return false;
            }
            $parts = explode('.', $ascii);
            if (end($parts) === '' && count($parts) > 1) {
                array_pop($parts);
            }
            $last = end($parts);
            if ($last !== '' && (ctype_digit($last) || self::ipv4Number($last) !== null)) {
                $v = $this->ipv4($ascii, $at);
                if ($v === null) {
                    return false;
                }
                $this->host = implode('.', [($v >> 24) & 255, ($v >> 16) & 255, ($v >> 8) & 255, $v & 255]);
                $this->hostType = UrlHostType::IpV4;
                return true;
            }
            $this->host = $ascii;
            $this->hostType = $ascii === '' ? UrlHostType::Empty : UrlHostType::Domain;
            return true;
        }

        /** [value, non-decimal] of an IPv4 number, or null */
        private static function ipv4Number(string $s): ?array
        {
            if ($s === '') {
                return null;
            }
            $r = 10;
            if (strlen($s) >= 2 && ($s[0] === '0') && ($s[1] === 'x' || $s[1] === 'X')) {
                $s = substr($s, 2);
                $r = 16;
            } elseif (strlen($s) >= 2 && $s[0] === '0') {
                $s = substr($s, 1);
                $r = 8;
            }
            if ($s === '') {
                return [0, true];
            }
            $ok = match ($r) {
                10 => ctype_digit($s),
                16 => ctype_xdigit($s),
                8 => (bool)preg_match('/^[0-7]+$/', $s),
            };
            if (!$ok) {
                return null;
            }
            $t = ltrim($s, '0');
            if (strlen($t) > 12) {
                return [PHP_INT_MAX, $r !== 10];
            }
            return [intval($s, $r), $r !== 10];
        }

        private function ipv4(string $s, int $at): ?int
        {
            $parts = explode('.', $s);
            if (end($parts) === '' && count($parts) > 1) {
                array_pop($parts);
                $this->err(UrlValidationErrorType::Ipv4EmptyPart, false, $at);
            }
            if (count($parts) > 4) {
                $this->err(UrlValidationErrorType::Ipv4TooManyParts, true, end($parts));
                return null;
            }
            $nums = [];
            foreach ($parts as $part) {
                $v = self::ipv4Number($part);
                if ($v === null) {
                    $this->err(UrlValidationErrorType::Ipv4NonNumericPart, true, $at);
                    return null;
                }
                if ($v[1]) {
                    $this->err(UrlValidationErrorType::Ipv4NonDecimalPart, false, $at + strlen($s));
                }
                $nums[] = $v[0];
            }
            $n = count($nums);
            foreach ($nums as $i => $v) {
                if ($v > 255) {
                    $this->err(UrlValidationErrorType::Ipv4OutOfRangePart, true, $parts[$i]);
                    if ($i < $n - 1) {
                        return null;
                    }
                }
            }
            if ($nums[$n - 1] >= 256 ** (5 - $n)) {
                return null;
            }
            $ip = $nums[$n - 1];
            for ($i = 0; $i < $n - 1; $i++) {
                $ip += $nums[$i] * 256 ** (3 - $i);
            }
            return $ip;
        }

        /** the IPv6 parser of the URL Standard: 8 pieces, or the error type */
        private static function ipv6(string $s): array|UrlValidationErrorType
        {
            $a = array_fill(0, 8, 0);
            $piece = 0;
            $comp = null;
            $p = 0;
            $n = strlen($s);
            if ($n > 0 && $s[0] === ':') {
                if (($s[1] ?? '') !== ':') {
                    return UrlValidationErrorType::Ipv6InvalidCompression;
                }
                $p = 2;
                $comp = ++$piece;
            }
            while ($p < $n) {
                if ($piece === 8) {
                    return UrlValidationErrorType::Ipv6TooManyPieces;
                }
                if ($s[$p] === ':') {
                    if ($comp !== null) {
                        return UrlValidationErrorType::Ipv6MultipleCompression;
                    }
                    $p++;
                    $comp = ++$piece;
                    continue;
                }
                $v = 0;
                $len = 0;
                while ($len < 4 && $p < $n && ctype_xdigit($s[$p])) {
                    $v = $v * 16 + hexdec($s[$p]);
                    $p++;
                    $len++;
                }
                if ($p < $n && $s[$p] === '.') {
                    if ($len === 0) {
                        return UrlValidationErrorType::Ipv4InIpv6InvalidCodePoint;
                    }
                    $p -= $len;
                    if ($piece > 6) {
                        return UrlValidationErrorType::Ipv4InIpv6TooManyPieces;
                    }
                    $seen = 0;
                    while ($p < $n) {
                        $v4 = null;
                        if ($seen > 0) {
                            if ($s[$p] === '.' && $seen < 4) {
                                $p++;
                                if ($p >= $n) {
                                    break;
                                }
                            } else {
                                return UrlValidationErrorType::Ipv4InIpv6InvalidCodePoint;
                            }
                        }
                        if (!ctype_digit($s[$p])) {
                            return UrlValidationErrorType::Ipv4InIpv6InvalidCodePoint;
                        }
                        while ($p < $n && ctype_digit($s[$p])) {
                            $d = (int)$s[$p];
                            if ($v4 === null) {
                                $v4 = $d;
                            } elseif ($v4 === 0) {
                                return UrlValidationErrorType::Ipv4InIpv6InvalidCodePoint;
                            } else {
                                $v4 = $v4 * 10 + $d;
                            }
                            if ($v4 > 255) {
                                return UrlValidationErrorType::Ipv4InIpv6OutOfRangePart;
                            }
                            $p++;
                        }
                        $a[$piece] = $a[$piece] * 0x100 + $v4;
                        $seen++;
                        if ($seen === 2 || $seen === 4) {
                            $piece++;
                        }
                    }
                    if ($seen !== 4) {
                        return UrlValidationErrorType::Ipv4InIpv6TooFewParts;
                    }
                    break;
                } elseif ($p < $n && $s[$p] === ':') {
                    $p++;
                    if ($p >= $n) {
                        return UrlValidationErrorType::Ipv6InvalidCodePoint;
                    }
                } elseif ($p < $n) {
                    return UrlValidationErrorType::Ipv6InvalidCodePoint;
                }
                $a[$piece] = $v;
                $piece++;
            }
            if ($comp !== null) {
                $swaps = $piece - $comp;
                $piece = 7;
                while ($piece !== 0 && $swaps > 0) {
                    $t = $a[$piece];
                    $a[$piece] = $a[$comp + $swaps - 1];
                    $a[$comp + $swaps - 1] = $t;
                    $piece--;
                    $swaps--;
                }
            } elseif ($piece !== 8) {
                return UrlValidationErrorType::Ipv6TooFewPieces;
            }
            return $a;
        }

        private static function ipv6Out(array $a): string
        {
            $best = -1;
            $bestLen = 1;
            for ($i = 0; $i < 8; $i++) {
                if ($a[$i] !== 0) {
                    continue;
                }
                $j = $i;
                while ($j < 8 && $a[$j] === 0) {
                    $j++;
                }
                if ($j - $i > $bestLen) {
                    $best = $i;
                    $bestLen = $j - $i;
                }
                $i = $j;
            }
            $out = '';
            $ignore0 = false;
            for ($i = 0; $i < 8; $i++) {
                if ($ignore0 && $a[$i] === 0) {
                    continue;
                }
                $ignore0 = false;
                if ($best === $i) {
                    $out .= $i === 0 ? '::' : ':';
                    $ignore0 = true;
                    continue;
                }
                $out .= dechex($a[$i]);
                if ($i !== 7) {
                    $out .= ':';
                }
            }
            return $out;
        }

        public function pathString(): string
        {
            return is_string($this->path) ? $this->path : ($this->path === [] ? '' : '/' . implode('/', $this->path));
        }

        public function serialize(bool $fragment = true, bool $unicode = false): string
        {
            $s = $this->scheme . ':';
            if ($this->host !== null) {
                $s .= '//';
                if ($this->username !== '' || $this->password !== '') {
                    $s .= $this->username . ($this->password !== '' ? ':' . $this->password : '') . '@';
                }
                $s .= $unicode ? $this->unicodeHost() : $this->host;
                if ($this->port !== null) {
                    $s .= ':' . $this->port;
                }
            } elseif (is_array($this->path) && count($this->path) > 1 && $this->path[0] === '') {
                $s .= '/.';
            }
            $s .= $this->pathString();
            if ($this->query !== null) {
                $s .= '?' . $this->query;
            }
            if ($fragment && $this->fragment !== null) {
                $s .= '#' . $this->fragment;
            }
            return $s;
        }

        public function unicodeHost(): ?string
        {
            if ($this->host === null) {
                return null;
            }
            return match ($this->hostType) {
                UrlHostType::Domain => Idna::toUnicode($this->host),
                UrlHostType::Opaque => strtolower($this->host),
                default => $this->host,
            };
        }
    }

    /** @internal domain to ASCII / Unicode: lower case mapping and Punycode (RFC 3492); no full UTS #46 tables */
    final class Idna
    {
        public static function toAscii(string $d): ?string
        {
            if (!preg_match('/[\x80-\xff]/', $d)) {
                foreach (explode('.', $d) as $label) {
                    if (str_starts_with(strtolower($label), 'xn--') && self::decode(substr($label, 4)) === null) {
                        return null;
                    }
                }
                return $d;
            }
            if (!mb_check_encoding($d, 'UTF-8')) {
                return null;
            }
            $d = str_replace(["\u{3002}", "\u{FF0E}", "\u{FF61}"], '.', mb_strtolower($d, 'UTF-8'));
            $out = [];
            foreach (explode('.', $d) as $label) {
                if (preg_match('/[\x80-\xff]/', $label)) {
                    $e = self::encode($label);
                    if ($e === null) {
                        return null;
                    }
                    $out[] = 'xn--' . $e;
                } else {
                    $out[] = $label;
                }
            }
            return implode('.', $out);
        }

        public static function toUnicode(string $d): string
        {
            $out = [];
            foreach (explode('.', $d) as $label) {
                $label = strtolower($label);
                $out[] = str_starts_with($label, 'xn--') ? (self::decode(substr($label, 4)) ?? $label) : $label;
            }
            return implode('.', $out);
        }

        private static function adapt(int $delta, int $num, bool $first): int
        {
            $delta = intdiv($delta, $first ? 700 : 2);
            $delta += intdiv($delta, $num);
            $k = 0;
            while ($delta > 455) {
                $delta = intdiv($delta, 35);
                $k += 36;
            }
            return $k + intdiv(36 * $delta, $delta + 38);
        }

        private static function digit(int $d): string
        {
            return chr($d < 26 ? $d + 97 : $d + 22);
        }

        public static function encode(string $label): ?string
        {
            $cps = array_map('mb_ord', mb_str_split($label, 1, 'UTF-8'));
            $out = '';
            foreach ($cps as $c) {
                if ($c < 0x80) {
                    $out .= chr($c);
                }
            }
            $b = $h = strlen($out);
            if ($b > 0) {
                $out .= '-';
            }
            $n = 128;
            $delta = 0;
            $bias = 72;
            $total = count($cps);
            while ($h < $total) {
                $m = PHP_INT_MAX;
                foreach ($cps as $c) {
                    if ($c >= $n && $c < $m) {
                        $m = $c;
                    }
                }
                $delta += ($m - $n) * ($h + 1);
                $n = $m;
                foreach ($cps as $c) {
                    if ($c < $n) {
                        $delta++;
                    }
                    if ($c === $n) {
                        $q = $delta;
                        for ($k = 36; ; $k += 36) {
                            $t = $k <= $bias ? 1 : ($k >= $bias + 26 ? 26 : $k - $bias);
                            if ($q < $t) {
                                break;
                            }
                            $out .= self::digit($t + ($q - $t) % (36 - $t));
                            $q = intdiv($q - $t, 36 - $t);
                        }
                        $out .= self::digit($q);
                        $bias = self::adapt($delta, $h + 1, $h === $b);
                        $delta = 0;
                        $h++;
                    }
                }
                $delta++;
                $n++;
            }
            return $out;
        }

        public static function decode(string $s): ?string
        {
            $s = strtolower($s);
            $d = strrpos($s, '-');
            $out = [];
            if ($d !== false) {
                for ($i = 0; $i < $d; $i++) {
                    if (ord($s[$i]) >= 0x80) {
                        return null;
                    }
                    $out[] = ord($s[$i]);
                }
                $p = $d + 1;
            } else {
                $p = 0;
            }
            $n = 128;
            $i = 0;
            $bias = 72;
            $len = strlen($s);
            if ($p >= $len) {
                return null;
            }
            while ($p < $len) {
                $old = $i;
                $w = 1;
                for ($k = 36; ; $k += 36) {
                    if ($p >= $len) {
                        return null;
                    }
                    $c = ord($s[$p++]);
                    $dg = $c >= 48 && $c <= 57 ? $c - 22 : ($c >= 97 && $c <= 122 ? $c - 97 : -1);
                    if ($dg < 0) {
                        return null;
                    }
                    $i += $dg * $w;
                    $t = $k <= $bias ? 1 : ($k >= $bias + 26 ? 26 : $k - $bias);
                    if ($dg < $t) {
                        break;
                    }
                    $w *= 36 - $t;
                    if ($w > 0x7fffffff) {
                        return null;
                    }
                }
                $cnt = count($out) + 1;
                $bias = self::adapt($i - $old, $cnt, $old === 0);
                $n += intdiv($i, $cnt);
                $i %= $cnt;
                if ($n > 0x10ffff || ($n >= 0xd800 && $n <= 0xdfff)) {
                    return null;
                }
                array_splice($out, $i, 0, [$n]);
                $i++;
            }
            if (max($out) < 0x80) {
                return null;
            }
            foreach ($out as $c) {
                if ($c >= 0x80 && $c < 0xa0) {
                    return null; // C1 controls are not valid in a domain
                }
            }
            return implode('', array_map('mb_chr', $out));
        }
    }

    final class Url
    {
        private Rec $r;

        public function __construct(string $uri, ?Url $baseUrl = null, &$softErrors = null)
        {
            $r = new Rec();
            $ok = $r->parse($uri, $baseUrl?->r);
            $softErrors = $r->errors;
            if (!$ok) {
                throw self::fail('The specified URI is malformed', $r->errors);
            }
            $this->r = $r;
        }

        public static function parse(string $uri, ?Url $baseUrl = null, &$errors = null): ?static
        {
            try {
                return new Url($uri, $baseUrl, $errors);
            } catch (InvalidUrlException) {
                return null;
            }
        }

        private static function fail(string $msg, array $errors): InvalidUrlException
        {
            foreach ($errors as $e) {
                if ($e->failure) {
                    $msg .= ' (' . $e->type->name . ')';
                    break;
                }
            }
            return new InvalidUrlException($msg, $errors);
        }

        public function __clone()
        {
            $this->r = clone $this->r;
        }

        public function getScheme(): string
        {
            return $this->r->scheme;
        }

        public function withScheme(string $scheme): static
        {
            $c = clone $this;
            $c->r->errors = [];
            if (!$c->r->parse($scheme . ':', null, 'scheme start')) {
                throw self::fail('The specified scheme is malformed', $c->r->errors);
            }
            return $c;
        }

        public function isSpecialScheme(): bool
        {
            return $this->r->special();
        }

        public function getUsername(): ?string
        {
            return $this->r->username === '' ? null : $this->r->username;
        }

        public function withUsername(?string $username): static
        {
            $c = clone $this;
            if ($c->r->host !== null && $c->r->host !== '' && $c->r->scheme !== 'file') {
                $c->r->username = Rec::enc($username ?? '', Rec::USERINFO);
            }
            return $c;
        }

        public function getPassword(): ?string
        {
            return $this->r->password === '' ? null : $this->r->password;
        }

        public function withPassword(?string $password): static
        {
            $c = clone $this;
            if ($c->r->host !== null && $c->r->host !== '' && $c->r->scheme !== 'file') {
                $c->r->password = Rec::enc($password ?? '', Rec::USERINFO);
            }
            return $c;
        }

        public function getAsciiHost(): ?string
        {
            return $this->r->host;
        }

        public function getUnicodeHost(): ?string
        {
            return $this->r->unicodeHost();
        }

        public function getHostType(): ?UrlHostType
        {
            return $this->r->host === null ? null : $this->r->hostType;
        }

        public function withHost(?string $host): static
        {
            $c = clone $this;
            if (is_string($c->r->path)) {
                return $c;
            }
            $c->r->errors = [];
            if ($host === null) {
                if ($c->r->special()) {
                    $c->r->errors[] = new UrlValidationError('', UrlValidationErrorType::HostMissing, true);
                    throw self::fail('The specified host is malformed', $c->r->errors);
                }
                $c->r->host = null;
                $c->r->hostType = null;
                return $c;
            }
            if (!$c->r->parse($host, null, 'host')) {
                throw self::fail('The specified host is malformed', $c->r->errors);
            }
            return $c;
        }

        public function getPort(): ?int
        {
            return $this->r->port;
        }

        public function withPort(?int $port): static
        {
            $c = clone $this;
            if ($c->r->host === null || $c->r->host === '' || $c->r->scheme === 'file') {
                return $c;
            }
            if ($port === null) {
                $c->r->port = null;
                return $c;
            }
            if ($port < 0 || $port > 65535) {
                $c->r->errors = [new UrlValidationError('', UrlValidationErrorType::PortOutOfRange, true)];
                throw self::fail('The specified port is malformed', $c->r->errors);
            }
            $c->r->port = $port === (Rec::SPECIAL[$c->r->scheme] ?? -1) ? null : $port;
            return $c;
        }

        public function getPath(): string
        {
            return $this->r->pathString();
        }

        public function withPath(string $path): static
        {
            $c = clone $this;
            if (is_string($c->r->path)) {
                return $c;
            }
            $c->r->path = [];
            $c->r->parse($path, null, 'path start');
            return $c;
        }

        public function getQuery(): ?string
        {
            return $this->r->query;
        }

        public function withQuery(?string $query): static
        {
            $c = clone $this;
            if ($query === null) {
                $c->r->query = null;
                return $c;
            }
            if (str_starts_with($query, '?')) {
                $query = substr($query, 1);
            }
            $c->r->query = '';
            $c->r->parse($query, null, 'query');
            return $c;
        }

        public function getFragment(): ?string
        {
            return $this->r->fragment;
        }

        public function withFragment(?string $fragment): static
        {
            $c = clone $this;
            if ($fragment === null) {
                $c->r->fragment = null;
                return $c;
            }
            if (str_starts_with($fragment, '#')) {
                $fragment = substr($fragment, 1);
            }
            $c->r->fragment = '';
            $c->r->parse($fragment, null, 'fragment');
            return $c;
        }

        public function equals(Url $url, UriComparisonMode $comparisonMode = UriComparisonMode::ExcludeFragment): bool
        {
            $f = $comparisonMode === UriComparisonMode::IncludeFragment;
            return $this->r->serialize($f) === $url->r->serialize($f);
        }

        public function toAsciiString(): string
        {
            return $this->r->serialize();
        }

        public function toUnicodeString(): string
        {
            return $this->r->serialize(true, true);
        }

        public function resolve(string $uri, &$softErrors = null): static
        {
            $r = new Rec();
            $ok = $r->parse($uri, $this->r);
            $softErrors = $r->errors;
            if (!$ok) {
                throw self::fail('The specified URI is malformed', $r->errors);
            }
            $u = clone $this;
            $u->r = $r;
            return $u;
        }

        public function __serialize(): array
        {
            return [['uri' => $this->toAsciiString()], []];
        }

        public function __unserialize(array $data): void
        {
            $uri = $data[0]['uri'] ?? null;
            $r = new Rec();
            if (count($data) !== 2 || !is_array($data[0]) || count($data[0]) !== 1 || !is_string($uri) || !is_array($data[1]) || $data[1] !== []
                || !$r->parse($uri)) {
                throw new \Exception('Invalid serialization data for Uri\\WhatWg\\Url object');
            }
            $this->r = $r;
        }

        public function __debugInfo(): array
        {
            return ['scheme' => $this->r->scheme, 'username' => $this->getUsername(), 'password' => $this->getPassword(),
                'host' => $this->r->host, 'port' => $this->r->port, 'path' => $this->getPath(), 'query' => $this->r->query,
                'fragment' => $this->r->fragment];
        }
    }

    final class UrlBuilder
    {
        private string $scheme = '';
        private ?string $username = null;
        private ?string $password = null;
        private ?string $host = null;
        private ?int $port = null;
        private string $path = '';
        private ?string $query = null;
        private ?string $fragment = null;

        public function reset(): static
        {
            $this->scheme = $this->path = '';
            $this->username = $this->password = $this->host = $this->query = $this->fragment = null;
            $this->port = null;
            return $this;
        }

        public function setScheme(string $scheme): static
        {
            $this->scheme = $scheme;
            return $this;
        }

        public function setUsername(?string $username): static
        {
            $this->username = $username;
            return $this;
        }

        public function setPassword(?string $password): static
        {
            $this->password = $password;
            return $this;
        }

        public function setHost(?string $host): static
        {
            $this->host = $host;
            return $this;
        }

        public function setPort(?int $port): static
        {
            $this->port = $port;
            return $this;
        }

        public function setPath(string $path): static
        {
            $this->path = $path;
            return $this;
        }

        public function setQuery(?string $query): static
        {
            $this->query = $query;
            return $this;
        }

        public function setFragment(?string $fragment): static
        {
            $this->fragment = $fragment;
            return $this;
        }

        public function build(?Url $baseUrl = null, &$softErrors = null): Url
        {
            $s = $this->scheme . ':';
            if ($this->host !== null) {
                $s .= '//';
                if ($this->username !== null || $this->password !== null) {
                    $s .= Rec::enc($this->username ?? '', Rec::USERINFO) . ($this->password !== null ? ':' . Rec::enc($this->password, Rec::USERINFO) : '') . '@';
                }
                $s .= $this->host . ($this->port !== null ? ':' . $this->port : '');
            }
            $s .= $this->path . ($this->query !== null ? '?' . $this->query : '') . ($this->fragment !== null ? '#' . $this->fragment : '');
            return new Url($s, $baseUrl, $softErrors);
        }
    }
}
