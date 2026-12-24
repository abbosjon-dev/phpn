/* phpn runtime: TCP sockets (stream_socket_*, basis for fsockopen).
 * A socket resource behaves like a PHP stream: reading — a buffered FILE (fgets, fread),
 * writing — a separate unbuffered FILE (fwrite sends immediately). libc only. */
#define _GNU_SOURCE
#include "phpn.h"

#include <errno.h>
#include <fcntl.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>
#include <sys/stat.h>
#ifdef _WIN32
/* Windows: winsock. Sockets are created with WSASocket without "overlapped" — so the CRT FILE (ReadFile/WriteFile)
 * works on them and fgets/fwrite stay unchanged. */
#include <winsock2.h>
#include <ws2tcpip.h>
#include <io.h>
#define poll(p, n, t) WSAPoll((p), (ULONG)(n), (t))
typedef ULONG nfds_t;
#define close(fd) closesocket(fd)
#define SOCK_CLOEXEC 0
#define SOCK_NONBLOCK 0
#define accept4(fd, a, l, f) accept((fd), (a), (l))
#undef EINPROGRESS
#define EINPROGRESS WSAEWOULDBLOCK
#define SOCKERR() WSAGetLastError()
typedef int socklen_t_;
static int mksock(int fam, int type, int proto) { return (int)WSASocketW(fam, type, proto, NULL, 0, 0); }
static void set_nonblock(int fd, bool on) { u_long v = on; ioctlsocket(fd, FIONBIO, &v); }
#else
#include <netdb.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <arpa/inet.h>
#include <poll.h>
#include <sys/socket.h>
#include <sys/time.h>
#define SOCKERR() errno
#ifndef SOCK_CLOEXEC /* macOS/BSD: no accept4 and SOCK_* flags */
#define SOCK_CLOEXEC 0
#define SOCK_NONBLOCK 0
#define PHPN_NO_SOCK_FLAGS 1
#define accept4(fd, a, l, f) accept((fd), (a), (l))
#endif
static int mksock(int fam, int type, int proto) { return socket(fam, type, proto); }
static void set_nonblock(int fd, bool on) {
    int fl = fcntl(fd, F_GETFL);
    fcntl(fd, F_SETFL, on ? (fl | O_NONBLOCK) : (fl & ~O_NONBLOCK));
}
#endif

#define ARG(i) (argv[i])
#define HAS(i) (argc > (i) && argv[i].t != T_NULL)
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

extern volatile sig_atomic_t phpn_pending_sig; /* runtime/sys.c */

static int last_errno = 0;
static char last_err[256] = "";
static uint32_t next_sock_id = 100000;

static void set_err(int e, const char *msg) {
    last_errno = e;
    snprintf(last_err, sizeof last_err, "%s", msg ? msg : strerror(e));
}

static void init_net(void) {
    static bool done = false;
    if (done) return;
    done = true;
#ifdef _WIN32
    WSADATA wd;
    WSAStartup(MAKEWORD(2, 2), &wd);
#else
    signal(SIGPIPE, SIG_IGN); /* writing to a closed connection must not kill the program */
#endif
}

static Value res_value(PRes *r) { Value v; v.t = T_RESOURCE; v.len = 0; v.r = r; return v; }

static Value sock_res(int fd, int kind) {
    PRes *r = phpn_alloc(sizeof(PRes));
    r->id = next_sock_id++;
    r->kind = kind;
    r->fd = fd;
    if (kind == RES_SOCKET) {
#ifdef _WIN32
        r->fp = _fdopen(_open_osfhandle((intptr_t)fd, _O_RDONLY | _O_BINARY), "rb");
        r->wfp = _fdopen(_open_osfhandle((intptr_t)fd, _O_WRONLY | _O_BINARY), "wb");
        if (r->fp) setvbuf(r->fp, NULL, _IONBF, 0); /* stream_select cannot see the buffer */
#else
        r->fp = fdopen(fd, "r");
        r->wfp = fdopen(dup(fd), "w");
#endif
        if (r->wfp) setvbuf(r->wfp, NULL, _IONBF, 0);
    }
    return res_value(r);
}

/* "tcp://host:port", "host:port", "[::1]:80" -> host, port */
static bool parse_addr(Value a, char *host, size_t hn, char *port, size_t pn) {
    a = S(a);
    const char *s = a.s->data;
    size_t len = a.len;
    const char *p = strstr(s, "://");
    if (p) {
        if (strncmp(s, "tcp://", 6) != 0) { set_err(EPROTONOSUPPORT, "only tcp:// is supported"); return false; }
        len -= (size_t)(p + 3 - s);
        s = p + 3;
    }
    const char *colon = NULL;
    if (len && s[0] == '[') {
        const char *rb = memchr(s, ']', len);
        if (!rb || rb + 1 >= s + len || rb[1] != ':') { set_err(EINVAL, "invalid address"); return false; }
        snprintf(host, hn, "%.*s", (int)(rb - s - 1), s + 1);
        colon = rb + 1;
    } else {
        for (size_t i = len; i > 0; i--) if (s[i - 1] == ':') { colon = s + i - 1; break; }
        if (!colon) { set_err(EINVAL, "port is missing"); return false; }
        snprintf(host, hn, "%.*s", (int)(colon - s), s);
    }
    snprintf(port, pn, "%.*s", (int)(s + len - colon - 1), colon + 1);
    return true;
}

