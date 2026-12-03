/* phpn runtime: jarayonlar (pcntl_fork, pcntl_waitpid, posix_kill) va ko'p jarayonli server
 * uchun nazoratchi (__prefork). Shuningdek WebSocket kadr niqobini olib tashlash (__ws_unmask). */
#define _GNU_SOURCE
#include "phpn.h"

#include <errno.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#ifndef _WIN32
#include <sys/wait.h>
#endif
#include <time.h>
#include <unistd.h>

#define ARG(i) (argv[i])

#ifdef _WIN32
/* Windows'da fork() yo'q: pcntl_fork -1 qaytaradi (PHP'ning pcntl kengaytmasi ham Windows'da yo'q),
 * ko'p jarayonli server bitta jarayonda ishlaydi. */
PHPN_BUILTIN(pcntl_fork) { (void)self_; (void)argc; (void)argv; return phpn_int(-1); }
PHPN_BUILTIN(__waitpid) {
    (void)self_; (void)argc; (void)argv;
    Value out = phpn_arr(2);
    phpn_arr_push(out.a, phpn_int(-1));
    phpn_arr_push(out.a, phpn_int(0));
    return out;
}
PHPN_BUILTIN(pcntl_wifexited) { (void)self_; (void)argc; (void)argv; return phpn_bool(true); }
PHPN_BUILTIN(pcntl_wexitstatus) { (void)self_; (void)argc; return phpn_int(phpn_to_int(argv[0]) & 0xFF); }
PHPN_BUILTIN(pcntl_wifsignaled) { (void)self_; (void)argc; (void)argv; return phpn_bool(false); }
PHPN_BUILTIN(pcntl_wtermsig) { (void)self_; (void)argc; (void)argv; return phpn_int(0); }
PHPN_BUILTIN(posix_kill) { (void)self_; (void)argc; (void)argv; return phpn_bool(false); }
PHPN_BUILTIN(posix_getpid) { (void)self_; (void)argc; (void)argv; return phpn_int(getpid()); }
PHPN_BUILTIN(posix_getppid) { (void)self_; (void)argc; (void)argv; return phpn_int(0); }
PHPN_BUILTIN(__prefork) {
    (void)self_; (void)argc; (void)argv;
    fprintf(stderr, "phpn: Windows'da ko'p jarayonli rejim yo'q — bitta jarayonda ishlanadi\n");
    return phpn_int(1);
}
#else
PHPN_BUILTIN(pcntl_fork) {
    (void)self_; (void)argc; (void)argv;
    fflush(NULL); /* buferdagi chiqish ikki marta yozilmasin */
    return phpn_int((int64_t)fork());
}

/* __waitpid(pid, flags) -> [natija, status] */
PHPN_BUILTIN(__waitpid) {
    (void)self_; (void)argc;
    int st = 0;
    pid_t r;
    do r = waitpid((pid_t)phpn_to_int(ARG(0)), &st, (int)phpn_to_int(ARG(1))); while (r < 0 && errno == EINTR);
    Value out = phpn_arr(2);
    phpn_arr_push(out.a, phpn_int(r));
    phpn_arr_push(out.a, phpn_int(st));
    return out;
}

PHPN_BUILTIN(pcntl_wifexited) { (void)self_; (void)argc; return phpn_bool(WIFEXITED((int)phpn_to_int(ARG(0)))); }
PHPN_BUILTIN(pcntl_wexitstatus) { (void)self_; (void)argc; return phpn_int(WEXITSTATUS((int)phpn_to_int(ARG(0)))); }
PHPN_BUILTIN(pcntl_wifsignaled) { (void)self_; (void)argc; return phpn_bool(WIFSIGNALED((int)phpn_to_int(ARG(0)))); }
PHPN_BUILTIN(pcntl_wtermsig) { (void)self_; (void)argc; return phpn_int(WTERMSIG((int)phpn_to_int(ARG(0)))); }
PHPN_BUILTIN(posix_kill) {
    (void)self_; (void)argc;
    return phpn_bool(kill((pid_t)phpn_to_int(ARG(0)), (int)phpn_to_int(ARG(1))) == 0);
}
PHPN_BUILTIN(posix_getpid) { (void)self_; (void)argc; (void)argv; return phpn_int(getpid()); }
PHPN_BUILTIN(posix_getppid) { (void)self_; (void)argc; (void)argv; return phpn_int(getppid()); }

