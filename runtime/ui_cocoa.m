/* phpn UI: macOS platform layer — NSWindow + software renderer (ui_soft.c).
 * The frame is drawn into an ARGB32 buffer and shown in an NSView as a CGImage (Retina: backingScaleFactor = ui_scale,
 * followed when the window moves to a screen with another density).
 * Events: mouse, trackpad (smooth, horizontal too) / wheel, keyboard (Cmd = the shortcut modifier: key "c" with
 * ctrl; Cmd+Left/Right = Home/End), resize (live: __ui_live while the edge is dragged), close.
 * Desktop: a menu bar (app menu with Quit, Edit with Cut/Copy/Paste/Select All, Window with Minimize/Zoom/Full Screen),
 * fullscreen, minimum window size, NSPasteboard clipboard, cursors (arrow, I-beam, hand), scripted input
 * (PHPN_UI_SCRIPT, ui_script.c: the window keeps the asked size even on a small screen, the real mouse is ignored).
 * Right / middle buttons (button 3 / 2: context menus), input methods (NSTextInputClient: marked text -> "compose"
 * events drawn by the app, the candidate window at the reported caret), files dropped from Finder (file URLs ->
 * "dragover" / "drop" events). Platform views: {webview} as a WKWebView, {video} as an AVPlayerView (subviews of the
 * content view, clipped to the visible part of their box; see below).
 * A frame marks only its damaged rectangles (ui_damage) for redrawing.
 * Compiled without ARC (the window and view live until program exit). */
#import <AVFoundation/AVFoundation.h>
#import <AVKit/AVKit.h>
#import <Cocoa/Cocoa.h>
#import <WebKit/WebKit.h>

#include "ui_platform.h"
#include "ui_image.h"
#include "ui_script.h"

#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

typedef struct {
    char type[12];
    double x, y, dx, dy;
    const char *key;
    char text[16];
    bool ctrl, shift, alt, smooth;
    int button; /* pointer: 2 middle, 3 right (0/1 left); compose: the caret */
    char *big;  /* malloc'd: compose / commit text, dropped paths ('\n'-separated) */
} MacEv;

#define QMAX 256
static MacEv queue[QMAX];
static int q_head = 0, q_len = 0;
static bool closed = false;
static NSWindow *window = nil;
static NSView *view = nil;
static bool scripted = false;
/* PHPN_UI_SCRIPT is set: the window keeps the size the app asked for even on a small screen (AppKit would shrink a
 * window taller than the screen, and the script's coordinates — the bottom tabs — would miss), and the real mouse
 * is ignored (a CI runner's pointer resting over the window must not interleave moves with the scripted taps) */
static bool keep_size = false;
static bool fixed_scale = false; /* PHPN_UI_SCALE: ignore screen density changes */
static NSCursor *cursor = nil;
static const char *const letters[26] = {"a", "b", "c", "d", "e", "f", "g", "h", "i", "j", "k", "l", "m",
                                        "n", "o", "p", "q", "r", "s", "t", "u", "v", "w", "x", "y", "z"};

static void ime_rect(int x, int y, int w, int h);

static void push(MacEv e) {
    if (q_len == QMAX) { free(queue[q_head].big); q_head = (q_head + 1) % QMAX; q_len--; }
    queue[(q_head + q_len) % QMAX] = e;
    q_len++;
}

static void push_simple(const char *type) {
    MacEv e = {0};
    strncpy(e.type, type, sizeof e.type - 1);
    push(e);
}

static void push_pointer(const char *type, NSPoint p) {
    if (scripted) return; /* scripted input: the real mouse is ignored */
    double x = p.x * ui_scale, y = p.y * ui_scale; /* physical pixels */
    if (!strcmp(type, "move") && q_len > 0) {
        MacEv *last = &queue[(q_head + q_len - 1) % QMAX];
        if (!strcmp(last->type, "move")) { last->x = x; last->y = y; return; }
    }
    MacEv e = {0};
    strncpy(e.type, type, sizeof e.type - 1);
    e.x = x;
    e.y = y;
    e.shift = (NSEvent.modifierFlags & NSEventModifierFlagShift) != 0;
    push(e);
}

static void push_button(const char *type, NSPoint p, int button) {
    if (scripted) return;
    push_pointer(type, p);
    queue[(q_head + q_len - 1) % QMAX].button = button;
}

/* input method text: "compose" (the marked text and its caret) or "commit" (typed) */
static void push_text(const char *type, NSString *s, int caret) {
    MacEv e = {0};
    strncpy(e.type, type, sizeof e.type - 1);
    const char *u = s.UTF8String;
    e.big = strdup(u ? u : "");
    e.button = caret;
    push(e);
}

/* a shortcut from the menu bar (Edit > Copy ...): the same key event as Ctrl+letter on the other platforms */
static void push_shortcut(const char *letter) {
    MacEv m = {0};
    strcpy(m.type, "key");
    m.key = letter;
    m.ctrl = true;
    push(m);
}

static void push_resize(void) {
    push_simple("resize");
}

static const char *key_name(unsigned short code) {
    switch (code) {
    case 51: return "Backspace";
    case 36: case 76: return "Enter";
    case 48: return "Tab";
    case 53: return "Escape";
    case 123: return "Left";
    case 124: return "Right";
    case 126: return "Up";
    case 125: return "Down";
    case 117: return "Delete";
    case 115: return "Home";
    case 119: return "End";
    case 116: return "PageUp";
    case 121: return "PageDown";
    }
    return NULL;
}

@interface PhpnView : NSView <NSTextInputClient> {
    NSString *marked; /* the input method's composition (retained), nil — none */
}
@end

@implementation PhpnView
- (BOOL)isFlipped { return YES; } /* y grows downwards — like the other backends */
- (BOOL)acceptsFirstResponder { return YES; }
- (BOOL)acceptsFirstMouse:(NSEvent *)e { (void)e; return YES; }

