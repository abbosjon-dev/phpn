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
 * Input: first finger -> down/move/up (as on Android); two fingers -> "pinch" {x, y, scale}; iPad trackpad / mouse
 * wheel -> "scroll" {x, y, dy}; iPad pointer hover -> "move"; hardware and on-screen keyboard -> "key".
 * Platform views: {webview} as a WKWebView, {video} as an AVPlayerViewController's view (see below).
 * Written for ARC (the exported Xcode project enables CLANG_ENABLE_OBJC_ARC). */
#import <AVFoundation/AVFoundation.h>
#import <AVKit/AVKit.h>
#import <QuartzCore/QuartzCore.h>
#import <UIKit/UIKit.h>
#import <UserNotifications/UserNotifications.h>
#import <WebKit/WebKit.h>

#include "ui_platform.h"
#include "ui_image.h"

#include <errno.h>
#include <math.h>
#include <pthread.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/time.h>
#include <time.h>
#include <unistd.h>

typedef struct {
    char type[8];
    double x, y;
    double d;        /* scroll: dy (lines, + = down); pinch: scale factor since the previous pinch event */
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

/* scroll (trackpad / mouse wheel) and pinch: consecutive events are merged, so a slow app thread gets one event
 * with the summed dy / multiplied scale instead of a backlog */
static void push_gesture(const char *type, double x, double y, double d) {
    pthread_mutex_lock(&mu);
    bool scroll = !strcmp(type, "scroll");
    if (q_len > 0) {
        IosEv *last = &queue[(q_head + q_len - 1) % QMAX];
        if (!strcmp(last->type, type)) {
            last->x = x;
            last->y = y;
            last->d = scroll ? last->d + d : last->d * d;
            pthread_mutex_unlock(&mu);
            return;
        }
    }
    IosEv e = {0};
    strncpy(e.type, type, sizeof e.type - 1);
    e.x = x;
    e.y = y;
    e.d = d;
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
 * Same commands as the headless backend, coordinates in points:
 *   tap X Y · down/move/up X Y · swipe X1 Y1 X2 Y2 [MS] (down, moves every ~16 ms, up) · scroll X Y DY (wheel, lines)
 *   drag (= swipe) · wheel X Y DX DY (trackpad pixels, vertical part) · clipboard TEXT (in-memory clipboard)
 *   pinch X Y SCALE · text ... · key NAME | key ctrl+LETTER · wait MS · back · mark NAME (prints "[ui] mark NAME" to stderr, so a
 *   driver such as CI can take a screenshot at that point; "shot" is ignored here — use simctl io screenshot).
 *   pview-tap ID X Y · pview-type ID TEXT: into a native web view (pv_script_input: a touch cannot be synthesized
 *   with public API, so the tap focuses and clicks the page's element at X Y; the text goes to the web view's own
 *   text input — the UIKeyInput the software keyboard types into — when it has the focus, else into the page with
 *   document.execCommand("insertText"), which fires the same input events).
 * Events go into the same queue as real touches and keys. */
static void pv_script_input(int64_t vid, const char *what, double x, double y, const char *text);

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
        } else if (!strcmp(cmd, "swipe") || !strcmp(cmd, "drag")) {
            double x1 = 0, y1 = 0, x2 = 0, y2 = 0, ms = 300, s = screen_scale > 0 ? screen_scale : 1;
            sscanf(rest, "%lf %lf %lf %lf %lf", &x1, &y1, &x2, &y2, &ms);
            int n = ms > 16 ? (int)(ms / 16) : 1;
            push_pointer("down", x1 * s, y1 * s);
            for (int i = 1; i <= n; i++) {
                usleep((useconds_t)(ms * 1000 / n));
                push_pointer("move", (x1 + (x2 - x1) * i / n) * s, (y1 + (y2 - y1) * i / n) * s);
            }
            push_pointer("up", x2 * s, y2 * s);
            push_pointer("move", -1000, -1000);
        } else if (!strcmp(cmd, "scroll") || !strcmp(cmd, "pinch")) {
            double d = 1, s = screen_scale > 0 ? screen_scale : 1;
            sscanf(rest, "%lf %lf %lf", &a, &b, &d);
            push_gesture(cmd, a * s, b * s, d);
        } else if (!strcmp(cmd, "mark")) {
            fprintf(stderr, "[ui] mark %s\n", rest);
            continue;
        } else if (!strcmp(cmd, "shot")) {
            continue;
        } else if (!strcmp(cmd, "text")) {
            push_key(NULL, rest, false);
        } else if (!strcmp(cmd, "wheel")) {
            double dx = 0, dy = 0, s = screen_scale > 0 ? screen_scale : 1;
            sscanf(rest, "%lf %lf %lf %lf", &a, &b, &dx, &dy);
            push_gesture("scroll", a * s, b * s, dy / 56.0);
        } else if (!strcmp(cmd, "clipboard")) {
            ui_clipboard_store(rest, strlen(rest));
            continue;
        } else if (!strcmp(cmd, "key")) {
            static const char *const letters[26] = {"a", "b", "c", "d", "e", "f", "g", "h", "i", "j", "k", "l", "m",
                                                    "n", "o", "p", "q", "r", "s", "t", "u", "v", "w", "x", "y", "z"};
            const char *k = script_key(rest);
            if (k) push_key(k, NULL, false);
            else if ((!strncmp(rest, "ctrl+", 5) || !strncmp(rest, "cmd+", 4)) && strlen(strchr(rest, '+') + 1) == 1) {
                char c = strchr(rest, '+')[1];
                if (c >= 'a' && c <= 'z') push_key(letters[c - 'a'], NULL, true); /* key "c" with ctrl */
            }
        } else if (!strcmp(cmd, "wait")) {
            sscanf(rest, "%lf", &a);
            usleep((useconds_t)(a * 1000));
            continue;
        } else if (!strcmp(cmd, "back")) {
            push_simple("back");
        } else if (!strcmp(cmd, "pview-tap")) {
            long long vid = 0;
            double x = 0, y = 0;
            if (sscanf(rest, "%lld %lf %lf", &vid, &x, &y) == 3) pv_script_input(vid, "tap", x, y, NULL);
        } else if (!strcmp(cmd, "pview-type")) {
            long long vid = 0;
            int n = 0;
            if (sscanf(rest, "%lld %n", &vid, &n) >= 1) pv_script_input(vid, "type", 0, 0, rest + n);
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

/* Touch tracking (main thread only). Like Android, the first finger drives down/move/up (drag-to-scroll, swipe,
 * long press and pull-to-refresh are built from those in lib/Ui.php / lib/View.php). A second finger turns the
 * gesture into a pinch: the first finger's gesture ends with an "up" off-screen (so nothing is clicked), then
 * "pinch" events {x, y, scale} follow until every finger is lifted. UITouch objects are not retained — only their
 * addresses are kept, as identities, for the duration of one touch sequence. */
static const void *touch1 = NULL, *touch2 = NULL;
static CGPoint touch1_at, touch2_at;
static bool pinching = false;
static double pinch_dist = 0;

static double dist(CGPoint a, CGPoint b) { return hypot(a.x - b.x, a.y - b.y); }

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
        self.multipleTouchEnabled = YES; /* second finger: pinch */
        self.opaque = YES;
        self.layer.contentsGravity = kCAGravityResize;
        self.layer.magnificationFilter = kCAFilterNearest;
        self.layer.contentsScale = screen_scale;
        if (@available(iOS 13.4, *)) {
            /* iPad trackpad / mouse wheel: two-finger scrolling arrives as a pan gesture with no touches */
            UIPanGestureRecognizer *pan = [[UIPanGestureRecognizer alloc] initWithTarget:self action:@selector(phpnScroll:)];
            pan.allowedScrollTypesMask = UIScrollTypeMaskAll;
            pan.maximumNumberOfTouches = 0; /* scroll events only — finger drags stay ordinary touches */
            pan.cancelsTouchesInView = NO; /* never delays or steals finger touches */
            pan.delaysTouchesEnded = NO;
            [self addGestureRecognizer:pan];
        }
        if (@available(iOS 13.0, *)) {
            /* iPad pointer (trackpad / mouse) hovering without a click: "move" events, like a desktop mouse */
            UIHoverGestureRecognizer *hover = [[UIHoverGestureRecognizer alloc] initWithTarget:self action:@selector(phpnHover:)];
            [self addGestureRecognizer:hover];
        }
    }
    return self;
}

