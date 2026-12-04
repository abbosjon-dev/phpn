/* phpn UI: Android platform (NativeActivity, no Java code).
 *
 * Architecture (our own, without android_native_app_glue):
 *   - main (UI) thread: ANativeActivity callbacks — window/input queue created/destroyed, pause, destroy;
 *   - app thread: the PHP program (phpn_app_main). __ui_poll() waits on the command pipe and the
 *     input queue via this thread's ALooper; __ui_present() copies the software renderer buffer to the ANativeWindow.
 * Window/queue pointers are under a mutex: once the main thread sets them to NULL, the app thread won't touch them.
 * Coordinates: physical pixel / density (dpi/160) = logical pixel (same sizes as desktop).
 * Content rect: the window's surface spans the whole screen (also under the status and navigation bars); the UI is
 * laid out in the content rect the activity reports (onContentRectChanged: without the system bars, and without the
 * soft keyboard — adjustResize), the bands outside it repeat the UI's edge pixels. */
#include "ui_platform.h"

#include <android/configuration.h>
#include <android/input.h>
#include <android/keycodes.h>
#include <android/log.h>
#include <android/looper.h>
#include <android/native_activity.h>
#include <android/native_window.h>
#include <errno.h>
#include <jni.h>
#include <pthread.h>
#include <setjmp.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <time.h>
#include <unistd.h>

#define TAG "phpn"
#define LOGI(...) __android_log_print(ANDROID_LOG_INFO, TAG, __VA_ARGS__)

extern int phpn_app_main(int argc, char **argv);
extern jmp_buf *phpn_exit_jmp;

enum { ID_CMD = 1, ID_INPUT = 2 };
enum { CMD_WINDOW = 1, CMD_RESIZE, CMD_REDRAW, CMD_DESTROY, CMD_PAUSE, CMD_RESUME };

static ANativeActivity *g_act;
static pthread_mutex_t mu = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t cv = PTHREAD_COND_INITIALIZER;
static ANativeWindow *g_win;       /* under mu */
static ARect g_rect;               /* under mu: content rect in window coordinates (empty: the whole window) */
static int ui_ox, ui_oy;           /* app thread: the UI's offset in the window (input coordinates) */
static AInputQueue *g_queue;       /* under mu */
static ALooper *g_looper;          /* the app thread's looper (set under mu) */
static int cmd_pipe[2] = {-1, -1};
static bool app_running, app_finished, destroyed;
static JNIEnv *app_env;
static Value pending;
static bool has_pending;

/* ---------- main thread -> app thread ---------- */
static void send_cmd(char c) {
    if (cmd_pipe[1] >= 0 && write(cmd_pipe[1], &c, 1) != 1) LOGI("failed to send command: %d", c);
}

static void on_window_created(ANativeActivity *a, ANativeWindow *w) {
    (void)a;
    ANativeWindow_setBuffersGeometry(w, 0, 0, WINDOW_FORMAT_RGBA_8888);
    pthread_mutex_lock(&mu);
    g_win = w;
    pthread_cond_broadcast(&cv);
    pthread_mutex_unlock(&mu);
    send_cmd(CMD_WINDOW);
}

static void on_window_destroyed(ANativeActivity *a, ANativeWindow *w) {
    (void)a; (void)w;
    pthread_mutex_lock(&mu); /* waits for present() to finish */
    g_win = NULL;
    pthread_mutex_unlock(&mu);
}

static void on_window_resized(ANativeActivity *a, ANativeWindow *w) { (void)a; (void)w; send_cmd(CMD_RESIZE); }
static void on_redraw_needed(ANativeActivity *a, ANativeWindow *w) { (void)a; (void)w; send_cmd(CMD_REDRAW); }
static void on_content_rect(ANativeActivity *a, const ARect *r) {
    (void)a;
    pthread_mutex_lock(&mu);
    g_rect = *r;
    pthread_mutex_unlock(&mu);
    send_cmd(CMD_RESIZE);
}
static void on_config_changed(ANativeActivity *a) { (void)a; send_cmd(CMD_RESIZE); }
static void on_pause(ANativeActivity *a) { (void)a; send_cmd(CMD_PAUSE); }
static void on_resume(ANativeActivity *a) { (void)a; send_cmd(CMD_RESUME); }