- (void)drawRect:(NSRect)dirty {
    (void)dirty;
    if (!ui_px) return;
    CGColorSpaceRef cs = CGColorSpaceCreateDeviceRGB();
    /* 0xAARRGGBB is B,G,R,A in little-endian memory */
    CGContextRef bm = CGBitmapContextCreate(ui_px, (size_t)ui_pw, (size_t)ui_ph, 8, (size_t)ui_pw * 4, cs,
                                            kCGImageAlphaNoneSkipFirst | kCGBitmapByteOrder32Little);
    CGImageRef img = CGBitmapContextCreateImage(bm);
    CGContextRef ctx = [[NSGraphicsContext currentContext] CGContext];
    CGContextSaveGState(ctx);
    /* flipped view: flip the image */
    CGContextTranslateCTM(ctx, 0, self.bounds.size.height);
    CGContextScaleCTM(ctx, 1, -1);
    CGContextSetInterpolationQuality(ctx, kCGInterpolationNone);
    CGContextDrawImage(ctx, CGRectMake(0, 0, ui_pw / ui_scale, ui_ph / ui_scale), img);
    CGContextRestoreGState(ctx);
    CGImageRelease(img);
    CGContextRelease(bm);
    CGColorSpaceRelease(cs);
}

- (void)updateTrackingAreas {
    for (NSTrackingArea *t in [self.trackingAreas copy]) [self removeTrackingArea:t];
    NSTrackingArea *t = [[NSTrackingArea alloc] initWithRect:self.bounds
        options:NSTrackingMouseMoved | NSTrackingMouseEnteredAndExited | NSTrackingActiveAlways | NSTrackingInVisibleRect
        owner:self userInfo:nil];
    [self addTrackingArea:t];
    [super updateTrackingAreas];
}

- (NSPoint)pt:(NSEvent *)e { return [self convertPoint:e.locationInWindow fromView:nil]; }
- (void)mouseMoved:(NSEvent *)e { push_pointer("move", [self pt:e]); }
- (void)mouseDragged:(NSEvent *)e { push_pointer("move", [self pt:e]); }
- (void)mouseDown:(NSEvent *)e { push_pointer("down", [self pt:e]); }
- (void)mouseUp:(NSEvent *)e { push_pointer("up", [self pt:e]); }
- (void)mouseExited:(NSEvent *)e { (void)e; push_pointer("move", NSMakePoint(-10000, -10000)); }
- (void)rightMouseDown:(NSEvent *)e { push_button("down", [self pt:e], 3); }
- (void)rightMouseUp:(NSEvent *)e { push_button("up", [self pt:e], 3); }
- (void)rightMouseDragged:(NSEvent *)e { push_pointer("move", [self pt:e]); }
- (void)otherMouseDown:(NSEvent *)e { push_button("down", [self pt:e], 2); }
- (void)otherMouseUp:(NSEvent *)e { push_button("up", [self pt:e], 2); }
/* no AppKit context menu: the app opens its own (right click -> button 3) */
- (NSMenu *)menuForEvent:(NSEvent *)e { (void)e; return nil; }

/* ---- files dragged from Finder ---- */
- (NSDragOperation)dragAt:(id<NSDraggingInfo>)info type:(const char *)type {
    NSPoint p = [self convertPoint:[info draggingLocation] fromView:nil];
    MacEv m = {0};
    strncpy(m.type, type, sizeof m.type - 1);
    m.x = p.x * ui_scale;
    m.y = p.y * ui_scale;
    push(m);
    return NSDragOperationCopy;
}
- (NSDragOperation)draggingEntered:(id<NSDraggingInfo>)info { return [self dragAt:info type:"dragover"]; }
- (NSDragOperation)draggingUpdated:(id<NSDraggingInfo>)info { return [self dragAt:info type:"dragover"]; }
- (void)draggingExited:(id<NSDraggingInfo>)info { (void)info; push_simple("dragleave"); }
- (BOOL)performDragOperation:(id<NSDraggingInfo>)info {
    NSArray *urls = [[info draggingPasteboard] readObjectsForClasses:@[ [NSURL class] ]
                                                             options:@{NSPasteboardURLReadingFileURLsOnlyKey : @YES}];
    NSMutableString *all = [NSMutableString string];
    for (NSURL *u in urls) {
        if (!u.path) continue;
        if (all.length) [all appendString:@"\n"];
        [all appendString:u.path];
    }
    NSPoint p = [self convertPoint:[info draggingLocation] fromView:nil];
    MacEv m = {0};
    strcpy(m.type, "drop");
    m.x = p.x * ui_scale;
    m.y = p.y * ui_scale;
    m.big = strdup(all.UTF8String ? all.UTF8String : "");
    push(m);
    return YES;
}

/* ---- NSTextInputClient: the input method's composition is drawn by the app ---- */
static NSString *plain(id s) { return [s isKindOfClass:[NSAttributedString class]] ? [(NSAttributedString *)s string] : (NSString *)s; }
- (void)insertText:(id)string replacementRange:(NSRange)r {
    (void)r;
    NSString *s = plain(string);
    bool had = marked != nil;
    [marked release];
    marked = nil;
    if (had) push_text("compose", @"", 0);
    if (s.length) push_text("commit", s, 0);
}
- (void)setMarkedText:(id)string selectedRange:(NSRange)sel replacementRange:(NSRange)r {
    (void)r;
    NSString *s = plain(string);
    [marked release];
    marked = s.length ? [s copy] : nil;
    /* the caret: UTF-16 units -> code points */
    NSUInteger loc = sel.location <= s.length ? sel.location : s.length;
    int caret = (int)([[s substringToIndex:loc] lengthOfBytesUsingEncoding:NSUTF32LittleEndianStringEncoding] / 4);
    push_text("compose", s ?: @"", caret);
}
- (void)unmarkText {
    if (marked) {
        NSString *s = [marked autorelease];
        marked = nil;
        push_text("compose", @"", 0);
        push_text("commit", s, 0);
    }
}
- (NSRange)selectedRange { return NSMakeRange(marked ? marked.length : 0, 0); }
- (NSRange)markedRange { return marked ? NSMakeRange(0, marked.length) : NSMakeRange(NSNotFound, 0); }
- (BOOL)hasMarkedText { return marked != nil; }
- (NSAttributedString *)attributedSubstringForProposedRange:(NSRange)r actualRange:(NSRangePointer)a {
    (void)r; (void)a;
    return nil;
}
- (NSArray<NSAttributedStringKey> *)validAttributesForMarkedText { return @[]; }
/* the caret rect the app reported (__ui_ime), in screen coordinates: the candidate window opens below it */
- (NSRect)firstRectForCharacterRange:(NSRange)r actualRange:(NSRangePointer)a {
    (void)r; (void)a;
    NSRect v = NSMakeRect(ui_ime_rect[0], ui_ime_rect[1], ui_ime_rect[2] > 0 ? ui_ime_rect[2] : 1, ui_ime_rect[3]);
    NSRect w = [self convertRect:v toView:nil];
    return self.window ? [self.window convertRectToScreen:w] : w;
}
- (NSUInteger)characterIndexForPoint:(NSPoint)p { (void)p; return NSNotFound; }
- (void)doCommandBySelector:(SEL)sel { (void)sel; }

