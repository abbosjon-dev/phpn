/* phpn UI: iOS platform layer (UIKit) for the software renderer (ui_soft.c).
 *
 * STATUS: experimental — written and syntax-reviewed without access to a Mac; not yet run on a device or simulator.
 *
 * Threads (same model as ui_android.c):
 *   - main (UI) thread: UIKit — PhpnViewController/PhpnView receive touches, keyboard input, layout changes
 *     (rotation, safe area, on-screen keyboard) and push them into an event queue (mutex + condition variable);
 *   - app thread: the PHP program (phpn_app_main, started by ios/main.m). ui_plat_poll() blocks on the condition
 *     variable; ui_plat_present() copies ui_px into a CGImage and hands it to the main thread, which sets it as the
 *     content view's layer contents.
 * ui_px / ui_resize() are only touched on the app thread; the main thread only publishes the wanted physical size.
 * Coordinates: UIKit points * screen scale = physical pixels (ui_scale = UIScreen.scale, so logical px == points).
 * The content view covers the safe area (minus the on-screen keyboard); the margins are filled with the colors of
 * the frame's top/bottom rows so the app looks edge-to-edge.
 * Written for ARC (the exported Xcode project enables CLANG_ENABLE_OBJC_ARC). */
#import <QuartzCore/QuartzCore.h>
#import <UIKit/UIKit.h>

#include "ui_platform.h"

#include <errno.h>
#include <pthread.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/time.h>
#include <time.h>

typedef struct {
    char type[8];
    double x, y;
    const char *key; /* static string (key name) or NULL */
    char *text;      /* malloc'd UTF-8 text or NULL */
    bool ctrl;
} IosEv;

#define QMAX 512
static IosEv queue[QMAX];
static int q_head = 0, q_len = 0;
static pthread_mutex_t mu = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t cv = PTHREAD_COND_INITIALIZER;
/* under mu: the size the main thread wants (physical pixels) and whether the view has been laid out */
static int want_pw = 0, want_ph = 0;
static bool view_ready = false;
static double screen_scale = 2.0;
/* frame hand-off app thread -> main thread (under mu) */
static CGImageRef next_frame = NULL;
static bool frame_scheduled = false;
static uint32_t edge_top = 0xFFFFFFFF, edge_bottom = 0xFFFFFFFF;

static void push_locked(IosEv e) {
    if (q_len == QMAX) { /* drop the oldest */
        free(queue[q_head].text);
        q_head = (q_head + 1) % QMAX;
        q_len--;
    }
    queue[(q_head + q_len) % QMAX] = e;
    q_len++;
    pthread_cond_signal(&cv);
}

static void push(IosEv e) {
    pthread_mutex_lock(&mu);
    push_locked(e);
    pthread_mutex_unlock(&mu);
}

static void push_simple(const char *type) {
    IosEv e = {0};
    strncpy(e.type, type, sizeof e.type - 1);
    push(e);
}

static void push_pointer(const char *type, double x, double y) {
    pthread_mutex_lock(&mu);
    if (!strcmp(type, "move") && q_len > 0) { /* coalesce consecutive moves */
        IosEv *last = &queue[(q_head + q_len - 1) % QMAX];
        if (!strcmp(last->type, "move")) {
            last->x = x;
            last->y = y;
            pthread_mutex_unlock(&mu);
            return;
        }
    }
    IosEv e = {0};
    strncpy(e.type, type, sizeof e.type - 1);
    e.x = x;
    e.y = y;
    push_locked(e);
    pthread_mutex_unlock(&mu);
}

static void push_key(const char *key, const char *text, bool ctrl) {
    IosEv e = {0};
    strcpy(e.type, "key");
    e.key = key;
    e.text = text ? strdup(text) : NULL;
    e.ctrl = ctrl;
    push(e);
}

/* ---------- PHPN_UI_SCRIPT: scripted input for automated runs (CI in the simulator) ----------
 * Same commands as the headless backend (tap X Y, down/move/up X Y, text ..., key NAME, wait MS, back),
 * coordinates in points. Events go into the same queue as real touches and keys. */

static const char *script_key(const char *name) {
    static const char *names[] = {"Enter", "Backspace", "Tab", "Escape", "Left", "Right", "Up", "Down", "Delete", "Home", "End"};
    for (size_t i = 0; i < sizeof names / sizeof *names; i++)
        if (!strcmp(names[i], name)) return names[i];
    return NULL;
}