/* __sock_server("tcp://0.0.0.0:8080", backlog, reuseport) — reuseport: a separate queue per worker in a multi-process server */
PHPN_BUILTIN(__sock_server) {
    (void)self_;
    init_net();
    char host[256], port[32];
    if (!parse_addr(ARG(0), host, sizeof host, port, sizeof port)) return phpn_bool(false);
    struct addrinfo hints = {0}, *res = NULL;
    hints.ai_family = AF_UNSPEC;
    hints.ai_socktype = SOCK_STREAM;
    hints.ai_flags = AI_PASSIVE;
    int rc = getaddrinfo(host[0] ? host : NULL, port, &hints, &res);
    if (rc != 0) { set_err(EINVAL, gai_strerror(rc)); return phpn_bool(false); }
    int fd = -1;
    for (struct addrinfo *ai = res; ai; ai = ai->ai_next) {
        fd = mksock(ai->ai_family, ai->ai_socktype | SOCK_CLOEXEC, ai->ai_protocol);
        if (fd < 0) continue;
        int one = 1;
        setsockopt(fd, SOL_SOCKET, SO_REUSEADDR, &one, sizeof one);
#ifdef SO_REUSEPORT
        if (argc > 2 && phpn_truthy(ARG(2))) setsockopt(fd, SOL_SOCKET, SO_REUSEPORT, &one, sizeof one);
#endif
        if (bind(fd, ai->ai_addr, ai->ai_addrlen) == 0 && listen(fd, (int)phpn_to_int(ARG(1))) == 0) break;
        set_err(SOCKERR(), NULL);
        close(fd);
        fd = -1;
    }
    freeaddrinfo(res);
    if (fd < 0) return phpn_bool(false);
    return sock_res(fd, RES_SERVER);
}

static int wait_fd(int fd, short ev, double timeout) {
    struct pollfd p = { fd, ev, 0 };
    int ms = timeout < 0 ? -1 : (int)(timeout * 1000);
    int rc;
    do rc = poll(&p, 1, ms); while (rc < 0 && errno == EINTR);
    return rc;
}

/* __sock_accept($server, timeout) — timeout < 0: wait forever */
PHPN_BUILTIN(__sock_accept) {
    (void)self_; (void)argc;
    Value s = ARG(0);
    if (s.t != T_RESOURCE || s.r->kind != RES_SERVER || s.r->closed)
        phpn_throwf(&cls_TypeError, "stream_socket_accept(): Argument #1 ($socket) must be a server socket");
    double t = phpn_to_float(ARG(1));
    int rc = wait_fd(s.r->fd, POLLIN, t);
    if (rc == 0) { set_err(ETIMEDOUT, "Accept failed: Connection timed out"); return phpn_bool(false); }
    int fd = accept4(s.r->fd, NULL, NULL, SOCK_CLOEXEC);
    if (fd < 0) { set_err(SOCKERR(), NULL); return phpn_bool(false); }
    int one = 1;
    setsockopt(fd, IPPROTO_TCP, TCP_NODELAY, &one, sizeof one);
    return sock_res(fd, RES_SOCKET);
}

/* __sock_client("tcp://host:port", timeout) */
PHPN_BUILTIN(__sock_client) {
    (void)self_; (void)argc;
    init_net();
    char host[256], port[32];
    if (!parse_addr(ARG(0), host, sizeof host, port, sizeof port)) return phpn_bool(false);
    double timeout = phpn_to_float(ARG(1));
    struct addrinfo hints = {0}, *res = NULL;
    hints.ai_family = AF_UNSPEC;
    hints.ai_socktype = SOCK_STREAM;
    int rc = getaddrinfo(host, port, &hints, &res);
    if (rc != 0) { set_err(EINVAL, gai_strerror(rc)); return phpn_bool(false); }
    int fd = -1;
    for (struct addrinfo *ai = res; ai; ai = ai->ai_next) {
        fd = mksock(ai->ai_family, ai->ai_socktype | SOCK_CLOEXEC | SOCK_NONBLOCK, ai->ai_protocol);
        if (fd < 0) continue;
#if defined(_WIN32) || defined(PHPN_NO_SOCK_FLAGS)
        set_nonblock(fd, true);
#endif
        if (connect(fd, ai->ai_addr, ai->ai_addrlen) == 0) break;
        int cerr = SOCKERR();
        if (cerr == EINPROGRESS && wait_fd(fd, POLLOUT, timeout) > 0) {
            int err = 0;
            socklen_t el = sizeof err;
            getsockopt(fd, SOL_SOCKET, SO_ERROR, (void *)&err, &el);
            if (err == 0) break;
            set_err(err, NULL);
        } else {
            set_err(cerr == EINPROGRESS ? ETIMEDOUT : cerr, cerr == EINPROGRESS ? "Connection timed out" : NULL);
        }
        close(fd);
        fd = -1;
    }
    freeaddrinfo(res);
    if (fd < 0) return phpn_bool(false);
    set_nonblock(fd, false);
    int one = 1;
    setsockopt(fd, IPPROTO_TCP, TCP_NODELAY, &one, sizeof one);
    return sock_res(fd, RES_SOCKET);
}

PHPN_BUILTIN(__sock_error) {
    (void)self_; (void)argc; (void)argv;
    Value r = phpn_arr(2);
    phpn_arr_push(r.a, phpn_int(last_errno));
    phpn_arr_push(r.a, phpn_str_cstr(last_err));
    return r;
}

static PRes *sock_arg(Value v, const char *fn) {
    if (v.t != T_RESOURCE || v.r->closed || (v.r->kind != RES_SOCKET && v.r->kind != RES_SERVER))
        phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($stream) must be a socket resource", fn);
    return v.r;
}

/* stream_socket_get_name($s, $remote) */
PHPN_BUILTIN(stream_socket_get_name) {
    (void)self_; (void)argc;
    PRes *r = sock_arg(ARG(0), "stream_socket_get_name");
    struct sockaddr_storage ss;
    socklen_t sl = sizeof ss;
    int rc = phpn_truthy(ARG(1)) ? getpeername(r->fd, (struct sockaddr *)&ss, &sl) : getsockname(r->fd, (struct sockaddr *)&ss, &sl);
    if (rc != 0) return phpn_bool(false);
    char host[INET6_ADDRSTRLEN], out[INET6_ADDRSTRLEN + 16];
    int port;
    if (ss.ss_family == AF_INET6) {
        struct sockaddr_in6 *a = (struct sockaddr_in6 *)&ss;
        inet_ntop(AF_INET6, &a->sin6_addr, host, sizeof host);
        port = ntohs(a->sin6_port);
        snprintf(out, sizeof out, "[%s]:%d", host, port);
    } else {
        struct sockaddr_in *a = (struct sockaddr_in *)&ss;
        inet_ntop(AF_INET, &a->sin_addr, host, sizeof host);
        port = ntohs(a->sin_port);
        snprintf(out, sizeof out, "%s:%d", host, port);
    }
    return phpn_str_cstr(out);
}

