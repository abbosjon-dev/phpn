/* phpn runtime: system helpers for deployment and self-update.
 *   __phpn_platform()            "linux-x86_64", "windows-x64", "macos-arm64", "android-arm64", ... (update feed keys)
 *   __phpn_exe()                 path of the running executable (false if unknown)
 *   __phpn_exec(path, args, wait) restart: POSIX execv (does not return on success); Windows: a new process
 *                                (wait: true -> waits and returns its exit code, otherwise returns true)
 *   __phpn_replace(src, dst)     atomic rename over an existing file (Windows: MoveFileEx REPLACE_EXISTING)
 *   chmod(path, mode)
 *   __sig_watch() / __sig_take() SIGTERM/SIGINT/SIGHUP set a flag instead of killing the process (graceful shutdown)
 *   __listen_fd()                systemd socket activation: the listening socket passed as fd 3 (LISTEN_FDS)
 *   __listen_reexec(server)      zero-downtime reload: exec argv[0] again, handing over the listening socket
 *   __ed25519_verify(sig, msg, pk) Ed25519 signature check (update feeds); SHA-512 below.
 * The Ed25519 code follows TweetNaCl (public domain, Bernstein, van Gastel, Janssen, Lange, Schwabe, Smetsers). */
#define _GNU_SOURCE
#include "phpn.h"

#include <errno.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#ifdef _WIN32
#include <windows.h>
#else
#include <fcntl.h>
#include <unistd.h>
#endif
#ifdef __APPLE__
#include <TargetConditionals.h>
#include <mach-o/dyld.h>
#endif

#define ARG(i) (argv[i])
#define HAS(i) (argc > (i) && argv[i].t != T_NULL)
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

/* ---------- platform ---------- */

/* __phpn_args(): the command line ($argv) from anywhere, e.g. Server::run() looking for --health */
PHPN_BUILTIN(__phpn_args) { (void)self_; (void)argc; (void)argv; return phpn_argv_value(); }

PHPN_BUILTIN(__phpn_platform) {
    (void)self_; (void)argc; (void)argv;
#if defined(__x86_64__) || defined(_M_X64)
    const char *arch = "x86_64";
#elif defined(__aarch64__) || defined(_M_ARM64)
    const char *arch = "arm64";
#elif defined(__wasm__)
    const char *arch = "wasm32";
#elif defined(__i386__)
    const char *arch = "x86";
#else
    const char *arch = "unknown";
#endif
#if defined(_WIN32)
    const char *os = "windows";
    if (strcmp(arch, "x86_64") == 0) arch = "x64"; /* same names as phpn --target windows-x64 */
#elif defined(__EMSCRIPTEN__)
    const char *os = "web";
#elif defined(__ANDROID__)
    const char *os = "android";
#elif defined(__APPLE__) && TARGET_OS_IPHONE
    const char *os = "ios";
#elif defined(__APPLE__)
    const char *os = "macos";
#elif defined(__linux__)
    const char *os = "linux";
#elif defined(__FreeBSD__)
    const char *os = "freebsd";
#else
    const char *os = "unknown";
#endif
    char buf[64];
    snprintf(buf, sizeof buf, "%s-%s", os, arch);
    return phpn_str_cstr(buf);
}

#ifdef _WIN32
static wchar_t *widen(const char *s) {
    int n = MultiByteToWideChar(CP_UTF8, 0, s, -1, NULL, 0);
    wchar_t *w = phpn_alloc_atomic((size_t)(n > 0 ? n : 1) * sizeof(wchar_t));
    if (n <= 0 || !MultiByteToWideChar(CP_UTF8, 0, s, -1, w, n)) w[0] = 0;
    return w;
}
#endif