/* trackpad/wheel: translation since the last callback -> "scroll" with dy in lines (+ = down), same scale as the
 * Cocoa backend for precise deltas (points / 40); on release a short coast from the gesture's velocity */
- (void)phpnScroll:(UIPanGestureRecognizer *)g {
    CGPoint p = [g locationInView:self];
    CGPoint tr = [g translationInView:self];
    [g setTranslation:CGPointZero inView:self];
    double s = screen_scale;
    if (tr.y != 0) push_gesture("scroll", p.x * s, p.y * s, -tr.y / 40.0);
    if (g.state == UIGestureRecognizerStateEnded) {
        double v = [g velocityInView:self].y; /* points per second */
        if (fabs(v) > 200) push_gesture("scroll", p.x * s, p.y * s, -fmax(-3000.0, fmin(3000.0, v * 0.35)) / 56.0);
    }
}

- (void)phpnHover:(UIGestureRecognizer *)g {
    if (touch1) return; /* a touch is in progress */
    if (g.state == UIGestureRecognizerStateBegan || g.state == UIGestureRecognizerStateChanged) {
        CGPoint p = [g locationInView:self];
        push_pointer("move", p.x * screen_scale, p.y * screen_scale);
    } else if (g.state == UIGestureRecognizerStateEnded || g.state == UIGestureRecognizerStateCancelled) {
        push_pointer("move", -1000, -1000);
    }
}