PHPN_BUILTIN(stream_set_timeout) { PHPN_USTREAM_ARG0("stream_set_timeout");
    (void)self_;
    PRes *r = sock_arg(ARG(0), "stream_set_timeout");
#ifdef _WIN32
    DWORD ms = (DWORD)(phpn_to_int(ARG(1)) * 1000 + (HAS(2) ? phpn_to_int(ARG(2)) / 1000 : 0));
    return phpn_bool(setsockopt(r->fd, SOL_SOCKET, SO_RCVTIMEO, (const char *)&ms, sizeof ms) == 0);
#else
    struct timeval tv = { (time_t)phpn_to_int(ARG(1)), HAS(2) ? (suseconds_t)phpn_to_int(ARG(2)) : 0 };
    return phpn_bool(setsockopt(r->fd, SOL_SOCKET, SO_RCVTIMEO, &tv, sizeof tv) == 0);
#endif
}

PHPN_BUILTIN(stream_set_blocking) { PHPN_USTREAM_ARG0("stream_set_blocking");
    (void)self_; (void)argc;
    if (ARG(0).t == T_RESOURCE && ARG(0).r->pipe && !ARG(0).r->closed) { /* proc_open() pipes */
#ifndef _WIN32
        int fl = fcntl(ARG(0).r->fd, F_GETFL);
        fcntl(ARG(0).r->fd, F_SETFL, phpn_truthy(ARG(1)) ? (fl & ~O_NONBLOCK) : (fl | O_NONBLOCK));
#endif
        return phpn_bool(true);
    }
    PRes *r = sock_arg(ARG(0), "stream_set_blocking");
    set_nonblock(r->fd, !phpn_truthy(ARG(1)));
    return phpn_bool(true);
}

PHPN_BUILTIN(stream_socket_shutdown) {
    (void)self_; (void)argc;
    PRes *r = sock_arg(ARG(0), "stream_socket_shutdown");
    if (r->wfp) fflush(r->wfp);
    return phpn_bool(shutdown(r->fd, (int)phpn_to_int(ARG(1))) == 0);
}

/* __sock_poll([key => res], [key => res], timeout) -> [[keys ready to read], [keys ready to write]] */
PHPN_BUILTIN(__sock_poll) {
    (void)self_; (void)argc;
    PArr *ra = ARG(0).t == T_ARRAY ? ARG(0).a : NULL, *wa = ARG(1).t == T_ARRAY ? ARG(1).a : NULL;
    size_t n = (ra ? ra->count : 0) + (wa ? wa->count : 0);
    struct pollfd *p = calloc(n ? n : 1, sizeof *p);
    Value *keys = calloc(n ? n : 1, sizeof *keys);
    bool *buffered = calloc(n ? n : 1, sizeof *buffered);
    size_t k = 0;
    int ready_buf = 0;
    for (int pass = 0; pass < 2; pass++) {
        PArr *a = pass ? wa : ra;
        if (!a) continue;
        for (uint32_t i = 0; i < a->used; i++) {
            PEntry *e = &a->e[i];
            if (e->key.t == T_UNDEF) continue;
            Value v = phpn_deref(e->val);
            if (v.t != T_RESOURCE || v.r->closed) continue;
            int fd = v.r->kind == RES_STREAM ? fileno(v.r->fp) : v.r->fd;
            p[k].fd = fd;
            p[k].events = pass ? POLLOUT : POLLIN;
            keys[k] = e->key;
            /* unread data in the FILE buffer — ready immediately */
#ifdef __GLIBC__
            if (!pass && v.r->fp && v.r->fp->_IO_read_ptr < v.r->fp->_IO_read_end) { buffered[k] = true; ready_buf++; }
#endif
            k++;
        }
    }
    double t = phpn_to_float(ARG(2));
    int rc;
    /* a signal __sig_watch() asked for (graceful shutdown, runtime/sys.c) ends the wait so the server sees it at once */
    do rc = poll(p, (nfds_t)k, ready_buf ? 0 : (t < 0 ? -1 : (int)(t * 1000))); while (rc < 0 && errno == EINTR && !phpn_pending_sig);
    Value out = phpn_arr(2), rr = phpn_arr(4), wr = phpn_arr(4);
    for (size_t i = 0; i < k; i++) {
        if (buffered[i] || (p[i].revents & (POLLIN | POLLHUP | POLLERR)) ) {
            if (p[i].events == POLLIN) phpn_arr_push(rr.a, keys[i]);
        }
        if (p[i].events == POLLOUT && (p[i].revents & (POLLOUT | POLLHUP | POLLERR))) phpn_arr_push(wr.a, keys[i]);
    }
    free(p); free(keys); free(buffered);
    phpn_arr_push(out.a, rr);
    phpn_arr_push(out.a, wr);
    return out;
}

/* ===================== Io\Poll (PHP 8.6, lib/io_poll.php) =====================
 * Event bits as lib/io_poll.php uses them (1 << the Io\Poll\Event case's position): Read 1, Write 2, Error 4,
 * HangUp 8, ReadHangUp 16, OneShot 32, EdgeTriggered 64. A failure is the negated
 * Io\Poll\FailedPollOperationException::ERROR_* code.
 *   __io_fd(stream)                     -> the descriptor of an open stream, -1 otherwise
 *   __io_buffered(stream)               -> whether the stream's read buffer holds data the descriptor no longer shows
 *   __io_epoll(op, epfd, fd, events)    -> op 0: a new epoll descriptor; 1 add, 2 modify, 3 remove: 0; 4: close
 *   __io_epoll_wait(epfd, max, ms)      -> [[fd, events], ...]
 *   __io_poll([fd => events], ms)       -> [[fd, events], ...] (poll(2): level-triggered only) */
