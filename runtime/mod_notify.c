/* phpn module: local notifications — notify(string $title, string $body = '', int $id = 0): bool
 * (docs/ui/notifications.md). The platform part:
 *   Android  ui_android.c (NotificationManager over JNI: a channel, POST_NOTIFICATIONS asked for on Android 13+)
 *   iOS      ui_ios.m (UNUserNotificationCenter)
 *   headless ui_headless.c (tests: a line on stderr)
 *   web      the Notification API (a service worker's showNotification() when the page has one)
 *   Linux    notify-send (libnotify), when it is installed
 *   macOS    osascript "display notification"
 *   Windows  a notification-area balloon (Shell_NotifyIcon), shown as a toast on Windows 10/11
 * The UI backends override phpn_platform_notify(); this file has the weak default for the rest.
 * PHPN_NOTIFY=log writes the notification to stderr instead (any platform), PHPN_NOTIFY=off drops it. */
#include "phpn.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

bool phpn_platform_notify(const char *title, const char *body, int id);

static char *dup_str(Value v) {
    v = S(v);
    char *p = malloc(v.len + 1);
    if (!p) return NULL;
    memcpy(p, phpn_sdata(v), v.len);
    p[v.len] = 0;
    return p;
}

#if defined(__EMSCRIPTEN__)
#include <emscripten.h>

EM_JS(int, web_notify, (const char *title, const char *body, int id), {
    if (typeof Notification === 'undefined') return 0;
    var t = UTF8ToString(title), b = UTF8ToString(body);
    var opts = {body: b, tag: id ? 'phpn-' + id : undefined, icon: (document.querySelector('link[rel="icon"]') || {}).href};
    var show = function () {
        // Chrome on Android has no `new Notification()`: a page with a service worker (the PWA build) uses it
        if (navigator.serviceWorker && navigator.serviceWorker.controller) {
            navigator.serviceWorker.ready.then(function (r) { r.showNotification(t, opts); });
        } else {
            try { new Notification(t, opts); } catch (e) { console.warn('notify:', e); }
        }
    };
    if (Notification.permission === 'granted') { show(); return 1; }
    if (Notification.permission === 'denied') return 0;
    Notification.requestPermission().then(function (p) { if (p === 'granted') show(); });
    return 1;
});

__attribute__((weak)) bool phpn_platform_notify(const char *title, const char *body, int id) {
    return web_notify(title, body, id) != 0;
}

#elif defined(_WIN32)
#include <windows.h>
#include <shellapi.h>

static HWND note_wnd;
static NOTIFYICONDATAW note_icon;

static void note_cleanup(void) {
    if (note_wnd) Shell_NotifyIconW(NIM_DELETE, &note_icon);
}

static void utf8_to_w(const char *s, wchar_t *out, int n) {
    if (MultiByteToWideChar(CP_UTF8, 0, s, -1, out, n) == 0) out[0] = 0;
    out[n - 1] = 0;
}

bool phpn_platform_notify(const char *title, const char *body, int id) {
    (void)id;
    if (!note_wnd) {
        /* a message-only window owns the notification-area icon; the icon is removed at exit */
        note_wnd = CreateWindowExW(0, L"STATIC", L"phpn", 0, 0, 0, 0, 0, HWND_MESSAGE, NULL, GetModuleHandleW(NULL), NULL);
        if (!note_wnd) return false;
        memset(&note_icon, 0, sizeof note_icon);
        note_icon.cbSize = sizeof note_icon;
        note_icon.hWnd = note_wnd;
        note_icon.uID = 1;
        note_icon.uFlags = NIF_ICON | NIF_TIP;
        note_icon.hIcon = LoadIconW(GetModuleHandleW(NULL), MAKEINTRESOURCEW(1));
        if (!note_icon.hIcon) note_icon.hIcon = LoadIconW(NULL, (LPCWSTR)IDI_INFORMATION);
        wcscpy(note_icon.szTip, L"phpn");
        if (!Shell_NotifyIconW(NIM_ADD, &note_icon)) { DestroyWindow(note_wnd); note_wnd = NULL; return false; }
        atexit(note_cleanup);
    }
    note_icon.uFlags = NIF_INFO;
    note_icon.dwInfoFlags = NIIF_INFO;
    utf8_to_w(title, note_icon.szInfoTitle, (int)(sizeof note_icon.szInfoTitle / sizeof(wchar_t)));
    utf8_to_w(body, note_icon.szInfo, (int)(sizeof note_icon.szInfo / sizeof(wchar_t)));
    if (!note_icon.szInfo[0]) wcscpy(note_icon.szInfo, L" ");
    return Shell_NotifyIconW(NIM_MODIFY, &note_icon) != 0;
}

