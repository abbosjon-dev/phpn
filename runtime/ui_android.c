/* phpn UI: Android platform (NativeActivity; Java code only for platform views).
 *
 * Architecture (our own, without android_native_app_glue):
 *   - main (UI) thread: ANativeActivity callbacks — window/input queue created/destroyed, pause, destroy;
 *   - app thread: the PHP program (phpn_app_main). __ui_poll() waits on the command pipe and the
 *     input queue via this thread's ALooper; __ui_present() copies the software renderer buffer to the ANativeWindow
 *     (only the damaged part, when the window kept the previous frame).
 * Window/queue pointers are under a mutex: once the main thread sets them to NULL, the app thread won't touch them.
 * Coordinates: physical pixel / density (dpi/160) = logical pixel (same sizes as desktop).
 * Content rect: the window's surface spans the whole screen (also under the status and navigation bars); the UI is
 * laid out in the content rect the activity reports (onContentRectChanged: without the system bars, and without the
 * soft keyboard — adjustResize), the bands outside it repeat the UI's edge pixels. The system bars' icons follow
 * those pixels: dark icons over a light band (light theme), light icons over a dark one — set with JNI on the main
 * thread (Window's WindowInsetsController on API 30+, View.setSystemUiVisibility flags before) whenever it changes.
 * Soft keyboard: NativeActivity's own view has no input connection, so the IME's committed text would reach the input
 * queue only as key events (non-ASCII text is lost on the way). Instead a hidden EditText (created with JNI, never
 * drawn: the native code owns the surface) takes the focus while the keyboard is up; the main thread reads its text
 * every few ms and hands the difference (typed text, backspaces — also for composing and autocorrect) to the app
 * thread. IME composition: the EditText's composing span (BaseInputConnection.getComposingSpanStart/End) is left
 * out of that difference and sent as "compose" events instead (the app draws it underlined at its caret); the text
 * is typed when the IME commits it. Key events the IME sends (Enter/the action key, Backspace in an empty field) still come through the input
 * queue; the text typed before them is flushed first, so the order is kept.
 * Platform views ({webview}, {video}: ui_pview.c): runtime/android/pview/PlatformViews.java (in classes.dex when the
 * app uses them) shows each one in a PopupWindow over the activity; the app thread queues create/move/remove requests,
 * the main thread runs them, the Java side reports events back through a JNI native. Without the class: fallback.
 * Map tiles ({map}: lib/View.php draws OSM raster tiles itself): ui_tiles.c's worker threads fetch them through
 * http_prepare/http_get below, which call the static PlatformViews.fetch (HttpURLConnection, the system's TLS) — no
 * HTTP library in the APK. Without the class the map shows its offline fallback. */
#include "ui_platform.h"
#include "ui_image.h"

#include <android/configuration.h>
#include <android/input.h>
#include <android/keycodes.h>
#include <android/log.h>
#include <android/looper.h>
#include <android/native_activity.h>
#include <android/native_window.h>
#include <errno.h>
#include <fcntl.h>
#include <jni.h>
#include <math.h>
#include <pthread.h>
#include <setjmp.h>
#include <stdarg.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <sys/system_properties.h>
#include <sys/timerfd.h>
#include <time.h>
#include <unistd.h>

#define TAG "phpn"
#define LOGI(...) __android_log_print(ANDROID_LOG_INFO, TAG, __VA_ARGS__)

extern int phpn_app_main(int argc, char **argv);
extern jmp_buf *phpn_exit_jmp;

enum { ID_CMD = 1, ID_INPUT = 2 };
enum { CMD_WINDOW = 1, CMD_RESIZE, CMD_REDRAW, CMD_DESTROY, CMD_PAUSE, CMD_RESUME, CMD_TEXT, CMD_PVIEW };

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
/* events waiting to be returned by ui_plat_poll (a GC root) */
#define PQ_CAP 256
static Value pq[PQ_CAP];
static int pq_head, pq_n;

static void pq_push(Value v) {
    if (pq_n < PQ_CAP) pq[(pq_head + pq_n++) % PQ_CAP] = v;
}
static Value pq_pop(void) {
    Value v = pq[pq_head];
    pq[pq_head] = PHPN_NULL;
    pq_head = (pq_head + 1) % PQ_CAP;
    pq_n--;
    return v;
}

/* app thread -> main thread requests (bars, keyboard), read by on_main_wake */
static int main_pipe[2] = {-1, -1};
static int req_kb;      /* 1: show, 2: hide, 0: none (atomic) */
static int req_bars = -1; /* bit 1: light status bar, bit 2: light navigation bar; -1: none (atomic) */
static int sent_bars = -1; /* app thread: the last value requested */
/* soft keyboard text: main thread -> app thread, under kb_mu; '\b' = backspace, '\x01'TEXT'\x02' = the IME's
 * composing text (preedit), the rest UTF-8 text */
static pthread_mutex_t kb_mu = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t kb_cv = PTHREAD_COND_INITIALIZER;
static char *kb_text;
static size_t kb_len, kb_cap;
static unsigned kb_flush_req, kb_flush_done; /* under kb_mu */
static bool kb_active; /* app thread: the keyboard was asked for */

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

static void kb_release(void);

/* phpn dev (dev_loader.c) sets this while it swaps builds: the old build is destroyed but the process lives on */
__attribute__((visibility("default"))) volatile bool phpn_dev_swapping;

static void on_destroy(ANativeActivity *a) {
    (void)a;
    kb_release();
    destroyed = true;
    send_cmd(CMD_DESTROY);
    if (phpn_dev_swapping) return; /* the program may finish right away (CMD_DESTROY): that must not exit */
    /* if the PHP program has finished, exit the process: the runtime starts from a clean state next launch.
     * _exit: no atexit handlers — a WebView's (platform views) aborts the process when they run while its threads
     * are still up ("pthread_mutex_lock called on a destroyed mutex") */
    if (app_finished) {
        fflush(NULL);
        _exit(0);
    }
}

/* ---------- main thread: system bars and the soft keyboard (JNI on the activity) ---------- */
static int sdk_int(void) {
    static int v;
    if (!v) {
        char b[PROP_VALUE_MAX] = "";
        __system_property_get("ro.build.version.sdk", b);
        v = atoi(b) > 0 ? atoi(b) : 24;
    }
    return v;
}

/* false (and the exception logged and cleared) if the last JNI call threw */
static bool jok(JNIEnv *env) {
    if (!(*env)->ExceptionCheck(env)) return true;
    (*env)->ExceptionDescribe(env);
    (*env)->ExceptionClear(env);
    return false;
}

static jmethodID method(JNIEnv *env, jobject o, const char *name, const char *sig) {
    if (!o) return NULL;
    jclass c = (*env)->GetObjectClass(env, o);
    jmethodID m = (*env)->GetMethodID(env, c, name, sig);
    (*env)->DeleteLocalRef(env, c);
    return jok(env) ? m : NULL;
}

static jobject call_obj(JNIEnv *env, jobject o, const char *name, const char *sig, ...) {
    jmethodID m = method(env, o, name, sig);
    if (!m) return NULL;
    va_list ap;
    va_start(ap, sig);
    jobject r = (*env)->CallObjectMethodV(env, o, m, ap);
    va_end(ap);
    return jok(env) ? r : NULL;
}