PHPN_BUILTIN(__phpn_exe) {
    (void)self_; (void)argc; (void)argv;
#if defined(_WIN32)
    wchar_t w[32768];
    DWORD n = GetModuleFileNameW(NULL, w, 32768);
    if (n == 0 || n >= 32768) return phpn_bool(false);
    w[n] = 0;
    char buf[4 * 32768];
    int m = WideCharToMultiByte(CP_UTF8, 0, w, -1, buf, sizeof buf, NULL, NULL);
    if (m <= 0) return phpn_bool(false);
    for (char *c = buf; *c; c++) if (*c == '\\') *c = '/'; /* C:/dir/app.exe: dirname()/basename() work on it */
    return phpn_str_cstr(buf);
#elif defined(__APPLE__)
    char buf[4096];
    uint32_t sz = sizeof buf;
    if (_NSGetExecutablePath(buf, &sz) != 0) return phpn_bool(false);
    char real[4096];
    return phpn_str_cstr(realpath(buf, real) ? real : buf);
#elif defined(__EMSCRIPTEN__)
    return phpn_bool(false);
#else
    char buf[4096];
    ssize_t n = readlink("/proc/self/exe", buf, sizeof buf - 1);
    if (n <= 0) return phpn_bool(false);
    buf[n] = 0;
    /* replaced while running: Linux appends " (deleted)" */
    size_t len = (size_t)n;
    if (len > 10 && strcmp(buf + len - 10, " (deleted)") == 0) buf[len - 10] = 0;
    return phpn_str_cstr(buf);
#endif
}

/* list<string> -> NULL-terminated char* array (argv[0] = path) */
static char **arg_list(const char *path, Value args) {
    size_t n = args.t == T_ARRAY ? args.a->count : 0;
    char **out = phpn_alloc((n + 2) * sizeof(char *));
    size_t k = 0;
    out[k++] = (char *)path;
    if (args.t == T_ARRAY) {
        PArr *a = args.a;
        for (uint32_t i = 0; i < a->used; i++) {
            if (a->e[i].key.t == T_UNDEF) continue;
            Value s = S(a->e[i].val);
            out[k++] = (char *)s.s->data;
        }
    }
    out[k] = NULL;
    return out;
}

PHPN_BUILTIN(__phpn_exec) {
    (void)self_;
    Value p = S(ARG(0));
    char **av = arg_list(p.s->data, argc > 1 ? ARG(1) : phpn_null());
    bool wait = HAS(2) && phpn_truthy(ARG(2));
    fflush(NULL);
#if defined(_WIN32)
    /* command line with Windows quoting rules (backslashes before a quote are doubled) */
    size_t cap = 64;
    for (char **a = av; *a; a++) cap += strlen(*a) * 2 + 3;
    char *cmd = phpn_alloc_atomic(cap), *o = cmd;
    for (char **a = av; *a; a++) {
        if (a != av) *o++ = ' ';
        *o++ = '"';
        size_t bs = 0;
        for (const char *c = *a; *c; c++) {
            if (*c == '\\') { bs++; *o++ = '\\'; continue; }
            if (*c == '"') { for (size_t j = 0; j < bs + 1; j++) *o++ = '\\'; }
            bs = 0;
            *o++ = *c;
        }
        for (size_t j = 0; j < bs; j++) *o++ = '\\';
        *o++ = '"';
    }
    *o = 0;
    STARTUPINFOW si;
    PROCESS_INFORMATION pi;
    memset(&si, 0, sizeof si);
    si.cb = sizeof si;
    si.dwFlags = STARTF_USESTDHANDLES;
    si.hStdInput = GetStdHandle(STD_INPUT_HANDLE);
    si.hStdOutput = GetStdHandle(STD_OUTPUT_HANDLE);
    si.hStdError = GetStdHandle(STD_ERROR_HANDLE);
    if (!CreateProcessW(widen(p.s->data), widen(cmd), NULL, NULL, TRUE, 0, NULL, NULL, &si, &pi)) return phpn_bool(false);
    CloseHandle(pi.hThread);
    if (wait) {
        DWORD code = 1;
        WaitForSingleObject(pi.hProcess, INFINITE);
        GetExitCodeProcess(pi.hProcess, &code);
        CloseHandle(pi.hProcess);
        return phpn_int((int64_t)code);
    }
    CloseHandle(pi.hProcess);
    return phpn_bool(true);
#elif defined(__EMSCRIPTEN__)
    (void)av; (void)wait;
    return phpn_bool(false);
#else
    (void)wait; /* the process image is replaced: same pid, so a supervisor (systemd) keeps tracking it */
    execv(p.s->data, av);
    return phpn_bool(false);
#endif
}

