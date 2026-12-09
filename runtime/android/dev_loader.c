/* phpn dev --target android: the hot reload host (libphpndev.so in the dev APK).
 *
 * The dev APK's NativeActivity loads this library instead of the app. The app library (libphpnapp.so: the PHP
 * program, the runtime and ui_android.c — the same file as in a release APK) runs as a "payload": its
 * ANativeActivity_onCreate fills in the activity callbacks, they are kept here and called from this library's
 * own callbacks, so the window, the input queue and the lifecycle can be handed over to a new payload at any time.
 *
 * A poller thread asks the dev server (phpn dev, tools/dev-android-router.php) for the current build id
 * (GET /__phpn/build). When it changes, the new app library is downloaded (/__phpn/app-<id>.so) into
 * files/phpn-dev/ and the main thread is woken up (an fd on its ALooper). On the main thread, between two
 * lifecycle callbacks, the payloads are swapped:
 *   old: input queue and window destroyed, onDestroy -> its PHP program gets "close", saves its state
 *        (PHPN_DEV_STATE, as with the desktop `phpn dev`) and returns;
 *   new: dlopen (a fresh copy of the runtime with its own globals), onCreate, then the current input queue and
 *        window are handed to it — the program starts and restores the state.
 * Old payloads stay loaded (never dlclose'd: a thread of theirs may still be finishing).
 *
 * Built by Driver::buildApk() with the dev options: PHPN_DEV_PORT, PHPN_DEV_HOSTS (tried in order, the last
 * one that answered first), PHPN_DEV_BUILD (build id of the bundled payload, "<session>-<n>"). */
#include <android/log.h>
#include <android/looper.h>
#include <android/native_activity.h>
#include <dirent.h>
#include <dlfcn.h>
#include <pthread.h>
#include <stdbool.h>
#include <sys/stat.h>

#include "dev_http.h"

#ifndef PHPN_DEV_PORT
#define PHPN_DEV_PORT 8100
#endif
#ifndef PHPN_DEV_HOSTS
#define PHPN_DEV_HOSTS "127.0.0.1,10.0.2.2"
#endif
#ifndef PHPN_DEV_BUILD
#define PHPN_DEV_BUILD "dev-0"
#endif
#ifndef PHPN_DEV_PAYLOAD
#define PHPN_DEV_PAYLOAD "libphpnapp.so"
#endif
#ifndef PHPN_DEV_POLL_MS
#define PHPN_DEV_POLL_MS 500
#endif

#define LOGI(...) __android_log_print(ANDROID_LOG_INFO, "phpn", __VA_ARGS__)

typedef void (*create_fn)(ANativeActivity *, void *, size_t);
typedef bool (*finished_fn)(void);

/* ---- main thread only ---- */
static ANativeActivity *g_act; /* NULL between onDestroy and the next onCreate */
static ANativeActivityCallbacks pay; /* callbacks registered by the running payload */
static void *pay_lib;
static create_fn pay_create;
static ANativeWindow *g_win;
static AInputQueue *g_queue;
static ARect g_rect; /* the last content rect (handed to a new payload) */
static bool g_has_rect;
static bool g_resumed;

/* ---- shared with the poller (under mu) ---- */
static pthread_mutex_t mu = PTHREAD_MUTEX_INITIALIZER;
static char cur_build[96] = PHPN_DEV_BUILD; /* the running payload */
static char ready_build[96]; /* downloaded, waiting for the main thread */
static char bad_build[96]; /* could not be loaded: not downloaded again */
static char dev_dir[512];
static char session[96];
static int wake_fd[2] = {-1, -1};

/* ---------- forwarding the activity callbacks to the payload ---------- */
#define FWD(name, ...) do { if (pay.name) pay.name(__VA_ARGS__); } while (0)

static void on_start(ANativeActivity *a) { FWD(onStart, a); }
static void on_resume(ANativeActivity *a) { g_resumed = true; FWD(onResume, a); }
static void on_pause(ANativeActivity *a) { g_resumed = false; FWD(onPause, a); }
static void on_stop(ANativeActivity *a) { FWD(onStop, a); }
static void on_focus(ANativeActivity *a, int f) { FWD(onWindowFocusChanged, a, f); }
static void on_config(ANativeActivity *a) { FWD(onConfigurationChanged, a); }
static void on_low_memory(ANativeActivity *a) { FWD(onLowMemory, a); }
static void on_content_rect(ANativeActivity *a, const ARect *r) {
    g_rect = *r;
    g_has_rect = true;
    FWD(onContentRectChanged, a, r);
}
static void on_win_resized(ANativeActivity *a, ANativeWindow *w) { FWD(onNativeWindowResized, a, w); }
static void on_win_redraw(ANativeActivity *a, ANativeWindow *w) { FWD(onNativeWindowRedrawNeeded, a, w); }