- (void)scrollWheel:(NSEvent *)e {
    if (scripted) return;
    NSPoint p = [self pt:e];
    MacEv m = {0};
    strcpy(m.type, "scroll");
    m.x = p.x * ui_scale;
    m.y = p.y * ui_scale;
    /* trackpad / Magic Mouse: precise point deltas, followed 1:1 (scroll events count 56 px per notch);
     * a wheel: lines. Same direction as X11 (down / right = +) */
    if (e.hasPreciseScrollingDeltas) {
        m.dy = -e.scrollingDeltaY / 56.0;
        m.dx = -e.scrollingDeltaX / 56.0;
        m.smooth = true;
    } else {
        m.dy = -e.scrollingDeltaY;
        m.dx = -e.scrollingDeltaX;
    }
    if (m.dy != 0 || m.dx != 0) push(m);
}

- (void)keyDown:(NSEvent *)e {
    /* a composition in progress: every key goes to the input method (Enter commits, Escape cancels...) */
    if (marked) { [self interpretKeyEvents:@[ e ]]; return; }
    MacEv m = {0};
    strcpy(m.type, "key");
    NSEventModifierFlags f = e.modifierFlags;
    bool cmd = (f & NSEventModifierFlagCommand) != 0;
    m.ctrl = (f & (NSEventModifierFlagControl | NSEventModifierFlagCommand)) != 0;
    m.shift = (f & NSEventModifierFlagShift) != 0;
    m.alt = (f & NSEventModifierFlagOption) != 0;
    m.key = key_name(e.keyCode);
    if (m.key && cmd && (!strcmp(m.key, "Left") || !strcmp(m.key, "Right"))) {
        m.key = !strcmp(m.key, "Left") ? "Home" : "End"; /* Cmd+arrows: line start / end */
        m.ctrl = false;
    }
    if (!m.key && m.ctrl) {
        /* shortcuts the menu bar did not take: key "c" with ctrl */
        NSString *c = e.charactersIgnoringModifiers.lowercaseString;
        unichar ch = c.length == 1 ? [c characterAtIndex:0] : 0;
        if (ch >= 'a' && ch <= 'z') m.key = letters[ch - 'a'];
        else return;
    }
    if (!m.key) {
        const char *t = e.characters.UTF8String;
        if (!t || !t[0] || (unsigned char)t[0] < 32 || (unsigned char)t[0] == 127) return;
        /* typed text goes through the input method (it may start a composition, or call insertText:) */
        [self interpretKeyEvents:@[ e ]];
        return;
    }
    push(m);
}

/* Edit menu (Cmd+X/C/V/A) — sent to the first responder, this view */
- (void)cut:(id)sender { (void)sender; push_shortcut("x"); }
- (void)copy:(id)sender { (void)sender; push_shortcut("c"); }
- (void)paste:(id)sender { (void)sender; push_shortcut("v"); }
- (void)selectAll:(id)sender { (void)sender; push_shortcut("a"); }

- (void)resetCursorRects {
    [self addCursorRect:self.bounds cursor:cursor ?: [NSCursor arrowCursor]];
}

- (void)setFrameSize:(NSSize)s {
    [super setFrameSize:s];
    int pw = (int)(s.width * ui_scale + 0.5), ph = (int)(s.height * ui_scale + 0.5);
    if (ui_px && (pw != ui_pw || ph != ui_ph)) {
        ui_resize(pw, ph);
        push_resize();
        if (self.inLiveResize) {
            /* the live-resize loop does not return to the app's event loop: relayout and repaint now */
            int lw, lh;
            ui_logical_size(&lw, &lh);
            Value ev = ui_event("resize");
            ui_event_set(ev, "w", phpn_int(lw));
            ui_event_set(ev, "h", phpn_int(lh));
            ui_live_event(ev);
        }
    }
}
@end

/* scripted runs: no shrinking to fit the screen (see keep_size) */
@interface PhpnWindow : NSWindow
@end
@implementation PhpnWindow
- (NSRect)constrainFrameRect:(NSRect)r toScreen:(NSScreen *)s {
    return keep_size ? r : [super constrainFrameRect:r toScreen:s];
}
@end

@interface PhpnDelegate : NSObject <NSWindowDelegate>
@end
@implementation PhpnDelegate
- (BOOL)windowShouldClose:(NSWindow *)w { (void)w; push_simple("close"); return NO; }
- (void)phpnQuit:(id)sender { (void)sender; push_simple("close"); }
/* moved to a screen with another density (Retina <-> not) */
- (void)windowDidChangeBackingProperties:(NSNotification *)n {
    (void)n;
    if (fixed_scale || !window || window.backingScaleFactor == ui_scale) return;
    ui_scale = window.backingScaleFactor;
    NSSize s = view.bounds.size;
    ui_resize((int)(s.width * ui_scale + 0.5), (int)(s.height * ui_scale + 0.5));
    push_resize();
}
@end