static void *script_thread(void *arg) {
    FILE *f = arg;
    char line[4096];
    while (fgets(line, sizeof line, f)) {
        line[strcspn(line, "\r\n")] = 0;
        char cmd[32] = "";
        int off = 0;
        double a = 0, b = 0;
        if (sscanf(line, "%31s %n", cmd, &off) < 1 || cmd[0] == '#') continue;
        const char *rest = line + off;
        if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] script: %s\n", line);
        if (!strcmp(cmd, "tap") || !strcmp(cmd, "down") || !strcmp(cmd, "move") || !strcmp(cmd, "up")) {
            sscanf(rest, "%lf %lf", &a, &b);
            double s = screen_scale > 0 ? screen_scale : 1;
            push_pointer(!strcmp(cmd, "tap") ? "down" : cmd, a * s, b * s);
            if (!strcmp(cmd, "tap")) {
                usleep(50000);
                push_pointer("up", a * s, b * s);
                push_pointer("move", -1000, -1000);
            }
        } else if (!strcmp(cmd, "text")) {
            push_key(NULL, rest, false);
        } else if (!strcmp(cmd, "key")) {
            const char *k = script_key(rest);
            if (k) push_key(k, NULL, false);
        } else if (!strcmp(cmd, "wait")) {
            sscanf(rest, "%lf", &a);
            usleep((useconds_t)(a * 1000));
            continue;
        } else if (!strcmp(cmd, "back")) {
            push_simple("back");
        } else {
            fprintf(stderr, "[ui] unknown script command: %s\n", line);
        }
        usleep(120000); /* let the app handle and draw each step, like a fast user */
    }
    fclose(f);
    fprintf(stderr, "[ui] script finished\n");
    return NULL;
}

static void start_script(void) {
    const char *path = getenv("PHPN_UI_SCRIPT");
    if (!path || !*path) return;
    FILE *f = fopen(path, "r");
    if (!f) { fprintf(stderr, "[ui] failed to open script: %s\n", path); return; }
    pthread_t t;
    pthread_create(&t, NULL, script_thread, f);
    pthread_detach(t);
}

static UIColor *color_of(uint32_t p) {
    return [UIColor colorWithRed:((p >> 16) & 255) / 255.0 green:((p >> 8) & 255) / 255.0 blue:(p & 255) / 255.0 alpha:1.0];
}

/* ---------- views (main thread) ---------- */

@interface PhpnView : UIView <UIKeyInput>
@property (nonatomic) UITextAutocorrectionType autocorrectionType;
@property (nonatomic) UITextAutocapitalizationType autocapitalizationType;
@property (nonatomic) UITextSpellCheckingType spellCheckingType;
@property (nonatomic) UITextSmartQuotesType smartQuotesType;
@property (nonatomic) UITextSmartDashesType smartDashesType;
@property (nonatomic) UITextSmartInsertDeleteType smartInsertDeleteType;
@property (nonatomic) UIKeyboardType keyboardType;
@property (nonatomic) UIReturnKeyType returnKeyType;
@end

@implementation PhpnView
- (instancetype)initWithFrame:(CGRect)frame {
    if ((self = [super initWithFrame:frame])) {
        self.autocorrectionType = UITextAutocorrectionTypeNo;
        self.autocapitalizationType = UITextAutocapitalizationTypeNone;
        self.spellCheckingType = UITextSpellCheckingTypeNo;
        self.smartQuotesType = UITextSmartQuotesTypeNo;
        self.smartDashesType = UITextSmartDashesTypeNo;
        self.smartInsertDeleteType = UITextSmartInsertDeleteTypeNo;
        self.keyboardType = UIKeyboardTypeDefault;
        self.returnKeyType = UIReturnKeyDefault;
        self.multipleTouchEnabled = NO;
        self.opaque = YES;
        self.layer.contentsGravity = kCAGravityResize;
        self.layer.magnificationFilter = kCAFilterNearest;
        self.layer.contentsScale = screen_scale;
    }
    return self;
}

- (BOOL)canBecomeFirstResponder { return YES; }

/* ---- touches: first finger only, physical pixels relative to the content view ---- */
- (void)touch:(NSSet<UITouch *> *)touches type:(const char *)type {
    UITouch *t = touches.anyObject;
    if (!t) return;
    CGPoint p = [t locationInView:self];
    push_pointer(type, p.x * screen_scale, p.y * screen_scale);
}
- (void)touchesBegan:(NSSet<UITouch *> *)touches withEvent:(UIEvent *)event { (void)event; [self touch:touches type:"down"]; }
- (void)touchesMoved:(NSSet<UITouch *> *)touches withEvent:(UIEvent *)event { (void)event; [self touch:touches type:"move"]; }
- (void)touchesEnded:(NSSet<UITouch *> *)touches withEvent:(UIEvent *)event {
    (void)event;
    [self touch:touches type:"up"];
    push_pointer("move", -1000, -1000); /* finger lifted: no hover (like Android) */
}
- (void)touchesCancelled:(NSSet<UITouch *> *)touches withEvent:(UIEvent *)event { [self touchesEnded:touches withEvent:event]; }