- (BOOL)canBecomeFirstResponder { return YES; }

/* ---- touches: physical pixels relative to the content view ---- */
- (void)touchesBegan:(NSSet<UITouch *> *)touches withEvent:(UIEvent *)event {
    (void)event;
    double s = screen_scale;
    for (UITouch *t in touches) {
        const void *id_ = (__bridge const void *)t;
        CGPoint p = [t locationInView:self];
        if (!touch1) { /* first finger of a new sequence */
            touch1 = id_;
            touch1_at = p;
            pinching = false;
            push_pointer("down", p.x * s, p.y * s);
        } else if (!touch2) { /* second finger: the single-finger gesture ends, a pinch starts */
            touch2 = id_;
            touch2_at = p;
            pinch_dist = dist(touch1_at, touch2_at);
            if (!pinching) push_pointer("up", -1000, -1000); /* off-screen: no click, ends drags/swipes/long presses */
            pinching = true;
        } /* third and later fingers are ignored */
    }
}

- (void)touchesMoved:(NSSet<UITouch *> *)touches withEvent:(UIEvent *)event {
    (void)event;
    bool moved1 = false, moved2 = false;
    for (UITouch *t in touches) {
        const void *id_ = (__bridge const void *)t;
        if (id_ == touch1) { touch1_at = [t locationInView:self]; moved1 = true; }
        else if (id_ == touch2) { touch2_at = [t locationInView:self]; moved2 = true; }
    }
    double s = screen_scale;
    if (!pinching) {
        if (moved1) push_pointer("move", touch1_at.x * s, touch1_at.y * s);
    } else if (touch1 && touch2 && (moved1 || moved2)) {
        double d = dist(touch1_at, touch2_at);
        if (pinch_dist > 1 && d > 1 && fabs(d - pinch_dist) >= 0.5) {
            push_gesture("pinch", (touch1_at.x + touch2_at.x) / 2 * s, (touch1_at.y + touch2_at.y) / 2 * s, d / pinch_dist);
            pinch_dist = d;
        }
    }
}

- (void)touchesEnded:(NSSet<UITouch *> *)touches withEvent:(UIEvent *)event { [self phpnTouchesFinished:touches event:event cancelled:NO]; }
/* cancelled by the system (incoming call, Control Center swipe...): end the gesture without a click */
- (void)touchesCancelled:(NSSet<UITouch *> *)touches withEvent:(UIEvent *)event { [self phpnTouchesFinished:touches event:event cancelled:YES]; }