static void on_input_created(ANativeActivity *a, AInputQueue *q) {
    (void)a;
    pthread_mutex_lock(&mu);
    g_queue = q;
    if (g_looper) AInputQueue_attachLooper(q, g_looper, ID_INPUT, NULL, NULL);
    pthread_mutex_unlock(&mu);
}

static void on_input_destroyed(ANativeActivity *a, AInputQueue *q) {
    (void)a;
    pthread_mutex_lock(&mu);
    if (g_looper) AInputQueue_detachLooper(q);
    g_queue = NULL;
    pthread_mutex_unlock(&mu);
}

static void on_destroy(ANativeActivity *a) {
    (void)a;
    destroyed = true;
    send_cmd(CMD_DESTROY);
    /* if the PHP program has finished, exit the process: the runtime starts from a clean state next launch */
    if (app_finished) exit(0);
}

/* ---------- stdout/stderr -> logcat ---------- */
static void *log_thread(void *arg) {
    int fd = (int)(intptr_t)arg;
    char buf[1024];
    size_t n = 0;
    for (;;) {
        ssize_t r = read(fd, buf + n, sizeof buf - 1 - n);
        if (r <= 0) break;
        n += (size_t)r;
        char *nl;
        while ((nl = memchr(buf, '\n', n)) || n == sizeof buf - 1) {
            size_t len = nl ? (size_t)(nl - buf) : n;
            buf[len] = 0;
            __android_log_write(ANDROID_LOG_INFO, TAG, buf);
            size_t used = nl ? len + 1 : n;
            memmove(buf, buf + used, n - used);
            n -= used;
        }
    }
    return NULL;
}

static void redirect_stdio(void) {
    /* phpn dev (runtime/android/dev_loader.c): a reloaded build shares the process — stdout already goes to logcat */
    if (getenv("PHPN_STDIO_LOGCAT")) return;
    setenv("PHPN_STDIO_LOGCAT", "1", 1);
    int p[2];
    if (pipe(p) != 0) return;
    setvbuf(stdout, NULL, _IOLBF, 0);
    setvbuf(stderr, NULL, _IONBF, 0);
    dup2(p[1], 1);
    dup2(p[1], 2);
    pthread_t t;
    pthread_create(&t, NULL, log_thread, (void *)(intptr_t)p[0]);
    pthread_detach(t);
}

/* phpn dev (dev_loader.c): true once the PHP program has returned — the next build may take over the window */
__attribute__((visibility("default"))) bool phpn_dev_finished(void) { return app_finished; }

/* ---------- app thread ---------- */
static void *app_thread(void *arg) {
    (void)arg;
    jmp_buf jb;
    phpn_exit_jmp = &jb;
    if (setjmp(jb) == 0) {
        char *argv[] = {"phpn-app", NULL};
        phpn_app_main(1, argv);
    }
    phpn_exit_jmp = NULL;
    fflush(stdout);
    app_finished = true;
    if (app_env) (*g_act->vm)->DetachCurrentThread(g_act->vm);
    if (!destroyed) ANativeActivity_finish(g_act);
    return NULL;
}