#else /* POSIX: Linux and macOS desktops; Android/iOS/headless override this */
#include <sys/types.h>
#include <sys/wait.h>
#include <unistd.h>

#if defined(__APPLE__)
#include <TargetConditionals.h>
#endif

#if !defined(__ANDROID__) && !(defined(__APPLE__) && TARGET_OS_IPHONE)
/* is `prog` an executable on PATH? */
static bool on_path(const char *prog) {
    const char *path = getenv("PATH");
    if (!path) path = "/usr/local/bin:/usr/bin:/bin";
    char buf[1024];
    while (*path) {
        const char *e = strchr(path, ':');
        size_t n = e ? (size_t)(e - path) : strlen(path);
        if (n > 0 && n + strlen(prog) + 2 < sizeof buf) {
            memcpy(buf, path, n);
            buf[n] = '/';
            strcpy(buf + n + 1, prog);
            if (access(buf, X_OK) == 0) return true;
        }
        if (!e) break;
        path = e + 1;
    }
    return false;
}

/* run argv detached (double fork: no zombie, no waiting for the notification daemon) */
static bool spawn(char *const argv[]) {
    pid_t pid = fork();
    if (pid < 0) return false;
    if (pid == 0) {
        if (fork() == 0) {
            FILE *devnull = freopen("/dev/null", "w", stdout);
            (void)devnull;
            devnull = freopen("/dev/null", "w", stderr);
            (void)devnull;
            execvp(argv[0], argv);
            _exit(127);
        }
        _exit(0);
    }
    int st;
    waitpid(pid, &st, 0);
    return true;
}
#endif

__attribute__((weak)) bool phpn_platform_notify(const char *title, const char *body, int id) {
    (void)id;
#if defined(__ANDROID__) || (defined(__APPLE__) && TARGET_OS_IPHONE)
    /* a console program (no UI backend): nothing to show it with */
    (void)title; (void)body;
    return false;
#elif defined(__APPLE__)
    /* AppleScript string literals: escape \ and " */
    size_t n = strlen(title) * 2 + strlen(body) * 2 + 64;
    char *script = malloc(n);
    if (!script) return false;
    char *o = script;
    o += sprintf(o, "display notification \"");
    for (const char *s = body; *s; s++) { if (*s == '"' || *s == '\\') *o++ = '\\'; *o++ = *s; }
    o += sprintf(o, "\" with title \"");
    for (const char *s = title; *s; s++) { if (*s == '"' || *s == '\\') *o++ = '\\'; *o++ = *s; }
    *o++ = '"';
    *o = 0;
    char *argv[] = {"osascript", "-e", script, NULL};
    bool ok = spawn(argv);
    free(script);
    return ok;
#else
    if (!on_path("notify-send")) return false;
    char *argv[] = {"notify-send", "--", (char *)title, (char *)body, NULL};
    return spawn(argv);
#endif
}
#endif

PHPN_BUILTIN(notify) {
    (void)self_;
    char *title = dup_str(ARG(0));
    char *body = argc > 1 ? dup_str(ARG(1)) : strdup("");
    int id = argc > 2 ? (int)phpn_to_int(ARG(2)) : 0;
    bool ok = false;
    const char *mode = getenv("PHPN_NOTIFY");
    if (title && body) {
        if (mode && !strcmp(mode, "log")) {
            fprintf(stderr, "[notification] %s: %s\n", title, body);
            ok = true;
        } else if (!(mode && !strcmp(mode, "off"))) {
            ok = phpn_platform_notify(title, body, id);
        }
    }
    free(title);
    free(body);
    return phpn_bool(ok);
}