static bool call_void(JNIEnv *env, jobject o, const char *name, const char *sig, ...) {
    jmethodID m = method(env, o, name, sig);
    if (!m) return false;
    va_list ap;
    va_start(ap, sig);
    (*env)->CallVoidMethodV(env, o, m, ap);
    va_end(ap);
    return jok(env);
}

static int call_int(JNIEnv *env, jobject o, const char *name, const char *sig, ...) {
    jmethodID m = method(env, o, name, sig);
    if (!m) return -1;
    va_list ap;
    va_start(ap, sig);
    int r = (*env)->CallIntMethodV(env, o, m, ap);
    va_end(ap);
    return jok(env) ? r : -1;
}

static bool call_bool(JNIEnv *env, jobject o, const char *name, const char *sig, ...) {
    jmethodID m = method(env, o, name, sig);
    if (!m) return false;
    va_list ap;
    va_start(ap, sig);
    jboolean r = (*env)->CallBooleanMethodV(env, o, m, ap);
    va_end(ap);
    return jok(env) && r;
}

/* light: bit 1 — the status bar band is light (dark icons), bit 2 — the navigation bar band */
static void apply_bars(JNIEnv *env, int light) {
    jobject win = call_obj(env, g_act->clazz, "getWindow", "()Landroid/view/Window;");
    jobject decor = call_obj(env, win, "getDecorView", "()Landroid/view/View;");
    if (decor) { /* View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR (API 23), SYSTEM_UI_FLAG_LIGHT_NAVIGATION_BAR (API 26) */
        int f = call_int(env, decor, "getSystemUiVisibility", "()I");
        if (f < 0) f = 0;
        f &= ~(0x2000 | 0x10);
        if (light & 1) f |= 0x2000;
        if ((light & 2) && sdk_int() >= 26) f |= 0x10;
        call_void(env, decor, "setSystemUiVisibility", "(I)V", f);
    }
    if (sdk_int() >= 30) { /* WindowInsetsController: APPEARANCE_LIGHT_STATUS_BARS 8, APPEARANCE_LIGHT_NAVIGATION_BARS 16 */
        jobject c = call_obj(env, win, "getInsetsController", "()Landroid/view/WindowInsetsController;");
        if (c) call_void(env, c, "setSystemBarsAppearance", "(II)V", ((light & 1) ? 8 : 0) | ((light & 2) ? 16 : 0), 8 | 16);
    }
    LOGI("system bars: %s status bar, %s navigation bar icons", (light & 1) ? "dark" : "light", (light & 2) ? "dark" : "light");
}

/* the hidden EditText that receives the IME's text (global refs; recreated for a new activity instance) */
static jobject kb_edit, kb_edit_act;
static jchar *kb_prev; /* its text at the last poll (UTF-16) */
static size_t kb_prev_n, kb_prev_cap;
static int kb_timer = -1, kb_ticks;
static bool kb_shown; /* main thread */

static jobject imm(JNIEnv *env) {
    jstring name = (*env)->NewStringUTF(env, "input_method");
    return call_obj(env, g_act->clazz, "getSystemService", "(Ljava/lang/String;)Ljava/lang/Object;", name);
}

static bool kb_ensure_edit(JNIEnv *env) {
    jobject act = g_act->clazz;
    if (kb_edit && (*env)->IsSameObject(env, kb_edit_act, act)) return true;
    if (kb_edit) {
        (*env)->DeleteGlobalRef(env, kb_edit);
        (*env)->DeleteGlobalRef(env, kb_edit_act);
        kb_edit = kb_edit_act = NULL;
    }
    jclass ec = (*env)->FindClass(env, "android/widget/EditText");
    jclass lc = (*env)->FindClass(env, "android/view/ViewGroup$LayoutParams");
    if (!jok(env) || !ec || !lc) return false;
    jmethodID ector = (*env)->GetMethodID(env, ec, "<init>", "(Landroid/content/Context;)V");
    jmethodID lctor = (*env)->GetMethodID(env, lc, "<init>", "(II)V");
    if (!jok(env)) return false;
    jobject et = (*env)->NewObject(env, ec, ector, act);
    jobject lp = (*env)->NewObject(env, lc, lctor, 1, 1);
    if (!jok(env) || !et || !lp) return false;
    /* single-line text (InputType.TYPE_CLASS_TEXT); action "Go" without the fullscreen extract UI — any action but
     * Next/Previous/Done reaches the input queue as an Enter key event */
    call_void(env, et, "setInputType", "(I)V", 1);
    call_void(env, et, "setImeOptions", "(I)V", 2 | 0x10000000);
    if (!call_void(env, act, "addContentView", "(Landroid/view/View;Landroid/view/ViewGroup$LayoutParams;)V", et, lp)) return false;
    kb_edit = (*env)->NewGlobalRef(env, et);
    kb_edit_act = (*env)->NewGlobalRef(env, act);
    LOGI("soft keyboard: text input view ready");
    return true;
}

static void kb_append(const char *s, size_t n) {
    pthread_mutex_lock(&kb_mu);
    if (kb_len + n > kb_cap) {
        size_t cap = (kb_len + n) * 2 + 64;
        char *p = realloc(kb_text, cap);
        if (!p) { pthread_mutex_unlock(&kb_mu); return; }
        kb_text = p, kb_cap = cap;
    }
    memcpy(kb_text + kb_len, s, n);
    kb_len += n;
    pthread_mutex_unlock(&kb_mu);
}

static char *kb_comp; /* main thread: the composing text sent last (UTF-8, malloc'd) */

/* the composing span of the EditText's text [start, end), or false: no composition */
static bool kb_composing(JNIEnv *env, jobject ed, int *start, int *end) {
    static jclass bic;
    static jmethodID ms, me;
    if (!bic) {
        jclass c = (*env)->FindClass(env, "android/view/inputmethod/BaseInputConnection");
        if (!jok(env) || !c) return false;
        bic = (*env)->NewGlobalRef(env, c);
        ms = (*env)->GetStaticMethodID(env, bic, "getComposingSpanStart", "(Landroid/text/Spannable;)I");
        me = (*env)->GetStaticMethodID(env, bic, "getComposingSpanEnd", "(Landroid/text/Spannable;)I");
        if (!jok(env)) { ms = me = NULL; }
    }
    if (!ms || !me || !ed) return false;
    *start = (*env)->CallStaticIntMethod(env, bic, ms, ed);
    *end = (*env)->CallStaticIntMethod(env, bic, me, ed);
    if (!jok(env)) return false;
    if (*start > *end) { int t = *start; *start = *end; *end = t; }
    return *start >= 0 && *end > *start;
}

static size_t utf16_to_utf8(const jchar *c, size_t n, char *out);

static bool hi_surr(jchar c) { return c >= 0xD800 && c < 0xDC00; }
static bool lo_surr(jchar c) { return c >= 0xDC00 && c < 0xE000; }