/* ---------- clipboard, cursor ---------- */
static void clip_set(const char *s, size_t n) {
    @autoreleasepool {
        NSString *str = [[NSString alloc] initWithBytes:s length:n encoding:NSUTF8StringEncoding];
        if (!str) return;
        NSPasteboard *pb = [NSPasteboard generalPasteboard];
        [pb clearContents];
        [pb setString:str forType:NSPasteboardTypeString];
        [str release];
    }
}

static char *clip_get(size_t *n) {
    char *r = NULL;
    @autoreleasepool {
        NSString *str = [[NSPasteboard generalPasteboard] stringForType:NSPasteboardTypeString];
        const char *u = str.UTF8String;
        if (u) {
            *n = strlen(u);
            r = malloc(*n + 1);
            memcpy(r, u, *n + 1);
        }
    }
    return r;
}

static void set_cursor(const char *name) {
    cursor = !strcmp(name, "text") ? [NSCursor IBeamCursor] : !strcmp(name, "pointer") ? [NSCursor pointingHandCursor] : [NSCursor arrowCursor];
    [cursor set];
    if (window && view) [window invalidateCursorRectsForView:view];
}

/* ---------- menu bar ---------- */
static NSMenuItem *item(NSMenu *m, NSString *title, SEL action, NSString *key) {
    return [m addItemWithTitle:title action:action keyEquivalent:key];
}

static void make_menu(NSString *name, id delegate) {
    NSMenu *bar = [[NSMenu alloc] init];
    NSMenuItem *appItem = [bar addItemWithTitle:@"" action:NULL keyEquivalent:@""];
    NSMenu *app = [[NSMenu alloc] initWithTitle:name];
    item(app, [@"About " stringByAppendingString:name], @selector(orderFrontStandardAboutPanel:), @"");
    [app addItem:[NSMenuItem separatorItem]];
    item(app, [@"Hide " stringByAppendingString:name], @selector(hide:), @"h");
    NSMenuItem *others = item(app, @"Hide Others", @selector(hideOtherApplications:), @"h");
    others.keyEquivalentModifierMask = NSEventModifierFlagOption | NSEventModifierFlagCommand;
    item(app, @"Show All", @selector(unhideAllApplications:), @"");
    [app addItem:[NSMenuItem separatorItem]];
    item(app, [@"Quit " stringByAppendingString:name], @selector(phpnQuit:), @"q").target = delegate;
    appItem.submenu = app;

    NSMenuItem *editItem = [bar addItemWithTitle:@"" action:NULL keyEquivalent:@""];
    NSMenu *edit = [[NSMenu alloc] initWithTitle:@"Edit"];
    item(edit, @"Cut", @selector(cut:), @"x");
    item(edit, @"Copy", @selector(copy:), @"c");
    item(edit, @"Paste", @selector(paste:), @"v");
    item(edit, @"Select All", @selector(selectAll:), @"a");
    editItem.submenu = edit;

    NSMenuItem *winItem = [bar addItemWithTitle:@"" action:NULL keyEquivalent:@""];
    NSMenu *win = [[NSMenu alloc] initWithTitle:@"Window"];
    item(win, @"Minimize", @selector(performMiniaturize:), @"m");
    item(win, @"Zoom", @selector(performZoom:), @"");
    [win addItem:[NSMenuItem separatorItem]];
    NSMenuItem *fs = item(win, @"Enter Full Screen", @selector(toggleFullScreen:), @"f");
    fs.keyEquivalentModifierMask = NSEventModifierFlagControl | NSEventModifierFlagCommand;
    winItem.submenu = win;

    NSApp.mainMenu = bar;
    NSApp.windowsMenu = win;
}

/* ---------- platform views (ui_pview.c): {webview} -> WKWebView, {video} -> AVPlayerView, {map} -> MKMapView ----------
 * Each view is a subview of the content view: a flipped clip view at the visible part of the widget's box, with the
 * WKWebView / AVPlayerView / MKMapView (ui_mapkit.m) inside it at the full box (offset by what is clipped away), so
 * scrolling clips it like the software-drawn content. Everything runs on the main thread (the app's thread here); what the views report is
 * queued with ui_pview_emit, and an application-defined event wakes ui_plat_poll's run loop. */
@interface PhpnClipView : NSView
@end
@implementation PhpnClipView
- (BOOL)isFlipped { return YES; }
@end

static NSString *const pv_bridge = @"window.phpn=window.phpn||{postMessage:function(m){"
                                    @"window.webkit.messageHandlers.phpn.postMessage(String(m));}};";

@interface PhpnPView : NSObject <WKNavigationDelegate, WKScriptMessageHandler> {
@public
    int64_t pid;
    PhpnClipView *clip;
    WKWebView *web;
    AVPlayerView *pview;
    void *map; /* MKMapView, retained by ui_mapkit_create */
    AVPlayer *player;
    NSString *src;   /* the loaded url / src (retained) */
    NSString *props; /* the applied props JSON (retained) */
    NSString *html;  /* the loaded inline page (retained; nil: none) */
    NSString *evalJs; /* eval=: run after each load and when it changes (retained) */
    BOOL loop, autoplay, observing, loaded;
    id endObserver;
}
- (void)stopObserving;
@end

static NSMutableDictionary *pv_views = nil; /* id -> PhpnPView */

static void pv_emit_ns(int64_t vid, const char *event, NSString *data) {
    const char *s = data ? data.UTF8String : NULL;
    ui_pview_emit(vid, event, s ? s : "");
}

/* eval=: the script in the page, its result as JSON -> "result" */
static void pv_eval(PhpnPView *p) {
    if (!p->web || !p->evalJs.length) return;
    int64_t pid = p->pid; /* not `id`: that would hide the Objective-C type */
    [p->web evaluateJavaScript:p->evalJs
             completionHandler:^(id r, NSError *e) {
                 if (e) {
                     pv_emit_ns(pid, "error", e.localizedDescription);
                     return;
                 }
                 NSData *d = r ? [NSJSONSerialization dataWithJSONObject:r options:NSJSONWritingFragmentsAllowed error:NULL] : nil;
                 NSString *j = d ? [[[NSString alloc] initWithData:d encoding:NSUTF8StringEncoding] autorelease] : @"null";
                 pv_emit_ns(pid, "result", j);
             }];
}