/* ---- UIKeyInput: on-screen keyboard and hardware keyboard text ---- */
- (BOOL)hasText { return YES; } /* so Backspace is always delivered */
- (void)insertText:(NSString *)text {
    NSUInteger start = 0, n = text.length;
    for (NSUInteger i = 0; i <= n; i++) {
        BOOL nl = i < n && ([text characterAtIndex:i] == '\n' || [text characterAtIndex:i] == '\r');
        if (i == n || nl) {
            if (i > start) {
                const char *s = [text substringWithRange:NSMakeRange(start, i - start)].UTF8String;
                if (s && s[0]) push_key(NULL, s, false);
            }
            if (nl) push_key("Enter", NULL, false);
            start = i + 1;
        }
    }
}
- (void)deleteBackward { push_key("Backspace", NULL, false); }

/* ---- hardware keyboard: keys that do not produce text (iOS 13.4+) ---- */
- (void)pressesBegan:(NSSet<UIPress *> *)presses withEvent:(UIPressesEvent *)event {
    BOOL handled = NO;
    if (@available(iOS 13.4, *)) {
        for (UIPress *p in presses) {
            UIKey *k = p.key;
            if (!k) continue;
            const char *name = NULL;
            switch (k.keyCode) {
            case UIKeyboardHIDUsageKeyboardLeftArrow: name = "Left"; break;
            case UIKeyboardHIDUsageKeyboardRightArrow: name = "Right"; break;
            case UIKeyboardHIDUsageKeyboardUpArrow: name = "Up"; break;
            case UIKeyboardHIDUsageKeyboardDownArrow: name = "Down"; break;
            case UIKeyboardHIDUsageKeyboardEscape: name = "Escape"; break;
            case UIKeyboardHIDUsageKeyboardTab: name = "Tab"; break;
            case UIKeyboardHIDUsageKeyboardDeleteForward: name = "Delete"; break;
            case UIKeyboardHIDUsageKeyboardHome: name = "Home"; break;
            case UIKeyboardHIDUsageKeyboardEnd: name = "End"; break;
            default: break;
            }
            bool ctrl = (k.modifierFlags & (UIKeyModifierControl | UIKeyModifierCommand)) != 0;
            if (name) {
                push_key(name, NULL, ctrl);
                handled = YES;
            } else if (ctrl && k.charactersIgnoringModifiers.length == 1) { /* Cmd/Ctrl + letter shortcuts */
                push_key(NULL, k.charactersIgnoringModifiers.lowercaseString.UTF8String, true);
                handled = YES;
            }
        }
    }
    if (!handled) [super pressesBegan:presses withEvent:event];
}
@end

@interface PhpnViewController : UIViewController
@property (nonatomic, strong) PhpnView *content;
@property (nonatomic, strong) UIView *bottomFill;
@property (nonatomic) CGFloat keyboardTop; /* in self.view coordinates; 0 = no keyboard */
@property (nonatomic) BOOL darkTop;
@end

static PhpnViewController *g_vc = nil;

@implementation PhpnViewController
- (void)viewDidLoad {
    [super viewDidLoad];
    screen_scale = self.view.window.screen.scale > 0 ? self.view.window.screen.scale : UIScreen.mainScreen.scale;
    self.view.backgroundColor = UIColor.whiteColor;
    self.bottomFill = [[UIView alloc] initWithFrame:CGRectZero];
    self.bottomFill.backgroundColor = UIColor.whiteColor;
    self.bottomFill.userInteractionEnabled = NO;
    [self.view addSubview:self.bottomFill];
    self.content = [[PhpnView alloc] initWithFrame:self.view.bounds];
    [self.view addSubview:self.content];
    NSNotificationCenter *nc = NSNotificationCenter.defaultCenter;
    [nc addObserver:self selector:@selector(keyboardChanged:) name:UIKeyboardWillChangeFrameNotification object:nil];
    [nc addObserver:self selector:@selector(keyboardHidden:) name:UIKeyboardWillHideNotification object:nil];
    [nc addObserver:self selector:@selector(becameActive:) name:UIApplicationDidBecomeActiveNotification object:nil];
}