/* the EditText's text against the last poll: backspaces for what was removed, then the new text */
static void kb_poll(JNIEnv *env) {
    if (!kb_edit) return;
    jobject ed = call_obj(env, kb_edit, "getText", "()Landroid/text/Editable;");
    jstring s = (jstring)call_obj(env, ed, "toString", "()Ljava/lang/String;");
    if (!s) return;
    size_t n = (size_t)(*env)->GetStringLength(env, s);
    const jchar *c0 = (*env)->GetStringChars(env, s, NULL);
    if (!c0) { jok(env); return; }
    /* the composing span is not typed yet: the committed text is the rest */
    int cs = 0, ce = 0;
    bool comp = kb_composing(env, ed, &cs, &ce) && (size_t)ce <= n;
    jchar *cbuf = NULL;
    const jchar *c = c0;
    char *ctext = NULL;
    if (comp) {
        cbuf = malloc((n - (size_t)(ce - cs) + 1) * sizeof *cbuf);
        ctext = malloc((size_t)(ce - cs) * 4 + 1);
        if (!cbuf || !ctext) { free(cbuf); free(ctext); (*env)->ReleaseStringChars(env, s, c0); return; }
        memcpy(cbuf, c0, (size_t)cs * sizeof *cbuf);
        memcpy(cbuf + cs, c0 + ce, (n - (size_t)ce) * sizeof *cbuf);
        ctext[utf16_to_utf8(c0 + cs, (size_t)(ce - cs), ctext)] = 0;
        n -= (size_t)(ce - cs);
        c = cbuf;
    }
    size_t p = 0;
    while (p < n && p < kb_prev_n && c[p] == kb_prev[p]) p++;
    if (p > 0 && hi_surr(c[p - 1])) p--; /* not between the halves of a surrogate pair */
    size_t bs = 0;
    for (size_t i = p; i < kb_prev_n; i++) bs += !lo_surr(kb_prev[i]);
    if (bs || n > p) {
        char out[256];
        size_t o = 0;
        for (size_t i = 0; i < bs; i++) {
            if (o == sizeof out) { kb_append(out, o); o = 0; }
            out[o++] = '\b';
        }
        for (size_t i = p; i < n; i++) {
            if (o + 4 > sizeof out) { kb_append(out, o); o = 0; }
            uint32_t u = c[i];
            if (hi_surr(c[i]) && i + 1 < n && lo_surr(c[i + 1])) u = 0x10000 + ((u - 0xD800) << 10) + (c[++i] - 0xDC00);
            else if (hi_surr(c[i]) || lo_surr(c[i])) u = 0xFFFD;
            if (u < 0x80) out[o++] = (char)u;
            else if (u < 0x800) { out[o++] = (char)(0xC0 | (u >> 6)); out[o++] = (char)(0x80 | (u & 63)); }
            else if (u < 0x10000) {
                out[o++] = (char)(0xE0 | (u >> 12)); out[o++] = (char)(0x80 | ((u >> 6) & 63)); out[o++] = (char)(0x80 | (u & 63));
            } else {
                out[o++] = (char)(0xF0 | (u >> 18)); out[o++] = (char)(0x80 | ((u >> 12) & 63));
                out[o++] = (char)(0x80 | ((u >> 6) & 63)); out[o++] = (char)(0x80 | (u & 63));
            }
        }
        kb_append(out, o);
        send_cmd(CMD_TEXT);
    }
    /* the composition changed: '\x01'TEXT'\x02' ("" — it ended) */
    const char *now = ctext ? ctext : "";
    if (strcmp(now, kb_comp ? kb_comp : "") != 0) {
        kb_append("\x01", 1);
        kb_append(now, strlen(now));
        kb_append("\x02", 1);
        send_cmd(CMD_TEXT);
        free(kb_comp);
        kb_comp = strdup(now);
    }
    if (n > kb_prev_cap) {
        jchar *q = realloc(kb_prev, n * sizeof *q);
        if (q) kb_prev = q, kb_prev_cap = n;
    }
    if (n <= kb_prev_cap) {
        memcpy(kb_prev, c, n * sizeof *c);
        kb_prev_n = n;
    }
    (*env)->ReleaseStringChars(env, s, c0);
    free(cbuf);
    free(ctext);
}

/* UTF-16 -> UTF-8 (out: room for 4 bytes per unit), returns the length */
static size_t utf16_to_utf8(const jchar *c, size_t n, char *out) {
    size_t o = 0;
    for (size_t i = 0; i < n; i++) {
        uint32_t u = c[i];
        if (hi_surr(c[i]) && i + 1 < n && lo_surr(c[i + 1])) u = 0x10000 + ((u - 0xD800) << 10) + (c[++i] - 0xDC00);
        else if (hi_surr(c[i]) || lo_surr(c[i])) u = 0xFFFD;
        if (u < 0x80) out[o++] = (char)u;
        else if (u < 0x800) { out[o++] = (char)(0xC0 | (u >> 6)); out[o++] = (char)(0x80 | (u & 63)); }
        else if (u < 0x10000) {
            out[o++] = (char)(0xE0 | (u >> 12)); out[o++] = (char)(0x80 | ((u >> 6) & 63)); out[o++] = (char)(0x80 | (u & 63));
        } else {
            out[o++] = (char)(0xF0 | (u >> 18)); out[o++] = (char)(0x80 | ((u >> 12) & 63));
            out[o++] = (char)(0x80 | ((u >> 6) & 63)); out[o++] = (char)(0x80 | (u & 63));
        }
    }
    return o;
}

static void kb_timer_set(int ms) {
    if (kb_timer < 0) return;
    struct itimerspec t = {{0, ms * 1000000L}, {0, ms * 1000000L}};
    timerfd_settime(kb_timer, 0, &t, NULL);
}

static void kb_show(JNIEnv *env) {
    if (!kb_ensure_edit(env)) { /* no EditText: NativeActivity's own view (ASCII through key events) */
        ANativeActivity_showSoftInput(g_act, ANATIVEACTIVITY_SHOW_SOFT_INPUT_FORCED);
        return;
    }
    if (!kb_shown) { /* a new input session: an empty field */
        call_void(env, kb_edit, "setText", "(Ljava/lang/CharSequence;)V", (*env)->NewStringUTF(env, ""));
        kb_prev_n = 0;
    }
    kb_shown = true;
    kb_ticks = 0;
    call_void(env, kb_edit, "setFocusable", "(Z)V", JNI_TRUE);
    call_void(env, kb_edit, "setFocusableInTouchMode", "(Z)V", JNI_TRUE);
    bool focus = call_bool(env, kb_edit, "requestFocus", "()Z");
    bool shown = call_bool(env, imm(env), "showSoftInput", "(Landroid/view/View;I)Z", kb_edit, 0);
    LOGI("soft keyboard: show (focus %d, showSoftInput %d)", focus, shown);
    kb_timer_set(30);
}

static void kb_hide(JNIEnv *env) {
    if (!kb_edit) { ANativeActivity_hideSoftInput(g_act, 0); return; }
    kb_poll(env);
    kb_shown = false;
    kb_timer_set(0);
    jobject token = call_obj(env, kb_edit, "getWindowToken", "()Landroid/os/IBinder;");
    if (token) call_bool(env, imm(env), "hideSoftInputFromWindow", "(Landroid/os/IBinder;I)Z", token, 0);
    /* not focusable: the system won't show the keyboard again by itself (a focused text field when the window regains
     * focus), and the focus doesn't come back to it */
    call_void(env, kb_edit, "setFocusable", "(Z)V", JNI_FALSE);
}