PHPN_BUILTIN(__phpn_replace) {
    (void)self_; (void)argc;
    Value a = S(ARG(0)), b = S(ARG(1));
#ifdef _WIN32
    return phpn_bool(MoveFileExW(widen(a.s->data), widen(b.s->data), MOVEFILE_REPLACE_EXISTING | MOVEFILE_WRITE_THROUGH) != 0);
#else
    return phpn_bool(rename(a.s->data, b.s->data) == 0);
#endif
}

PHPN_BUILTIN(chmod) { PHPN_UPATH("chmod");
    (void)self_; (void)argc;
    Value p = S(ARG(0));
    int mode = (int)phpn_to_int(ARG(1));
#ifdef _WIN32
    return phpn_bool(_wchmod(widen(p.s->data), (mode & 0200) ? (_S_IREAD | _S_IWRITE) : _S_IREAD) == 0);
#else
    if (chmod(p.s->data, (mode_t)mode) != 0) { phpn_warn("chmod(): %s", strerror(errno)); return phpn_bool(false); }
    return phpn_bool(true);
#endif
}

/* ---------- signals (graceful shutdown) ---------- */

volatile sig_atomic_t phpn_pending_sig; /* also read by __sock_poll (runtime/net.c) */
#define pending_sig phpn_pending_sig

#ifdef _WIN32
static BOOL WINAPI on_ctrl(DWORD ev) {
    pending_sig = ev == CTRL_BREAK_EVENT ? 15 : 2;
    return TRUE;
}
#elif !defined(__EMSCRIPTEN__)
static void on_sig(int s) { pending_sig = s; }
#endif

PHPN_BUILTIN(__sig_watch) {
    (void)self_; (void)argc; (void)argv;
#ifdef _WIN32
    SetConsoleCtrlHandler(on_ctrl, TRUE);
#elif !defined(__EMSCRIPTEN__)
    struct sigaction sa;
    memset(&sa, 0, sizeof sa);
    sa.sa_handler = on_sig; /* no SA_RESTART: poll()/select() return early */
    sigaction(SIGTERM, &sa, NULL);
    sigaction(SIGINT, &sa, NULL);
    sigaction(SIGHUP, &sa, NULL);
#endif
    return phpn_bool(true);
}

PHPN_BUILTIN(__sig_take) {
    (void)self_; (void)argc; (void)argv;
    int s = pending_sig;
    pending_sig = 0;
    return phpn_int(s);
}

/* ---------- systemd socket activation ---------- */

PHPN_BUILTIN(__listen_fd) {
    (void)self_; (void)argc; (void)argv;
#if defined(_WIN32) || defined(__EMSCRIPTEN__)
    return phpn_bool(false);
#else
    const char *pid = getenv("LISTEN_PID"), *fds = getenv("LISTEN_FDS");
    if (!pid || !fds || atol(pid) != (long)getpid() || atoi(fds) < 1) return phpn_bool(false);
    unsetenv("LISTEN_PID");
    unsetenv("LISTEN_FDS");
    unsetenv("LISTEN_FDNAMES");
    int fd = 3; /* SD_LISTEN_FDS_START */
    fcntl(fd, F_SETFD, FD_CLOEXEC);
    signal(SIGPIPE, SIG_IGN);
    static uint32_t next_id = 900000;
    PRes *r = phpn_alloc(sizeof(PRes));
    r->id = next_id++;
    r->kind = RES_SERVER;
    r->fd = fd;
    Value v;
    v.t = T_RESOURCE;
    v.len = 0;
    v.r = r;
    return v;
#endif
}

/* __listen_reexec($server): zero-downtime reload — the listening socket becomes fd 3 (LISTEN_FDS=1, LISTEN_PID = this
 * pid, which exec keeps) and the program is executed again from argv[0] (e.g. /srv/app/current/server after a new
 * release was linked), so connections queue in the kernel instead of being refused. Returns false if exec failed. */