static void *on_save(ANativeActivity *a, size_t *n) {
    *n = 0;
    return pay.onSaveInstanceState ? pay.onSaveInstanceState(a, n) : NULL;
}

static void on_win_created(ANativeActivity *a, ANativeWindow *w) { g_win = w; FWD(onNativeWindowCreated, a, w); }
static void on_win_destroyed(ANativeActivity *a, ANativeWindow *w) { FWD(onNativeWindowDestroyed, a, w); g_win = NULL; }
static void on_queue_created(ANativeActivity *a, AInputQueue *q) { g_queue = q; FWD(onInputQueueCreated, a, q); }
static void on_queue_destroyed(ANativeActivity *a, AInputQueue *q) { FWD(onInputQueueDestroyed, a, q); g_queue = NULL; }

static void on_destroy(ANativeActivity *a) {
    g_act = NULL;
    g_win = NULL;
    g_queue = NULL;
    FWD(onDestroy, a); /* may exit the process if the program has finished */
}

static void install_callbacks(ANativeActivity *a) {
    ANativeActivityCallbacks *c = a->callbacks;
    c->onStart = on_start;
    c->onResume = on_resume;
    c->onSaveInstanceState = on_save;
    c->onPause = on_pause;
    c->onStop = on_stop;
    c->onDestroy = on_destroy;
    c->onWindowFocusChanged = on_focus;
    c->onNativeWindowCreated = on_win_created;
    c->onNativeWindowResized = on_win_resized;
    c->onNativeWindowRedrawNeeded = on_win_redraw;
    c->onNativeWindowDestroyed = on_win_destroyed;
    c->onInputQueueCreated = on_queue_created;
    c->onInputQueueDestroyed = on_queue_destroyed;
    c->onContentRectChanged = on_content_rect;
    c->onConfigurationChanged = on_config;
    c->onLowMemory = on_low_memory;
}

/* the payload's onCreate writes its callbacks into the activity: keep them, put ours back */
static void payload_create(ANativeActivity *a) {
    memset(a->callbacks, 0, sizeof *a->callbacks);
    pay_create(a, NULL, 0);
    pay = *a->callbacks;
    install_callbacks(a);
}

/* ---------- swapping payloads (main thread) ---------- */
static void stop_payload(void) {
    finished_fn fin = (finished_fn)dlsym(pay_lib, "phpn_dev_finished");
    if (g_queue) FWD(onInputQueueDestroyed, g_act, g_queue);
    if (g_win) FWD(onNativeWindowDestroyed, g_act, g_win);
    volatile bool *swapping = (volatile bool *)dlsym(pay_lib, "phpn_dev_swapping");
    if (swapping) *swapping = true; /* its onDestroy must not exit the process when the program finishes */
    if (!(fin && fin())) FWD(onDestroy, g_act); /* the program gets "close" and saves its state */
    for (int i = 0; fin && !fin() && i < 300; i++) usleep(10000);
    if (fin && !fin()) LOGI("hot reload: the previous build is still running after 3 s — starting the new one anyway");
    memset(&pay, 0, sizeof pay);
}

static void start_payload(void *lib, create_fn create) {
    pay_lib = lib;
    pay_create = create;
    payload_create(g_act);
    /* hand over what the old payload had: the same order as the system (resume, input queue, window) */
    if (g_resumed) FWD(onResume, g_act);
    if (g_queue) FWD(onInputQueueCreated, g_act, g_queue);
    if (g_win) FWD(onNativeWindowCreated, g_act, g_win);
    if (g_has_rect) FWD(onContentRectChanged, g_act, &g_rect); /* the UI's area (without the system bars) */
}

static void payload_path(char *out, size_t cap, const char *build) {
    snprintf(out, cap, "%s/app-%s.so", dev_dir, build);
}

