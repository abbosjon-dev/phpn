/* phpn UI: macOS platforma qatlami — NSWindow + dasturiy renderer (ui_soft.c).
 * Kadr ARGB32 buferda chiziladi va CGImage sifatida NSView'ga chiqariladi (Retina: backingScaleFactor = ui_scale).
 * Hodisalar: sichqoncha, trackpad/g'ildirak, klaviatura, o'lcham o'zgarishi, yopish.
 * ARC'siz kompilyatsiya qilinadi (oyna va view dastur oxirigacha yashaydi). */
#import <Cocoa/Cocoa.h>

#include "ui_platform.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>

typedef struct {
    char type[8];
    double x, y, dy;
    const char *key;
    char text[16];
    bool ctrl;
} MacEv;

#define QMAX 256
static MacEv queue[QMAX];
static int q_head = 0, q_len = 0;
static bool closed = false;
static NSWindow *window = nil;
static NSView *view = nil;

static void push(MacEv e) {
    if (q_len == QMAX) { q_head = (q_head + 1) % QMAX; q_len--; }
    queue[(q_head + q_len) % QMAX] = e;
    q_len++;
}

static void push_simple(const char *type) {
    MacEv e = {0};
    strncpy(e.type, type, sizeof e.type - 1);
    push(e);
}

static void push_pointer(const char *type, NSPoint p) {
    double x = p.x * ui_scale, y = p.y * ui_scale; /* fizik piksel */
    if (!strcmp(type, "move") && q_len > 0) {
        MacEv *last = &queue[(q_head + q_len - 1) % QMAX];
        if (!strcmp(last->type, "move")) { last->x = x; last->y = y; return; }
    }
    MacEv e = {0};
    strncpy(e.type, type, sizeof e.type - 1);
    e.x = x;
    e.y = y;
    push(e);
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
    }
    return NULL;
}

@interface PhpnView : NSView
@end

@implementation PhpnView
- (BOOL)isFlipped { return YES; } /* y pastga o'sadi — qolgan backend'lar kabi */
- (BOOL)acceptsFirstResponder { return YES; }
- (BOOL)acceptsFirstMouse:(NSEvent *)e { (void)e; return YES; }

