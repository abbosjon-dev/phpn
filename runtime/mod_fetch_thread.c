/* phpn module: async http() requests on the socket/mbedTLS transports (Android, Windows, iOS; native with
 * PHPN_TLS=mbedtls) — lib/fetch_sock.php, lib/fetch_tls.php.
 *
 * Every request runs on its own worker thread: connect (with a timeout), send the prepared HTTP/1.0 request, read
 * until the server closes the connection. The thread works only with plain C buffers (malloc), never with phpn
 * values or the GC; the event loop picks the result up with __fetch_thread_poll().
 *
 * __fetch_thread_start(host, port, https, request bytes, timeout) -> id
 * __fetch_thread_poll(id) -> null (in flight) | [true, raw response] | [false, error message]  (the job is then freed)
 * __fetch_thread_cancel(id) — the result is dropped; the thread stops at its next wait (or at the timeout)
 *
 * https:// goes through phpn_fetch_tls_hook, set by mod_tls.c when the TLS module is linked. */
#include "phpn.h"

#include <errno.h>
#include <pthread.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <time.h>
#ifdef _WIN32
#include <winsock2.h>
#include <ws2tcpip.h>
#define poll(p, n, t) WSAPoll((p), (ULONG)(n), (t))
#define CLOSESOCK(fd) closesocket(fd)
#define SOCKERR() WSAGetLastError()
#define IN_PROGRESS(e) ((e) == WSAEWOULDBLOCK || (e) == WSAEINPROGRESS)
#else
#include <fcntl.h>
#include <netdb.h>
#include <poll.h>
#include <signal.h>
#include <sys/socket.h>
#include <unistd.h>
#define CLOSESOCK(fd) close(fd)
#define SOCKERR() errno
#define IN_PROGRESS(e) ((e) == EINPROGRESS)
#endif

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

typedef struct FetchJob {
    char host[256];
    int port, https;
    char *req;
    size_t req_len;
    double deadline;
    volatile int cancelled; /* set by the loop: stop and free yourself */
    int finished;           /* set by the thread (under mu) */
    int ok;
    char *out;
    size_t out_len, out_cap;
    char err[256];
} FetchJob;

/* wait for the socket (readable or, with wr, writable): 0 — ready, -1 — timeout or cancelled */
typedef int (*FetchWait)(FetchJob *job, int fd, int wr);
/* the HTTPS exchange on a connected socket (mod_tls.c); returns 0 or -1 with job->err set */
int (*phpn_fetch_tls_hook)(FetchJob *job, int fd, FetchWait wait) = NULL;
/* called on the main thread before the first https:// job (loads the CA list) */
void (*phpn_fetch_tls_init)(void) = NULL;

static pthread_mutex_t mu = PTHREAD_MUTEX_INITIALIZER;
static FetchJob **jobs;
static size_t n_jobs;

static double now_s(void) {
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (double)ts.tv_sec + ts.tv_nsec / 1e9;
}

/* exported for mod_tls.c: append received bytes to the job's output */
void phpn_fetch_job_append(FetchJob *j, const char *p, size_t n) {
    if (j->out_len + n > j->out_cap) {
        j->out_cap = (j->out_len + n) * 2 + 4096;
        j->out = realloc(j->out, j->out_cap);
    }
    memcpy(j->out + j->out_len, p, n);
    j->out_len += n;
}

/* exported for mod_tls.c (FetchJob is opaque there) */
const char *phpn_fetch_job_host(FetchJob *j) { return j->host; }
void phpn_fetch_job_error(FetchJob *j, const char *msg) { snprintf(j->err, sizeof j->err, "%s", msg); }
void phpn_fetch_job_request(FetchJob *j, const char **req, size_t *len) { *req = j->req; *len = j->req_len; }

static int job_wait(FetchJob *j, int fd, int wr) {
    for (;;) {
        if (j->cancelled) { snprintf(j->err, sizeof j->err, "cancelled"); return -1; }
        double left = j->deadline - now_s();
        if (left <= 0) { snprintf(j->err, sizeof j->err, "timed out"); return -1; }
        struct pollfd p = {.fd = fd, .events = (short)(wr ? POLLOUT : POLLIN)};
        int ms = left > 0.1 ? 100 : (int)(left * 1000) + 1; /* wake up regularly to notice a cancel */
        int r = poll(&p, 1, ms);
        if (r > 0) return 0;
        if (r < 0 && SOCKERR() != EINTR) { snprintf(j->err, sizeof j->err, "poll failed"); return -1; }
    }
}

