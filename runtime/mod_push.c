/* phpn module: receiving remote push notifications in an app (docs/ui/notifications.md, lib/kit_push.php).
 *   push_subscribe(string $vapidPublicKey = ''): ?string   asks for permission and registers with the platform's
 *                                                          push service; the token to send to the server, or null
 *                                                          while it is not known yet (a 'token' event follows)
 *   push_token(): ?string                                   the last token, without registering
 *   push_platform(): string                                 'web' | 'android' | 'ios' | '' (the /api/devices platform)
 *   __push_poll(): ?array                                   the next event: [type, data] — type 't' token, 'm' message,
 *                                                          'o' a notification was tapped, 'e' error (lib/kit_push.php)
 * Platforms:
 *   web      the Push API: the service worker (runtime/web/sw.js) shows the notification and forwards the message to
 *            the page; the subscription is the browser's PushSubscription JSON (endpoint + keys) — the server sends
 *            Web Push (lib/Push.php). Needs the installable build (sw.js) over https:// or http://localhost.
 *   Android  UnifiedPush (https://unifiedpush.org): a distributor app (ntfy, …) holds the connection; the APK gets a
 *            small receiver class (runtime/android/push/PushReceiver.java, added by the APK build) that registers,
 *            decrypts the Web Push messages and shows a notification when the app is not in front. The token is a
 *            Web Push subscription JSON as on the web, so the server sends both the same way.
 *   iOS      APNs: registerForRemoteNotifications in runtime/ios/main.m (-DPHPN_PUSH); the token is the device token
 *            in hex (UNTESTED on a device: compiled in CI only).
 *   others   no push service: push_subscribe() returns $PHPN_PUSH_TOKEN (tests, desktop development) or null
 *            (also an Android program run outside an APK). */
#include "phpn.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

static char *dup_value(Value v) {
    v = S(v);
    char *p = malloc(v.len + 1);
    if (!p) return NULL;
    memcpy(p, phpn_sdata(v), v.len);
    p[v.len] = 0;
    return p;
}

static Value event_value(int type, const char *data, size_t n) {
    char t[2] = {(char)type, 0};
    PArr *a = phpn_arr_new(2);
    phpn_arr_push(a, phpn_str_cstr(t));
    phpn_arr_push(a, phpn_str(data ? data : "", data ? n : 0));
    return phpn_arr_value(a);
}

/* no push service (desktop, tests, an Android binary outside an APK): PHPN_PUSH_TOKEN is a stand-in token, so the
 * registration flow can be tried and tested; push_subscribe() returns it and a 'token' event follows */
static char *fake_tok;
static bool fake_announced;

__attribute__((unused)) static Value fake_token(void) {
    return fake_tok ? phpn_str_cstr(fake_tok) : PHPN_NULL;
}

__attribute__((unused)) static Value fake_subscribe(void) {
    const char *t = getenv("PHPN_PUSH_TOKEN");
    if (t && *t && (!fake_tok || strcmp(fake_tok, t))) {
        free(fake_tok);
        fake_tok = strdup(t);
        fake_announced = false;
    }
    return fake_token();
}

__attribute__((unused)) static Value fake_poll(void) {
    if (fake_tok && !fake_announced) {
        fake_announced = true;
        return event_value('t', fake_tok, strlen(fake_tok));
    }
    return PHPN_NULL;
}

/* ===================================================================== web */
#if defined(__EMSCRIPTEN__)
#include <emscripten.h>

#define PUSH_PLATFORM "web"

/* events from the service worker (push 'm', notificationclick 'o') and from subscribing ('t', 'e') wait in
 * Module.phpnPush.q; the bytes of the current one in Module.phpnPush.buf */
EM_JS(void, web_push_listen, (void), {
    var P = Module['phpnPush'] || (Module['phpnPush'] = {'q': [], 'token': "", 'buf': null, 'on': false});
    if (P['on'] || typeof navigator == 'undefined' || !navigator['serviceWorker']) return;
    P['on'] = true;
    navigator['serviceWorker']['addEventListener']('message', function (e) {
        var d = e['data'];
        if (!d || ['m', 'o', 't'].indexOf(d['phpnPush']) < 0) return;
        if (d['phpnPush'] == 't') P['token'] = String(d['payload']);
        P['q'].push([d['phpnPush'], String(d['payload'] || "")]);
    });
});