static int io_err(int e, bool add) {
    switch (e) {
    case ENOMEM: return 2;
    case EINVAL: case EBADF: return 3;
    case EEXIST: return 4;
    case ENOENT: return 5;
    case ETIMEDOUT: return 6;
    case EINTR: return 7;
    case EACCES: return 8;
    case EPERM: return add ? 11 : 8; /* epoll_ctl(ADD): the file does not support polling (a regular file) */
    case EMFILE: case ENFILE: return 9;
    case EAGAIN: return 10;
    case ENOSYS: case EOPNOTSUPP: return 11;
    default: return 1;
    }
}
static int io_res_fd(Value v) {
    v = phpn_deref(v);
    if (v.t != T_RESOURCE || v.r->closed) return -1;
    if (v.r->kind == RES_STREAM) return v.r->fp ? fileno(v.r->fp) : -1;
    return v.r->fd;
}
PHPN_BUILTIN(__io_fd) { (void)self_; (void)argc; return phpn_int(io_res_fd(ARG(0))); }
PHPN_BUILTIN(__io_buffered) {
    (void)self_; (void)argc;
    Value v = phpn_deref(ARG(0));
    if (v.t != T_RESOURCE || v.r->closed || !v.r->fp) return phpn_bool(false);
#ifdef __GLIBC__
    return phpn_bool(v.r->fp->_IO_read_ptr < v.r->fp->_IO_read_end);
#else
    return phpn_bool(false);
#endif
}
#if defined(__linux__) && !defined(__EMSCRIPTEN__)
#include <sys/epoll.h>
static uint32_t io_to_epoll(int64_t ev) {
    return (ev & 1 ? EPOLLIN : 0) | (ev & 2 ? EPOLLOUT : 0) | (ev & 4 ? EPOLLERR : 0) | (ev & 8 ? EPOLLHUP : 0)
           | (ev & 16 ? EPOLLRDHUP : 0) | (ev & 32 ? EPOLLONESHOT : 0) | (ev & 64 ? EPOLLET : 0);
}
PHPN_BUILTIN(__io_epoll) {
    (void)self_; (void)argc;
    int op = (int)phpn_to_int(ARG(0)), epfd = (int)phpn_to_int(ARG(1)), fd = (int)phpn_to_int(ARG(2));
    if (op == 0) { int r = epoll_create1(EPOLL_CLOEXEC); return phpn_int(r < 0 ? -1 : r); }
    if (op == 4) { close(epfd); return phpn_int(0); }
    struct epoll_event e = {0};
    e.events = io_to_epoll(phpn_to_int(ARG(3)));
    e.data.fd = fd;
    if (epoll_ctl(epfd, op == 1 ? EPOLL_CTL_ADD : op == 2 ? EPOLL_CTL_MOD : EPOLL_CTL_DEL, fd, &e) < 0)
        return phpn_int(-io_err(errno, op == 1));
    return phpn_int(0);
}
PHPN_BUILTIN(__io_epoll_wait) {
    (void)self_; (void)argc;
    int epfd = (int)phpn_to_int(ARG(0)), max = (int)phpn_to_int(ARG(1)), ms = (int)phpn_to_int(ARG(2));
    if (max < 1) max = 1;
    struct epoll_event *evs = calloc((size_t)max, sizeof *evs);
    int n = epoll_wait(epfd, evs, max, ms);
    if (n < 0) { int e = errno; free(evs); return phpn_int(-io_err(e, false)); }
    Value out = phpn_arr((uint32_t)n);
    for (int i = 0; i < n; i++) {
        uint32_t x = evs[i].events;
        Value pair = phpn_arr(2);
        phpn_arr_push(pair.a, phpn_int(evs[i].data.fd));
        phpn_arr_push(pair.a, phpn_int((x & EPOLLIN ? 1 : 0) | (x & EPOLLOUT ? 2 : 0) | (x & EPOLLERR ? 4 : 0)
                                       | (x & EPOLLHUP ? 8 : 0) | (x & EPOLLRDHUP ? 16 : 0)));
        phpn_arr_push(out.a, pair);
    }
    free(evs);
    return out;
}
#else
PHPN_BUILTIN(__io_epoll) { (void)self_; (void)argc; (void)argv; return phpn_int(-11); }
PHPN_BUILTIN(__io_epoll_wait) { (void)self_; (void)argc; (void)argv; return phpn_int(-11); }
#endif
PHPN_BUILTIN(__io_poll) {
    (void)self_; (void)argc;
#ifdef __EMSCRIPTEN__
    (void)argv;
    return phpn_int(-11);
#else
    PArr *a = ARG(0).t == T_ARRAY ? ARG(0).a : NULL;
    size_t n = a ? a->count : 0, k = 0;
    struct pollfd *p = calloc(n ? n : 1, sizeof *p);
    if (a) FOREACH_RAW(a, e) {
        int64_t ev = phpn_to_int(phpn_deref(e->val));
        p[k].fd = (int)phpn_to_int(e->key);
        p[k].events = (short)((ev & 1 ? POLLIN : 0) | (ev & 2 ? POLLOUT : 0));
#ifdef POLLRDHUP
        if (ev & 16) p[k].events |= POLLRDHUP;
#endif
        k++;
    }
    int rc = poll(p, (nfds_t)k, (int)phpn_to_int(ARG(1)));
    if (rc < 0) { int e = SOCKERR(); free(p); return phpn_int(-io_err(e, false)); }
    Value out = phpn_arr(4);
    for (size_t i = 0; i < k; i++) {
        short x = p[i].revents;
        if (!x || (x & POLLNVAL)) continue;
        int64_t r = (x & POLLIN ? 1 : 0) | (x & POLLOUT ? 2 : 0) | (x & POLLERR ? 4 : 0) | (x & POLLHUP ? 8 : 0);
#ifdef POLLRDHUP
        if (x & POLLRDHUP) r |= 16;
#endif
        Value pair = phpn_arr(2);
        phpn_arr_push(pair.a, phpn_int(p[i].fd));
        phpn_arr_push(pair.a, phpn_int(r));
        phpn_arr_push(out.a, pair);
    }
    free(p);
    return out;
#endif
}

/* ===================== unix datagram sockets =====================
 * The broadcast hub of a multi-process server (lib/Broadcast.php): every worker binds a datagram socket in a shared
 * directory; a message for all workers is one sendto() per socket file — no central process, no connection state.
 *   __udg_bind(path)        -> socket resource (select-able, non-blocking) | false
 *   __udg_recv(socket)      -> the next datagram | false (none waiting)
 *   __udg_send(path, data)  -> 0, or the errno (ECONNREFUSED / ENOENT: nobody listens there any more)
 * Windows and WebAssembly: not available (bind returns false; a single process needs no hub). */