/* onDestroy (also a hot reload's old build): the EditText leaves the activity, the keyboard goes down with it */
static void kb_release(void) {
    if (!kb_edit || !g_act) return;
    JNIEnv *env = g_act->env;
    if ((*env)->PushLocalFrame(env, 16) != 0) { jok(env); return; }
    if (kb_shown) kb_hide(env);
    jobject parent = call_obj(env, kb_edit, "getParent", "()Landroid/view/ViewParent;");
    if (parent) call_void(env, parent, "removeView", "(Landroid/view/View;)V", kb_edit);
    (*env)->PopLocalFrame(env, NULL);
    (*env)->DeleteGlobalRef(env, kb_edit);
    (*env)->DeleteGlobalRef(env, kb_edit_act);
    kb_edit = kb_edit_act = NULL;
}

static int on_kb_timer(int fd, int events, void *data) {
    (void)events; (void)data;
    uint64_t n;
    if (read(fd, &n, sizeof n) != sizeof n) return 1;
    if (destroyed || !g_act || !kb_shown) return 1;
    JNIEnv *env = g_act->env;
    if ((*env)->PushLocalFrame(env, 32) != 0) { jok(env); return 1; }
    kb_poll(env);
    /* the focus may have reached the EditText after the first request: ask once more */
    if (++kb_ticks == 8) call_bool(env, imm(env), "showSoftInput", "(Landroid/view/View;I)Z", kb_edit, 0);
    (*env)->PopLocalFrame(env, NULL);
    return 1;
}

/* ---------- local notifications: notify() (mod_notify.c) — queued by the app thread, posted on the main thread ---------- */
static void main_request(void);
typedef struct { char *title, *body; int id; } Note;
#define NOTE_CAP 16
static pthread_mutex_t note_mu = PTHREAD_MUTEX_INITIALIZER;
static Note notes[NOTE_CAP]; /* under note_mu */
static int note_n;           /* under note_mu */
static bool note_channel, note_asked;
static int note_seq;

/* UTF-8 -> java.lang.String (NewStringUTF wants modified UTF-8: characters outside the BMP would break) */
static jstring jstr_utf8(JNIEnv *env, const char *s) {
    size_t n = strlen(s), k = 0;
    jchar *u = malloc((n + 1) * sizeof(jchar));
    if (!u) return NULL;
    for (size_t i = 0; i < n;) {
        unsigned c = (unsigned char)s[i];
        unsigned cp;
        int len = c < 0x80 ? 1 : c < 0xE0 ? 2 : c < 0xF0 ? 3 : 4;
        if (i + len > n) break;
        if (len == 1) cp = c;
        else if (len == 2) cp = ((c & 0x1F) << 6) | (s[i + 1] & 0x3F);
        else if (len == 3) cp = ((c & 0x0F) << 12) | ((s[i + 1] & 0x3F) << 6) | (s[i + 2] & 0x3F);
        else cp = ((c & 0x07) << 18) | ((s[i + 1] & 0x3F) << 12) | ((s[i + 2] & 0x3F) << 6) | (s[i + 3] & 0x3F);
        i += len;
        if (cp >= 0x10000) {
            cp -= 0x10000;
            u[k++] = (jchar)(0xD800 + (cp >> 10));
            u[k++] = (jchar)(0xDC00 + (cp & 0x3FF));
        } else {
            u[k++] = (jchar)cp;
        }
    }
    jstring r = (*env)->NewString(env, u, (jsize)k);
    free(u);
    return jok(env) ? r : NULL;
}

/* app thread */
bool phpn_platform_notify(const char *title, const char *body, int id) {
    if (!g_act || destroyed) return false;
    pthread_mutex_lock(&note_mu);
    bool ok = note_n < NOTE_CAP;
    if (ok) {
        notes[note_n].title = strdup(title);
        notes[note_n].body = strdup(body);
        notes[note_n].id = id;
        note_n++;
    }
    pthread_mutex_unlock(&note_mu);
    if (ok) main_request();
    return ok;
}

/* main thread: Android 13+ asks for POST_NOTIFICATIONS once (the manifest declares it), Android 8+ needs a channel */
static void notes_post(JNIEnv *env) {
    Note batch[NOTE_CAP];
    pthread_mutex_lock(&note_mu);
    int n = note_n;
    memcpy(batch, notes, sizeof(Note) * (size_t)n);
    note_n = 0;
    pthread_mutex_unlock(&note_mu);
    if (!n) return;
    jobject act = g_act->clazz;
    int sdk = sdk_int();
    if (sdk >= 33 && !note_asked) {
        jstring perm = (*env)->NewStringUTF(env, "android.permission.POST_NOTIFICATIONS");
        if (call_int(env, act, "checkSelfPermission", "(Ljava/lang/String;)I", perm) != 0) {
            jclass sc = (*env)->FindClass(env, "java/lang/String");
            jobjectArray arr = sc ? (*env)->NewObjectArray(env, 1, sc, perm) : NULL;
            if (arr) call_void(env, act, "requestPermissions", "([Ljava/lang/String;I)V", arr, 7301);
            LOGI("notify: asked for POST_NOTIFICATIONS");
        }
        note_asked = true;
    }
    jobject nm = call_obj(env, act, "getSystemService", "(Ljava/lang/String;)Ljava/lang/Object;", (*env)->NewStringUTF(env, "notification"));
    if (nm && sdk >= 26 && !note_channel) {
        jclass cc = (*env)->FindClass(env, "android/app/NotificationChannel");
        jmethodID ctor = cc ? (*env)->GetMethodID(env, cc, "<init>", "(Ljava/lang/String;Ljava/lang/CharSequence;I)V") : NULL;
        jobject ch = ctor ? (*env)->NewObject(env, cc, ctor, (*env)->NewStringUTF(env, "phpn"), (*env)->NewStringUTF(env, "Notifications"), 3) : NULL;
        if (jok(env) && ch) note_channel = call_void(env, nm, "createNotificationChannel", "(Landroid/app/NotificationChannel;)V", ch);
    }
    /* small icon: the app's launcher icon, else android.R.drawable.ic_dialog_info */
    int icon = 0;
    jobject ai = call_obj(env, act, "getApplicationInfo", "()Landroid/content/pm/ApplicationInfo;");
    if (ai) {
        jclass aic = (*env)->GetObjectClass(env, ai);
        jfieldID f = (*env)->GetFieldID(env, aic, "icon", "I");
        if (jok(env) && f) icon = (*env)->GetIntField(env, ai, f);
    }
    if (!icon) icon = 17301659;
    /* a tap opens the app: PendingIntent.getActivity(launch intent, FLAG_IMMUTABLE | FLAG_UPDATE_CURRENT) */
    jobject pi = NULL;
    jobject pm = call_obj(env, act, "getPackageManager", "()Landroid/content/pm/PackageManager;");
    jobject pkg = call_obj(env, act, "getPackageName", "()Ljava/lang/String;");
    jobject intent = pm && pkg ? call_obj(env, pm, "getLaunchIntentForPackage", "(Ljava/lang/String;)Landroid/content/Intent;", pkg) : NULL;
    if (intent) {
        jclass pic = (*env)->FindClass(env, "android/app/PendingIntent");
        jmethodID ga = pic ? (*env)->GetStaticMethodID(env, pic, "getActivity",
            "(Landroid/content/Context;ILandroid/content/Intent;I)Landroid/app/PendingIntent;") : NULL;
        if (ga) pi = (*env)->CallStaticObjectMethod(env, pic, ga, act, 0, intent, (jint)(0x04000000 | 0x08000000));
        if (!jok(env)) pi = NULL;
    }
    jclass bc = (*env)->FindClass(env, "android/app/Notification$Builder");
    jmethodID bnew = !bc ? NULL : sdk >= 26 ? (*env)->GetMethodID(env, bc, "<init>", "(Landroid/content/Context;Ljava/lang/String;)V")
                                            : (*env)->GetMethodID(env, bc, "<init>", "(Landroid/content/Context;)V");
    jok(env);
    for (int i = 0; i < n; i++) {
        if (nm && bnew && (*env)->PushLocalFrame(env, 16) == 0) {
            jobject b = sdk >= 26 ? (*env)->NewObject(env, bc, bnew, act, (*env)->NewStringUTF(env, "phpn")) : (*env)->NewObject(env, bc, bnew, act);
            if (jok(env) && b) {
                const char *B = "Landroid/app/Notification$Builder;";
                char sig[96];
                snprintf(sig, sizeof sig, "(I)%s", B);
                call_obj(env, b, "setSmallIcon", sig, icon);
                snprintf(sig, sizeof sig, "(Ljava/lang/CharSequence;)%s", B);
                call_obj(env, b, "setContentTitle", sig, jstr_utf8(env, batch[i].title));
                if (batch[i].body[0]) call_obj(env, b, "setContentText", sig, jstr_utf8(env, batch[i].body));
                snprintf(sig, sizeof sig, "(Z)%s", B);
                call_obj(env, b, "setAutoCancel", sig, JNI_TRUE);
                if (pi) {
                    snprintf(sig, sizeof sig, "(Landroid/app/PendingIntent;)%s", B);
                    call_obj(env, b, "setContentIntent", sig, pi);
                }
                jobject note = call_obj(env, b, "build", "()Landroid/app/Notification;");
                int id = batch[i].id ? batch[i].id : 100000 + ++note_seq;
                if (note && call_void(env, nm, "notify", "(ILandroid/app/Notification;)V", id, note)) LOGI("notify: posted #%d", id);
            }
            (*env)->PopLocalFrame(env, NULL);
        }
        free(batch[i].title);
        free(batch[i].body);
    }
}