/* downloaded payloads and state files of other builds/sessions are removed */
static void cleanup(const char *keep_build) {
    DIR *d = opendir(dev_dir);
    if (!d) return;
    char keep_so[160], keep_state[160], p[1024];
    snprintf(keep_so, sizeof keep_so, "app-%s.so", keep_build);
    snprintf(keep_state, sizeof keep_state, "state-%s.json", session);
    struct dirent *e;
    while ((e = readdir(d))) {
        const char *n = e->d_name;
        bool so = strncmp(n, "app-", 4) == 0 && strcmp(n, keep_so) != 0;
        bool st = strncmp(n, "state-", 6) == 0 && strcmp(n, keep_state) != 0;
        if (so || st) {
            snprintf(p, sizeof p, "%s/%s", dev_dir, n);
            unlink(p);
        }
    }
    closedir(d);
}

static int on_wake(int fd, int events, void *data) {
    (void)events; (void)data;
    char c;
    while (read(fd, &c, 1) == 1) {}
    if (!g_act) return 1; /* no activity: swapped at the next onCreate */
    char build[96];
    pthread_mutex_lock(&mu);
    snprintf(build, sizeof build, "%s", ready_build);
    pthread_mutex_unlock(&mu);
    if (!build[0]) return 1;
    char path[700];
    payload_path(path, sizeof path, build);
    void *lib = dlopen(path, RTLD_NOW | RTLD_LOCAL);
    create_fn create = lib ? (create_fn)dlsym(lib, "ANativeActivity_onCreate") : NULL;
    pthread_mutex_lock(&mu);
    ready_build[0] = 0;
    if (!create) snprintf(bad_build, sizeof bad_build, "%s", build);
    /* current from now on: the poller must not download it again while the old build is stopping */
    else snprintf(cur_build, sizeof cur_build, "%s", build);
    pthread_mutex_unlock(&mu);
    if (!create) {
        LOGI("hot reload: cannot load build %s: %s", build, lib ? "no ANativeActivity_onCreate" : dlerror());
        return 1;
    }
    stop_payload();
    start_payload(lib, create);
    /* the next cold start of the app (in this session) starts from this build */
    char cur[600];
    snprintf(cur, sizeof cur, "%s/current", dev_dir);
    FILE *f = fopen(cur, "w");
    if (f) {
        fputs(build, f);
        fclose(f);
    }
    cleanup(build);
    LOGI("hot reload: build %s", build);
    return 1;
}

/* ---------- poller thread ---------- */
static bool valid_build(const char *b) {
    if (!*b) return false;
    for (; *b; b++) {
        if (!((*b >= 'a' && *b <= 'z') || (*b >= 'A' && *b <= 'Z') || (*b >= '0' && *b <= '9') || *b == '-')) return false;
    }
    return true;
}

static void *poller(void *arg) {
    (void)arg;
    char hosts[512], *host[8];
    int nh = 0, good = 0;
    snprintf(hosts, sizeof hosts, "%s", PHPN_DEV_HOSTS);
    for (char *s = strtok(hosts, ","); s && nh < 8; s = strtok(NULL, ",")) host[nh++] = s;
    bool online = false;
    for (;;) {
        usleep(PHPN_DEV_POLL_MS * 1000);
        char body[1024];
        int status = -1, h = good;
        for (int k = 0; k < nh && status != 200; k++) {
            h = (good + k) % nh;
            status = phpn_dev_get(host[h], PHPN_DEV_PORT, "/__phpn/build", 700, -1, body, sizeof body);
        }
        if (status != 200) {
            if (online) LOGI("hot reload: dev server lost (port %d)", PHPN_DEV_PORT);
            online = false;
            continue;
        }
        if (!online) LOGI("hot reload: connected to %s:%d", host[h], PHPN_DEV_PORT);
        online = true;
        good = h;
        char build[96];
        if (!phpn_dev_json_str(body, "build", build, sizeof build) || !valid_build(build)) continue;
        pthread_mutex_lock(&mu);
        bool skip = !strcmp(build, cur_build) || !strcmp(build, bad_build) || !strcmp(build, ready_build);
        pthread_mutex_unlock(&mu);
        if (skip) continue;
        char path[700], tmp[720], url[160];
        payload_path(path, sizeof path, build);
        snprintf(tmp, sizeof tmp, "%s.part", path);
        snprintf(url, sizeof url, "/__phpn/app-%s.so", build);
        int fd = open(tmp, O_WRONLY | O_CREAT | O_TRUNC | O_CLOEXEC, 0600);
        if (fd < 0) continue;
        status = phpn_dev_get(host[h], PHPN_DEV_PORT, url, 700, fd, NULL, 0);
        close(fd);
        if (status != 200 || chmod(tmp, 0500) != 0 || rename(tmp, path) != 0) {
            unlink(tmp);
            continue;
        }
        pthread_mutex_lock(&mu);
        snprintf(ready_build, sizeof ready_build, "%s", build);
        pthread_mutex_unlock(&mu);
        if (write(wake_fd[1], "r", 1) != 1) LOGI("hot reload: wake failed");
    }
    return NULL;
}