static void set_nonblock(int fd) {
#ifdef _WIN32
    u_long v = 1;
    ioctlsocket(fd, FIONBIO, &v);
#else
    fcntl(fd, F_SETFL, fcntl(fd, F_GETFL) | O_NONBLOCK);
#endif
}

/* connect with the job's deadline: the socket stays non-blocking; -1 with j->err on failure */
static int job_connect(FetchJob *j) {
    char port[16];
    snprintf(port, sizeof port, "%d", j->port);
    struct addrinfo hints, *res = NULL, *ai;
    memset(&hints, 0, sizeof hints);
    hints.ai_family = AF_UNSPEC;
    hints.ai_socktype = SOCK_STREAM;
    int rc = getaddrinfo(j->host, port, &hints, &res);
    if (rc != 0 || !res) {
        snprintf(j->err, sizeof j->err, "Cannot connect: %s:%d (host not found)", j->host, j->port);
        return -1;
    }
    int fd = -1;
    const char *why = "connection refused";
    for (ai = res; ai; ai = ai->ai_next) {
        fd = (int)socket(ai->ai_family, ai->ai_socktype, ai->ai_protocol);
        if (fd < 0) continue;
        set_nonblock(fd);
        if (connect(fd, ai->ai_addr, (int)ai->ai_addrlen) == 0) break;
        if (IN_PROGRESS(SOCKERR())) {
            if (job_wait(j, fd, 1) == 0) {
                int e = 0;
                socklen_t el = sizeof e;
                getsockopt(fd, SOL_SOCKET, SO_ERROR, (char *)&e, &el);
                if (e == 0) break;
                why = strerror(e);
            } else {
                why = j->err[0] ? j->err : "timed out";
                if (j->cancelled || j->deadline <= now_s()) { CLOSESOCK(fd); fd = -1; break; }
            }
        }
        CLOSESOCK(fd);
        fd = -1;
    }
    freeaddrinfo(res);
    if (fd < 0) {
        char w[200];
        snprintf(w, sizeof w, "%s", why);
        snprintf(j->err, sizeof j->err, "Cannot connect: %s:%d (%s)", j->host, j->port, w);
        return -1;
    }
    j->err[0] = 0;
    return fd;
}

/* plain http:// — send everything, read until EOF */
static int job_plain(FetchJob *j, int fd) {
    size_t off = 0;
    while (off < j->req_len) {
        int n = (int)send(fd, j->req + off, (int)(j->req_len - off), 0);
        if (n > 0) { off += (size_t)n; continue; }
        int e = SOCKERR();
#ifdef _WIN32
        if (n < 0 && e == WSAEWOULDBLOCK) { if (job_wait(j, fd, 1)) return -1; continue; }
#else
        if (n < 0 && (e == EAGAIN || e == EWOULDBLOCK || e == EINTR)) { if (job_wait(j, fd, 1)) return -1; continue; }
#endif
        snprintf(j->err, sizeof j->err, "write failed");
        return -1;
    }
    char buf[65536];
    for (;;) {
        int n = (int)recv(fd, buf, sizeof buf, 0);
        if (n > 0) { phpn_fetch_job_append(j, buf, (size_t)n); continue; }
        if (n == 0) return 0;
        int e = SOCKERR();
#ifdef _WIN32
        if (e == WSAEWOULDBLOCK) { if (job_wait(j, fd, 0)) return -1; continue; }
#else
        if (e == EAGAIN || e == EWOULDBLOCK || e == EINTR) { if (job_wait(j, fd, 0)) return -1; continue; }
#endif
        snprintf(j->err, sizeof j->err, "connection reset");
        return -1;
    }
}

static void job_free(FetchJob *j) {
    free(j->req);
    free(j->out);
    free(j);
}