/* ---------- __prefork(n): n ta ishchi jarayon ----------
 * Ishchida 1..n qaytaradi. Nazoratchi (asosiy jarayon) ishchilarni kuzatadi: biri o'lsa qayta ishga
 * tushiradi; SIGINT/SIGTERM kelganda hammasini to'xtatib 0 qaytaradi. */
static volatile sig_atomic_t stop_sig;
static void on_stop(int s) { stop_sig = s; }

static pid_t spawn(int idx, int *out_idx) {
    fflush(NULL);
    pid_t p = fork();
    if (p == 0) {
        signal(SIGINT, SIG_DFL);
        signal(SIGTERM, SIG_DFL);
        *out_idx = idx;
    }
    return p;
}

PHPN_BUILTIN(__prefork) {
    (void)self_;
    int n = (int)phpn_to_int(ARG(0));
    if (n < 1) n = 1;
    pid_t *pids = calloc((size_t)n, sizeof *pids);
    time_t *born = calloc((size_t)n, sizeof *born);
    struct sigaction sa;
    memset(&sa, 0, sizeof sa);
    sa.sa_handler = on_stop; /* SA_RESTART yo'q: waitpid uzilsin */
    sigaction(SIGINT, &sa, NULL);
    sigaction(SIGTERM, &sa, NULL);
    int me = 0;
    for (int i = 0; i < n; i++) {
        pid_t p = spawn(i + 1, &me);
        if (p == 0) { free(pids); free(born); return phpn_int(me); }
        pids[i] = p;
        born[i] = time(NULL);
    }
    if (argc > 1 && argv[1].t != T_NULL) phpn_call_value(argv[1], 0, NULL); /* ishchilar tayyor: nazoratchi chaqiruvi */
    while (!stop_sig) {
        int st;
        pid_t p = waitpid(-1, &st, 0);
        if (p < 0) {
            if (errno == EINTR) continue;
            break;
        }
        for (int i = 0; i < n; i++) {
            if (pids[i] != p) continue;
            pids[i] = 0;
            if (stop_sig) break;
            if (WIFEXITED(st) && WEXITSTATUS(st) == 0) break; /* toza chiqdi (masalan, maxRequests) */
            if (time(NULL) - born[i] < 1) usleep(200000); /* tez-tez qulasa — sekinlashtirish */
            fprintf(stderr, "phpn: ishchi %d (pid %d) %s, qayta ishga tushirilmoqda\n", i + 1, (int)p,
                    WIFSIGNALED(st) ? strsignal(WTERMSIG(st)) : "xato bilan chiqdi");
            pid_t q = spawn(i + 1, &me);
            if (q == 0) { free(pids); free(born); return phpn_int(me); }
            pids[i] = q;
            born[i] = time(NULL);
            break;
        }
        bool any = false;
        for (int i = 0; i < n; i++) any |= pids[i] != 0;
        if (!any) break;
    }
    for (int i = 0; i < n; i++) if (pids[i]) kill(pids[i], SIGTERM);
    for (int i = 0; i < n; i++) if (pids[i]) { int st; while (waitpid(pids[i], &st, 0) < 0 && errno == EINTR) {} }
    signal(SIGINT, SIG_DFL);
    signal(SIGTERM, SIG_DFL);
    free(pids);
    free(born);
    return phpn_int(0);
}

#endif

/* __ws_unmask(payload, 4 baytli niqob) — WebSocket mijoz kadrlari XOR bilan niqoblangan */
PHPN_BUILTIN(__ws_unmask) {
    (void)self_; (void)argc;
    Value p = ARG(0).t == T_STRING ? ARG(0) : phpn_to_str(ARG(0));
    Value m = ARG(1).t == T_STRING ? ARG(1) : phpn_to_str(ARG(1));
    if (m.len < 4) return p;
    char *buf = phpn_alloc_atomic(p.len + 1);
    const unsigned char *src = (const unsigned char *)p.s->data, *k = (const unsigned char *)m.s->data;
    for (size_t i = 0; i < p.len; i++) buf[i] = (char)(src[i] ^ k[i & 3]);
    return phpn_str(buf, p.len);
}
