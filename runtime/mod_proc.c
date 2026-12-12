/* phpn module: processes for proc_open() and friends (lib/proc.php).
 *   __proc_spawn(cmd string|list, specs, cwd|null, env list|null, bypass_shell) -> [process, [index => stream]] | error string
 *       specs: list of [index, kind, a, b] — kind pipe (a: 'r' the parent reads, 'w' the parent writes... see below),
 *       socket, file (a: path, b: mode), res (a: stream), null, redirect (a: target index)
 *   __proc_wait(process, fn)        -> [command, pid, cached, running, signaled, stopped, exitcode, termsig, stopsig]
 *   __proc_close(process, fn)       -> exit code (closes the pipes first, then waits)
 *   __proc_kill(process, sig, fn)   -> bool
 *   __proc_nice(priority)           -> bool
 * POSIX: fork + exec; a pipe reports exec's errno to the parent, so a command that cannot start fails in proc_open()
 * as PHP's posix_spawn() does. Windows: CreateProcess with inherited pipe handles. Web: no processes. */
#include "phpn.h"

#include <errno.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#ifdef _WIN32
#include <winsock2.h>
#include <windows.h>
#include <fcntl.h>
#include <io.h>
#else
#include <fcntl.h>
#include <signal.h>
#include <sys/resource.h>
#include <sys/socket.h>
#include <sys/wait.h>
#include <unistd.h>
#endif

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))
#define FOREACH(A_, E_) for (PArr *E_##_arr = phpn_arr_plain(A_); E_##_arr; E_##_arr = NULL) for (PEntry *E_ = E_##_arr->e, *E_##_end = E_##_arr->e + E_##_arr->used; E_ < E_##_end; E_++) if ((E_->key.t != T_UNDEF))

enum { P_CACHED = 1, P_CLOSED = 2 };

static Value res_value(PRes *r) { Value v; v.t = T_RESOURCE; v.len = 0; v.r = r; return v; }

static PRes *proc_arg(Value v, const char *fn) {
    v = phpn_deref(v);
    if (v.t != T_RESOURCE) phpn_throwf(&cls_TypeError, "%s(): Argument #1 ($process) must be of type resource, %s given", fn, phpn_value_name(v));
    if (v.r->kind != RES_PROC || v.r->closed) phpn_throwf(&cls_TypeError, "%s(): supplied resource is not a valid process resource", fn);
    return v.r;
}

static Value err_str(const char *fmt, const char *a) {
    char b[512];
    snprintf(b, sizeof b, fmt, a);
    return phpn_str_cstr(b);
}

/* the stream for the parent's end of a pipe ('r': the parent reads) */
static Value pipe_stream(int fd, char mode) {
#ifdef _WIN32
    FILE *fp = _fdopen(fd, mode == 'r' ? "rb" : "wb");
#else
    FILE *fp = fdopen(fd, mode == 'r' ? "r" : "w");
#endif
    Value s = phpn_res_new(fp, false);
    s.r->pipe = true;
    s.r->fd = fd;
    s.r->rw = mode == 'r' ? 1 : 2;
    snprintf(s.r->mode, sizeof s.r->mode, "%s", mode == 'r' ? "r" : "w");
#ifdef _WIN32
    setvbuf(fp, NULL, _IONBF, 0); /* writes go out at once; reads (PeekNamedPipe) see no hidden buffer */
#else
    if (mode == 'w') setvbuf(fp, NULL, _IONBF, 0); /* writes go out at once */
#endif
    return s;
}

#if defined(__EMSCRIPTEN__)

PHPN_BUILTIN(__proc_spawn) { (void)self_; (void)argc; (void)argv; return phpn_str_cstr("Process creation is not supported on the web target"); }
PHPN_BUILTIN(__proc_wait) { (void)self_; (void)argc; proc_arg(ARG(0), "proc_get_status"); return PHPN_NULL; }
PHPN_BUILTIN(__proc_close) { (void)self_; (void)argc; proc_arg(ARG(0), "proc_close"); return phpn_int(-1); }
PHPN_BUILTIN(__proc_kill) { (void)self_; (void)argc; proc_arg(ARG(0), "proc_terminate"); return phpn_bool(false); }
PHPN_BUILTIN(__proc_nice) { (void)self_; (void)argc; (void)argv; return phpn_bool(false); }

#else