@implementation PhpnPView
- (void)webView:(WKWebView *)w didFinishNavigation:(WKNavigation *)n {
    (void)n;
    pv_emit_ns(pid, "load", w.URL.absoluteString);
    loaded = YES;
    pv_eval(self);
}
- (void)webView:(WKWebView *)w didFailNavigation:(WKNavigation *)n withError:(NSError *)e {
    (void)w; (void)n;
    pv_emit_ns(pid, "error", e.localizedDescription);
}
- (void)webView:(WKWebView *)w didFailProvisionalNavigation:(WKNavigation *)n withError:(NSError *)e {
    (void)w; (void)n;
    pv_emit_ns(pid, "error", e.localizedDescription);
}
- (void)userContentController:(WKUserContentController *)c didReceiveScriptMessage:(WKScriptMessage *)m {
    (void)c;
    pv_emit_ns(pid, "message", [m.body isKindOfClass:[NSString class]] ? (NSString *)m.body : [m.body description]);
}
- (void)observeValueForKeyPath:(NSString *)path ofObject:(id)obj change:(NSDictionary *)change context:(void *)ctx {
    (void)obj; (void)change; (void)ctx;
    if ([path isEqualToString:@"status"]) {
        AVPlayerItem *it = player.currentItem;
        if (it.status == AVPlayerItemStatusReadyToPlay) pv_emit_ns(pid, "load", src);
        else if (it.status == AVPlayerItemStatusFailed) pv_emit_ns(pid, "error", it.error.localizedDescription);
    } else if ([path isEqualToString:@"rate"]) {
        pv_emit_ns(pid, player.rate != 0 ? "play" : "pause", nil);
    }
}
- (void)stopObserving {
    if (observing && player) {
        [player removeObserver:self forKeyPath:@"rate"];
        [player.currentItem removeObserver:self forKeyPath:@"status"];
    }
    observing = NO;
    if (endObserver) [[NSNotificationCenter defaultCenter] removeObserver:endObserver];
    endObserver = nil;
}
@end

/* a video src: a URL, or a path (relative to the working directory) */
static NSURL *pv_url(NSString *s) {
    if (!s.length) return nil;
    if ([s rangeOfString:@"://"].location != NSNotFound || [s hasPrefix:@"data:"]) return [NSURL URLWithString:s];
    return [NSURL fileURLWithPath:s];
}

static void pv_apply(PhpnPView *p, const char *json) {
    NSString *js = [NSString stringWithUTF8String:json ? json : "{}"];
    if (!js) js = @"{}";
    if (p->props && [p->props isEqualToString:js]) return;
    [p->props release];
    p->props = [js retain];
    if (p->map) return; /* pv_place applies them (they need the box) */
    NSDictionary *o = [NSJSONSerialization JSONObjectWithData:[js dataUsingEncoding:NSUTF8StringEncoding] options:0 error:NULL];
    if (![o isKindOfClass:[NSDictionary class]]) o = @{};
    if (p->web) {
        NSString *url = [o[@"url"] isKindOfClass:[NSString class]] ? o[@"url"] : @"";
        if (url.length) {
            if (![url isEqualToString:p->src ? p->src : @""]) {
                [p->src release];
                p->src = [url retain];
                [p->html release];
                p->html = nil;
                p->loaded = NO;
                NSURL *u = [NSURL URLWithString:url];
                if (u) [p->web loadRequest:[NSURLRequest requestWithURL:u]];
            }
        } else {
            NSString *html = [o[@"html"] isKindOfClass:[NSString class]] ? o[@"html"] : @"";
            if (!p->html || p->src || ![html isEqualToString:p->html]) {
                [p->src release];
                p->src = nil;
                [p->html release];
                p->html = [html retain];
                p->loaded = NO;
                [p->web loadHTMLString:html baseURL:nil];
            }
        }
        NSString *ev = [o[@"eval"] isKindOfClass:[NSString class]] ? o[@"eval"] : @"";
        if (![ev isEqualToString:p->evalJs ? p->evalJs : @""]) {
            [p->evalJs release];
            p->evalJs = [ev retain];
            if (p->loaded) pv_eval(p);
        }
        return;
    }
    BOOL controls = [o[@"controls"] boolValue], muted = [o[@"muted"] boolValue];
    p->loop = [o[@"loop"] boolValue];
    p->autoplay = [o[@"autoplay"] boolValue];
    p->pview.controlsStyle = controls ? AVPlayerViewControlsStyleInline : AVPlayerViewControlsStyleNone;
    NSString *s = [o[@"src"] isKindOfClass:[NSString class]] ? o[@"src"] : @"";
    if (![s isEqualToString:p->src ? p->src : @""]) {
        [p stopObserving];
        [p->src release];
        p->src = [s retain];
        NSURL *u = pv_url(s);
        AVPlayer *pl = u ? [AVPlayer playerWithURL:u] : nil;
        [p->player release];
        p->player = [pl retain];
        p->pview.player = pl;
        if (pl) {
            [pl addObserver:p forKeyPath:@"rate" options:0 context:NULL];
            [pl.currentItem addObserver:p forKeyPath:@"status" options:0 context:NULL];
            p->observing = YES;
            int64_t vid = p->pid;
            p->endObserver = [[NSNotificationCenter defaultCenter]
                addObserverForName:AVPlayerItemDidPlayToEndTimeNotification object:pl.currentItem queue:nil
                        usingBlock:^(NSNotification *n) {
                            (void)n;
                            PhpnPView *cur = pv_views[@(vid)];
                            if (!cur) return;
                            if (cur->loop) {
                                [cur->player seekToTime:kCMTimeZero];
                                [cur->player play];
                            } else {
                                ui_pview_emit(vid, "ended", "");
                            }
                        }];
            if (p->autoplay) [pl play];
        }
    }
    if (p->player) p->player.muted = muted;
}