- (void)drawRect:(NSRect)dirty {
    (void)dirty;
    if (!ui_px) return;
    CGColorSpaceRef cs = CGColorSpaceCreateDeviceRGB();
    /* 0xAARRGGBB little-endian xotirada B,G,R,A */
    CGContextRef bm = CGBitmapContextCreate(ui_px, (size_t)ui_pw, (size_t)ui_ph, 8, (size_t)ui_pw * 4, cs,
                                            kCGImageAlphaNoneSkipFirst | kCGBitmapByteOrder32Little);
    CGImageRef img = CGBitmapContextCreateImage(bm);
    CGContextRef ctx = [[NSGraphicsContext currentContext] CGContext];
    CGContextSaveGState(ctx);
    /* flipped view: rasmni teskari aylantiramiz */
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
- (void)mouseExited:(NSEvent *)e { (void)e; push_pointer("move", NSMakePoint(-1000, -1000)); }

- (void)scrollWheel:(NSEvent *)e {
    NSPoint p = [self pt:e];
    MacEv m = {0};
    strcpy(m.type, "scroll");
    m.x = p.x * ui_scale;
    m.y = p.y * ui_scale;
    /* trackpad: aniq piksel deltalari; g'ildirak: qatorlar. X11 bilan bir xil yo'nalish (pastga = +) */
    m.dy = e.hasPreciseScrollingDeltas ? -e.scrollingDeltaY / 40.0 : -e.scrollingDeltaY;
    if (m.dy != 0) push(m);
}

- (void)keyDown:(NSEvent *)e {
    MacEv m = {0};
    strcpy(m.type, "key");
    m.ctrl = (e.modifierFlags & (NSEventModifierFlagControl | NSEventModifierFlagCommand)) != 0;
    m.key = key_name(e.keyCode);
    if (!m.key) {
        const char *t = e.characters.UTF8String;
        if (!t || !t[0] || (unsigned char)t[0] < 32 || (unsigned char)t[0] == 127) return;
        strncpy(m.text, t, sizeof m.text - 1);
    }
    push(m);
}

- (void)setFrameSize:(NSSize)s {
    [super setFrameSize:s];
    int pw = (int)(s.width * ui_scale + 0.5), ph = (int)(s.height * ui_scale + 0.5);
    if (ui_px && (pw != ui_pw || ph != ui_ph)) {
        ui_resize(pw, ph);
        push_simple("resize");
    }
}
@end

@interface PhpnDelegate : NSObject <NSWindowDelegate>
@end
@implementation PhpnDelegate
- (BOOL)windowShouldClose:(NSWindow *)w { (void)w; push_simple("close"); return NO; }
@end

bool ui_plat_open(const char *title, int w, int h) {
    @autoreleasepool {
        [NSApplication sharedApplication];
        [NSApp setActivationPolicy:NSApplicationActivationPolicyRegular];
        NSRect r = NSMakeRect(0, 0, w, h);
        window = [[NSWindow alloc] initWithContentRect:r
                                             styleMask:NSWindowStyleMaskTitled | NSWindowStyleMaskClosable |
                                                       NSWindowStyleMaskMiniaturizable | NSWindowStyleMaskResizable
                                               backing:NSBackingStoreBuffered
                                                 defer:NO];
        if (!window) return false;
        const char *s = getenv("PHPN_UI_SCALE");
        ui_scale = s && atof(s) > 0 ? atof(s) : window.backingScaleFactor;
        window.title = [NSString stringWithUTF8String:title] ?: @"phpn";
        window.delegate = [[PhpnDelegate alloc] init];
        view = [[PhpnView alloc] initWithFrame:r];
        window.contentView = view;
        window.acceptsMouseMovedEvents = YES;
        [window makeFirstResponder:view];
        [window center];
        ui_resize((int)(w * ui_scale + 0.5), (int)(h * ui_scale + 0.5));
        [window makeKeyAndOrderFront:nil];
        [NSApp finishLaunching];
        [NSApp activateIgnoringOtherApps:YES];
        q_len = 0;
    }
    return true;
}

void ui_plat_present(void) {
    if (!view) return;
    [view setNeedsDisplay:YES];
    [view displayIfNeeded];
}

void ui_plat_keyboard(bool show) { (void)show; }

static void pump(NSDate *until) {
    @autoreleasepool {
        NSEvent *e;
        while ((e = [NSApp nextEventMatchingMask:NSEventMaskAny untilDate:until inMode:NSDefaultRunLoopMode dequeue:YES])) {
            [NSApp sendEvent:e];
            until = [NSDate distantPast]; /* birinchisidan keyin — faqat tayyorlarini olamiz */
        }
    }
}

Value ui_plat_poll(int timeout_ms) {
    if (closed) return ui_event("close");
    pump([NSDate distantPast]);
    if (q_len == 0 && timeout_ms != 0)
        pump(timeout_ms < 0 ? [NSDate distantFuture] : [NSDate dateWithTimeIntervalSinceNow:timeout_ms / 1000.0]);
    if (q_len == 0) return PHPN_NULL;
    MacEv e = queue[q_head];
    q_head = (q_head + 1) % QMAX;
    q_len--;
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] %s %.0f %.0f %s%s\n", e.type, e.x, e.y, e.key ? e.key : "", e.text);
    if (!strcmp(e.type, "move") || !strcmp(e.type, "down") || !strcmp(e.type, "up")) return ui_pointer_event(e.type, e.x, e.y);
    Value v = ui_event(e.type);
    if (!strcmp(e.type, "scroll")) {
        ui_event_set(v, "x", phpn_float(e.x / ui_scale));
        ui_event_set(v, "y", phpn_float(e.y / ui_scale));
        ui_event_set(v, "dy", phpn_float(e.dy));
    } else if (!strcmp(e.type, "resize")) {
        int lw, lh;
        ui_logical_size(&lw, &lh);
        ui_event_set(v, "w", phpn_int(lw));
        ui_event_set(v, "h", phpn_int(lh));
    } else if (!strcmp(e.type, "key")) {
        ui_event_set(v, "key", e.key ? phpn_str_cstr(e.key) : PHPN_NULL);
        ui_event_set(v, "ctrl", phpn_bool(e.ctrl));
        if (e.text[0]) ui_event_set(v, "text", phpn_str_cstr(e.text));
    } else if (!strcmp(e.type, "close")) {
        closed = true;
    }
    return v;
}

void ui_plat_close(void) {
    const char *shot = getenv("PHPN_UI_SHOT");
    if (shot) ui_write_png(shot);
    if (window) [window orderOut:nil];
    window = nil;
    view = nil;
}