/* ---------- platform views (ui_pview.c): {webview} / {video} as a WebView / VideoView in a PopupWindow ----------
 * runtime/android/pview/PlatformViews.java (in classes.dex when the app uses them) does the Android side on the
 * main thread; the app thread queues the changes (rects in window pixels) and wakes it. Without the class (an APK
 * built before, or a hot reload) supports() is false and the app draws its fallbacks. */
typedef struct { bool remove; int id; char kind[16]; char *props; int r[8]; bool hidden; } PvReq;
#define PVQ_CAP 64
static pthread_mutex_t pv_mu = PTHREAD_MUTEX_INITIALIZER;
static PvReq pvq[PVQ_CAP]; /* under pv_mu */
static int pvq_n;          /* under pv_mu */
static jclass pv_cls;      /* global ref, set on the app thread before the first request */
static jmethodID pv_update_m, pv_remove_m;
static bool pv_missing;

/* PlatformViews.report(id, event, data): any thread */
static void JNICALL pv_report(JNIEnv *env, jclass c, jint id, jstring ev, jstring data) {
    (void)c;
    char *s[2] = {NULL, NULL};
    jstring js[2] = {ev, data};
    for (int i = 0; i < 2; i++) {
        if (!js[i]) continue;
        size_t n = (size_t)(*env)->GetStringLength(env, js[i]);
        const jchar *u = (*env)->GetStringChars(env, js[i], NULL);
        s[i] = malloc(n * 4 + 1);
        if (u && s[i]) s[i][utf16_to_utf8(u, n, s[i])] = 0;
        else if (s[i]) s[i][0] = 0;
        if (u) (*env)->ReleaseStringChars(env, js[i], u);
    }
    ui_pview_emit(id, s[0] ? s[0] : "", s[1] ? s[1] : "");
    free(s[0]);
    free(s[1]);
}

static void pv_wake(void) { send_cmd(CMD_PVIEW); }

static bool pv_load(void);

/* app thread: can a web view / video be native? */
static bool pv_supports(const char *kind) {
    if (strcmp(kind, "webview") != 0 && strcmp(kind, "video") != 0) return false;
    return pv_load();
}

/* ---------- map tiles over HTTP (ui_tiles.c): PlatformViews.fetch (HttpURLConnection) on the worker thread ---------- */
static jmethodID pv_fetch_m;

static bool http_prepare(void) { return pv_load() && pv_fetch_m != NULL; }

static bool http_get(const char *url, const char *ua, UiHttpResult *r) {
    JNIEnv *env = NULL;
    JavaVM *vm = g_act->vm;
    if ((*vm)->AttachCurrentThread(vm, &env, NULL) != JNI_OK || !env) {
        snprintf(r->err, sizeof r->err, "no JVM thread");
        return false;
    }
    bool ok = false;
    if ((*env)->PushLocalFrame(env, 16) == 0) {
        jlongArray meta = (*env)->NewLongArray(env, 2);
        jbyteArray body = meta ? (*env)->CallStaticObjectMethod(env, pv_cls, pv_fetch_m, jstr_utf8(env, url), jstr_utf8(env, ua), meta) : NULL;
        if ((*env)->ExceptionCheck(env)) {
            (*env)->ExceptionClear(env);
            body = NULL;
        }
        jlong m[2] = {0, -1};
        if (meta) (*env)->GetLongArrayRegion(env, meta, 0, 2, m);
        r->status = (int)m[0];
        r->max_age = (long)m[1];
        if (body) {
            jsize n = (*env)->GetArrayLength(env, body);
            jbyte *b = (*env)->GetByteArrayElements(env, body, NULL);
            if (b) {
                ui_http_append(r, b, (size_t)n);
                (*env)->ReleaseByteArrayElements(env, body, b, JNI_ABORT);
            }
            ok = true;
        } else {
            snprintf(r->err, sizeof r->err, "no answer (see logcat)");
        }
        (*env)->PopLocalFrame(env, NULL);
    }
    (*vm)->DetachCurrentThread(vm);
    return ok;
}