static bool pv_supports(const char *kind) { return !strcmp(kind, "webview") || !strcmp(kind, "video") || !strcmp(kind, "map"); }

static void pv_place(PhpnPView *p, UiPView *v) {
    /* logical px -> points (equal unless PHPN_UI_SCALE overrides the screen's density) */
    double f = window && window.backingScaleFactor > 0 ? ui_scale / window.backingScaleFactor : 1;
    p->clip.frame = NSMakeRect(v->vx * f, v->vy * f, v->vw * f, v->vh * f);
    NSView *inner = p->web ? (NSView *)p->web : p->map ? (NSView *)p->map : (NSView *)p->pview;
    inner.frame = NSMakeRect((v->x - v->vx) * f, (v->y - v->vy) * f, v->w * f, v->h * f);
    p->clip.hidden = v->hidden || v->vw <= 0 || v->vh <= 0;
    if (p->map) ui_mapkit_apply(p->map, v->props, v->w * f, v->h * f);
    if (getenv("PHPN_UI_TRACE"))
        fprintf(stderr, "[ui] pview #%lld native %s at %.0f,%.0f %.0fx%.0f%s\n", (long long)v->id, inner.className.UTF8String,
                p->clip.frame.origin.x, p->clip.frame.origin.y, p->clip.frame.size.width, p->clip.frame.size.height,
                p->clip.hidden ? " hidden" : "");
}

static void pv_create(UiPView *v) {
    if (!view) return;
    if (!pv_views) pv_views = [[NSMutableDictionary alloc] init];
    PhpnPView *p = [[PhpnPView alloc] init];
    p->pid = v->id;
    p->clip = [[PhpnClipView alloc] initWithFrame:NSZeroRect];
    p->clip.wantsLayer = YES;
    p->clip.layer.masksToBounds = YES;
    if (!strcmp(v->kind, "video")) {
        p->pview = [[AVPlayerView alloc] initWithFrame:NSZeroRect];
        [p->clip addSubview:p->pview];
    } else if (!strcmp(v->kind, "map")) {
        p->map = ui_mapkit_create(v->id);
        [p->clip addSubview:(NSView *)p->map];
    } else {
        WKWebViewConfiguration *cfg = [[[WKWebViewConfiguration alloc] init] autorelease];
        WKUserScript *us = [[[WKUserScript alloc] initWithSource:pv_bridge injectionTime:WKUserScriptInjectionTimeAtDocumentStart
                                                forMainFrameOnly:YES] autorelease];
        [cfg.userContentController addUserScript:us];
        [cfg.userContentController addScriptMessageHandler:p name:@"phpn"];
        p->web = [[WKWebView alloc] initWithFrame:NSZeroRect configuration:cfg];
        p->web.navigationDelegate = p;
        [p->clip addSubview:p->web];
    }
    [view addSubview:p->clip];
    pv_views[@(v->id)] = p;
    [p release];
    pv_apply(p, v->props);
    pv_place(p, v);
}

static void pv_update(UiPView *v, int changed) {
    PhpnPView *p = pv_views[@(v->id)];
    if (!p) return;
    if (changed & UI_PV_PROPS) pv_apply(p, v->props);
    pv_place(p, v);
}

static void pv_destroy(UiPView *v) {
    PhpnPView *p = pv_views[@(v->id)];
    if (!p) return;
    [p stopObserving];
    if (p->web) {
        [p->web stopLoading];
        p->web.navigationDelegate = nil;
        [p->web.configuration.userContentController removeScriptMessageHandlerForName:@"phpn"];
        [p->web release];
        p->web = nil;
    }
    if (p->map) ui_mapkit_destroy(p->map);
    p->map = NULL;
    if (p->player) [p->player pause];
    p->pview.player = nil;
    [p->pview release];
    [p->player release];
    [p->clip removeFromSuperview];
    [p->clip release];
    [p->src release];
    [p->props release];
    [p->html release];
    [p->evalJs release];
    p->html = nil;
    p->evalJs = nil;
    p->pview = nil;
    p->player = nil;
    p->clip = nil;
    p->src = nil;
    p->props = nil;
    [pv_views removeObjectForKey:@(v->id)];
}

/* scripted input into a native web view (ui_script.c "pview-tap ID X Y", "pview-type ID TEXT"): real AppKit mouse
 * and key events sent through the window, so they take the same path as a user's (hit-testing, first responder,
 * WebKit's text input) */
static void pv_input(int64_t vid, const char *what, double x, double y, const char *text) {
    PhpnPView *p = pv_views[@(vid)];
    if (!p || !p->web || !window) {
        fprintf(stderr, "[ui] %s: view #%lld is not a native web view\n", what, (long long)vid);
        return;
    }
    NSTimeInterval now = [NSProcessInfo processInfo].systemUptime;
    if (!strcmp(what, "tap")) {
        double f = window.backingScaleFactor > 0 ? ui_scale / window.backingScaleFactor : 1;
        NSPoint in = NSMakePoint(x * f, p->web.isFlipped ? y * f : p->web.bounds.size.height - y * f);
        NSPoint at = [p->web convertPoint:in toView:nil];
        for (int i = 0; i < 2; i++) {
            NSEvent *e = [NSEvent mouseEventWithType:i ? NSEventTypeLeftMouseUp : NSEventTypeLeftMouseDown location:at modifierFlags:0
                                           timestamp:now + i * 0.05 windowNumber:window.windowNumber context:nil eventNumber:0 clickCount:1
                                            pressure:i ? 0 : 1];
            [window sendEvent:e];
        }
        fprintf(stderr, "[ui] pview-tap #%lld at %.0f,%.0f (window %.0f,%.0f), first responder: %s\n", (long long)vid, x, y, at.x, at.y,
                window.firstResponder.className.UTF8String);
        return;
    }
    /* type: one key down / up per character (the characters carry the text; key codes do not matter to WebKit's
     * insertText path) */
    if (![window.firstResponder isKindOfClass:[NSView class]] || ![(NSView *)window.firstResponder isDescendantOf:p->web])
        [window makeFirstResponder:p->web];
    NSString *t = [NSString stringWithUTF8String:text ? text : ""];
    for (NSUInteger i = 0; i < t.length; i++) {
        NSString *c = [t substringWithRange:NSMakeRange(i, 1)];
        for (int up = 0; up < 2; up++) {
            NSEvent *e = [NSEvent keyEventWithType:up ? NSEventTypeKeyUp : NSEventTypeKeyDown location:NSZeroPoint modifierFlags:0
                                         timestamp:now windowNumber:window.windowNumber context:nil characters:c
                       charactersIgnoringModifiers:c isARepeat:NO keyCode:0];
            [window sendEvent:e];
        }
    }
    fprintf(stderr, "[ui] pview-type #%lld: %lu characters, first responder: %s\n", (long long)vid, (unsigned long)t.length,
            window.firstResponder.className.UTF8String);
}