PHPN_BUILTIN(__listen_reexec) {
    (void)self_; (void)argc;
#if defined(_WIN32) || defined(__EMSCRIPTEN__)
    (void)argv;
    return phpn_bool(false);
#else
    Value s = ARG(0);
    if (s.t != T_RESOURCE || s.r->kind != RES_SERVER || s.r->closed) return phpn_bool(false);
    Value av = phpn_argv_value();
    PArr *a = av.a;
    if (a->count < 1) return phpn_bool(false);
    char **args = phpn_alloc((a->count + 1) * sizeof(char *));
    uint32_t k = 0;
    for (uint32_t i = 0; i < a->used; i++) {
        if (a->e[i].key.t == T_UNDEF) continue;
        args[k++] = (char *)S(a->e[i].val).s->data;
    }
    args[k] = NULL;
    char exe[4096];
    const char *path = args[0];
    if (!strchr(path, '/')) {
        ssize_t n = readlink("/proc/self/exe", exe, sizeof exe - 1);
        if (n <= 0) return phpn_bool(false);
        exe[n] = 0;
        path = exe;
    }
    if (s.r->fd != 3 && dup2(s.r->fd, 3) < 0) return phpn_bool(false);
    fcntl(3, F_SETFD, 0);
    char pid[32];
    snprintf(pid, sizeof pid, "%ld", (long)getpid());
    setenv("LISTEN_PID", pid, 1);
    setenv("LISTEN_FDS", "1", 1);
    fflush(NULL);
    execv(path, args);
    unsetenv("LISTEN_PID");
    unsetenv("LISTEN_FDS");
    return phpn_bool(false);
#endif
}

/* ---------- SHA-512 ---------- */

static const uint64_t K512[80] = {
    0x428a2f98d728ae22ULL, 0x7137449123ef65cdULL, 0xb5c0fbcfec4d3b2fULL, 0xe9b5dba58189dbbcULL, 0x3956c25bf348b538ULL,
    0x59f111f1b605d019ULL, 0x923f82a4af194f9bULL, 0xab1c5ed5da6d8118ULL, 0xd807aa98a3030242ULL, 0x12835b0145706fbeULL,
    0x243185be4ee4b28cULL, 0x550c7dc3d5ffb4e2ULL, 0x72be5d74f27b896fULL, 0x80deb1fe3b1696b1ULL, 0x9bdc06a725c71235ULL,
    0xc19bf174cf692694ULL, 0xe49b69c19ef14ad2ULL, 0xefbe4786384f25e3ULL, 0x0fc19dc68b8cd5b5ULL, 0x240ca1cc77ac9c65ULL,
    0x2de92c6f592b0275ULL, 0x4a7484aa6ea6e483ULL, 0x5cb0a9dcbd41fbd4ULL, 0x76f988da831153b5ULL, 0x983e5152ee66dfabULL,
    0xa831c66d2db43210ULL, 0xb00327c898fb213fULL, 0xbf597fc7beef0ee4ULL, 0xc6e00bf33da88fc2ULL, 0xd5a79147930aa725ULL,
    0x06ca6351e003826fULL, 0x142929670a0e6e70ULL, 0x27b70a8546d22ffcULL, 0x2e1b21385c26c926ULL, 0x4d2c6dfc5ac42aedULL,
    0x53380d139d95b3dfULL, 0x650a73548baf63deULL, 0x766a0abb3c77b2a8ULL, 0x81c2c92e47edaee6ULL, 0x92722c851482353bULL,
    0xa2bfe8a14cf10364ULL, 0xa81a664bbc423001ULL, 0xc24b8b70d0f89791ULL, 0xc76c51a30654be30ULL, 0xd192e819d6ef5218ULL,
    0xd69906245565a910ULL, 0xf40e35855771202aULL, 0x106aa07032bbd1b8ULL, 0x19a4c116b8d2d0c8ULL, 0x1e376c085141ab53ULL,
    0x2748774cdf8eeb99ULL, 0x34b0bcb5e19b48a8ULL, 0x391c0cb3c5c95a63ULL, 0x4ed8aa4ae3418acbULL, 0x5b9cca4f7763e373ULL,
    0x682e6ff3d6b2b8a3ULL, 0x748f82ee5defb2fcULL, 0x78a5636f43172f60ULL, 0x84c87814a1f0ab72ULL, 0x8cc702081a6439ecULL,
    0x90befffa23631e28ULL, 0xa4506cebde82bde9ULL, 0xbef9a3f7b2c67915ULL, 0xc67178f2e372532bULL, 0xca273eceea26619cULL,
    0xd186b8c721c0c207ULL, 0xeada7dd6cde0eb1eULL, 0xf57d4f7fee6ed178ULL, 0x06f067aa72176fbaULL, 0x0a637dc5a2c898a6ULL,
    0x113f9804bef90daeULL, 0x1b710b35131c471bULL, 0x28db77f523047d84ULL, 0x32caab7b40c72493ULL, 0x3c9ebe0a15c9bebcULL,
    0x431d67c49c100d4cULL, 0x4cc5d4becb3e42b6ULL, 0x597f299cfc657e2aULL, 0x5fcb6fab3ad6faecULL, 0x6c44198c4a475817ULL,
};