#if defined(_WIN32) || defined(__EMSCRIPTEN__)
PHPN_BUILTIN(__udg_bind) { (void)self_; (void)argc; (void)argv; set_err(EPROTONOSUPPORT, "unix sockets are not available"); return phpn_bool(false); }
PHPN_BUILTIN(__udg_recv) { (void)self_; (void)argc; (void)argv; return phpn_bool(false); }
PHPN_BUILTIN(__udg_send) { (void)self_; (void)argc; (void)argv; return phpn_int(EPROTONOSUPPORT); }
#else
#include <sys/un.h>
static bool udg_addr(Value path, struct sockaddr_un *a) {
    path = S(path);
    memset(a, 0, sizeof *a);
    a->sun_family = AF_UNIX;
    if (path.len == 0 || path.len >= sizeof a->sun_path) { set_err(ENAMETOOLONG, NULL); return false; }
    memcpy(a->sun_path, path.s->data, path.len);
    return true;
}

PHPN_BUILTIN(__udg_bind) {
    (void)self_; (void)argc;
    init_net();
    struct sockaddr_un a;
    if (!udg_addr(ARG(0), &a)) return phpn_bool(false);
    int fd = socket(AF_UNIX, SOCK_DGRAM | SOCK_CLOEXEC, 0);
    if (fd < 0) { set_err(errno, NULL); return phpn_bool(false); }
    unlink(a.sun_path); /* a stale file of an earlier process */
    if (bind(fd, (struct sockaddr *)&a, sizeof a) != 0) { set_err(errno, NULL); close(fd); return phpn_bool(false); }
    int sz = 4 << 20;
    setsockopt(fd, SOL_SOCKET, SO_RCVBUF, &sz, sizeof sz);
    set_nonblock(fd, true);
    return sock_res(fd, RES_SOCKET);
}

PHPN_BUILTIN(__udg_recv) {
    (void)self_; (void)argc;
    PRes *r = sock_arg(ARG(0), "__udg_recv");
    static char *buf = NULL;
    const size_t cap = 1 << 20;
    if (!buf) buf = malloc(cap);
    ssize_t n;
    do n = recv(r->fd, buf, cap, MSG_DONTWAIT); while (n < 0 && errno == EINTR);
    if (n < 0) return phpn_bool(false);
    return phpn_str(buf, (size_t)n);
}

PHPN_BUILTIN(__udg_send) {
    (void)self_; (void)argc;
    init_net();
    static int fd = -1;
    if (fd < 0) {
        fd = socket(AF_UNIX, SOCK_DGRAM | SOCK_CLOEXEC, 0);
        if (fd < 0) return phpn_int(errno);
        int sz = 4 << 20;
        setsockopt(fd, SOL_SOCKET, SO_SNDBUF, &sz, sizeof sz);
        struct timeval tv = { 0, 500000 }; /* a receiver whose queue is full: wait at most 0.5 s */
        setsockopt(fd, SOL_SOCKET, SO_SNDTIMEO, &tv, sizeof tv);
    }
    struct sockaddr_un a;
    if (!udg_addr(ARG(0), &a)) return phpn_int(ENAMETOOLONG);
    Value d = S(ARG(1));
    ssize_t n;
    do n = sendto(fd, d.s->data, d.len, 0, (struct sockaddr *)&a, sizeof a); while (n < 0 && errno == EINTR);
    return phpn_int(n < 0 ? errno : 0);
}
#endif

/* stream_socket_pair(domain, type, protocol): two connected sockets as streams ("generic_socket", mode r+).
   Windows has no socketpair(): a stream pair is a loopback TCP connection. The web target has no sockets. */
static Value pair_stream(int fd) {
    Value s = phpn_res_new(NULL, false);
    s.r->kind = RES_SOCKET;
    s.r->fd = fd;
    s.r->pflags |= 0x80; /* a stream_socket_pair() stream */
    snprintf(s.r->mode, sizeof s.r->mode, "r+");
#ifdef _WIN32
    s.r->fp = _fdopen(_open_osfhandle((intptr_t)fd, _O_RDONLY | _O_BINARY), "rb");
    s.r->wfp = _fdopen(_open_osfhandle((intptr_t)fd, _O_WRONLY | _O_BINARY), "wb");
    if (s.r->fp) setvbuf(s.r->fp, NULL, _IONBF, 0);
#else
    s.r->fp = fdopen(fd, "r");
    s.r->wfp = fdopen(dup(fd), "w");
#endif
    if (s.r->wfp) setvbuf(s.r->wfp, NULL, _IONBF, 0);
    return s;
}
static void report(int level, Value msg, int loc);
static Value pair_fail(int e, const char *msg) {
    char m[300];
    snprintf(m, sizeof m, "stream_socket_pair(): Failed to create sockets: [%d]: %s", e, msg ? msg : strerror(e));
    report(2, phpn_str_cstr(m), phpn_line);
    return phpn_bool(false);
}
PHPN_BUILTIN(stream_socket_pair) {
    (void)self_; (void)argc;
    int domain = (int)phpn_to_int(ARG(0)), type = (int)phpn_to_int(ARG(1)), proto = (int)phpn_to_int(ARG(2));
    phpn_default_ctx(); /* PHP's stream_socket_pair() takes the default context's id first */
#if defined(__EMSCRIPTEN__)
    (void)domain; (void)type; (void)proto;
    return pair_fail(38, "Sockets are not supported on the web target");
#elif defined(_WIN32)
    init_net();
    if (domain != 1 && domain != 2) return pair_fail(10047, "An address incompatible with the requested protocol was used.");
    if (type != 1) return pair_fail(10044, "The support for the specified socket type does not exist in this address family.");
    (void)proto;
    SOCKET l = socket(AF_INET, SOCK_STREAM, IPPROTO_TCP), a = INVALID_SOCKET, b = INVALID_SOCKET;
    struct sockaddr_in ad;
    int len = sizeof ad;
    memset(&ad, 0, sizeof ad);
    ad.sin_family = AF_INET;
    ad.sin_addr.s_addr = htonl(INADDR_LOOPBACK);
    if (l == INVALID_SOCKET || bind(l, (struct sockaddr *)&ad, sizeof ad) != 0 || listen(l, 1) != 0
        || getsockname(l, (struct sockaddr *)&ad, &len) != 0
        || (a = socket(AF_INET, SOCK_STREAM, IPPROTO_TCP)) == INVALID_SOCKET
        || connect(a, (struct sockaddr *)&ad, sizeof ad) != 0 || (b = accept(l, NULL, NULL)) == INVALID_SOCKET) {
        int e = WSAGetLastError();
        if (l != INVALID_SOCKET) closesocket(l);
        if (a != INVALID_SOCKET) closesocket(a);
        return pair_fail(e, "Unable to create a loopback connection");
    }
    closesocket(l);
    Value r = phpn_arr(2);
    phpn_arr_push(r.a, pair_stream((int)a));
    phpn_arr_push(r.a, pair_stream((int)b));
    return r;
#else
    int fds[2];
    if (socketpair(domain, type, proto, fds) != 0) return pair_fail(errno, NULL);
    Value r = phpn_arr(2);
    for (int i = 0; i < 2; i++) {
        Value st = pair_stream(fds[i]);
        if (type != SOCK_STREAM) st.r->pflags |= 0x40; /* datagrams: one per read */
        phpn_arr_push(r.a, st);
    }
    return r;
#endif
}