EM_ASYNC_JS(int, web_push_subscribe, (const char *vapid), {
    var P = Module['phpnPush'] || (Module['phpnPush'] = {'q': [], 'token': "", 'buf': null, 'on': false});
    var fail = function (m) { P['q'].push(['e', m]); return 0; };
    if (typeof navigator == 'undefined' || !navigator['serviceWorker'] || typeof PushManager == 'undefined') {
        return fail('Web Push is not available in this browser');
    }
    try {
        if (typeof Notification != 'undefined' && Notification['permission'] != 'granted') {
            var perm = await Notification['requestPermission']();
            if (perm != 'granted') return fail('notification permission: ' + perm);
        }
        // the installable build registers sw.js; without it there is nothing to receive pushes with
        var reg = await Promise.race([navigator['serviceWorker']['ready'],
            new Promise(function (r) { setTimeout(function () { r(null); }, 10000); })]);
        if (!reg) return fail('no service worker: Web Push needs the installable web build over https:// or http://localhost');
        var key = UTF8ToString(vapid);
        var bytes = null;
        if (key) {
            var b = atob(key.replace(/-/g, '+').replace(/_/g, '/') + '===='.slice(0, (4 - key.length % 4) % 4));
            bytes = new Uint8Array(b.length);
            for (var i = 0; i < b.length; i++) bytes[i] = b.charCodeAt(i);
        }
        var pm = reg['pushManager'];
        var sub = await pm['getSubscription']();
        if (sub && bytes) {
            // subscribed with another server key (the VAPID keys changed): subscribe again
            var old = sub['options'] && sub['options']['applicationServerKey'] ? new Uint8Array(sub['options']['applicationServerKey']) : null;
            if (old && (old.length != bytes.length || old.some(function (v, i) { return v != bytes[i]; }))) {
                await sub['unsubscribe']();
                sub = null;
            }
        }
        if (!sub) {
            var opts = {'userVisibleOnly': true};
            if (bytes) opts['applicationServerKey'] = bytes;
            sub = await pm['subscribe'](opts);
        }
        var j = sub['toJSON']();
        var json = JSON.stringify({'endpoint': j['endpoint'], 'keys': j['keys']});
        if (json != P['token']) {
            P['token'] = json;
            P['q'].push(['t', json]);
        }
        return 1;
    } catch (e) {
        return fail(String((e && e['message']) || e));
    }
});

/* the next event's type (0: none); its data is then in buf */
EM_JS(int, web_push_next, (void), {
    var P = Module['phpnPush'];
    if (!P || !P['q'].length) return 0;
    var ev = P['q'].shift();
    P['buf'] = new TextEncoder().encode(ev[1]);
    return ev[0].charCodeAt(0);
});

/* the token into buf; its length (-1: none) */
EM_JS(int, web_push_token, (void), {
    var P = Module['phpnPush'];
    if (!P || !P['token']) return -1;
    P['buf'] = new TextEncoder().encode(P['token']);
    return P['buf'].length;
});

EM_JS(int, web_push_buf_len, (void), {
    var P = Module['phpnPush'];
    return P && P['buf'] ? P['buf'].length : 0;
});

EM_JS(void, web_push_buf_copy, (char *dst), {
    var P = Module['phpnPush'];
    if (P && P['buf'] && P['buf'].length) HEAPU8.set(P['buf'], dst);
});

static Value buf_value(void) {
    int n = web_push_buf_len();
    if (n <= 0) return phpn_str("", 0);
    char *p = malloc((size_t)n);
    if (!p) return phpn_str("", 0);
    web_push_buf_copy(p);
    Value v = phpn_str(p, (size_t)n);
    free(p);
    return v;
}

static Value plat_token(void) {
    return web_push_token() < 0 ? PHPN_NULL : buf_value();
}

static Value plat_subscribe(const char *vapid) {
    web_push_listen();
    web_push_subscribe(vapid);
    return plat_token();
}

static Value plat_poll(void) {
    web_push_listen();
    int t = web_push_next();
    if (!t) return PHPN_NULL;
    Value data = buf_value();
    return event_value(t, phpn_sdata(data), data.len);
}

/* ===================================================================== Android (UnifiedPush) */
#elif defined(__ANDROID__)
#include <android/native_activity.h>
#include <jni.h>

#define PUSH_PLATFORM "android"

/* ui_android.c has the activity (a console APK has none: no push there) */
__attribute__((weak)) ANativeActivity *phpn_android_activity(void) { return NULL; }

static jclass push_cls; /* phpn.push.PushReceiver (a global reference), loaded through the app's class loader */
static bool push_missing;

static JNIEnv *jenv(ANativeActivity *a) {
    JNIEnv *env = NULL;
    if ((*a->vm)->GetEnv(a->vm, (void **)&env, JNI_VERSION_1_6) == JNI_OK) return env;
    return (*a->vm)->AttachCurrentThread(a->vm, &env, NULL) == 0 ? env : NULL;
}

static bool jclear(JNIEnv *env) {
    if ((*env)->ExceptionCheck(env)) {
        (*env)->ExceptionClear(env);
        return true;
    }
    return false;
}

/* the receiver class: FindClass on a native thread only sees system classes, so ask the activity's class loader */
static jclass receiver(JNIEnv *env, ANativeActivity *a) {
    if (push_cls || push_missing) return push_cls;
    jclass ac = (*env)->GetObjectClass(env, a->clazz);
    jmethodID gcl = ac ? (*env)->GetMethodID(env, ac, "getClassLoader", "()Ljava/lang/ClassLoader;") : NULL;
    jobject loader = gcl ? (*env)->CallObjectMethod(env, a->clazz, gcl) : NULL;
    jclass lc = loader ? (*env)->FindClass(env, "java/lang/ClassLoader") : NULL;
    jmethodID load = lc ? (*env)->GetMethodID(env, lc, "loadClass", "(Ljava/lang/String;)Ljava/lang/Class;") : NULL;
    jobject c = load ? (*env)->CallObjectMethod(env, loader, load, (*env)->NewStringUTF(env, "phpn.push.PushReceiver")) : NULL;
    if (jclear(env) || !c) {
        push_missing = true; /* built without the receiver (not an APK with the push module) */
        fprintf(stderr, "push: phpn.push.PushReceiver is not in this APK\n");
        return NULL;
    }
    push_cls = (jclass)(*env)->NewGlobalRef(env, c);
    return push_cls;
}