typedef struct {
    int index;
    char kind;      /* p pipe, s socket, o other (file, null, resource, redirect) */
    char pmode;     /* pipes: 'r' the parent reads, 'w' the parent writes */
#ifdef _WIN32
    HANDLE child, parent;
#else
    int child, parent;
#endif
} Desc;

static const char *spec_kind(Value e, int i) {
    Value v = e.a->e[i].val;
    return v.t == T_STRING ? v.s->data : "";
}

#ifdef _WIN32
static HANDLE dup_inherit(HANDLE h) {
    HANDLE c = NULL;
    if (!DuplicateHandle(GetCurrentProcess(), h, GetCurrentProcess(), &c, 0, TRUE, DUPLICATE_SAME_ACCESS)) return NULL;
    return c;
}
static char *win_err(void) {
    static char b[256];
    DWORD e = GetLastError();
    b[0] = 0;
    FormatMessageA(FORMAT_MESSAGE_FROM_SYSTEM | FORMAT_MESSAGE_IGNORE_INSERTS, NULL, e, 0, b, sizeof b, NULL);
    size_t n = strlen(b);
    while (n && (b[n - 1] == '\n' || b[n - 1] == '\r' || b[n - 1] == ' ' || b[n - 1] == '.')) b[--n] = 0;
    return b;
}
/* one argument of a command line, quoted as the C runtime's parser reads it back */
static void win_quote(Value *out, Value a) {
    phpn_str_append_own(out, "\"", 1);
    size_t bs = 0;
    for (uint32_t i = 0; i < a.len; i++) {
        char c = a.s->data[i];
        if (c == '\\') { bs++; continue; }
        if (c == '"') bs = bs * 2 + 1;
        for (size_t k = 0; k < bs; k++) phpn_str_append_own(out, "\\", 1);
        phpn_str_append_own(out, &c, 1);
        bs = 0;
    }
    for (size_t k = 0; k < bs * 2; k++) phpn_str_append_own(out, "\\", 1);
    phpn_str_append_own(out, "\"", 1);
}
#endif

static void close_descs(Desc *d, int n, bool parents) {
    for (int i = 0; i < n; i++) {
#ifdef _WIN32
        if (d[i].child) CloseHandle(d[i].child);
        if (parents && d[i].parent) CloseHandle(d[i].parent);
        d[i].child = NULL;
#else
        if (d[i].child >= 0) close(d[i].child);
        if (parents && d[i].parent >= 0) close(d[i].parent);
        d[i].child = -1;
#endif
    }
}