/* a view reported something: wake the run loop that ui_plat_poll waits in */
static void pv_wake(void) {
    NSEvent *e = [NSEvent otherEventWithType:NSEventTypeApplicationDefined location:NSZeroPoint modifierFlags:0 timestamp:0
                                windowNumber:0 context:nil subtype:0 data1:0 data2:0];
    [NSApp postEvent:e atStart:NO];
}

/* __ui_open_url: the default browser (or the URL's handler); scripted runs open nothing */
static bool open_url(const char *url) {
    if (scripted && !getenv("PHPN_UI_OPEN_URLS")) return true;
    NSString *s = [NSString stringWithUTF8String:url];
    NSURL *u = s ? [NSURL URLWithString:s] : nil;
    return u && [[NSWorkspace sharedWorkspace] openURL:u];
}

static bool script_resize(int w, int h) {
    [window setContentSize:NSMakeSize(w, h)];
    return false; /* setFrameSize: pushes the resize */
}

bool ui_plat_open(const char *title, int w, int h) {
    @autoreleasepool {
        [NSApplication sharedApplication];
        [NSApp setActivationPolicy:NSApplicationActivationPolicyRegular];
        NSRect r = NSMakeRect(0, 0, w, h);
        const char *sp = getenv("PHPN_UI_SCRIPT");
        keep_size = sp && *sp;
        window = [[PhpnWindow alloc] initWithContentRect:r
                                             styleMask:NSWindowStyleMaskTitled | NSWindowStyleMaskClosable |
                                                       NSWindowStyleMaskMiniaturizable | NSWindowStyleMaskResizable
                                               backing:NSBackingStoreBuffered
                                                 defer:NO];
        if (!window) return false;
        const char *s = getenv("PHPN_UI_SCALE");
        fixed_scale = s && atof(s) > 0;
        ui_scale = fixed_scale ? atof(s) : window.backingScaleFactor;
        window.title = [NSString stringWithUTF8String:title] ?: @"phpn";
        window.delegate = [[PhpnDelegate alloc] init];
        window.collectionBehavior |= NSWindowCollectionBehaviorFullScreenPrimary;
        window.contentMinSize = NSMakeSize(w < 320 ? w : 320, h < 240 ? h : 240);
        make_menu(window.title, window.delegate);
        view = [[PhpnView alloc] initWithFrame:r];
        window.contentView = view;
        [view registerForDraggedTypes:@[ NSPasteboardTypeFileURL ]];
        window.acceptsMouseMovedEvents = YES;
        [window makeFirstResponder:view];
        [window center];
        NSRect vis = window.screen ? window.screen.visibleFrame : NSScreen.mainScreen.visibleFrame;
        if (keep_size && window.frame.size.height > vis.size.height) {
            /* taller than the screen: the title bar just below the menu bar, the bottom off-screen */
            [window setFrameTopLeftPoint:NSMakePoint(vis.origin.x + (vis.size.width - window.frame.size.width) / 2, NSMaxY(vis))];
        }
        ui_resize((int)(w * ui_scale + 0.5), (int)(h * ui_scale + 0.5));
        [window makeKeyAndOrderFront:nil];
        [NSApp finishLaunching];
        [NSApp activateIgnoringOtherApps:YES];
        q_len = 0;
        NSSize cs = view.bounds.size;
        if (keep_size || cs.width != w || cs.height != h)
            fprintf(stderr, "[ui] Cocoa: content %gx%g (asked %dx%d), scale %g, buffer %dx%d, screen %gx%g visible\n",
                    cs.width, cs.height, w, h, ui_scale, ui_pw, ui_ph, vis.size.width, vis.size.height);
        /* the window's number: `screencapture -l N` takes a picture of it with the native views (CI) */
        if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] Cocoa: window number %ld\n", (long)window.windowNumber);
        if (keep_size && window.frame.size.height > vis.size.height)
            fprintf(stderr, "[ui] Cocoa: the window is taller than the screen: its bottom is off-screen (the app's own "
                            "frames, \"shot\", are whole)\n");
    }
    ui_clipboard_set_hook = clip_set;
    ui_clipboard_get_hook = clip_get;
    ui_cursor_hook = set_cursor;
    ui_ime_hook = ime_rect;
    ui_pview_hooks = (UiPViewHooks){.supports = pv_supports, .create = pv_create, .update = pv_update, .destroy = pv_destroy};
    ui_pview_input_hook = pv_input;
    ui_pview_wake = pv_wake;
    ui_open_url_hook = open_url;
    scripted = ui_script_start(&(UiScriptHost){.virtual_clock = false, .resize = script_resize, .shot = ui_write_png});
    return true;
}

/* only the damaged rectangles (ui_soft.c) are marked for redrawing (drawRect: draws the whole image, AppKit clips it
 * to them); a live resize or a buffer of another size than the view (a resize on its way): the whole view */