/* calls a static byte[] method of the receiver: (Context[, String]) or () — the UTF-8 result (NULL: none) */
static char *call_bytes(const char *name, const char *arg, size_t *len) {
    ANativeActivity *a = phpn_android_activity();
    JNIEnv *env = a ? jenv(a) : NULL;
    if (!env || (*env)->PushLocalFrame(env, 16) != 0) return NULL;
    char *out = NULL;
    jclass c = receiver(env, a);
    if (c) {
        jbyteArray r = NULL;
        if (arg) {
            jmethodID m = (*env)->GetStaticMethodID(env, c, name, "(Landroid/content/Context;Ljava/lang/String;)[B");
            if (m) r = (jbyteArray)(*env)->CallStaticObjectMethod(env, c, m, a->clazz, (*env)->NewStringUTF(env, arg));
        } else if (!strcmp(name, "poll")) {
            jmethodID m = (*env)->GetStaticMethodID(env, c, name, "()[B");
            if (m) r = (jbyteArray)(*env)->CallStaticObjectMethod(env, c, m);
        } else {
            jmethodID m = (*env)->GetStaticMethodID(env, c, name, "(Landroid/content/Context;)[B");
            if (m) r = (jbyteArray)(*env)->CallStaticObjectMethod(env, c, m, a->clazz);
        }
        if (jclear(env)) r = NULL;
        if (r) {
            jsize n = (*env)->GetArrayLength(env, r);
            out = malloc((size_t)n + 1);
            if (out) {
                (*env)->GetByteArrayRegion(env, r, 0, n, (jbyte *)out);
                out[n] = 0;
                *len = (size_t)n;
            }
        }
    }
    (*env)->PopLocalFrame(env, NULL);
    return out;
}

static Value take(char *s, size_t n) {
    if (!s) return PHPN_NULL;
    Value v = phpn_str(s, n);
    free(s);
    return v;
}

static Value plat_token(void) {
    if (!phpn_android_activity()) return fake_token();
    size_t n = 0;
    return take(call_bytes("token", NULL, &n), n);
}

static Value plat_subscribe(const char *vapid) {
    if (!phpn_android_activity()) return fake_subscribe();
    size_t n = 0;
    return take(call_bytes("subscribe", vapid, &n), n);
}

static Value plat_poll(void) {
    if (!phpn_android_activity()) return fake_poll();
    if (push_missing) return PHPN_NULL;
    size_t n = 0;
    char *s = call_bytes("poll", NULL, &n);
    if (!s) return PHPN_NULL;
    Value v = n ? event_value(s[0], s + 1, n - 1) : PHPN_NULL;
    free(s);
    return v;
}

/* ===================================================================== iOS (APNs) */
#elif defined(PHPN_IOS)

#define PUSH_PLATFORM "ios"

/* runtime/ios/main.m (-DPHPN_PUSH): malloc'd UTF-8 strings, NULL when there is none */
char *phpn_ios_push_subscribe(void);
char *phpn_ios_push_token(void);
char *phpn_ios_push_poll(int *type);

static Value take(char *s) {
    if (!s) return PHPN_NULL;
    Value v = phpn_str_cstr(s);
    free(s);
    return v;
}

static Value plat_token(void) { return take(phpn_ios_push_token()); }

static Value plat_subscribe(const char *vapid) {
    (void)vapid; /* APNs has no application server key */
    return take(phpn_ios_push_subscribe());
}

static Value plat_poll(void) {
    int t = 0;
    char *s = phpn_ios_push_poll(&t);
    if (!s) return PHPN_NULL;
    Value v = event_value(t, s, strlen(s));
    free(s);
    return v;
}

/* ===================================================================== no push service */
#else

#define PUSH_PLATFORM ""

static Value plat_token(void) { return fake_token(); }
static Value plat_subscribe(const char *vapid) { (void)vapid; return fake_subscribe(); }
static Value plat_poll(void) { return fake_poll(); }
#endif

PHPN_BUILTIN(push_subscribe) {
    (void)self_;
    char *vapid = argc > 0 && ARG(0).t != T_NULL ? dup_value(ARG(0)) : strdup("");
    Value r = plat_subscribe(vapid ? vapid : "");
    free(vapid);
    return r;
}

PHPN_BUILTIN(push_token) {
    (void)self_; (void)argc; (void)argv;
    return plat_token();
}

PHPN_BUILTIN(push_platform) {
    (void)self_; (void)argc; (void)argv;
    return phpn_str_cstr(PUSH_PLATFORM);
}

PHPN_BUILTIN(__push_poll) {
    (void)self_; (void)argc; (void)argv;
    return plat_poll();
}