- (void)phpnTouchesFinished:(NSSet<UITouch *> *)touches event:(UIEvent *)event cancelled:(BOOL)cancelled {
    double s = screen_scale;
    for (UITouch *t in touches) {
        const void *id_ = (__bridge const void *)t;
        if (id_ == touch1) {
            if (cancelled && !pinching) {
                push_pointer("up", -1000, -1000);
            } else if (!pinching) {
                CGPoint p = [t locationInView:self];
                push_pointer("up", p.x * s, p.y * s);
            }
            push_pointer("move", -1000, -1000); /* finger lifted: no hover (like Android) */
            touch1 = NULL;
        } else if (id_ == touch2) {
            touch2 = NULL;
        }
    }
    /* the sequence is over when no finger is left on the view; until then a pinch stays a pinch */
    bool any = false;
    for (UITouch *t in [event touchesForView:self])
        if (t.phase != UITouchPhaseEnded && t.phase != UITouchPhaseCancelled) any = true;
    if (!any) {
        touch1 = touch2 = NULL;
        pinching = false;
    } else if (!touch1 && touch2) { /* the first finger left mid-pinch: the other one becomes the first */
        touch1 = touch2;
        touch1_at = touch2_at;
        touch2 = NULL;
    }
}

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

/* ---------- platform views (ui_pview.c): {webview} -> WKWebView, {video} -> AVPlayerViewController, {map} -> MKMapView ----------
 * The app thread reports the views (ui_pview_hooks); the changes are copied and applied on the main thread, where
 * each view is a subview of the content view: a clipping UIView at the visible part of the widget's box with the
 * WKWebView / player view / MKMapView (ui_mapkit.m) inside it at the full box (offset by what is clipped away). What the views report is
 * queued with ui_pview_emit; a "pview" entry in the event queue wakes ui_plat_poll. Logical px == points. */
static NSString *const pv_bridge = @"window.phpn=window.phpn||{postMessage:function(m){"
                                    @"window.webkit.messageHandlers.phpn.postMessage(String(m));}};";

@interface PhpnPView : NSObject <WKNavigationDelegate, WKScriptMessageHandler>
@property (nonatomic) int64_t pid;
@property (nonatomic, strong) UIView *clip;
@property (nonatomic, strong) WKWebView *web;
@property (nonatomic, strong) AVPlayerViewController *pvc;
@property (nonatomic) void *map; /* MKMapView, retained by ui_mapkit_create */
@property (nonatomic, strong) NSString *src;
@property (nonatomic, strong) NSString *props;
@property (nonatomic, strong) NSString *html;   /* the loaded inline page (nil: none) */
@property (nonatomic, strong) NSString *evalJs; /* eval=: run after each load and when it changes */
@property (nonatomic) BOOL loop, observing, loaded;
@property (nonatomic, strong) id endObserver;
- (void)stopObserving;
@end

static NSMutableDictionary<NSNumber *, PhpnPView *> *pv_views; /* main thread only */

static void pv_emit_ns(int64_t vid, const char *event, NSString *data) {
    const char *s = data ? data.UTF8String : NULL;
    ui_pview_emit(vid, event, s ? s : "");
}

/* eval=: the script in the page, its result as JSON -> "result" */
static void pv_eval(PhpnPView *p) {
    if (!p.web || !p.evalJs.length) return;
    int64_t vid = p.pid;
    [p.web evaluateJavaScript:p.evalJs
            completionHandler:^(id r, NSError *e) {
                if (e) {
                    pv_emit_ns(vid, "error", e.localizedDescription);
                    return;
                }
                NSData *d = r ? [NSJSONSerialization dataWithJSONObject:r options:NSJSONWritingFragmentsAllowed error:NULL] : nil;
                pv_emit_ns(vid, "result", d ? [[NSString alloc] initWithData:d encoding:NSUTF8StringEncoding] : @"null");
            }];
}