/* fread() on a socket: waits for at least 1 byte, then takes only what is available (PHP behavior) */
size_t phpn_sock_read(PRes *r, char *buf, size_t n) {
#ifndef _WIN32
    if (r->pflags & 0x40) { ssize_t k; do k = recv(r->fd, buf, n, 0); while (k < 0 && errno == EINTR); return k < 0 ? 0 : (size_t)k; }
#endif
    int c = fgetc(r->fp);
    if (c == EOF) return 0;
    buf[0] = (char)c;
    if (n == 1) return 1;
#ifdef _WIN32
    u_long avail = 0;
    ioctlsocket(r->fd, FIONREAD, &avail);
    size_t want = n - 1 < avail ? n - 1 : avail;
    size_t got = want ? fread(buf + 1, 1, want, r->fp) : 0;
#else
    int fl = fcntl(r->fd, F_GETFL);
    fcntl(r->fd, F_SETFL, fl | O_NONBLOCK);
    size_t got = fread(buf + 1, 1, n - 1, r->fp);
    clearerr(r->fp);
    fcntl(r->fd, F_SETFL, fl);
#endif
    return got + 1;
}

/* ===================== trigger_error ===================== */
static void report(int level, Value msg, int loc) {
    msg = S(msg);
    int r = phpn_error_dispatch(level, msg.s->data, msg.len, loc); /* set_error_handler(), @, error_reporting() */
    if (r == 2) return;
    if (r == 1) { if (level == 256) phpn_exit(phpn_int(255)); return; }
    if (level == 256) { /* E_USER_ERROR: with the stack trace (fatal_error_backtraces) */
        phpn_print_fatal(level, msg.s->data, msg.len, loc);
        phpn_gc_mark_destructed(); /* a fatal error: no destructor runs after it (PHP's php_error_cb()) */
        phpn_exit(phpn_int(255));
    }
    const char *kind = (level == 1024 || level == 8) ? "Notice" : (level == 16384 || level == 8192) ? "Deprecated" : "Warning";
    phpn_print_error_loc(kind, msg.s->data, msg.len, loc);
}

PHPN_BUILTIN(trigger_error) {
    (void)self_;
    int level = HAS(1) ? (int)phpn_to_int(ARG(1)) : 1024;
    if (level != 256 && level != 512 && level != 1024 && level != 16384)
        phpn_throwf(&cls_ValueError, "trigger_error(): Argument #2 ($error_level) must be one of E_USER_ERROR, E_USER_WARNING, E_USER_NOTICE, or E_USER_DEPRECATED");
    if (level == 256)
        phpn_error(8192, "Passing E_USER_ERROR to trigger_error() is deprecated since 8.4, throw an exception or call exit with a string message instead");
    report(level, ARG(0), phpn_line);
    return phpn_bool(true);
}
PHPN_BUILTIN(user_error) { return phpn_b_trigger_error(self_, argc, argv); }

/* for library functions: warning with the caller's line (like PHP internal functions) */
PHPN_BUILTIN(__warn_caller) {
    (void)self_; (void)argc;
    report(2, ARG(0), phpn_depth > 0 ? phpn_frames[phpn_depth - 1].line : phpn_line); /* E_WARNING, like internal functions */
    return PHPN_NULL;
}

PHPN_BUILTIN(__notice_caller) {
    (void)self_; (void)argc;
    report(8, ARG(0), phpn_depth > 0 ? phpn_frames[phpn_depth - 1].line : phpn_line);
    return PHPN_NULL;
}

/* user-space streams (lib/stream_wrapper.php): a diagnostic at the line of the file function the program called */
int phpn_ustream_line;
PHPN_BUILTIN(__ustream_warn) {
    (void)self_; (void)argc;
    report((int)phpn_to_int(ARG(0)), ARG(1), phpn_ustream_line);
    return PHPN_NULL;
}

PHPN_BUILTIN(__deprecated_caller) {
    (void)self_; (void)argc;
    report(8192, ARG(0), phpn_depth > 0 ? phpn_frames[phpn_depth - 1].line : phpn_line); /* E_DEPRECATED */
    return PHPN_NULL;
}

PHPN_BUILTIN(is_resource) { (void)self_; (void)argc; return phpn_bool(ARG(0).t == T_RESOURCE && !ARG(0).r->closed); }
PHPN_BUILTIN(get_resource_type) {
    (void)self_; (void)argc;
    if (ARG(0).t != T_RESOURCE) phpn_throwf(&cls_TypeError, "get_resource_type(): Argument #1 ($resource) must be of type resource, %s given", phpn_value_name(ARG(0)));
    return phpn_str_cstr(phpn_res_type(ARG(0).r));
}
PHPN_BUILTIN(get_resource_id) {
    (void)self_; (void)argc;
    if (ARG(0).t != T_RESOURCE) phpn_throwf(&cls_TypeError, "get_resource_id(): Argument #1 ($resource) must be of type resource, %s given", phpn_value_name(ARG(0)));
    return phpn_int(ARG(0).r->id);
}
PHPN_BUILTIN(getmypid) { (void)self_; (void)argc; (void)argv; return phpn_int((int64_t)getpid()); }

