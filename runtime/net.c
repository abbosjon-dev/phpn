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

PHPN_BUILTIN(stream_set_timeout) {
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

PHPN_BUILTIN(stream_set_blocking) {
    (void)self_; (void)argc;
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

/* fread() on a socket: waits for at least 1 byte, then takes only what is available (PHP behavior) */
size_t phpn_sock_read(PRes *r, char *buf, size_t n) {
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
    const char *kind = level == 256 ? "Fatal error" : level == 1024 ? "Notice" : level == 16384 ? "Deprecated" : "Warning";
    phpn_print_error_loc(kind, msg.s->data, msg.len, loc);
    if (level == 256) phpn_exit(phpn_int(255));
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

PHPN_BUILTIN(is_resource) { (void)self_; (void)argc; return phpn_bool(ARG(0).t == T_RESOURCE && !ARG(0).r->closed); }
PHPN_BUILTIN(get_resource_type) {
    (void)self_; (void)argc;
    if (ARG(0).t != T_RESOURCE) phpn_throwf(&cls_TypeError, "get_resource_type(): Argument #1 ($resource) must be of type resource, %s given", phpn_value_name(ARG(0)));
    return phpn_str_cstr(ARG(0).r->closed ? "Unknown" : ARG(0).r->kind == RES_FILTER ? "stream filter" : "stream");
}
PHPN_BUILTIN(get_resource_id) {
    (void)self_; (void)argc;
    if (ARG(0).t != T_RESOURCE) phpn_throwf(&cls_TypeError, "get_resource_id(): Argument #1 ($resource) must be of type resource, %s given", phpn_value_name(ARG(0)));
    return phpn_int(ARG(0).r->id);
}
PHPN_BUILTIN(getmypid) { (void)self_; (void)argc; (void)argv; return phpn_int((int64_t)getpid()); }

/* ctype_*: strings only (int arguments are deprecated in PHP 8.1+; false here) */
#include <ctype.h>
#define CTYPE_FN(name, test)                                                              \
    PHPN_BUILTIN(name) {                                                                  \
        (void)self_; (void)argc;                                                          \
        Value v = phpn_deref(argv[0]);                                                    \
        if (v.t != T_STRING || v.len == 0) return phpn_bool(false);                       \
        for (size_t i = 0; i < v.len; i++)                                                \
            if (!test((unsigned char)v.s->data[i])) return phpn_bool(false);              \
        return phpn_bool(true);                                                           \
    }
CTYPE_FN(ctype_digit, isdigit)
CTYPE_FN(ctype_alpha, isalpha)
CTYPE_FN(ctype_alnum, isalnum)
CTYPE_FN(ctype_space, isspace)
CTYPE_FN(ctype_upper, isupper)
CTYPE_FN(ctype_lower, islower)
CTYPE_FN(ctype_xdigit, isxdigit)
CTYPE_FN(ctype_punct, ispunct)
CTYPE_FN(ctype_cntrl, iscntrl)
CTYPE_FN(ctype_print, isprint)
CTYPE_FN(ctype_graph, isgraph)