PHPN_BUILTIN(__proc_spawn) {
    (void)self_; (void)argc;
    Value cmd = ARG(0), specs = ARG(1), cwd = ARG(2), env = ARG(3);
    bool bypass = phpn_truthy(ARG(4));
    int n = (int)specs.a->count;
    Desc *d = calloc(n ? (size_t)n : 1, sizeof *d);
    int k = 0;
#ifndef _WIN32
    for (int i = 0; i < n; i++) d[i].child = d[i].parent = -1;
#endif
    Value err = PHPN_NULL;
    int file_streams = 0;
    FOREACH(specs.a, e) {
        Value s = phpn_deref(e->val);
        Desc *x = &d[k];
        x->index = (int)phpn_to_int(s.a->e[0].val);
        x->kind = 'o';
        const char *kind = spec_kind(s, 1);
        Value a = phpn_deref(s.a->e[2].val), b = phpn_deref(s.a->e[3].val);
        if (strcmp(kind, "pipe") == 0) {
            x->kind = 'p';
            x->pmode = a.t == T_STRING && a.s->data[0] == 'w' ? 'r' : 'w'; /* 'w': the child writes, the parent reads */
#ifdef _WIN32
            SECURITY_ATTRIBUTES sa = {sizeof sa, NULL, TRUE};
            HANDLE rd, wr;
            if (!CreatePipe(&rd, &wr, &sa, 0)) { err = err_str("Unable to create pipe %s", win_err()); break; }
            x->child = x->pmode == 'r' ? wr : rd;
            HANDLE p = x->pmode == 'r' ? rd : wr;
            SetHandleInformation(p, HANDLE_FLAG_INHERIT, 0);
            x->parent = p;
#else
            int fds[2];
            if (pipe(fds) != 0) { err = err_str("Unable to create pipe %s", strerror(errno)); break; }
            x->child = x->pmode == 'r' ? fds[1] : fds[0];
            x->parent = x->pmode == 'r' ? fds[0] : fds[1];
            fcntl(x->parent, F_SETFD, FD_CLOEXEC);
#endif
        } else if (strcmp(kind, "socket") == 0) {
#ifdef _WIN32
            err = phpn_str_cstr("Unable to create socket pair: not supported");
            break;
#else
            int sv[2];
            if (socketpair(AF_UNIX, SOCK_STREAM, 0, sv) != 0) { err = err_str("Unable to create socket pair: %s", strerror(errno)); break; }
            x->kind = 's';
            x->parent = sv[0];
            x->child = sv[1];
            fcntl(x->parent, F_SETFD, FD_CLOEXEC);
#endif
        } else if (strcmp(kind, "file") == 0) {
            const char *path = S(a).s->data, *mode = S(b).s->data;
            bool plus = strchr(mode, '+') != NULL;
            int fl = mode[0] == 'r' ? (plus ? O_RDWR : O_RDONLY)
                   : (plus ? O_RDWR : O_WRONLY) | O_CREAT | (mode[0] == 'w' ? O_TRUNC : mode[0] == 'a' ? O_APPEND : mode[0] == 'x' ? O_EXCL : 0);
#ifdef _WIN32
            int fd = _open(path, fl | _O_BINARY, 0666);
            if (fd < 0) { err = err_str("Failed to open stream: %s", strerror(errno)); break; }
            x->child = dup_inherit((HANDLE)_get_osfhandle(fd));
            if (mode[0] == 'a') SetFilePointer(x->child, 0, NULL, FILE_END);
            _close(fd);
#else
            int fd = open(path, fl, 0666);
            if (fd < 0) { err = err_str("Failed to open stream: %s", strerror(errno)); break; }
            x->child = fd;
#endif
            file_streams++;
        } else if (strcmp(kind, "res") == 0) {
            PRes *r = a.r;
            FILE *fp = r->wfp ? r->wfp : r->fp;
            if (r->closed || r->user || (!fp && r->kind != RES_SOCKET)) { err = phpn_str_cstr("Cannot represent a stream of type user-space as a File Descriptor"); break; }
            if (fp) fflush(fp);
#ifdef _WIN32
            HANDLE h = r->kind == RES_SOCKET ? (HANDLE)(intptr_t)r->fd : (HANDLE)_get_osfhandle(_fileno(fp));
            x->child = dup_inherit(h);
            if (!x->child) { char b[64]; snprintf(b, sizeof b, "Failed to dup() for descriptor %d", x->index); err = phpn_str_cstr(b); break; }
#else
            int fd = r->kind == RES_SOCKET ? r->fd : fileno(fp);
            x->child = dup(fd);
            if (x->child < 0) { char b[160]; snprintf(b, sizeof b, "Failed to dup() for descriptor %d: %s", x->index, strerror(errno)); err = phpn_str_cstr(b); break; }
#endif
        } else if (strcmp(kind, "null") == 0) {
#ifdef _WIN32
            SECURITY_ATTRIBUTES sa = {sizeof sa, NULL, TRUE};
            x->child = CreateFileA("nul", GENERIC_READ | GENERIC_WRITE, FILE_SHARE_READ | FILE_SHARE_WRITE, &sa, OPEN_EXISTING, 0, NULL);
            if (x->child == INVALID_HANDLE_VALUE) { x->child = NULL; err = phpn_str_cstr("Failed to open nul"); break; }
#else
            x->child = open("/dev/null", O_RDWR);
            if (x->child < 0) { err = err_str("Failed to open /dev/null: %s", strerror(errno)); break; }
#endif
        } else { /* redirect */
            int target = (int)phpn_to_int(a);
            bool found = false;
            for (int i = 0; i < k; i++) {
                if (d[i].index != target) continue;
                found = true;
#ifdef _WIN32
                x->child = dup_inherit(d[i].child);
#else
                x->child = dup(d[i].child);
#endif
                break;
            }
            if (!found) {
#ifdef _WIN32
                x->child = dup_inherit(GetStdHandle(target == 0 ? STD_INPUT_HANDLE : target == 1 ? STD_OUTPUT_HANDLE : STD_ERROR_HANDLE));
#else
                x->child = dup(target);
#endif
            }
        }
        k++;
    }
    if (err.t != T_NULL) {
        close_descs(d, k, true);
        free(d);
        return err;
    }
    fflush(stdout);
    fflush(stderr);
    Value command; /* what proc_get_status() reports: the string, or the program of an array */
#ifdef _WIN32
    Value line = phpn_str("", 0);
    if (cmd.t == T_ARRAY) {
        bool first = true;
        FOREACH(cmd.a, e) {
            if (!first) phpn_str_append_own(&line, " ", 1);
            win_quote(&line, S(e->val));
            first = false;
        }
        command = S(cmd.a->e[0].val);
    } else {
        command = cmd;
        if (!bypass) phpn_str_append_own(&line, "cmd.exe /s /c \"", 15);
        phpn_str_append_own(&line, cmd.s->data, cmd.len);
        if (!bypass) phpn_str_append_own(&line, "\"", 1);
    }
    line = phpn_str_own_finish(line);
    STARTUPINFOA si;
    memset(&si, 0, sizeof si);
    si.cb = sizeof si;
    si.dwFlags = STARTF_USESTDHANDLES;
    si.hStdInput = GetStdHandle(STD_INPUT_HANDLE);
    si.hStdOutput = GetStdHandle(STD_OUTPUT_HANDLE);
    si.hStdError = GetStdHandle(STD_ERROR_HANDLE);
    for (int i = 0; i < k; i++) {
        if (d[i].index == 0) si.hStdInput = d[i].child;
        else if (d[i].index == 1) si.hStdOutput = d[i].child;
        else if (d[i].index == 2) si.hStdError = d[i].child;
    }
    char *envblock = NULL;
    if (env.t == T_ARRAY) {
        size_t tot = 2;
        FOREACH(env.a, e) tot += S(e->val).len + 1;
        envblock = malloc(tot);
        size_t o = 0;
        FOREACH(env.a, e) { Value s = S(e->val); memcpy(envblock + o, s.s->data, s.len); o += s.len; envblock[o++] = 0; }
        envblock[o++] = 0;
        if (o == 1) envblock[o++] = 0;
    }
    PROCESS_INFORMATION pi;
    memset(&pi, 0, sizeof pi);
    char *cl = strdup(line.s->data);
    BOOL ok = CreateProcessA(NULL, cl, NULL, NULL, TRUE, 0, envblock, cwd.t == T_STRING ? cwd.s->data : NULL, &si, &pi);
    free(cl);
    free(envblock);
    if (!ok) {
        Value e = err_str("CreateProcess failed: %s", win_err());
        close_descs(d, k, true);
        free(d);
        return e;
    }
    CloseHandle(pi.hThread);
    close_descs(d, k, false);
#else
    /* everything the child needs, prepared before fork (the child only calls async-signal-safe functions) */
    char **args;
    int na;
    if (cmd.t == T_ARRAY) {
        na = (int)cmd.a->count;
        args = calloc((size_t)na + 1, sizeof *args);
        int i = 0;
        FOREACH(cmd.a, e) args[i++] = S(e->val).s->data;
        command = S(cmd.a->e[0].val);
    } else {
        na = 3;
        args = calloc(4, sizeof *args);
        args[0] = "sh";
        args[1] = "-c";
        args[2] = cmd.s->data;
        command = cmd;
    }
    (void)bypass;
    extern char **environ;
    char **envp = environ;
    if (env.t == T_ARRAY) {
        envp = calloc(env.a->count + 1, sizeof *envp);
        int i = 0;
        FOREACH(env.a, e) envp[i++] = S(e->val).s->data;
    }
    /* the program's candidates: as given with a '/', else each directory of the parent's PATH */
    const char *prog = cmd.t == T_ARRAY ? args[0] : "/bin/sh";
    char **cands;
    int nc = 0;
    if (strchr(prog, '/')) {
        cands = calloc(2, sizeof *cands);
        cands[nc++] = strdup(prog);
    } else {
        const char *path = getenv("PATH");
        if (!path) path = "/usr/local/bin:/usr/bin:/bin";
        size_t np = 2;
        for (const char *p = path; *p; p++) np += *p == ':';
        cands = calloc(np, sizeof *cands);
        const char *p = path;
        for (;;) {
            const char *c = strchr(p, ':');
            size_t l = c ? (size_t)(c - p) : strlen(p);
            char *full = malloc(l + strlen(prog) + 2);
            if (l == 0) sprintf(full, "%s", prog);
            else sprintf(full, "%.*s/%s", (int)l, p, prog);
            cands[nc++] = full;
            if (!c) break;
            p = c + 1;
        }
    }
    const char *dir = cwd.t == T_STRING ? cwd.s->data : NULL;
    int ep[2];
    if (pipe(ep) != 0) ep[0] = ep[1] = -1;
    else { fcntl(ep[0], F_SETFD, FD_CLOEXEC); fcntl(ep[1], F_SETFD, FD_CLOEXEC); }
    pid_t pid = fork();
    if (pid == 0) {
        /* the child ends to their numbers: first out of the way (dup above the highest index), then into place */
        int hi = 3;
        for (int i = 0; i < k; i++) if (d[i].index >= hi) hi = d[i].index + 1;
        for (int i = 0; i < k; i++) {
            int t = fcntl(d[i].child, F_DUPFD, hi);
            if (t >= 0) { close(d[i].child); d[i].child = t; }
        }
        for (int i = 0; i < k; i++) {
            dup2(d[i].child, d[i].index);
        }
        for (int i = 0; i < k; i++) close(d[i].child);
        int en = 0;
        if (dir && chdir(dir) != 0) en = errno;
        else {
            en = ENOENT;
            for (int i = 0; i < nc; i++) {
                execve(cands[i], args, envp);
                if (errno != ENOENT || en == ENOENT) en = errno;
            }
        }
        if (ep[1] >= 0) { ssize_t w = write(ep[1], &en, sizeof en); (void)w; }
        _exit(127);
    }
    int child_err = 0;
    if (pid < 0) child_err = errno;
    if (ep[1] >= 0) close(ep[1]);
    if (pid > 0 && ep[0] >= 0) {
        int en;
        ssize_t got;
        do got = read(ep[0], &en, sizeof en); while (got < 0 && errno == EINTR);
        if (got == (ssize_t)sizeof en) {
            child_err = en;
            int st;
            while (waitpid(pid, &st, 0) < 0 && errno == EINTR) {}
        }
    }
    if (ep[0] >= 0) close(ep[0]);
    for (int i = 0; i < nc; i++) free(cands[i]);
    free(cands);
    free(args);
    if (envp != environ) free(envp);
    if (child_err) {
        Value e = err_str(pid < 0 ? "Fork failed: %s" : "posix_spawn() failed: %s", strerror(child_err));
        close_descs(d, k, true);
        free(d);
        return e;
    }
    close_descs(d, k, false);
#endif
    /* the streams of the parent's ends (in the order of the spec, as PHP registers them), then the process */
    for (int i = 0; i < file_streams; i++) phpn_res_new(NULL, false); /* PHP opened (and closed) a stream for each file */
    Value pipes = phpn_arr(4), own = phpn_arr(4);
    for (int i = 0; i < k; i++) {
        if (d[i].kind == 'o') continue;
        Value s;
#ifdef _WIN32
        int fd = _open_osfhandle((intptr_t)d[i].parent, d[i].pmode == 'r' ? _O_RDONLY | _O_BINARY : _O_WRONLY | _O_BINARY);
        s = pipe_stream(fd, d[i].pmode);
#else
        if (d[i].kind == 's') {
            s = phpn_res_new(fdopen(d[i].parent, "r"), false);
            s.r->kind = RES_SOCKET;
            s.r->fd = d[i].parent;
            s.r->wfp = fdopen(dup(d[i].parent), "w");
            if (s.r->wfp) setvbuf(s.r->wfp, NULL, _IONBF, 0);
        } else {
            s = pipe_stream(d[i].parent, d[i].pmode);
        }
#endif
        phpn_arr_set(pipes.a, phpn_int(d[i].index), s);
        phpn_arr_push(own.a, s);
    }
    free(d);
    Value p = phpn_res_new(NULL, false);
    p.r->kind = RES_PROC;
#ifdef _WIN32
    p.r->h = pi.hProcess;
    p.r->pid = (int64_t)pi.dwProcessId;
#else
    p.r->pid = (int64_t)pid;
#endif
    p.r->uri = command;
    p.r->extra = own;
    Value r = phpn_arr(2);
    phpn_arr_push(r.a, p);
    phpn_arr_push(r.a, pipes);
    return r;
}