#define ROR64(x, n) (((x) >> (n)) | ((x) << (64 - (n))))

static void sha512_block(uint64_t h[8], const unsigned char *p) {
    uint64_t w[80];
    for (int i = 0; i < 16; i++) {
        w[i] = 0;
        for (int j = 0; j < 8; j++) w[i] = (w[i] << 8) | p[i * 8 + j];
    }
    for (int i = 16; i < 80; i++) {
        uint64_t s0 = ROR64(w[i - 15], 1) ^ ROR64(w[i - 15], 8) ^ (w[i - 15] >> 7);
        uint64_t s1 = ROR64(w[i - 2], 19) ^ ROR64(w[i - 2], 61) ^ (w[i - 2] >> 6);
        w[i] = w[i - 16] + s0 + w[i - 7] + s1;
    }
    uint64_t a = h[0], b = h[1], c = h[2], d = h[3], e = h[4], f = h[5], g = h[6], hh = h[7];
    for (int i = 0; i < 80; i++) {
        uint64_t t1 = hh + (ROR64(e, 14) ^ ROR64(e, 18) ^ ROR64(e, 41)) + ((e & f) ^ (~e & g)) + K512[i] + w[i];
        uint64_t t2 = (ROR64(a, 28) ^ ROR64(a, 34) ^ ROR64(a, 39)) + ((a & b) ^ (a & c) ^ (b & c));
        hh = g; g = f; f = e; e = d + t1; d = c; c = b; b = a; a = t1 + t2;
    }
    h[0] += a; h[1] += b; h[2] += c; h[3] += d; h[4] += e; h[5] += f; h[6] += g; h[7] += hh;
}

/* SHA-512 (sha384: its other initial values, the first 48 bytes of the output are the digest); hash(), hash_hmac() */
void phpn_sha512(const unsigned char *m, size_t n, unsigned char out[64], int sha384) {
    static const uint64_t iv512[8] = {0x6a09e667f3bcc908ULL, 0xbb67ae8584caa73bULL, 0x3c6ef372fe94f82bULL, 0xa54ff53a5f1d36f1ULL,
                                      0x510e527fade682d1ULL, 0x9b05688c2b3e6c1fULL, 0x1f83d9abfb41bd6bULL, 0x5be0cd19137e2179ULL};
    static const uint64_t iv384[8] = {0xcbbb9d5dc1059ed8ULL, 0x629a292a367cd507ULL, 0x9159015a3070dd17ULL, 0x152fecd8f70e5939ULL,
                                      0x67332667ffc00b31ULL, 0x8eb44a8768581511ULL, 0xdb0c2e0d64f98fa7ULL, 0x47b5481dbefa4fa4ULL};
    uint64_t h[8];
    memcpy(h, sha384 ? iv384 : iv512, sizeof h);
    size_t i = 0;
    for (; i + 128 <= n; i += 128) sha512_block(h, m + i);
    unsigned char buf[256];
    size_t rest = n - i;
    memset(buf, 0, sizeof buf);
    memcpy(buf, m + i, rest);
    buf[rest] = 0x80;
    size_t total = rest + 1 + 16 <= 128 ? 128 : 256;
    uint64_t bits = (uint64_t)n * 8;
    for (int j = 0; j < 8; j++) buf[total - 1 - j] = (unsigned char)(bits >> (8 * j));
    sha512_block(h, buf);
    if (total == 256) sha512_block(h, buf + 128);
    for (int j = 0; j < 8; j++)
        for (int k = 0; k < 8; k++) out[j * 8 + k] = (unsigned char)(h[j] >> (56 - 8 * k));
}

