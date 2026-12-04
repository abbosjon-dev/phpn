/* phpn dev --target android: a minimal HTTP/1.0 client for the dev loader (dev_loader.c).
 * Plain POSIX sockets, so it also builds on Linux (tests/android_dev) and as a static Android binary (qemu). */
#ifndef PHPN_DEV_HTTP_H
#define PHPN_DEV_HTTP_H

#include <errno.h>
#include <fcntl.h>
#include <netdb.h>
#include <poll.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/socket.h>
#include <sys/time.h>
#include <unistd.h>

/* TCP connection to host:port (numeric address or name), connect timeout in ms; -1 on failure */
static int phpn_dev_connect(const char *host, int port, int timeout_ms) {
    char ps[16];
    snprintf(ps, sizeof ps, "%d", port);
    struct addrinfo hints, *res = NULL;
    memset(&hints, 0, sizeof hints);
    hints.ai_family = AF_UNSPEC;
    hints.ai_socktype = SOCK_STREAM;
    hints.ai_flags = AI_NUMERICHOST; /* the usual case: no resolver involved */
    if (getaddrinfo(host, ps, &hints, &res) != 0) {
        hints.ai_flags = 0;
        if (getaddrinfo(host, ps, &hints, &res) != 0) return -1;
    }
    int fd = -1;
    for (struct addrinfo *ai = res; ai; ai = ai->ai_next) {
        fd = socket(ai->ai_family, ai->ai_socktype, ai->ai_protocol);
        if (fd < 0) continue;
        fcntl(fd, F_SETFD, FD_CLOEXEC);
        int fl = fcntl(fd, F_GETFL, 0);
        fcntl(fd, F_SETFL, fl | O_NONBLOCK);
        int ok = connect(fd, ai->ai_addr, ai->ai_addrlen) == 0;
        if (!ok && errno == EINPROGRESS) {
            struct pollfd p = {fd, POLLOUT, 0};
            int err = 0;
            socklen_t len = sizeof err;
            ok = poll(&p, 1, timeout_ms) == 1 && getsockopt(fd, SOL_SOCKET, SO_ERROR, &err, &len) == 0 && err == 0;
        }
        if (ok) {
            fcntl(fd, F_SETFL, fl);
            struct timeval tv = {5, 0}; /* a stalled server must not block the poller forever */
            setsockopt(fd, SOL_SOCKET, SO_RCVTIMEO, &tv, sizeof tv);
            setsockopt(fd, SOL_SOCKET, SO_SNDTIMEO, &tv, sizeof tv);
            break;
        }
        close(fd);
        fd = -1;
    }
    freeaddrinfo(res);
    return fd;
}

/* GET http://host:port/path. The body is written to out_fd (>= 0) or copied to buf (NUL-terminated, cut at cap-1).
 * Returns the HTTP status, or -1: no connection, broken response, or a body shorter than its Content-Length. */
static int phpn_dev_get(const char *host, int port, const char *path, int timeout_ms, int out_fd, char *buf, size_t cap) {
    if (buf && cap) buf[0] = 0;
    int fd = phpn_dev_connect(host, port, timeout_ms);
    if (fd < 0) return -1;
    char req[512];
    int n = snprintf(req, sizeof req, "GET %s HTTP/1.0\r\nHost: %s:%d\r\nConnection: close\r\n\r\n", path, host, port);
    if (n <= 0 || n >= (int)sizeof req || send(fd, req, (size_t)n, 0) != n) {
        close(fd);
        return -1;
    }
    char hd[8192];
    size_t hn = 0;
    char *end = NULL;
    while (!end) {
        if (hn == sizeof hd - 1) { close(fd); return -1; }
        ssize_t r = recv(fd, hd + hn, sizeof hd - 1 - hn, 0);
        if (r <= 0) { close(fd); return -1; }
        hn += (size_t)r;
        hd[hn] = 0;
        end = strstr(hd, "\r\n\r\n");
    }
    int status = -1;
    if (sscanf(hd, "HTTP/%*d.%*d %d", &status) != 1) { close(fd); return -1; }
    long long want = -1;
    for (char *l = strstr(hd, "\r\n"); l && l < end; l = strstr(l + 2, "\r\n")) {
        if (strncasecmp(l + 2, "Content-Length:", 15) == 0) want = atoll(l + 17);
    }
    size_t bn = 0;
    long long got = 0;
    char *body = end + 4;
    size_t first = hn - (size_t)(body - hd);
    char chunk[16384];
    for (;;) {
        const char *p;
        size_t len;
        if (first) {
            p = body;
            len = first;
            first = 0;
        } else {
            ssize_t r = recv(fd, chunk, sizeof chunk, 0);
            if (r < 0 && errno == EINTR) continue;
            if (r < 0) { close(fd); return -1; }
            if (r == 0) break;
            p = chunk;
            len = (size_t)r;
        }
        got += (long long)len;
        if (out_fd >= 0) {
            while (len) {
                ssize_t w = write(out_fd, p, len);
                if (w <= 0) { close(fd); return -1; }
                p += w;
                len -= (size_t)w;
            }
        } else if (buf && cap) {
            size_t c = len < cap - 1 - bn ? len : cap - 1 - bn;
            memcpy(buf + bn, p, c);
            bn += c;
            buf[bn] = 0;
        }
    }
    close(fd);
    if (want >= 0 && got != want) return -1;
    return status;
}

/* "key":"value" from a flat JSON object -> out; false if missing or not a string */
static int phpn_dev_json_str(const char *json, const char *key, char *out, size_t cap) {
    char pat[64];
    snprintf(pat, sizeof pat, "\"%s\"", key);
    const char *p = strstr(json, pat);
    if (!p) return 0;
    p += strlen(pat);
    while (*p == ' ' || *p == ':') p++;
    if (*p != '"') return 0;
    p++;
    size_t n = 0;
    while (*p && *p != '"' && n + 1 < cap) out[n++] = *p++;
    out[n] = 0;
    return *p == '"';
}

#endif