/* ctype_*: strings; any other type gives PHP's deprecation, an int -128..255 is tested as a character
 * (ext/ctype/ctype.c), other ints give allow_digits / allow_minus */
#include <ctype.h>
static Value ctype_fallback(const char *fn, Value v, int (*test)(int), bool allow_digits, bool allow_minus) {
    char m[200];
    snprintf(m, sizeof m, "%s(): Argument of type %s will be interpreted as string in the future", fn, phpn_type_name(v));
    phpn_error(8192, m);
    if (v.t != T_INT) return phpn_bool(false);
    if (v.i >= 0 && v.i <= 255) return phpn_bool(test((int)v.i) != 0);
    if (v.i >= -128 && v.i < 0) return phpn_bool(test((int)v.i + 256) != 0);
    return phpn_bool(v.i >= 0 ? allow_digits : allow_minus);
}
/* in a multibyte locale a byte >= 0x80 is no character on its own (glibc answers so; macOS would test it
 * as the Latin-1 code point) */
#define CTYPE_FN(name, test, dig, minus)                                                  \
    static int name##_t(int c) { return (c >= 0x80 && MB_CUR_MAX > 1) ? 0 : test(c); }    \
    PHPN_BUILTIN(name) {                                                                  \
        (void)self_; (void)argc;                                                          \
        Value v = phpn_deref(argv[0]);                                                    \
        if (v.t != T_STRING) return ctype_fallback(#name, v, name##_t, dig, minus);       \
        if (v.len == 0) return phpn_bool(false);                                          \
        for (size_t i = 0; i < v.len; i++)                                                \
            if (!name##_t((unsigned char)v.s->data[i])) return phpn_bool(false);          \
        return phpn_bool(true);                                                           \
    }
CTYPE_FN(ctype_digit, isdigit, 1, 0)
CTYPE_FN(ctype_alpha, isalpha, 0, 0)
CTYPE_FN(ctype_alnum, isalnum, 1, 0)
CTYPE_FN(ctype_space, isspace, 0, 0)
CTYPE_FN(ctype_upper, isupper, 0, 0)
CTYPE_FN(ctype_lower, islower, 0, 0)
CTYPE_FN(ctype_xdigit, isxdigit, 1, 0)
CTYPE_FN(ctype_punct, ispunct, 0, 0)
CTYPE_FN(ctype_cntrl, iscntrl, 0, 0)
CTYPE_FN(ctype_print, isprint, 1, 1)
CTYPE_FN(ctype_graph, isgraph, 1, 1)

/* ===================== system information (ext/standard) ===================== */
#ifndef _WIN32
#include <pwd.h>
#include <sys/resource.h>
#endif
#include <time.h>

PHPN_BUILTIN(gettimeofday) {
    (void)self_;
    struct timespec ts;
    clock_gettime(CLOCK_REALTIME, &ts);
    if (HAS(0) && phpn_truthy(ARG(0))) return phpn_float((double)ts.tv_sec + (double)(ts.tv_nsec / 1000) / 1e6);
    time_t now = ts.tv_sec;
    struct tm lt;
#ifdef _WIN32
    localtime_s(&lt, &now);
    long off = 0;
#else
    localtime_r(&now, &lt);
    long off = -(long)lt.tm_gmtoff / 60;
#endif
    Value r = phpn_arr(4);
    phpn_arr_set(r.a, phpn_str_cstr("sec"), phpn_int((int64_t)ts.tv_sec));
    phpn_arr_set(r.a, phpn_str_cstr("usec"), phpn_int((int64_t)(ts.tv_nsec / 1000)));
    phpn_arr_set(r.a, phpn_str_cstr("minuteswest"), phpn_int(off));
    phpn_arr_set(r.a, phpn_str_cstr("dsttime"), phpn_int(lt.tm_isdst > 0));
    return r;
}

PHPN_BUILTIN(getrusage) {
    (void)self_;
    Value r = phpn_arr(17);
#ifdef _WIN32
    (void)argc; (void)argv;
    phpn_arr_set(r.a, phpn_str_cstr("ru_utime.tv_usec"), phpn_int(0));
    phpn_arr_set(r.a, phpn_str_cstr("ru_utime.tv_sec"), phpn_int(0));
    phpn_arr_set(r.a, phpn_str_cstr("ru_stime.tv_usec"), phpn_int(0));
    phpn_arr_set(r.a, phpn_str_cstr("ru_stime.tv_sec"), phpn_int(0));
#else
    struct rusage u;
    if (getrusage(HAS(0) && phpn_to_int(ARG(0)) == 1 ? RUSAGE_CHILDREN : RUSAGE_SELF, &u) != 0) return phpn_bool(false);
#define RU(k, v) phpn_arr_set(r.a, phpn_str_cstr(k), phpn_int((int64_t)(v)))
    RU("ru_oublock", u.ru_oublock); RU("ru_inblock", u.ru_inblock); RU("ru_msgsnd", u.ru_msgsnd); RU("ru_msgrcv", u.ru_msgrcv);
    RU("ru_maxrss", u.ru_maxrss); RU("ru_ixrss", u.ru_ixrss); RU("ru_idrss", u.ru_idrss); RU("ru_minflt", u.ru_minflt);
    RU("ru_majflt", u.ru_majflt); RU("ru_nsignals", u.ru_nsignals); RU("ru_nvcsw", u.ru_nvcsw); RU("ru_nivcsw", u.ru_nivcsw);
    RU("ru_nswap", u.ru_nswap); RU("ru_utime.tv_usec", u.ru_utime.tv_usec); RU("ru_utime.tv_sec", u.ru_utime.tv_sec);
    RU("ru_stime.tv_usec", u.ru_stime.tv_usec); RU("ru_stime.tv_sec", u.ru_stime.tv_sec);
#undef RU
#endif
    return r;
}

/* getmyuid(), getmygid(), getmyinode(), getlastmod(), get_current_user(): of the main script's file */
static bool script_stat(struct stat *st) { return stat(phpn_files[0], st) == 0; }
PHPN_BUILTIN(getmyuid) { (void)self_; (void)argc; (void)argv; struct stat st; return script_stat(&st) ? phpn_int((int64_t)st.st_uid) : phpn_bool(false); }
PHPN_BUILTIN(getmygid) { (void)self_; (void)argc; (void)argv; struct stat st; return script_stat(&st) ? phpn_int((int64_t)st.st_gid) : phpn_bool(false); }
PHPN_BUILTIN(getmyinode) { (void)self_; (void)argc; (void)argv; struct stat st; return script_stat(&st) ? phpn_int((int64_t)st.st_ino) : phpn_bool(false); }
PHPN_BUILTIN(getlastmod) { (void)self_; (void)argc; (void)argv; struct stat st; return script_stat(&st) ? phpn_int((int64_t)st.st_mtime) : phpn_bool(false); }
PHPN_BUILTIN(get_current_user) {
    (void)self_; (void)argc; (void)argv;
#ifdef _WIN32
    const char *u = getenv("USERNAME");
    return phpn_str_cstr(u ? u : "");
#else
    struct stat st;
    if (!script_stat(&st)) return phpn_str("", 0);
    struct passwd *pw = getpwuid(st.st_uid);
    return pw ? phpn_str_cstr(pw->pw_name) : phpn_str("", 0);
#endif
}

PHPN_BUILTIN(sys_getloadavg) {
    (void)self_; (void)argc; (void)argv;
#if defined(_WIN32) || defined(__EMSCRIPTEN__) || defined(__ANDROID__)
    return phpn_bool(false);
#else
    double l[3];
    if (getloadavg(l, 3) != 3) return phpn_bool(false);
    Value r = phpn_arr(3);
    for (int i = 0; i < 3; i++) phpn_arr_push(r.a, phpn_float(l[i]));
    return r;
#endif
}

PHPN_BUILTIN(time_nanosleep) {
    (void)self_; (void)argc;
    int64_t s = phpn_to_int(ARG(0)), ns = phpn_to_int(ARG(1));
    if (s < 0) phpn_throwf(&cls_ValueError, "time_nanosleep(): Argument #1 ($seconds) must be greater than or equal to 0");
    if (ns < 0) phpn_throwf(&cls_ValueError, "time_nanosleep(): Argument #2 ($nanoseconds) must be greater than or equal to 0");
    struct timespec t = {(time_t)s, (long)ns}, rem = {0, 0};
    if (nanosleep(&t, &rem) == 0) return phpn_bool(true);
    if (errno == EINTR) {
        Value r = phpn_arr(2);
        phpn_arr_set(r.a, phpn_str_cstr("seconds"), phpn_int((int64_t)rem.tv_sec));
        phpn_arr_set(r.a, phpn_str_cstr("nanoseconds"), phpn_int((int64_t)rem.tv_nsec));
        return r;
    }
    if (errno == EINVAL) phpn_throwf(&cls_ValueError, "time_nanosleep(): Argument #2 ($nanoseconds) must be less than or equal to 999 999 999");
    return phpn_bool(false);
}
PHPN_BUILTIN(time_sleep_until) {
    (void)self_; (void)argc;
    double until = phpn_to_float(ARG(0));
    struct timespec now;
    clock_gettime(CLOCK_REALTIME, &now);
    double d = until - ((double)now.tv_sec + (double)now.tv_nsec / 1e9);
    if (d < 0) { phpn_warn("time_sleep_until(): Argument #1 ($timestamp) must be greater than or equal to the current time"); return phpn_bool(false); }
    struct timespec t = {(time_t)d, (long)((d - (double)(time_t)d) * 1e9)};
    while (nanosleep(&t, &t) != 0 && errno == EINTR) {}
    return phpn_bool(true);
}

/* inet_pton(), inet_ntop(), ip2long(), long2ip() */
PHPN_BUILTIN(inet_pton) {
    (void)self_; (void)argc;
    Value s = S(phpn_deref(ARG(0)));
    char *ip = phpn_alloc_atomic(s.len + 1);
    memcpy(ip, s.s->data, s.len);
    ip[s.len] = 0;
    unsigned char buf[16];
    if (strchr(ip, ':')) {
        if (inet_pton(AF_INET6, ip, buf) == 1) return phpn_str((const char *)buf, 16);
    } else if (strchr(ip, '.') && inet_pton(AF_INET, ip, buf) == 1) return phpn_str((const char *)buf, 4);
    return phpn_bool(false);
}
PHPN_BUILTIN(inet_ntop) {
    (void)self_; (void)argc;
    Value s = S(phpn_deref(ARG(0)));
    char out[64];
    if (s.len == 4 && inet_ntop(AF_INET, s.s->data, out, sizeof out)) return phpn_str_cstr(out);
    if (s.len == 16 && inet_ntop(AF_INET6, s.s->data, out, sizeof out)) return phpn_str_cstr(out);
    return phpn_bool(false);
}
PHPN_BUILTIN(ip2long) {
    (void)self_; (void)argc;
    Value s = S(phpn_deref(ARG(0)));
    if (s.len == 0 || memchr(s.s->data, 0, s.len)) return phpn_bool(false);
    char *ip = phpn_alloc_atomic(s.len + 1);
    memcpy(ip, s.s->data, s.len);
    ip[s.len] = 0;
    struct in_addr a;
    if (inet_pton(AF_INET, ip, &a) != 1) return phpn_bool(false);
    return phpn_int((int64_t)ntohl(a.s_addr));
}
PHPN_BUILTIN(long2ip) {
    (void)self_; (void)argc;
    uint32_t ip = (uint32_t)phpn_to_int(ARG(0));
    char out[16];
    snprintf(out, sizeof out, "%u.%u.%u.%u", ip >> 24, (ip >> 16) & 255, (ip >> 8) & 255, ip & 255);
    return phpn_str_cstr(out);
}
PHPN_BUILTIN(strcoll) {
    (void)self_; (void)argc;
    Value a = S(phpn_deref(ARG(0))), b = S(phpn_deref(ARG(1)));
    char *x = phpn_alloc_atomic(a.len + 1), *y = phpn_alloc_atomic(b.len + 1);
    memcpy(x, a.s->data, a.len); x[a.len] = 0;
    memcpy(y, b.s->data, b.len); y[b.len] = 0;
    return phpn_int(strcoll(x, y));
}