- (void)keyboardChanged:(NSNotification *)n {
    UIScreen *screen = self.view.window.screen;
    if (!screen) return;
    CGRect r = [n.userInfo[UIKeyboardFrameEndUserInfoKey] CGRectValue]; /* screen coordinates */
    r = [self.view convertRect:r fromCoordinateSpace:screen.coordinateSpace];
    self.keyboardTop = r.origin.y < self.view.bounds.size.height ? r.origin.y : 0;
    [self.view setNeedsLayout];
}

- (void)keyboardHidden:(NSNotification *)n {
    (void)n;
    self.keyboardTop = 0;
    [self.view setNeedsLayout];
}

- (void)becameActive:(NSNotification *)n { (void)n; push_simple("expose"); }

- (void)viewDidLayoutSubviews {
    [super viewDidLayoutSubviews];
    CGRect f = self.view.safeAreaLayoutGuide.layoutFrame;
    if (self.keyboardTop > 0 && self.keyboardTop < CGRectGetMaxY(f)) f.size.height = self.keyboardTop - f.origin.y;
    if (f.size.width < 1 || f.size.height < 1) return;
    if (self.view.window.screen.scale > 0) screen_scale = self.view.window.screen.scale;
    self.content.frame = f;
    self.content.layer.contentsScale = screen_scale;
    CGFloat bottom = CGRectGetMaxY(f);
    self.bottomFill.frame = CGRectMake(0, bottom, self.view.bounds.size.width, self.view.bounds.size.height - bottom);
    int pw = (int)(f.size.width * screen_scale + 0.5), ph = (int)(f.size.height * screen_scale + 0.5);
    pthread_mutex_lock(&mu);
    bool changed = pw != want_pw || ph != want_ph;
    want_pw = pw;
    want_ph = ph;
    view_ready = true;
    if (changed) {
        IosEv e = {0};
        strcpy(e.type, "resize");
        push_locked(e);
    }
    pthread_cond_broadcast(&cv);
    pthread_mutex_unlock(&mu);
}

- (void)showFrame {
    pthread_mutex_lock(&mu);
    CGImageRef img = next_frame;
    next_frame = NULL;
    frame_scheduled = false;
    uint32_t top = edge_top, bottom = edge_bottom;
    pthread_mutex_unlock(&mu);
    if (!img) return;
    [CATransaction begin];
    [CATransaction setDisableActions:YES];
    self.content.layer.contents = (__bridge id)img;
    [CATransaction commit];
    CGImageRelease(img);
    self.view.backgroundColor = color_of(top);
    self.bottomFill.backgroundColor = color_of(bottom);
    BOOL dark = (((top >> 16) & 255) * 299 + ((top >> 8) & 255) * 587 + (top & 255) * 114) / 1000 < 128;
    if (dark != self.darkTop) {
        self.darkTop = dark;
        [self setNeedsStatusBarAppearanceUpdate];
    }
}

- (UIStatusBarStyle)preferredStatusBarStyle {
    if (@available(iOS 13.0, *)) return self.darkTop ? UIStatusBarStyleLightContent : UIStatusBarStyleDarkContent;
    return UIStatusBarStyleDefault;
}

- (BOOL)prefersHomeIndicatorAutoHidden { return NO; }
@end

/* called by ios/main.m on the main thread: the window's root view controller */
UIViewController *phpn_ios_ui_controller(void) {
    if (!g_vc) g_vc = [[PhpnViewController alloc] init];
    return g_vc;
}

/* ---------- platform interface (app thread) ---------- */

static void deadline_in(struct timespec *ts, int ms) {
    struct timeval now;
    gettimeofday(&now, NULL);
    long long ns = (long long)now.tv_usec * 1000 + (long long)(ms % 1000) * 1000000;
    ts->tv_sec = now.tv_sec + ms / 1000 + (time_t)(ns / 1000000000);
    ts->tv_nsec = (long)(ns % 1000000000);
}

bool ui_plat_open(const char *title, int w, int h) {
    (void)title; /* iOS apps have no window title (the home screen shows CFBundleDisplayName) */
    pthread_mutex_lock(&mu);
    struct timespec ts;
    deadline_in(&ts, 10000); /* the scene/view may not exist yet — wait up to 10 seconds */
    while (!view_ready) if (pthread_cond_timedwait(&cv, &mu, &ts) == ETIMEDOUT) break;
    bool ok = view_ready;
    int pw = want_pw, ph = want_ph;
    ui_scale = screen_scale;
    /* the first frame is drawn at this size: drop the queued resize events */
    for (int i = 0; i < q_len; i++) {
        IosEv *e = &queue[(q_head + i) % QMAX];
        if (!strcmp(e->type, "resize")) strcpy(e->type, "expose");
    }
    pthread_mutex_unlock(&mu);
    if (ok) ui_resize(pw, ph);
    else ui_resize((int)(w * ui_scale), (int)(h * ui_scale));
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] iOS: %dx%d pixels, scale %.2f\n", ui_pw, ui_ph, ui_scale);
    start_script();
    return ok;
}