__attribute__((visibility("default"))) void ANativeActivity_onCreate(ANativeActivity *act, void *saved, size_t saved_size) {
    (void)saved; (void)saved_size;
    g_act = act;
    act->callbacks->onNativeWindowCreated = on_window_created;
    act->callbacks->onNativeWindowDestroyed = on_window_destroyed;
    act->callbacks->onNativeWindowResized = on_window_resized;
    act->callbacks->onNativeWindowRedrawNeeded = on_redraw_needed;
    act->callbacks->onContentRectChanged = on_content_rect;
    act->callbacks->onConfigurationChanged = on_config_changed;
    act->callbacks->onInputQueueCreated = on_input_created;
    act->callbacks->onInputQueueDestroyed = on_input_destroyed;
    act->callbacks->onPause = on_pause;
    act->callbacks->onResume = on_resume;
    act->callbacks->onDestroy = on_destroy;
    destroyed = false;
    if (app_running) return; /* runtime state is global — the program runs once per process */
    app_running = true;
    if (pipe(cmd_pipe) != 0) LOGI("pipe: %s", strerror(errno));
    redirect_stdio();
    if (act->internalDataPath) {
        mkdir(act->internalDataPath, 0700); /* not created until first use on some versions */
        setenv("TMPDIR", act->internalDataPath, 1);
        /* relative paths (app.db, caches) live in the app's private files dir, as on iOS (Documents) and web (/data) */
        if (chdir(act->internalDataPath) != 0) LOGI("chdir(%s): %s", act->internalDataPath, strerror(errno));
    }
    pthread_attr_t attr;
    pthread_attr_init(&attr);
    pthread_attr_setstacksize(&attr, 16 << 20); /* 16 MB for deep recursion */
    pthread_attr_setdetachstate(&attr, PTHREAD_CREATE_DETACHED);
    pthread_t t;
    pthread_create(&t, &attr, app_thread, NULL);
    pthread_attr_destroy(&attr);
}

/* ---------- platform interface (on the app thread) ---------- */
/* the UI's box in a window of ww x wh: the content rect if it is valid, else the whole window (under mu) */
static void content_box(int ww, int wh, int *x, int *y, int *w, int *h) {
    ARect r = g_rect;
    if (r.left < 0) r.left = 0;
    if (r.top < 0) r.top = 0;
    if (r.right > ww) r.right = ww;
    if (r.bottom > wh) r.bottom = wh;
    if (r.right - r.left < 32 || r.bottom - r.top < 32) r = (ARect){0, 0, ww, wh};
    *x = r.left, *y = r.top, *w = r.right - r.left, *h = r.bottom - r.top;
}

static void sync_size(void) {
    pthread_mutex_lock(&mu);
    if (g_win) {
        int x, y, w, h;
        content_box(ANativeWindow_getWidth(g_win), ANativeWindow_getHeight(g_win), &x, &y, &w, &h);
        if (w != ui_pw || h != ui_ph || x != ui_ox || y != ui_oy) {
            ui_resize(w, h);
            ui_ox = x, ui_oy = y;
            LOGI("UI: %dx%d pixels at %d,%d, density %.2f", w, h, x, y, ui_scale);
        }
    }
    pthread_mutex_unlock(&mu);
}

bool ui_plat_open(const char *title, int w, int h) {
    (void)title; (void)w; (void)h;
    AConfiguration *cfg = AConfiguration_new();
    AConfiguration_fromAssetManager(cfg, g_act->assetManager);
    int dpi = AConfiguration_getDensity(cfg);
    AConfiguration_delete(cfg);
    const char *s = getenv("PHPN_UI_SCALE");
    ui_scale = s && atof(s) > 0 ? atof(s) : (dpi > 0 && dpi != ACONFIGURATION_DENSITY_ANY ? dpi / 160.0 : 1.0);
    (*g_act->vm)->AttachCurrentThread(g_act->vm, &app_env, NULL);
    phpn_gc_add_root(&pending, sizeof pending);

    /* ALLOW_NON_CALLBACKS: the command pipe and the input queue are polled by identifier (no callbacks) */
    ALooper *lp = ALooper_prepare(ALOOPER_PREPARE_ALLOW_NON_CALLBACKS);
    ALooper_addFd(lp, cmd_pipe[0], ID_CMD, ALOOPER_EVENT_INPUT, NULL, NULL);
    pthread_mutex_lock(&mu);
    g_looper = lp;
    if (g_queue) AInputQueue_attachLooper(g_queue, lp, ID_INPUT, NULL, NULL);
    /* the window may not exist yet — wait up to 10 seconds */
    struct timespec ts;
    clock_gettime(CLOCK_REALTIME, &ts);
    ts.tv_sec += 10;
    while (!g_win && !destroyed) if (pthread_cond_timedwait(&cv, &mu, &ts) == ETIMEDOUT) break;
    /* no window yet (the app was started in the background, or a hot reload raced the surface): keep running,
     * CMD_WINDOW brings it — only an activity already destroyed is an error */
    bool ok = g_win != NULL || !destroyed;
    pthread_mutex_unlock(&mu);
    sync_size();
    if (!ui_px) {
        ui_resize((int)(w * ui_scale), (int)(h * ui_scale));
        LOGI("UI: no window yet, %dx%d pixels, density %.2f", ui_pw, ui_ph, ui_scale);
    }
    return ok;
}