static void sha512(const unsigned char *m, size_t n, unsigned char out[64]) { phpn_sha512(m, n, out, 0); }

/* ---------- Ed25519 verification (TweetNaCl) ---------- */

typedef int64_t gf[16];
static const gf gf0 = {0}, gf1 = {1},
    D = {0x78a3, 0x1359, 0x4dca, 0x75eb, 0xd8ab, 0x4141, 0x0a4d, 0x0070, 0xe898, 0x7779, 0x4079, 0x8cc7, 0xfe73, 0x2b6f, 0x6cee, 0x5203},
    D2 = {0xf159, 0x26b2, 0x9b94, 0xebd6, 0xb156, 0x8283, 0x149a, 0x00e0, 0xd130, 0xeef3, 0x80f2, 0x198e, 0xfce7, 0x56df, 0xd9dc, 0x2406},
    X = {0xd51a, 0x8f25, 0x2d60, 0xc956, 0xa7b2, 0x9525, 0xc760, 0x692c, 0xdc5c, 0xfdd6, 0xe231, 0xc0a4, 0x53fe, 0xcd6e, 0x36d3, 0x2169},
    Y = {0x6658, 0x6666, 0x6666, 0x6666, 0x6666, 0x6666, 0x6666, 0x6666, 0x6666, 0x6666, 0x6666, 0x6666, 0x6666, 0x6666, 0x6666, 0x6666},
    I = {0xa0b0, 0x4a0e, 0x1b27, 0xc4ee, 0xe478, 0xad2f, 0x1806, 0x2f43, 0xd7a7, 0x3dfb, 0x0099, 0x2b4d, 0xdf0b, 0x4fc1, 0x2480, 0x2b83};

static void set25519(gf r, const gf a) { for (int i = 0; i < 16; i++) r[i] = a[i]; }

static void car25519(gf o) {
    for (int i = 0; i < 16; i++) {
        o[i] += (1LL << 16);
        int64_t c = o[i] >> 16;
        o[(i + 1) * (i < 15)] += c - 1 + 37 * (c - 1) * (i == 15);
        o[i] -= c << 16;
    }
}

static void sel25519(gf p, gf q, int b) {
    int64_t c = ~(int64_t)(b - 1);
    for (int i = 0; i < 16; i++) {
        int64_t t = c & (p[i] ^ q[i]);
        p[i] ^= t;
        q[i] ^= t;
    }
}

static void pack25519(unsigned char *o, const gf n) {
    gf m, t;
    set25519(t, n);
    car25519(t);
    car25519(t);
    car25519(t);
    for (int j = 0; j < 2; j++) {
        m[0] = t[0] - 0xffed;
        for (int i = 1; i < 15; i++) {
            m[i] = t[i] - 0xffff - ((m[i - 1] >> 16) & 1);
            m[i - 1] &= 0xffff;
        }
        m[15] = t[15] - 0x7fff - ((m[14] >> 16) & 1);
        int b = (int)((m[15] >> 16) & 1);
        m[14] &= 0xffff;
        sel25519(t, m, 1 - b);
    }
    for (int i = 0; i < 16; i++) {
        o[2 * i] = (unsigned char)(t[i] & 0xff);
        o[2 * i + 1] = (unsigned char)(t[i] >> 8);
    }
}