static void release_pixels(void *info, const void *data, size_t size) {
    (void)info; (void)size;
    free((void *)data);
}

void ui_plat_present(void) {
    if (!ui_px) return;
    size_t n = (size_t)ui_pw * (size_t)ui_ph * 4;
    void *copy = malloc(n);
    if (!copy) return;
    memcpy(copy, ui_px, n);
    CGColorSpaceRef cs = CGColorSpaceCreateDeviceRGB();
    CGDataProviderRef dp = CGDataProviderCreateWithData(NULL, copy, n, release_pixels);
    /* 0xAARRGGBB is B,G,R,A in little-endian memory */
    CGImageRef img = CGImageCreate((size_t)ui_pw, (size_t)ui_ph, 8, 32, (size_t)ui_pw * 4, cs,
                                   kCGImageAlphaNoneSkipFirst | kCGBitmapByteOrder32Little, dp, NULL, false,
                                   kCGRenderingIntentDefault);
    CGDataProviderRelease(dp);
    CGColorSpaceRelease(cs);
    if (!img) return;
    pthread_mutex_lock(&mu);
    if (next_frame) CGImageRelease(next_frame); /* the main thread has not shown the previous one: skip it */
    next_frame = img;
    edge_top = ui_px[0];
    edge_bottom = ui_px[(size_t)(ui_ph - 1) * (size_t)ui_pw];
    bool schedule = !frame_scheduled;
    frame_scheduled = true;
    pthread_mutex_unlock(&mu);
    if (schedule) dispatch_async(dispatch_get_main_queue(), ^{ [g_vc showFrame]; });
}

void ui_plat_keyboard(bool show) {
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] keyboard: %s\n", show ? "shown" : "hidden");
    dispatch_async(dispatch_get_main_queue(), ^{
        if (!g_vc) return;
        if (show) [g_vc.content becomeFirstResponder];
        else [g_vc.content resignFirstResponder];
    });
}

Value ui_plat_poll(int timeout_ms) {
    pthread_mutex_lock(&mu);
    if (q_len == 0 && timeout_ms < 0) {
        while (q_len == 0) pthread_cond_wait(&cv, &mu);
    } else if (q_len == 0 && timeout_ms > 0) {
        struct timespec ts;
        deadline_in(&ts, timeout_ms);
        while (q_len == 0) if (pthread_cond_timedwait(&cv, &mu, &ts) == ETIMEDOUT) break;
    }
    if (q_len == 0) {
        pthread_mutex_unlock(&mu);
        return PHPN_NULL;
    }
    IosEv e = queue[q_head];
    q_head = (q_head + 1) % QMAX;
    q_len--;
    int pw = want_pw, ph = want_ph;
    pthread_mutex_unlock(&mu);

    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] %s %.0f %.0f %s%s\n", e.type, e.x, e.y, e.key ? e.key : "", e.text ? e.text : "");
    if (!strcmp(e.type, "move") || !strcmp(e.type, "down") || !strcmp(e.type, "up")) return ui_pointer_event(e.type, e.x, e.y);
    if (!strcmp(e.type, "resize")) {
        if (pw == ui_pw && ph == ui_ph) return ui_event("expose");
        ui_resize(pw, ph);
        int lw, lh;
        ui_logical_size(&lw, &lh);
        Value v = ui_event("resize");
        ui_event_set(v, "w", phpn_int(lw));
        ui_event_set(v, "h", phpn_int(lh));
        return v;
    }
    Value v = ui_event(e.type);
    if (!strcmp(e.type, "key")) {
        ui_event_set(v, "key", e.key ? phpn_str_cstr(e.key) : PHPN_NULL);
        ui_event_set(v, "ctrl", phpn_bool(e.ctrl));
        if (e.text) ui_event_set(v, "text", phpn_str_cstr(e.text));
    }
    free(e.text);
    return v;
}

void ui_plat_close(void) {
    const char *shot = getenv("PHPN_UI_SHOT");
    if (shot) ui_write_png(shot);
    ui_plat_keyboard(false);
}