/* waits (blocking or not); true when the status is known */
static bool proc_reap(PRes *r, bool block) {
    if (r->pflags & P_CACHED) return true;
#ifdef _WIN32
    if (block) WaitForSingleObject((HANDLE)r->h, INFINITE);
    DWORD code = STILL_ACTIVE;
    GetExitCodeProcess((HANDLE)r->h, &code);
    if (code == STILL_ACTIVE) return false;
    r->pstatus = (int)code;
    return true;
#else
    int st;
    pid_t w;
    do w = waitpid((pid_t)r->pid, &st, block ? 0 : WNOHANG | WUNTRACED); while (w < 0 && errno == EINTR);
    if (w <= 0) {
        if (w < 0) r->pstatus = -1, r->pflags |= 4; /* not our child (any more) */
        return false;
    }
    r->pstatus = st;
    if (WIFEXITED(st)) r->pflags |= P_CACHED;
    return true;
#endif
}

PHPN_BUILTIN(__proc_wait) {
    (void)self_; (void)argc;
    PRes *r = proc_arg(ARG(0), S(ARG(1)).s->data);
    bool running = true, signaled = false, stopped = false, cached;
    int64_t exitcode = -1, termsig = 0, stopsig = 0;
#ifdef _WIN32
    if (proc_reap(r, false)) { running = false; exitcode = r->pstatus; }
    cached = false;
#else
    bool was = (r->pflags & P_CACHED) != 0;
    r->pflags &= ~4;
    if (proc_reap(r, false)) {
        int st = r->pstatus;
        if (WIFEXITED(st)) { running = false; exitcode = WEXITSTATUS(st); }
        if (WIFSIGNALED(st)) { running = false; signaled = true; termsig = WTERMSIG(st); }
        if (WIFSTOPPED(st)) { stopped = true; stopsig = WSTOPSIG(st); }
    } else if (r->pflags & 4) {
        running = false;
    }
    (void)was;
    cached = (r->pflags & P_CACHED) != 0;
#endif
    Value a = phpn_arr(9);
    phpn_arr_push(a.a, r->uri);
    phpn_arr_push(a.a, phpn_int(r->pid));
    phpn_arr_push(a.a, phpn_bool(cached));
    phpn_arr_push(a.a, phpn_bool(running));
    phpn_arr_push(a.a, phpn_bool(signaled));
    phpn_arr_push(a.a, phpn_bool(stopped));
    phpn_arr_push(a.a, phpn_int(exitcode));
    phpn_arr_push(a.a, phpn_int(termsig));
    phpn_arr_push(a.a, phpn_int(stopsig));
    return a;
}