/* app thread: is phpn.pview.PlatformViews in the APK? (FindClass on a native thread only sees system classes) */
static bool pv_load(void) {
    if (pv_cls || pv_missing) return pv_cls != NULL;
    JNIEnv *env = app_env;
    if (!env || (*env)->PushLocalFrame(env, 16) != 0) return false;
    jobject loader = call_obj(env, g_act->clazz, "getClassLoader", "()Ljava/lang/ClassLoader;");
    jobject c = loader ? call_obj(env, loader, "loadClass", "(Ljava/lang/String;)Ljava/lang/Class;", (*env)->NewStringUTF(env, "phpn.pview.PlatformViews")) : NULL;
    if (c) {
        JNINativeMethod m = {"report", "(ILjava/lang/String;Ljava/lang/String;)V", (void *)pv_report};
        pv_update_m = (*env)->GetStaticMethodID(env, c, "update", "(Landroid/app/Activity;ILjava/lang/String;Ljava/lang/String;IIIIIIIIZ)V");
        pv_remove_m = jok(env) ? (*env)->GetStaticMethodID(env, c, "remove", "(I)V") : NULL;
        pv_fetch_m = jok(env) ? (*env)->GetStaticMethodID(env, c, "fetch", "(Ljava/lang/String;Ljava/lang/String;[J)[B") : NULL;
        if (!jok(env)) pv_fetch_m = NULL; /* an older PlatformViews: no tiles */
        if (jok(env) && pv_update_m && pv_remove_m && (*env)->RegisterNatives(env, c, &m, 1) == 0 && jok(env)) {
            pv_cls = (*env)->NewGlobalRef(env, c);
            ui_pview_wake = pv_wake;
        }
    }
    if (!pv_cls) {
        pv_missing = true;
        LOGI("platform views: phpn.pview.PlatformViews is not in this APK, drawing fallbacks");
    }
    (*env)->PopLocalFrame(env, NULL);
    return pv_cls != NULL;
}

static void pv_queue(UiPView *v, bool remove) {
    pthread_mutex_lock(&pv_mu);
    PvReq *q = NULL;
    if (!remove) /* a newer state of a view still waiting replaces the old one */
        for (int i = 0; i < pvq_n; i++)
            if (pvq[i].id == (int)v->id && !pvq[i].remove) { q = &pvq[i]; free(q->props); break; }
    if (!q && pvq_n < PVQ_CAP) q = &pvq[pvq_n++];
    if (q) {
        q->remove = remove;
        q->id = (int)v->id;
        snprintf(q->kind, sizeof q->kind, "%s", v->kind);
        q->props = remove ? NULL : strdup(v->props ? v->props : "{}");
        double s = ui_scale;
        double d[8] = {v->x, v->y, v->w, v->h, v->vx, v->vy, v->vw, v->vh};
        for (int i = 0; i < 8; i++) q->r[i] = (int)lround(d[i] * s) + (i == 0 || i == 4 ? ui_ox : i == 1 || i == 5 ? ui_oy : 0);
        q->hidden = v->hidden;
    }
    pthread_mutex_unlock(&pv_mu);
    main_request();
}

static void pv_create(UiPView *v) { pv_queue(v, false); }
static void pv_update(UiPView *v, int changed) { (void)changed; pv_queue(v, false); }
static void pv_destroy(UiPView *v) { pv_queue(v, true); }

/* main thread: apply the queued changes */
static void pv_run(JNIEnv *env) {
    PvReq batch[PVQ_CAP];
    pthread_mutex_lock(&pv_mu);
    int n = pvq_n;
    memcpy(batch, pvq, sizeof(PvReq) * (size_t)n);
    pvq_n = 0;
    pthread_mutex_unlock(&pv_mu);
    for (int i = 0; i < n; i++) {
        PvReq *q = &batch[i];
        if (pv_cls && (*env)->PushLocalFrame(env, 8) == 0) {
            if (q->remove) {
                (*env)->CallStaticVoidMethod(env, pv_cls, pv_remove_m, q->id);
            } else {
                (*env)->CallStaticVoidMethod(env, pv_cls, pv_update_m, g_act->clazz, q->id, jstr_utf8(env, q->kind), jstr_utf8(env, q->props),
                                             q->r[0], q->r[1], q->r[2], q->r[3], q->r[4], q->r[5], q->r[6], q->r[7], (jboolean)q->hidden);
            }
            jok(env);
            (*env)->PopLocalFrame(env, NULL);
        }
        free(q->props);
    }
}

/* __ui_open_url: an ACTION_VIEW intent (the browser, a video player ...) — from the app thread, Context.startActivity
 * with FLAG_ACTIVITY_NEW_TASK is safe off the main thread */
static bool open_url(const char *url) {
    JNIEnv *env = app_env;
    if (!env || destroyed || (*env)->PushLocalFrame(env, 16) != 0) return false;
    bool ok = false;
    jclass uc = (*env)->FindClass(env, "android/net/Uri");
    jclass ic = jok(env) ? (*env)->FindClass(env, "android/content/Intent") : NULL;
    if (jok(env) && uc && ic) {
        jmethodID parse = (*env)->GetStaticMethodID(env, uc, "parse", "(Ljava/lang/String;)Landroid/net/Uri;");
        jmethodID ctor = jok(env) ? (*env)->GetMethodID(env, ic, "<init>", "(Ljava/lang/String;Landroid/net/Uri;)V") : NULL;
        jobject uri = jok(env) && parse ? (*env)->CallStaticObjectMethod(env, uc, parse, jstr_utf8(env, url)) : NULL;
        jobject in = jok(env) && uri && ctor ? (*env)->NewObject(env, ic, ctor, (*env)->NewStringUTF(env, "android.intent.action.VIEW"), uri) : NULL;
        if (jok(env) && in) {
            call_obj(env, in, "addFlags", "(I)Landroid/content/Intent;", 0x10000000); /* FLAG_ACTIVITY_NEW_TASK */
            ok = call_void(env, g_act->clazz, "startActivity", "(Landroid/content/Intent;)V", in);
        }
    }
    (*env)->PopLocalFrame(env, NULL);
    return ok;
}

static int on_main_wake(int fd, int events, void *data) {
    (void)events; (void)data;
    char c;
    while (read(fd, &c, 1) == 1) {}
    JNIEnv *env = g_act ? g_act->env : NULL;
    bool live = !destroyed && env && (*env)->PushLocalFrame(env, 64) == 0;
    if (live) {
        int kb = __atomic_exchange_n(&req_kb, 0, __ATOMIC_ACQ_REL);
        if (kb == 1) kb_show(env);
        else if (kb == 2) kb_hide(env);
        int bars = __atomic_exchange_n(&req_bars, -1, __ATOMIC_ACQ_REL);
        if (bars >= 0) apply_bars(env, bars);
        notes_post(env);
        pv_run(env);
    } else if (env) {
        jok(env);
    }
    pthread_mutex_lock(&kb_mu);
    bool flush = kb_flush_done != kb_flush_req;
    pthread_mutex_unlock(&kb_mu);
    if (flush) { /* kb_sync() waits for this (also when there is nothing to poll) */
        if (live && kb_shown) kb_poll(env);
        pthread_mutex_lock(&kb_mu);
        kb_flush_done = kb_flush_req;
        pthread_cond_broadcast(&kb_cv);
        pthread_mutex_unlock(&kb_mu);
    }
    if (live) (*env)->PopLocalFrame(env, NULL);
    return 1;
}

/* app thread: wake the main thread for the requests above */
static void main_request(void) {
    if (main_pipe[1] >= 0 && write(main_pipe[1], "r", 1) != 1) LOGI("failed to wake the main thread");
}