@implementation PhpnPView
- (void)webView:(WKWebView *)w didFinishNavigation:(WKNavigation *)n {
    (void)n;
    pv_emit_ns(self.pid, "load", w.URL.absoluteString);
    self.loaded = YES;
    pv_eval(self);
}
- (void)webView:(WKWebView *)w didFailNavigation:(WKNavigation *)n withError:(NSError *)e {
    (void)w; (void)n;
    pv_emit_ns(self.pid, "error", e.localizedDescription);
}
- (void)webView:(WKWebView *)w didFailProvisionalNavigation:(WKNavigation *)n withError:(NSError *)e {
    (void)w; (void)n;
    pv_emit_ns(self.pid, "error", e.localizedDescription);
}
- (void)userContentController:(WKUserContentController *)c didReceiveScriptMessage:(WKScriptMessage *)m {
    (void)c;
    pv_emit_ns(self.pid, "message", [m.body isKindOfClass:[NSString class]] ? (NSString *)m.body : [m.body description]);
}
- (void)observeValueForKeyPath:(NSString *)path ofObject:(id)obj change:(NSDictionary *)change context:(void *)ctx {
    (void)obj; (void)change; (void)ctx;
    AVPlayer *player = self.pvc.player;
    if ([path isEqualToString:@"status"]) {
        AVPlayerItem *it = player.currentItem;
        if (it.status == AVPlayerItemStatusReadyToPlay) pv_emit_ns(self.pid, "load", self.src);
        else if (it.status == AVPlayerItemStatusFailed) pv_emit_ns(self.pid, "error", it.error.localizedDescription);
    } else if ([path isEqualToString:@"rate"]) {
        pv_emit_ns(self.pid, player.rate != 0 ? "play" : "pause", nil);
    }
}
- (void)stopObserving {
    AVPlayer *player = self.pvc.player;
    if (self.observing && player) {
        [player removeObserver:self forKeyPath:@"rate"];
        [player.currentItem removeObserver:self forKeyPath:@"status"];
    }
    self.observing = NO;
    if (self.endObserver) [[NSNotificationCenter defaultCenter] removeObserver:self.endObserver];
    self.endObserver = nil;
}
@end

/* a video src: a URL, or a path (relative to the working directory: the app bundle's resources) */
static NSURL *pv_url(NSString *s) {
    if (!s.length) return nil;
    if ([s rangeOfString:@"://"].location != NSNotFound || [s hasPrefix:@"data:"]) return [NSURL URLWithString:s];
    return [NSURL fileURLWithPath:s];
}

static void pv_apply(PhpnPView *p, NSString *js) {
    if (p.props && [p.props isEqualToString:js]) return;
    p.props = js;
    if (p.map) return; /* pv_place applies them (they need the box) */
    NSDictionary *o = [NSJSONSerialization JSONObjectWithData:[js dataUsingEncoding:NSUTF8StringEncoding] options:0 error:NULL];
    if (![o isKindOfClass:[NSDictionary class]]) o = @{};
    if (p.web) {
        NSString *url = [o[@"url"] isKindOfClass:[NSString class]] ? o[@"url"] : @"";
        if (url.length) {
            if (![url isEqualToString:p.src ?: @""]) {
                p.src = url;
                p.html = nil;
                p.loaded = NO;
                NSURL *u = [NSURL URLWithString:url];
                if (u) [p.web loadRequest:[NSURLRequest requestWithURL:u]];
            }
        } else {
            NSString *html = [o[@"html"] isKindOfClass:[NSString class]] ? o[@"html"] : @"";
            if (!p.html || p.src || ![html isEqualToString:p.html]) {
                p.src = nil;
                p.html = html;
                p.loaded = NO;
                [p.web loadHTMLString:html baseURL:nil];
            }
        }
        NSString *ev = [o[@"eval"] isKindOfClass:[NSString class]] ? o[@"eval"] : @"";
        if (![ev isEqualToString:p.evalJs ?: @""]) {
            p.evalJs = ev;
            if (p.loaded) pv_eval(p);
        }
        return;
    }
    BOOL muted = [o[@"muted"] boolValue], autoplay = [o[@"autoplay"] boolValue];
    p.loop = [o[@"loop"] boolValue];
    p.pvc.showsPlaybackControls = [o[@"controls"] boolValue];
    NSString *s = [o[@"src"] isKindOfClass:[NSString class]] ? o[@"src"] : @"";
    if (![s isEqualToString:p.src ?: @""]) {
        [p stopObserving];
        p.src = s;
        NSURL *u = pv_url(s);
        AVPlayer *pl = u ? [AVPlayer playerWithURL:u] : nil;
        p.pvc.player = pl;
        if (pl) {
            [pl addObserver:p forKeyPath:@"rate" options:0 context:NULL];
            [pl.currentItem addObserver:p forKeyPath:@"status" options:0 context:NULL];
            p.observing = YES;
            int64_t vid = p.pid;
            p.endObserver = [[NSNotificationCenter defaultCenter]
                addObserverForName:AVPlayerItemDidPlayToEndTimeNotification object:pl.currentItem queue:nil
                        usingBlock:^(NSNotification *n) {
                            (void)n;
                            PhpnPView *cur = pv_views[@(vid)];
                            if (!cur) return;
                            if (cur.loop) {
                                [cur.pvc.player seekToTime:kCMTimeZero];
                                [cur.pvc.player play];
                            } else {
                                ui_pview_emit(vid, "ended", "");
                            }
                        }];
            if (autoplay) [pl play];
        }
    }
    p.pvc.player.muted = muted;
}