static int neq25519(const gf a, const gf b) {
    unsigned char c[32], d[32];
    pack25519(c, a);
    pack25519(d, b);
    return memcmp(c, d, 32) != 0;
}

static unsigned char par25519(const gf a) {
    unsigned char d[32];
    pack25519(d, a);
    return d[0] & 1;
}

static void unpack25519(gf o, const unsigned char *n) {
    for (int i = 0; i < 16; i++) o[i] = n[2 * i] + ((int64_t)n[2 * i + 1] << 8);
    o[15] &= 0x7fff;
}

static void fadd(gf o, const gf a, const gf b) { for (int i = 0; i < 16; i++) o[i] = a[i] + b[i]; }
static void fsub(gf o, const gf a, const gf b) { for (int i = 0; i < 16; i++) o[i] = a[i] - b[i]; }

static void fmul(gf o, const gf a, const gf b) {
    int64_t t[31];
    for (int i = 0; i < 31; i++) t[i] = 0;
    for (int i = 0; i < 16; i++)
        for (int j = 0; j < 16; j++) t[i + j] += a[i] * b[j];
    for (int i = 0; i < 15; i++) t[i] += 38 * t[i + 16];
    for (int i = 0; i < 16; i++) o[i] = t[i];
    car25519(o);
    car25519(o);
}

static void fsq(gf o, const gf a) { fmul(o, a, a); }

static void inv25519(gf o, const gf i) {
    gf c;
    set25519(c, i);
    for (int a = 253; a >= 0; a--) {
        fsq(c, c);
        if (a != 2 && a != 4) fmul(c, c, i);
    }
    set25519(o, c);
}

static void pow2523(gf o, const gf i) {
    gf c;
    set25519(c, i);
    for (int a = 250; a >= 0; a--) {
        fsq(c, c);
        if (a != 1) fmul(c, c, i);
    }
    set25519(o, c);
}

static void ge_add(gf p[4], gf q[4]) {
    gf a, b, c, d, t, e, f, g, h;
    fsub(a, p[1], p[0]);
    fsub(t, q[1], q[0]);
    fmul(a, a, t);
    fadd(b, p[0], p[1]);
    fadd(t, q[0], q[1]);
    fmul(b, b, t);
    fmul(c, p[3], q[3]);
    fmul(c, c, D2);
    fmul(d, p[2], q[2]);
    fadd(d, d, d);
    fsub(e, b, a);
    fsub(f, d, c);
    fadd(g, d, c);
    fadd(h, b, a);
    fmul(p[0], e, f);
    fmul(p[1], h, g);
    fmul(p[2], g, f);
    fmul(p[3], e, h);
}

static void cswap(gf p[4], gf q[4], unsigned char b) {
    for (int i = 0; i < 4; i++) sel25519(p[i], q[i], b);
}

static void ge_pack(unsigned char *r, gf p[4]) {
    gf tx, ty, zi;
    inv25519(zi, p[2]);
    fmul(tx, p[0], zi);
    fmul(ty, p[1], zi);
    pack25519(r, ty);
    r[31] ^= (unsigned char)(par25519(tx) << 7);
}

static void scalarmult(gf p[4], gf q[4], const unsigned char *s) {
    set25519(p[0], gf0);
    set25519(p[1], gf1);
    set25519(p[2], gf1);
    set25519(p[3], gf0);
    for (int i = 255; i >= 0; --i) {
        unsigned char b = (s[i / 8] >> (i & 7)) & 1;
        cswap(p, q, b);
        ge_add(q, p);
        ge_add(p, p);
        cswap(p, q, b);
    }
}

static void scalarbase(gf p[4], const unsigned char *s) {
    gf q[4];
    set25519(q[0], X);
    set25519(q[1], Y);
    set25519(q[2], gf1);
    fmul(q[3], X, Y);
    scalarmult(p, q, s);
}

static const int64_t L[32] = {0xed, 0xd3, 0xf5, 0x5c, 0x1a, 0x63, 0x12, 0x58, 0xd6, 0x9c, 0xf7, 0xa2, 0xde, 0xf9, 0xde, 0x14,
                              0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0x10};