/* ---------- start ---------- */
static void *open_payload(const char *build, create_fn *create) {
    char path[700];
    if (build) payload_path(path, sizeof path, build);
    void *lib = dlopen(build ? path : PHPN_DEV_PAYLOAD, RTLD_NOW | RTLD_LOCAL);
    *create = lib ? (create_fn)dlsym(lib, "ANativeActivity_onCreate") : NULL;
    if (!*create) LOGI("hot reload: cannot load %s: %s", build ? path : PHPN_DEV_PAYLOAD, lib ? "no ANativeActivity_onCreate" : dlerror());
    return *create ? lib : NULL;
}

static bool first_start(ANativeActivity *a) {
    snprintf(dev_dir, sizeof dev_dir, "%s/phpn-dev", a->internalDataPath ? a->internalDataPath : "/data/local/tmp");
    mkdir(dev_dir, 0700);
    snprintf(session, sizeof session, "%s", PHPN_DEV_BUILD);
    char *dash = strrchr(session, '-');
    if (dash) *dash = 0;
    /* app state survives reloads and app restarts within one `phpn dev` session */
    char state[700];
    snprintf(state, sizeof state, "%s/state-%s.json", dev_dir, session);
    setenv("PHPN_DEV_STATE", state, 1);
    /* the newest build downloaded in this session, if any (the bundled one is older) */
    char cur[600], build[96] = "";
    snprintf(cur, sizeof cur, "%s/current", dev_dir);
    FILE *f = fopen(cur, "r");
    if (f) {
        if (!fgets(build, sizeof build, f)) build[0] = 0;
        fclose(f);
    }
    size_t sl = strlen(session);
    bool ours = valid_build(build) && strncmp(build, session, sl) == 0 && build[sl] == '-';
    if (!ours) unlink(cur); /* left by another session */
    void *lib = NULL;
    create_fn create = NULL;
    if (ours && (lib = open_payload(build, &create))) {
        snprintf(cur_build, sizeof cur_build, "%s", build);
    } else if ((lib = open_payload(NULL, &create))) {
        snprintf(cur_build, sizeof cur_build, "%s", PHPN_DEV_BUILD);
    } else {
        return false;
    }
    cleanup(cur_build);
    pay_lib = lib;
    pay_create = create;
    if (pipe(wake_fd) != 0) return true; /* runs, without hot reload */
    fcntl(wake_fd[0], F_SETFL, O_NONBLOCK);
    fcntl(wake_fd[0], F_SETFD, FD_CLOEXEC);
    fcntl(wake_fd[1], F_SETFD, FD_CLOEXEC);
    ALooper_addFd(ALooper_forThread(), wake_fd[0], ALOOPER_POLL_CALLBACK, ALOOPER_EVENT_INPUT, on_wake, NULL);
    pthread_t t;
    pthread_create(&t, NULL, poller, NULL);
    pthread_detach(t);
    LOGI("hot reload: build %s, dev server port %d (%s)", cur_build, PHPN_DEV_PORT, PHPN_DEV_HOSTS);
    return true;
}

__attribute__((visibility("default"))) void ANativeActivity_onCreate(ANativeActivity *a, void *saved, size_t saved_size) {
    (void)saved; (void)saved_size;
    g_act = a;
    g_win = NULL;
    g_queue = NULL;
    g_has_rect = false;
    g_resumed = false;
    install_callbacks(a);
    if (!pay_lib && !first_start(a)) {
        ANativeActivity_finish(a);
        return;
    }
    payload_create(a);
    pthread_mutex_lock(&mu);
    bool pending = ready_build[0] != 0;
    pthread_mutex_unlock(&mu);
    if (pending && write(wake_fd[1], "r", 1) != 1) LOGI("hot reload: wake failed");
}