typedef struct { double x, y, w, h, vx, vy, vw, vh; bool hidden; } PvRect;

static void pv_place(PhpnPView *p, PvRect r) {
    p.clip.frame = CGRectMake(r.vx, r.vy, r.vw, r.vh);
    UIView *inner = p.web ? (UIView *)p.web : p.map ? (__bridge UIView *)p.map : p.pvc.view;
    inner.frame = CGRectMake(r.x - r.vx, r.y - r.vy, r.w, r.h);
    p.clip.hidden = r.hidden || r.vw <= 0 || r.vh <= 0;
    if (p.map) ui_mapkit_apply(p.map, p.props.UTF8String, r.w, r.h);
    if (getenv("PHPN_UI_TRACE"))
        fprintf(stderr, "[ui] pview #%lld native %s at %.0f,%.0f %.0fx%.0f%s\n", (long long)p.pid, NSStringFromClass([inner class]).UTF8String,
                r.vx, r.vy, r.vw, r.vh, p.clip.hidden ? " hidden" : "");
}

static PvRect pv_rect(UiPView *v) { return (PvRect){v->x, v->y, v->w, v->h, v->vx, v->vy, v->vw, v->vh, v->hidden}; }

static bool pv_supports(const char *kind) { return !strcmp(kind, "webview") || !strcmp(kind, "video") || !strcmp(kind, "map"); }

/* app thread -> main thread: create or update view id */
static void pv_set(UiPView *v) {
    int64_t vid = v->id;
    BOOL video = !strcmp(v->kind, "video"), map = !strcmp(v->kind, "map");
    NSString *props = [NSString stringWithUTF8String:v->props ? v->props : "{}"] ?: @"{}";
    PvRect r = pv_rect(v);
    dispatch_async(dispatch_get_main_queue(), ^{
        if (!g_vc || !g_vc.content) return;
        if (!pv_views) pv_views = [NSMutableDictionary dictionary];
        PhpnPView *p = pv_views[@(vid)];
        if (!p) {
            p = [[PhpnPView alloc] init];
            p.pid = vid;
            p.clip = [[UIView alloc] initWithFrame:CGRectZero];
            p.clip.clipsToBounds = YES;
            if (video) {
                p.pvc = [[AVPlayerViewController alloc] init];
                [g_vc addChildViewController:p.pvc];
                [p.clip addSubview:p.pvc.view];
                [p.pvc didMoveToParentViewController:g_vc];
            } else if (map) {
                p.map = ui_mapkit_create(vid);
                [p.clip addSubview:(__bridge UIView *)p.map];
            } else {
                WKWebViewConfiguration *cfg = [[WKWebViewConfiguration alloc] init];
                cfg.allowsInlineMediaPlayback = YES;
                [cfg.userContentController addUserScript:[[WKUserScript alloc] initWithSource:pv_bridge
                                                                                injectionTime:WKUserScriptInjectionTimeAtDocumentStart
                                                                             forMainFrameOnly:YES]];
                [cfg.userContentController addScriptMessageHandler:p name:@"phpn"];
                p.web = [[WKWebView alloc] initWithFrame:CGRectZero configuration:cfg];
                p.web.navigationDelegate = p;
                [p.clip addSubview:p.web];
            }
            [g_vc.content addSubview:p.clip];
            pv_views[@(vid)] = p;
        }
        pv_apply(p, props);
        pv_place(p, r);
    });
}