static void modL(unsigned char *r, int64_t x[64]) {
    int64_t carry;
    int i, j;
    for (i = 63; i >= 32; --i) {
        carry = 0;
        for (j = i - 32; j < i - 12; ++j) {
            x[j] += carry - 16 * x[i] * L[j - (i - 32)];
            carry = (x[j] + 128) >> 8;
            x[j] -= carry * 256;
        }
        x[j] += carry;
        x[i] = 0;
    }
    carry = 0;
    for (j = 0; j < 32; j++) {
        x[j] += carry - (x[31] >> 4) * L[j];
        carry = x[j] >> 8;
        x[j] &= 255;
    }
    for (j = 0; j < 32; j++) x[j] -= carry * L[j];
    for (i = 0; i < 32; i++) {
        x[i + 1] += x[i] >> 8;
        r[i] = (unsigned char)(x[i] & 255);
    }
}

static void reduce(unsigned char *r) {
    int64_t x[64];
    for (int i = 0; i < 64; i++) x[i] = (int64_t)r[i];
    for (int i = 0; i < 64; i++) r[i] = 0;
    modL(r, x);
}

static int unpackneg(gf r[4], const unsigned char p[32]) {
    gf t, chk, num, den, den2, den4, den6;
    set25519(r[2], gf1);
    unpack25519(r[1], p);
    fsq(num, r[1]);
    fmul(den, num, D);
    fsub(num, num, r[2]);
    fadd(den, r[2], den);
    fsq(den2, den);
    fsq(den4, den2);
    fmul(den6, den4, den2);
    fmul(t, den6, num);
    fmul(t, t, den);
    pow2523(t, t);
    fmul(t, t, num);
    fmul(t, t, den);
    fmul(t, t, den);
    fmul(r[0], t, den);
    fsq(chk, r[0]);
    fmul(chk, chk, den);
    if (neq25519(chk, num)) fmul(r[0], r[0], I);
    fsq(chk, r[0]);
    fmul(chk, chk, den);
    if (neq25519(chk, num)) return -1;
    if (par25519(r[0]) == (p[31] >> 7)) fsub(r[0], gf0, r[0]);
    fmul(r[3], r[0], r[1]);
    return 0;
}

/* s < L (rejects malleable signatures) */
static bool scalar_ok(const unsigned char *s) {
    for (int i = 31; i >= 0; i--) {
        if (s[i] < L[i]) return true;
        if (s[i] > L[i]) return false;
    }
    return false;
}

static bool ed25519_verify(const unsigned char *sig, const unsigned char *m, size_t n, const unsigned char *pk) {
    gf p[4], q[4];
    unsigned char t[32], h[64];
    if (!scalar_ok(sig + 32) || unpackneg(q, pk)) return false;
    unsigned char *buf = malloc(n + 64);
    if (!buf) return false;
    memcpy(buf, sig, 32);
    memcpy(buf + 32, pk, 32);
    memcpy(buf + 64, m, n);
    sha512(buf, n + 64, h);
    free(buf);
    reduce(h);
    scalarmult(p, q, h);
    scalarbase(q, sig + 32);
    ge_add(p, q);
    ge_pack(t, p);
    return memcmp(sig, t, 32) == 0;
}

/* __ed25519_verify(signature (64 bytes), message, public key (32 bytes)) -> bool */
PHPN_BUILTIN(__ed25519_verify) {
    (void)self_; (void)argc;
    Value sig = S(ARG(0)), msg = S(ARG(1)), pk = S(ARG(2));
    if (sig.len != 64 || pk.len != 32) return phpn_bool(false);
    return phpn_bool(ed25519_verify((const unsigned char *)sig.s->data, (const unsigned char *)msg.s->data, msg.len,
                                    (const unsigned char *)pk.s->data));
}

/* __sha512(data) -> raw 64 bytes */
PHPN_BUILTIN(__sha512) {
    (void)self_; (void)argc;
    Value s = S(ARG(0));
    unsigned char d[64];
    sha512((const unsigned char *)s.s->data, s.len, d);
    return phpn_str((const char *)d, 64);
}