static void *job_run(void *arg) {
    FetchJob *j = arg;
    int ok = -1;
    int fd = job_connect(j);
    if (fd >= 0) {
        if (!j->https) ok = job_plain(j, fd);
        else if (phpn_fetch_tls_hook) ok = phpn_fetch_tls_hook(j, fd, job_wait);
        else snprintf(j->err, sizeof j->err, "HTTPS is not supported on this platform yet");
        CLOSESOCK(fd);
    }
    pthread_mutex_lock(&mu);
    j->ok = ok == 0;
    j->finished = 1;
    int drop = j->cancelled;
    pthread_mutex_unlock(&mu);
    if (drop) job_free(j);
    return NULL;
}

PHPN_BUILTIN(__fetch_thread_start) {
    (void)self_; (void)argc;
    static int inited = 0;
    if (!inited) {
        inited = 1;
#ifdef _WIN32
        WSADATA wd;
        WSAStartup(MAKEWORD(2, 2), &wd);
#else
        signal(SIGPIPE, SIG_IGN);
#endif
    }
    FetchJob *j = calloc(1, sizeof *j);
    Value h = S(ARG(0)), r = S(ARG(3));
    snprintf(j->host, sizeof j->host, "%.*s", (int)h.len, h.s->data);
    j->port = (int)phpn_to_int(ARG(1));
    j->https = phpn_truthy(ARG(2));
    j->req = malloc(r.len ? r.len : 1);
    memcpy(j->req, r.s->data, r.len);
    j->req_len = r.len;
    double tmo = phpn_to_float(ARG(4));
    j->deadline = now_s() + (tmo > 0 ? tmo : 30);
    if (j->https && phpn_fetch_tls_init) phpn_fetch_tls_init();
    pthread_mutex_lock(&mu);
    size_t slot = n_jobs;
    for (size_t i = 0; i < n_jobs; i++) if (!jobs[i]) { slot = i; break; }
    if (slot == n_jobs) { jobs = realloc(jobs, (n_jobs + 1) * sizeof *jobs); n_jobs++; }
    jobs[slot] = j;
    pthread_mutex_unlock(&mu);
    pthread_attr_t attr;
    pthread_attr_init(&attr);
    pthread_attr_setdetachstate(&attr, PTHREAD_CREATE_DETACHED);
    pthread_attr_setstacksize(&attr, 512 << 10);
    pthread_t t;
    if (pthread_create(&t, &attr, job_run, j) != 0) {
        snprintf(j->err, sizeof j->err, "cannot start a thread");
        j->finished = 1;
    }
    pthread_attr_destroy(&attr);
    return phpn_int((int64_t)slot + 1);
}

PHPN_BUILTIN(__fetch_thread_poll) {
    (void)self_; (void)argc;
    int64_t id = phpn_to_int(ARG(0));
    pthread_mutex_lock(&mu);
    FetchJob *j = id >= 1 && (size_t)id <= n_jobs ? jobs[id - 1] : NULL;
    if (j && !j->finished) j = (FetchJob *)1; /* still running */
    else if (j) jobs[id - 1] = NULL;
    pthread_mutex_unlock(&mu);
    if (j == (FetchJob *)1) return PHPN_NULL;
    PArr *r = phpn_arr_new(2);
    if (!j) {
        phpn_arr_push(r, phpn_bool(false));
        phpn_arr_push(r, phpn_str_cstr("request not found"));
        return phpn_arr_value(r);
    }
    phpn_arr_push(r, phpn_bool(j->ok));
    phpn_arr_push(r, j->ok ? phpn_str(j->out ? j->out : "", j->out_len) : phpn_str_cstr(j->err[0] ? j->err : "Network error"));
    job_free(j);
    return phpn_arr_value(r);
}

PHPN_BUILTIN(__fetch_thread_cancel) {
    (void)self_; (void)argc;
    int64_t id = phpn_to_int(ARG(0));
    FetchJob *done = NULL;
    pthread_mutex_lock(&mu);
    FetchJob *j = id >= 1 && (size_t)id <= n_jobs ? jobs[id - 1] : NULL;
    if (j) {
        jobs[id - 1] = NULL;
        if (j->finished) done = j;
        else j->cancelled = 1; /* the thread frees it */
    }
    pthread_mutex_unlock(&mu);
    if (done) job_free(done);
    return PHPN_NULL;
}