static void pv_create(UiPView *v) { pv_set(v); }
static void pv_update(UiPView *v, int changed) { (void)changed; pv_set(v); }

static void pv_destroy(UiPView *v) {
    int64_t vid = v->id;
    dispatch_async(dispatch_get_main_queue(), ^{
        PhpnPView *p = pv_views[@(vid)];
        if (!p) return;
        [p stopObserving];
        if (p.web) {
            [p.web stopLoading];
            p.web.navigationDelegate = nil;
            [p.web.configuration.userContentController removeScriptMessageHandlerForName:@"phpn"];
        }
        if (p.pvc) {
            [p.pvc.player pause];
            [p.pvc willMoveToParentViewController:nil];
            [p.pvc.view removeFromSuperview];
            [p.pvc removeFromParentViewController];
        }
        if (p.map) ui_mapkit_destroy(p.map);
        p.map = NULL;
        [p.clip removeFromSuperview];
        [pv_views removeObjectForKey:@(vid)];
    });
}

/* the first responder inside a view (the web view's content view while a field of the page has the focus) */
static UIResponder *pv_responder(UIView *v) {
    if (v.isFirstResponder) return v;
    for (UIView *s in v.subviews) {
        UIResponder *r = pv_responder(s);
        if (r) return r;
    }
    return nil;
}

/* scripted input into a web view (from the script thread; runs on the main thread) */
static void pv_script_input(int64_t vid, const char *what, double x, double y, const char *text) {
    bool tap = !strcmp(what, "tap");
    NSString *t = text ? [NSString stringWithUTF8String:text] : @"";
    dispatch_async(dispatch_get_main_queue(), ^{
        PhpnPView *p = pv_views[@(vid)];
        if (!p.web) {
            fprintf(stderr, "[ui] pview-%s: view #%lld is not a native web view\n", tap ? "tap" : "type", (long long)vid);
            return;
        }
        if (tap) {
            NSString *js = [NSString stringWithFormat:@"(function(){var e=document.elementFromPoint(%f,%f);if(!e)return '';"
                                                      @"e.focus();if(e.click)e.click();return e.tagName;})()", x, y];
            [p.web evaluateJavaScript:js
                    completionHandler:^(id r, NSError *e) {
                        (void)e;
                        fprintf(stderr, "[ui] pview-tap #%lld at %.0f,%.0f: %s\n", (long long)vid, x, y,
                                [r isKindOfClass:[NSString class]] ? [(NSString *)r UTF8String] : "nothing there");
                    }];
            return;
        }
        UIResponder *r = pv_responder(p.web);
        if ([r conformsToProtocol:@protocol(UIKeyInput)]) {
            for (NSUInteger i = 0; i < t.length; i++) [(id<UIKeyInput>)r insertText:[t substringWithRange:NSMakeRange(i, 1)]];
            fprintf(stderr, "[ui] pview-type #%lld: %lu characters typed into %s\n", (long long)vid, (unsigned long)t.length,
                    NSStringFromClass([r class]).UTF8String);
            return;
        }
        NSData *d = [NSJSONSerialization dataWithJSONObject:@[ t ] options:0 error:NULL];
        NSString *arg = d ? [[NSString alloc] initWithData:d encoding:NSUTF8StringEncoding] : @"[\"\"]";
        NSString *js = [NSString stringWithFormat:@"(function(a){var e=document.activeElement;if(!e||e===document.body)"
                                                  @"e=document.querySelector('input,textarea');if(!e)return false;e.focus();"
                                                  @"return document.execCommand('insertText',false,a[0]);})(%@)", arg];
        [p.web evaluateJavaScript:js
                completionHandler:^(id res, NSError *e) {
                    (void)e;
                    fprintf(stderr, "[ui] pview-type #%lld: %lu characters inserted into the page (insertText: %s)\n", (long long)vid,
                            (unsigned long)t.length, [res boolValue] ? "ok" : "failed");
                }];
    });
}