void ui_plat_present(void) {
    pthread_mutex_lock(&mu);
    if (g_win) {
        ANativeWindow_Buffer b;
        if (ANativeWindow_lock(g_win, &b, NULL) == 0) {
            /* the UI at (ui_ox, ui_oy); outside it (system bars) the nearest edge pixel of the UI */
            for (int y = 0; y < b.height && ui_pw > 0 && ui_ph > 0; y++) {
                uint32_t *dst = (uint32_t *)b.bits + (size_t)y * (size_t)b.stride;
                int sy = y - ui_oy < 0 ? 0 : y - ui_oy >= ui_ph ? ui_ph - 1 : y - ui_oy;
                const uint32_t *src = ui_px + (size_t)sy * (size_t)ui_pw;
                for (int x = 0; x < b.width; x++) {
                    int sx = x - ui_ox < 0 ? 0 : x - ui_ox >= ui_pw ? ui_pw - 1 : x - ui_ox;
                    uint32_t p = src[sx]; /* 0xAARRGGBB -> R,G,B,A in memory */
                    dst[x] = 0xFF000000u | ((p & 0xFF) << 16) | (p & 0xFF00) | ((p >> 16) & 0xFF);
                }
            }
            ANativeWindow_unlockAndPost(g_win);
        }
    }
    pthread_mutex_unlock(&mu);
}

void ui_plat_keyboard(bool show) {
    if (show) ANativeActivity_showSoftInput(g_act, ANATIVEACTIVITY_SHOW_SOFT_INPUT_FORCED);
    else ANativeActivity_hideSoftInput(g_act, 0);
}

static int unicode_char(int keycode, int meta) {
    if (!app_env) return 0;
    JNIEnv *env = app_env;
    jclass kc = (*env)->FindClass(env, "android/view/KeyEvent");
    if (!kc) { (*env)->ExceptionClear(env); return 0; }
    jmethodID ctor = (*env)->GetMethodID(env, kc, "<init>", "(II)V");
    jmethodID guc = (*env)->GetMethodID(env, kc, "getUnicodeChar", "(I)I");
    jobject ke = (*env)->NewObject(env, kc, ctor, AKEY_EVENT_ACTION_DOWN, keycode);
    int uc = (*env)->CallIntMethod(env, ke, guc, meta);
    (*env)->DeleteLocalRef(env, ke);
    (*env)->DeleteLocalRef(env, kc);
    return uc;
}

static Value key_event(const char *name, const char *text) {
    Value e = ui_event("key");
    ui_event_set(e, "key", name ? phpn_str_cstr(name) : PHPN_NULL);
    ui_event_set(e, "ctrl", phpn_bool(false));
    if (text) ui_event_set(e, "text", phpn_str_cstr(text));
    return e;
}