PHPN_BUILTIN(__proc_close) {
    (void)self_; (void)argc;
    PRes *r = proc_arg(ARG(0), S(ARG(1)).s->data);
    /* the pipes first (a child waiting for its input to end would never exit) */
    if (r->extra.t == T_ARRAY) {
        FOREACH(r->extra.a, e) {
            PRes *s = e->val.r;
            if (s->closed) continue;
            if (s->wfp) fclose(s->wfp);
            if (s->fp) fclose(s->fp);
            s->closed = true;
        }
    }
    int64_t code = -1;
#ifdef _WIN32
    if (proc_reap(r, true)) code = r->pstatus;
    CloseHandle((HANDLE)r->h);
#else
    if (proc_reap(r, true)) {
        int st = r->pstatus;
        code = WIFEXITED(st) ? WEXITSTATUS(st) : st;
    }
#endif
    r->closed = true;
    return phpn_int(code);
}

PHPN_BUILTIN(__proc_kill) {
    (void)self_; (void)argc;
    PRes *r = proc_arg(ARG(0), S(ARG(2)).s->data);
#ifdef _WIN32
    return phpn_bool(TerminateProcess((HANDLE)r->h, 255) != 0);
#else
    return phpn_bool(kill((pid_t)r->pid, (int)phpn_to_int(ARG(1))) == 0);
#endif
}

PHPN_BUILTIN(__proc_nice) {
    (void)self_; (void)argc;
#ifdef _WIN32
    (void)argv;
    return phpn_bool(false);
#else
    errno = 0;
    int r = nice((int)phpn_to_int(ARG(0)));
    if (r == -1 && errno) {
        phpn_warn("proc_nice(): Only a super user may attempt to increase the priority of a process");
        return phpn_bool(false);
    }
    return phpn_bool(true);
#endif
}

#endif