void ui_plat_present(void) {
    if (!view) return;
    NSSize s = view.bounds.size;
    bool full = view.inLiveResize || ui_damage_n <= 0 || (int)(s.width * ui_scale + 0.5) != ui_pw ||
                (int)(s.height * ui_scale + 0.5) != ui_ph;
    if (full) [view setNeedsDisplay:YES];
    else
        for (int i = 0; i < ui_damage_n; i++) {
            /* physical pixels -> points (the view is flipped: y grows downwards, like ui_px), rounded outwards */
            double x0 = floor(ui_damage[i][0] / ui_scale), y0 = floor(ui_damage[i][1] / ui_scale);
            double x1 = ceil(ui_damage[i][2] / ui_scale), y1 = ceil(ui_damage[i][3] / ui_scale);
            [view setNeedsDisplayInRect:NSMakeRect(x0, y0, x1 - x0, y1 - y0)];
        }
    if (!view.inLiveResize) [view displayIfNeeded]; /* live resize: AppKit draws after the size change */
}

void ui_plat_keyboard(bool show) { (void)show; }

/* the caret moved: the input method asks firstRectForCharacterRange: again */
static void ime_rect(int x, int y, int w, int h) {
    (void)x; (void)y; (void)w; (void)h;
    if (view) [[view inputContext] invalidateCharacterCoordinates];
}

static void pump(NSDate *until) {
    @autoreleasepool {
        NSEvent *e;
        while ((e = [NSApp nextEventMatchingMask:NSEventMaskAny untilDate:until inMode:NSDefaultRunLoopMode dequeue:YES])) {
            [NSApp sendEvent:e];
            until = [NSDate distantPast]; /* after the first one — take only the ready ones */
        }
    }
}

Value ui_plat_poll(int timeout_ms) {
    if (closed) return ui_event("close");
    pump([NSDate distantPast]);
    if (scripted && q_len == 0) {
        /* scripted input between the real events: the next step, or how long until it is due */
        int wait = 0;
        Value se = ui_script_poll(timeout_ms, &wait);
        if (se.t != T_NULL) return se;
        if (ui_script_active()) timeout_ms = timeout_ms < 0 || wait < timeout_ms ? wait : timeout_ms;
        else scripted = false;
    }
    if (q_len == 0 && timeout_ms != 0)
        pump(timeout_ms < 0 ? [NSDate distantFuture] : [NSDate dateWithTimeIntervalSinceNow:timeout_ms / 1000.0]);
    if (q_len == 0) return ui_pview_next_event(); /* woken by a platform view (or nothing: null) */
    MacEv e = queue[q_head];
    q_head = (q_head + 1) % QMAX;
    q_len--;
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] %s %.0f %.0f %s%s\n", e.type, e.x, e.y, e.key ? e.key : "", e.text);
    if (!strcmp(e.type, "move") || !strcmp(e.type, "down") || !strcmp(e.type, "up")) {
        Value p = ui_pointer_event(e.type, e.x, e.y);
        if (e.shift) ui_event_set(p, "shift", phpn_bool(true));
        if (e.button > 1) ui_event_set(p, "button", phpn_int(e.button));
        return p;
    }
    if (!strcmp(e.type, "drop") || !strcmp(e.type, "dragover")) {
        Value p = ui_pointer_event(e.type, e.x, e.y);
        if (e.big) {
            Value paths = phpn_arr(4);
            for (char *t = e.big, *nl; t && *t; t = nl ? nl + 1 : NULL) {
                nl = strchr(t, '\n');
                phpn_arr_push(paths.a, phpn_str(t, nl ? (size_t)(nl - t) : strlen(t)));
            }
            ui_event_set(p, "paths", paths);
            free(e.big);
        }
        return p;
    }
    if (!strcmp(e.type, "compose") || !strcmp(e.type, "commit")) {
        bool comp = !strcmp(e.type, "compose"); /* else commit: the text is typed */
        Value v = ui_event(comp ? "compose" : "key");
        ui_event_set(v, "text", phpn_str_cstr(e.big ? e.big : ""));
        if (comp) ui_event_set(v, "caret", phpn_int(e.button));
        else {
            ui_event_set(v, "key", PHPN_NULL);
            ui_event_set(v, "ctrl", phpn_bool(false));
            ui_event_set(v, "shift", phpn_bool(false));
            ui_event_set(v, "alt", phpn_bool(false));
        }
        free(e.big);
        return v;
    }
    Value v = ui_event(e.type);
    if (!strcmp(e.type, "scroll")) {
        ui_event_set(v, "x", phpn_float(e.x / ui_scale));
        ui_event_set(v, "y", phpn_float(e.y / ui_scale));
        ui_event_set(v, "dx", phpn_float(e.dx));
        ui_event_set(v, "dy", phpn_float(e.dy));
        if (e.smooth) ui_event_set(v, "smooth", phpn_bool(true));
    } else if (!strcmp(e.type, "resize")) {
        int lw, lh;
        ui_logical_size(&lw, &lh);
        ui_event_set(v, "w", phpn_int(lw));
        ui_event_set(v, "h", phpn_int(lh));
    } else if (!strcmp(e.type, "key")) {
        ui_event_set(v, "key", e.key ? phpn_str_cstr(e.key) : PHPN_NULL);
        ui_event_set(v, "ctrl", phpn_bool(e.ctrl));
        ui_event_set(v, "shift", phpn_bool(e.shift));
        ui_event_set(v, "alt", phpn_bool(e.alt));
        if (e.text[0]) ui_event_set(v, "text", phpn_str_cstr(e.text));
    } else if (!strcmp(e.type, "close")) {
        closed = true;
    }
    return v;
}

void ui_plat_close(void) {
    const char *shot = getenv("PHPN_UI_SHOT");
    if (shot) ui_write_png(shot);
    ui_script_stop();
    ui_clipboard_set_hook = NULL;
    ui_clipboard_get_hook = NULL;
    ui_cursor_hook = NULL;
    ui_ime_hook = NULL;
    ui_pview_hooks = (UiPViewHooks){0};
    ui_pview_wake = NULL;
    ui_open_url_hook = NULL;
    if (window) [window orderOut:nil];
    window = nil;
    view = nil;
}