/* one input event -> PHP event (or NULL), *handled — for returning to the system */
static bool convert_input(AInputEvent *ev, Value *out, int *handled) {
    *handled = 0;
    if (AInputEvent_getType(ev) == AINPUT_EVENT_TYPE_MOTION) {
        int action = AMotionEvent_getAction(ev) & AMOTION_EVENT_ACTION_MASK;
        double x = AMotionEvent_getX(ev, 0) - ui_ox, y = AMotionEvent_getY(ev, 0) - ui_oy; /* window -> UI */
        *handled = 1;
        if (action == AMOTION_EVENT_ACTION_DOWN) { *out = ui_pointer_event("down", x, y); return true; }
        if (action == AMOTION_EVENT_ACTION_UP) {
            *out = ui_pointer_event("up", x, y);
            pending = ui_pointer_event("move", -1000, -1000); /* finger lifted: no hover */
            has_pending = true;
            return true;
        }
        if (action == AMOTION_EVENT_ACTION_MOVE) { *out = ui_pointer_event("move", x, y); return true; }
        return false;
    }
    if (AInputEvent_getType(ev) == AINPUT_EVENT_TYPE_KEY && AKeyEvent_getAction(ev) == AKEY_EVENT_ACTION_DOWN) {
        int code = AKeyEvent_getKeyCode(ev);
        *handled = 1;
        switch (code) {
        case AKEYCODE_BACK: *out = ui_event("back"); return true;
        case AKEYCODE_DEL: *out = key_event("Backspace", NULL); return true;
        case AKEYCODE_FORWARD_DEL: *out = key_event("Delete", NULL); return true;
        case AKEYCODE_ENTER: case AKEYCODE_NUMPAD_ENTER: *out = key_event("Enter", NULL); return true;
        case AKEYCODE_TAB: *out = key_event("Tab", NULL); return true;
        case AKEYCODE_ESCAPE: *out = key_event("Escape", NULL); return true;
        case AKEYCODE_DPAD_LEFT: *out = key_event("Left", NULL); return true;
        case AKEYCODE_DPAD_RIGHT: *out = key_event("Right", NULL); return true;
        case AKEYCODE_DPAD_UP: *out = key_event("Up", NULL); return true;
        case AKEYCODE_DPAD_DOWN: *out = key_event("Down", NULL); return true;
        case AKEYCODE_VOLUME_UP: case AKEYCODE_VOLUME_DOWN: case AKEYCODE_VOLUME_MUTE: *handled = 0; return false;
        }
        int uc = unicode_char(code, AKeyEvent_getMetaState(ev));
        if (uc > 0) {
            char t[5] = {0};
            if (uc < 0x80) t[0] = (char)uc;
            else if (uc < 0x800) { t[0] = (char)(0xC0 | (uc >> 6)); t[1] = (char)(0x80 | (uc & 63)); }
            else { t[0] = (char)(0xE0 | (uc >> 12)); t[1] = (char)(0x80 | ((uc >> 6) & 63)); t[2] = (char)(0x80 | (uc & 63)); }
            *out = key_event(NULL, t);
            return true;
        }
        *handled = 0;
    }
    return false;
}

Value ui_plat_poll(int timeout_ms) {
    if (has_pending) { has_pending = false; return pending; }
    int id, events;
    void *data;
    while ((id = ALooper_pollOnce(timeout_ms, NULL, &events, &data)) >= 0) {
        if (id == ID_CMD) {
            char c = 0;
            if (read(cmd_pipe[0], &c, 1) != 1) continue;
            switch (c) {
            case CMD_WINDOW:
            case CMD_RESIZE: {
                int ow = ui_pw, oh = ui_ph;
                sync_size();
                if (ui_pw != ow || ui_ph != oh) {
                    int lw, lh;
                    ui_logical_size(&lw, &lh);
                    Value e = ui_event("resize");
                    ui_event_set(e, "w", phpn_int(lw));
                    ui_event_set(e, "h", phpn_int(lh));
                    return e;
                }
                return ui_event("expose");
            }
            case CMD_REDRAW:
            case CMD_RESUME: return ui_event("expose");
            case CMD_DESTROY: return ui_event("close");
            default: continue;
            }
        }
        if (id == ID_INPUT) {
            Value out = PHPN_NULL;
            bool got = false;
            pthread_mutex_lock(&mu);
            AInputEvent *ev = NULL;
            while (!got && g_queue && AInputQueue_getEvent(g_queue, &ev) >= 0) {
                if (AInputQueue_preDispatchEvent(g_queue, ev)) continue; /* the IME handled it itself */
                int handled = 0;
                got = convert_input(ev, &out, &handled);
                AInputQueue_finishEvent(g_queue, ev, handled);
            }
            pthread_mutex_unlock(&mu);
            if (got) return out;
        }
        timeout_ms = 0; /* check the remaining ready sources without waiting */
    }
    return PHPN_NULL;
}

void ui_plat_close(void) {
    ui_plat_keyboard(false);
}