/* main thread, in onCreate: the request pipe and the keyboard timer on its looper */
static void main_init(void) {
    if (main_pipe[0] >= 0) return;
    if (pipe(main_pipe) != 0) { main_pipe[0] = main_pipe[1] = -1; return; }
    fcntl(main_pipe[0], F_SETFL, O_NONBLOCK);
    fcntl(main_pipe[0], F_SETFD, FD_CLOEXEC);
    fcntl(main_pipe[1], F_SETFD, FD_CLOEXEC);
    ALooper *lp = ALooper_forThread();
    ALooper_addFd(lp, main_pipe[0], ALOOPER_POLL_CALLBACK, ALOOPER_EVENT_INPUT, on_main_wake, NULL);
    kb_timer = timerfd_create(CLOCK_MONOTONIC, TFD_NONBLOCK | TFD_CLOEXEC);
    if (kb_timer >= 0) ALooper_addFd(lp, kb_timer, ALOOPER_POLL_CALLBACK, ALOOPER_EVENT_INPUT, on_kb_timer, NULL);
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

/* mod_push.c (UnifiedPush over JNI from the app thread): the activity, NULL once it is destroyed */
ANativeActivity *phpn_android_activity(void) { return destroyed ? NULL : g_act; }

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
    main_init();
    if (app_running) return; /* runtime state is global — the program runs once per process */
    app_running = true;
    if (pipe(cmd_pipe) != 0) LOGI("pipe: %s", strerror(errno));
    redirect_stdio();
    /* `adb shell setprop debug.phpn.ui_a11y 1` before a launch: PHPN_UI_A11Y (lib/Ui.php), the accessibility tree
     * in logcat whenever it changes — tools/ci-android-emulator.sh waits for UI states with it */
    char a11y[PROP_VALUE_MAX] = "";
    if (!getenv("PHPN_UI_A11Y") && __system_property_get("debug.phpn.ui_a11y", a11y) > 0) {
        setenv("PHPN_UI_A11Y", a11y, 1);
        LOGI("accessibility tree in logcat (debug.phpn.ui_a11y=%s)", a11y);
    }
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
    bool moved = false;
    pthread_mutex_lock(&mu);
    if (g_win) {
        int x, y, w, h;
        content_box(ANativeWindow_getWidth(g_win), ANativeWindow_getHeight(g_win), &x, &y, &w, &h);
        if (w != ui_pw || h != ui_ph || x != ui_ox || y != ui_oy) {
            ui_resize(w, h);
            moved = x != ui_ox || y != ui_oy;
            ui_ox = x, ui_oy = y;
            LOGI("UI: %dx%d pixels at %d,%d, density %.2f", w, h, x, y, ui_scale);
        }
    }
    pthread_mutex_unlock(&mu);
    /* the platform views' window positions include the UI's offset (the status bar): move them too, even where
     * their logical boxes stay the same */
    if (moved) ui_pview_refresh();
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
    phpn_gc_add_root(pq, sizeof pq);
    ui_pview_hooks = (UiPViewHooks){.supports = pv_supports, .create = pv_create, .update = pv_update, .destroy = pv_destroy};
    ui_http_prepare_hook = http_prepare; /* map tiles: through PlatformViews.fetch */
    ui_http_get_hook = http_get;
    ui_open_url_hook = open_url;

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

/* average brightness (0..255) of n UI pixels from (x, y), step (dx, dy) */
static int brightness(int x, int y, int dx, int dy, int n) {
    long sum = 0;
    int k = 0;
    for (int i = 0; i < n; i += 4, k++) {
        uint32_t p = ui_px[(size_t)(y + dy * i) * (size_t)ui_pw + (size_t)(x + dx * i)];
        sum += (299 * ((p >> 16) & 255) + 587 * ((p >> 8) & 255) + 114 * (p & 255)) / 1000;
    }
    return k ? (int)(sum / k) : 0;
}

/* the system bars' icons follow the bands drawn under them (the UI's edge pixels): dark icons on a light band.
 * Status bar: the top row; navigation bar: the edge the content rect leaves free (bottom, or a side in landscape) */
static void update_bars(int ww, int wh) {
    if (ui_pw <= 0 || ui_ph <= 0) return;
    int light = brightness(0, 0, 1, 0, ui_pw) >= 128 ? 1 : 0;
    int nav;
    if (wh - (ui_oy + ui_ph) <= 0 && ww - (ui_ox + ui_pw) > 0) nav = brightness(ui_pw - 1, 0, 0, 1, ui_ph);
    else if (wh - (ui_oy + ui_ph) <= 0 && ui_ox > 0) nav = brightness(0, 0, 0, 1, ui_ph);
    else nav = brightness(0, ui_ph - 1, 1, 0, ui_pw);
    if (nav >= 128) light |= 2;
    if (light == sent_bars) return;
    sent_bars = light;
    __atomic_store_n(&req_bars, light, __ATOMIC_RELEASE);
    main_request();
}

/* Only the damaged rectangles (ui_soft.c), as one dirty box: ANativeWindow_lock copies the rest back from the frame
 * shown before, or, when it cannot (a new window or buffer size, the first frame), widens the box to the whole
 * buffer — so exactly the box it returns is filled. A new window, a moved UI or an unknown state: everything. */
void ui_plat_present(void) {
    static ANativeWindow *shown_win = NULL; /* the window the last frame went to, its UI offset */
    static int shown_ox = -1, shown_oy = -1;
    pthread_mutex_lock(&mu);
    if (g_win) {
        int ww = ANativeWindow_getWidth(g_win), wh = ANativeWindow_getHeight(g_win);
        ARect dirty = {0, 0, ww, wh};
        if (g_win == shown_win && ui_ox == shown_ox && ui_oy == shown_oy && ui_damage_n > 0) {
            int x0 = ui_pw, y0 = ui_ph, x1 = 0, y1 = 0;
            for (int i = 0; i < ui_damage_n; i++) {
                const int *d = ui_damage[i];
                if (d[0] < x0) x0 = d[0];
                if (d[1] < y0) y0 = d[1];
                if (d[2] > x1) x1 = d[2];
                if (d[3] > y1) y1 = d[3];
            }
            /* the system bars repeat the UI's edge pixels: damage on an edge reaches the window's edge */
            dirty.left = x0 <= 0 ? 0 : x0 + ui_ox;
            dirty.top = y0 <= 0 ? 0 : y0 + ui_oy;
            dirty.right = x1 >= ui_pw ? ww : x1 + ui_ox;
            dirty.bottom = y1 >= ui_ph ? wh : y1 + ui_oy;
        }
        ANativeWindow_Buffer b;
        if (ANativeWindow_lock(g_win, &b, &dirty) == 0) {
            if (dirty.left < 0) dirty.left = 0;
            if (dirty.top < 0) dirty.top = 0;
            if (dirty.right > b.width) dirty.right = b.width;
            if (dirty.bottom > b.height) dirty.bottom = b.height;
            /* the UI at (ui_ox, ui_oy); outside it (system bars) the nearest edge pixel of the UI */
            for (int y = dirty.top; y < dirty.bottom && ui_pw > 0 && ui_ph > 0; y++) {
                uint32_t *dst = (uint32_t *)b.bits + (size_t)y * (size_t)b.stride;
                int sy = y - ui_oy < 0 ? 0 : y - ui_oy >= ui_ph ? ui_ph - 1 : y - ui_oy;
                const uint32_t *src = ui_px + (size_t)sy * (size_t)ui_pw;
                for (int x = dirty.left; x < dirty.right; x++) {
                    int sx = x - ui_ox < 0 ? 0 : x - ui_ox >= ui_pw ? ui_pw - 1 : x - ui_ox;
                    uint32_t p = src[sx]; /* 0xAARRGGBB -> R,G,B,A in memory */
                    dst[x] = 0xFF000000u | ((p & 0xFF) << 16) | (p & 0xFF00) | ((p >> 16) & 0xFF);
                }
            }
            ANativeWindow_unlockAndPost(g_win);
            shown_win = g_win;
            shown_ox = ui_ox;
            shown_oy = ui_oy;
            update_bars(b.width, b.height);
        } else {
            shown_win = NULL; /* nothing shown: the next frame goes out whole */
        }
    } else {
        shown_win = NULL;
    }
    pthread_mutex_unlock(&mu);
}

void ui_plat_keyboard(bool show) {
    kb_active = show;
    __atomic_store_n(&req_kb, show ? 1 : 2, __ATOMIC_RELEASE);
    main_request();
}

/* app thread, before a key event while the keyboard is up: the main thread polls the EditText once more, so the text
 * typed before the key (e.g. the IME's action key) comes first; waits at most 150 ms */
static void kb_sync(void) {
    pthread_mutex_lock(&kb_mu);
    unsigned want = ++kb_flush_req;
    pthread_mutex_unlock(&kb_mu);
    main_request();
    struct timespec ts;
    clock_gettime(CLOCK_REALTIME, &ts);
    ts.tv_nsec += 150 * 1000000L;
    if (ts.tv_nsec >= 1000000000L) ts.tv_sec++, ts.tv_nsec -= 1000000000L;
    pthread_mutex_lock(&kb_mu);
    while ((int)(kb_flush_done - want) < 0)
        if (pthread_cond_timedwait(&kb_cv, &kb_mu, &ts) == ETIMEDOUT) break;
    pthread_mutex_unlock(&kb_mu);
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

/* the keyboard text from the main thread -> key events in the queue: a run of text is one event, '\b' Backspace,
 * '\n' Enter */
static void kb_drain(void) {
    pthread_mutex_lock(&kb_mu);
    char *t = kb_text;
    size_t n = kb_len, i = 0;
    kb_text = NULL, kb_len = kb_cap = 0;
    pthread_mutex_unlock(&kb_mu);
    while (i < n) {
        if (pq_n >= PQ_CAP - 2) { /* the queue is full: the rest stays for the next polls */
            pthread_mutex_lock(&kb_mu);
            char *r = malloc(n - i + kb_len);
            if (r) {
                memcpy(r, t + i, n - i);
                if (kb_len) memcpy(r + n - i, kb_text, kb_len);
                free(kb_text);
                kb_text = r, kb_len = kb_cap = n - i + kb_len;
            }
            pthread_mutex_unlock(&kb_mu);
            break;
        }
        if (t[i] == '\b' || t[i] == '\n') {
            pq_push(key_event(t[i] == '\b' ? "Backspace" : "Enter", NULL));
            i++;
            continue;
        }
        if (t[i] == '\x01') { /* the IME's composing text */
            size_t j = i + 1;
            while (j < n && t[j] != '\x02') j++;
            Value e = ui_event("compose");
            ui_event_set(e, "text", phpn_str(t + i + 1, j - i - 1));
            ui_event_set(e, "caret", phpn_int(-1));
            pq_push(e);
            i = j < n ? j + 1 : j;
            continue;
        }
        size_t j = i;
        while (j < n && t[j] != '\b' && t[j] != '\n' && t[j] != '\x01') j++;
        Value e = key_event(NULL, NULL);
        ui_event_set(e, "text", phpn_str(t + i, j - i));
        pq_push(e);
        i = j;
    }
    free(t);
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
            pq_push(ui_pointer_event("move", -1000, -1000)); /* finger lifted: no hover */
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
        if (uc > 0 && !(uc & 0x80000000)) { /* KeyCharacterMap.COMBINING_ACCENT: a dead key, skipped */
            char t[5] = {0};
            if (uc < 0x80) t[0] = (char)uc;
            else if (uc < 0x800) { t[0] = (char)(0xC0 | (uc >> 6)); t[1] = (char)(0x80 | (uc & 63)); }
            else if (uc < 0x10000) { t[0] = (char)(0xE0 | (uc >> 12)); t[1] = (char)(0x80 | ((uc >> 6) & 63)); t[2] = (char)(0x80 | (uc & 63)); }
            else {
                t[0] = (char)(0xF0 | (uc >> 18)); t[1] = (char)(0x80 | ((uc >> 12) & 63));
                t[2] = (char)(0x80 | ((uc >> 6) & 63)); t[3] = (char)(0x80 | (uc & 63));
            }
            *out = key_event(NULL, t);
            return true;
        }
        *handled = 0;
    }
    if (AInputEvent_getType(ev) == AINPUT_EVENT_TYPE_KEY && AKeyEvent_getAction(ev) == AKEY_EVENT_ACTION_UP) {
        /* the release of a key handled above stays here too (the hidden EditText would act on Enter: move the focus,
         * hide the keyboard); unknown keys and the volume keys go on to the system */
        int code = AKeyEvent_getKeyCode(ev);
        *handled = code != AKEYCODE_UNKNOWN && code != AKEYCODE_VOLUME_UP && code != AKEYCODE_VOLUME_DOWN && code != AKEYCODE_VOLUME_MUTE;
    }
    return false;
}

Value ui_plat_poll(int timeout_ms) {
    if (!pq_n) {
        pthread_mutex_lock(&kb_mu);
        bool more = kb_len > 0;
        pthread_mutex_unlock(&kb_mu);
        if (more) kb_drain();
    }
    if (pq_n) return pq_pop();
    int id, events;
    void *data;
    while ((id = ALooper_pollOnce(timeout_ms, NULL, &events, &data)) >= 0) {
        if (id == ID_CMD) {
            char c = 0;
            if (read(cmd_pipe[0], &c, 1) != 1) continue;
            switch (c) {
            case CMD_TEXT:
                kb_drain();
                if (pq_n) return pq_pop();
                continue;
            case CMD_WINDOW:
                sent_bars = -1; /* a new window: set the bars' icons again */
                /* fall through */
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
            case CMD_PVIEW: { /* a platform view reported something (ui_pview_emit) */
                Value pe = ui_pview_next_event();
                if (pe.t != T_NULL) return pe;
                continue;
            }
            default: continue;
            }
        }
        if (id == ID_INPUT) {
            Value out = PHPN_NULL;
            bool got = false;
            pthread_mutex_lock(&mu);
            AInputEvent *ev = NULL;
            bool key = false;
            while (!got && g_queue && AInputQueue_getEvent(g_queue, &ev) >= 0) {
                if (AInputQueue_preDispatchEvent(g_queue, ev)) continue; /* the IME handled it itself */
                int handled = 0;
                got = convert_input(ev, &out, &handled);
                key = AInputEvent_getType(ev) == AINPUT_EVENT_TYPE_KEY;
                AInputQueue_finishEvent(g_queue, ev, handled);
            }
            pthread_mutex_unlock(&mu);
            if (got && key && kb_active) {
                /* a key while the keyboard is up: the text typed before it comes first */
                kb_sync();
                kb_drain();
                if (pq_n) {
                    pq_push(out);
                    return pq_pop();
                }
            }
            if (got) return out;
        }
        timeout_ms = 0; /* check the remaining ready sources without waiting */
    }
    return PHPN_NULL;
}

void ui_plat_close(void) {
    ui_plat_keyboard(false);
}