/* a view reported something (main thread): wake ui_plat_poll */
static void pv_wake(void) { push_simple("pview"); }

/* __ui_open_url: Safari (or the URL's handler) */
static bool open_url(const char *url) {
    NSString *s = [NSString stringWithUTF8String:url];
    NSURL *u = s ? [NSURL URLWithString:s] : nil;
    if (!u) return false;
    dispatch_async(dispatch_get_main_queue(), ^{ [UIApplication.sharedApplication openURL:u options:@{} completionHandler:nil]; });
    return true;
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
    ui_pview_hooks = (UiPViewHooks){.supports = pv_supports, .create = pv_create, .update = pv_update, .destroy = pv_destroy};
    ui_pview_wake = pv_wake;
    ui_open_url_hook = open_url;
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
    if (!strcmp(e.type, "pview")) return ui_pview_next_event(); /* a platform view reported (null: already taken) */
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
    if (!strcmp(e.type, "scroll") || !strcmp(e.type, "pinch")) {
        ui_event_set(v, "x", phpn_float(e.x / ui_scale));
        ui_event_set(v, "y", phpn_float(e.y / ui_scale));
        ui_event_set(v, !strcmp(e.type, "scroll") ? "dy" : "scale", phpn_float(e.d));
    } else if (!strcmp(e.type, "key")) {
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

/* ---------- local notifications: notify() (mod_notify.c) — UNUserNotificationCenter (UNTESTED: needs a Mac) ----------
 * Authorization is asked for on the first notify(); a notification posted while the app is in front is shown as a
 * banner too (the delegate below). */
@interface PhpnNoteDelegate : NSObject <UNUserNotificationCenterDelegate>
@end

@implementation PhpnNoteDelegate
- (void)userNotificationCenter:(UNUserNotificationCenter *)center
       willPresentNotification:(UNNotification *)notification
         withCompletionHandler:(void (^)(UNNotificationPresentationOptions))completionHandler {
    (void)center; (void)notification;
    if (@available(iOS 14.0, *)) completionHandler(UNNotificationPresentationOptionBanner | UNNotificationPresentationOptionSound);
    else completionHandler(UNNotificationPresentationOptionAlert | UNNotificationPresentationOptionSound);
}
@end

static PhpnNoteDelegate *note_delegate;
static int note_seq;

bool phpn_platform_notify(const char *title, const char *body, int vid) {
    NSString *t = [NSString stringWithUTF8String:title] ?: @"";
    NSString *b = [NSString stringWithUTF8String:body] ?: @"";
    NSString *ident = vid ? [NSString stringWithFormat:@"phpn-%d", vid] : [NSString stringWithFormat:@"phpn-n%d", ++note_seq];
    dispatch_async(dispatch_get_main_queue(), ^{
        UNUserNotificationCenter *c = [UNUserNotificationCenter currentNotificationCenter];
        if (!note_delegate) {
            note_delegate = [PhpnNoteDelegate new];
            if (!c.delegate) c.delegate = note_delegate; /* push (ios/main.m, PHPN_PUSH) has its own, which shows these too */
        }
        [c requestAuthorizationWithOptions:(UNAuthorizationOptionAlert | UNAuthorizationOptionSound | UNAuthorizationOptionBadge)
                         completionHandler:^(BOOL granted, NSError *error) {
            (void)error;
            if (!granted) return;
            UNMutableNotificationContent *content = [UNMutableNotificationContent new];
            content.title = t;
            content.body = b;
            content.sound = [UNNotificationSound defaultSound];
            UNNotificationRequest *req = [UNNotificationRequest requestWithIdentifier:ident content:content trigger:nil];
            [c addNotificationRequest:req withCompletionHandler:nil];
        }];
    });
    return true;
}
