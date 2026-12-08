/* phpn UI: Linux desktop backend (X11 window + cairo drawing).
 * Graphics primitives only; widgets and layout live in lib/Ui.php (in PHP syntax).
 * Other platforms (Android, Windows, macOS) implement these functions in their own way.
 * Desktop integration: HiDPI (Xft.dpi or PHPN_UI_SCALE: the app works in logical pixels), a minimum window size,
 * F11 toggles fullscreen (_NET_WM_STATE), the CLIPBOARD selection (copy / paste, UTF-8), mouse cursors
 * (I-beam, hand), wheel scrolling (buttons 4-7: vertical and horizontal), scripted input (PHPN_UI_SCRIPT,
 * ui_script.c — the events are mixed with the real ones), input methods (XIM: on-the-spot preedit callbacks
 * -> "compose" events drawn by the app, else over-the-spot at the caret rect the app reports), files dropped from
 * other apps (XDND, text/uri-list -> "dragover" / "drop" events). */
#include "phpn.h"
#include "ui_image.h"
#include "ui_script.h"

#include <X11/Xatom.h>
#include <X11/Xlib.h>
#include <X11/Xresource.h>
#include <X11/Xutil.h>
#include <X11/cursorfont.h>
#include <X11/keysym.h>
#include <locale.h>
#include <cairo/cairo-xlib.h>
#include <cairo/cairo.h>
#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <sys/select.h>
#include <sys/time.h>

#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

static Display *dpy;
static Window win;
static Atom wm_delete;
static XIM xim;
static XIC xic;
static int W, H;        /* logical size */
static int PW, PH;      /* physical (window) size */
static double S = 1.0;  /* logical -> physical */
double ui_scale = 1.0;  /* the same, for the shared parts (ui_tiles.c: __ui_density) */
static Atom a_clipboard, a_utf8, a_targets, a_prop, a_incr, a_state, a_fullscreen;
static char *own_clip;  /* our clipboard contents (we answer SelectionRequest while we own CLIPBOARD) */
static size_t own_len;
static Cursor cursors[3];
static bool scripted = false;
static cairo_surface_t *back;   /* double-buffered drawing: first to an image, then to the window */
static cairo_t *cr;
static cairo_surface_t *xsurf;
static const char *font_regular = "Inter";

/* events produced inside callbacks (input method, drag and drop), handed out by __ui_poll first */
static Value evq[16];
static int evq_n = 0;
static bool evq_rooted = false;
static XIMStyle im_style = 0;
static int ime_x = 0, ime_y = 0, ime_h = 0;
/* XDND: atoms, the source window and the last drop position (physical px) */
static Atom a_xdnd_aware, a_xdnd_enter, a_xdnd_position, a_xdnd_status, a_xdnd_leave, a_xdnd_drop, a_xdnd_finished,
    a_xdnd_selection, a_xdnd_copy, a_uri_list, a_xdnd_prop;
static Window dnd_source = None;
static bool dnd_has_uris = false;
static int dnd_x = 0, dnd_y = 0;

static double g_opacity = 1.0;
static void set_color(int64_t c) {
    double a = (((c >> 24) & 0xFF) ? ((c >> 24) & 0xFF) / 255.0 : 1.0) * g_opacity;
    cairo_set_source_rgba(cr, ((c >> 16) & 0xFF) / 255.0, ((c >> 8) & 0xFF) / 255.0, (c & 0xFF) / 255.0, a);
}

static void ensure_backbuffer(void) {
    if (back && cairo_image_surface_get_width(back) == PW && cairo_image_surface_get_height(back) == PH) return;
    if (cr) cairo_destroy(cr);
    if (back) cairo_surface_destroy(back);
    back = cairo_image_surface_create(CAIRO_FORMAT_RGB24, PW, PH);
    cr = cairo_create(back);
    cairo_scale(cr, S, S); /* the app draws in logical pixels */
    if (xsurf) cairo_xlib_surface_set_size(xsurf, PW, PH);
}

/* screen density: PHPN_UI_SCALE, else Xft.dpi (what desktop environments set for HiDPI screens) / 96 */
static double screen_scale(void) {
    const char *s = getenv("PHPN_UI_SCALE");
    if (s && atof(s) > 0) return atof(s);
    char *rms = XResourceManagerString(dpy);
    if (!rms) return 1.0;
    XrmInitialize();
    XrmDatabase db = XrmGetStringDatabase(rms);
    double k = 1.0;
    char *type = NULL;
    XrmValue v;
    if (db && XrmGetResource(db, "Xft.dpi", "Xft.Dpi", &type, &v) && v.addr) {
        double dpi = atof(v.addr);
        if (dpi >= 96) k = round(dpi / 96.0 * 4) / 4; /* 1, 1.25, 1.5 ... */
    }
    if (db) XrmDestroyDatabase(db);
    return k;
}

/* ---------- clipboard: the CLIPBOARD selection ---------- */
static void clip_set(const char *s, size_t n) {
    free(own_clip);
    own_clip = malloc(n + 1);
    memcpy(own_clip, s, n);
    own_len = n;
    XSetSelectionOwner(dpy, a_clipboard, win, CurrentTime);
    XFlush(dpy);
}

static char *clip_get(size_t *n) {
    Window owner = XGetSelectionOwner(dpy, a_clipboard);
    if (owner == win && own_clip) {
        char *r = malloc(own_len + 1);
        memcpy(r, own_clip, own_len);
        *n = own_len;
        return r;
    }
    if (owner == None) return NULL;
    XDeleteProperty(dpy, win, a_prop);
    XConvertSelection(dpy, a_clipboard, a_utf8, a_prop, win, CurrentTime);
    XFlush(dpy);
    /* wait (at most 1 s) for the owner's answer; other events stay queued */
    XEvent ev;
    bool got = false;
    for (int i = 0; i < 100 && !got; i++) {
        if (XCheckTypedWindowEvent(dpy, win, SelectionNotify, &ev)) { got = true; break; }
        int fd = ConnectionNumber(dpy);
        fd_set fds;
        FD_ZERO(&fds);
        FD_SET(fd, &fds);
        struct timeval tv = {0, 10000};
        select(fd + 1, &fds, NULL, NULL, &tv);
    }
    if (!got || ev.xselection.property == None) return NULL;
    Atom type;
    int fmt;
    unsigned long items, after;
    unsigned char *data = NULL;
    if (XGetWindowProperty(dpy, win, a_prop, 0, 1 << 24, True, AnyPropertyType, &type, &fmt, &items, &after, &data) != Success) return NULL;
    char *r = NULL;
    if (data && type != a_incr && fmt == 8) { /* INCR (very large transfers) is not supported */
        r = malloc(items + 1);
        memcpy(r, data, items);
        *n = items;
    }
    if (data) XFree(data);
    return r;
}

/* another app asks for our clipboard contents */
static void clip_answer(XSelectionRequestEvent *r) {
    XSelectionEvent sev = {0};
    sev.type = SelectionNotify;
    sev.display = r->display;
    sev.requestor = r->requestor;
    sev.selection = r->selection;
    sev.target = r->target;
    sev.time = r->time;
    sev.property = None;
    Atom prop = r->property != None ? r->property : r->target;
    if (r->target == a_targets) {
        Atom t[3] = {a_targets, a_utf8, XA_STRING};
        XChangeProperty(dpy, r->requestor, prop, XA_ATOM, 32, PropModeReplace, (unsigned char *)t, 3);
        sev.property = prop;
    } else if ((r->target == a_utf8 || r->target == XA_STRING) && own_clip) {
        XChangeProperty(dpy, r->requestor, prop, r->target, 8, PropModeReplace, (unsigned char *)own_clip, (int)own_len);
        sev.property = prop;
    }
    XSendEvent(dpy, r->requestor, False, 0, (XEvent *)&sev);
    XFlush(dpy);
}

static void set_cursor(const char *name) {
    if (!dpy) return;
    int i = !strcmp(name, "text") ? 1 : !strcmp(name, "pointer") ? 2 : 0;
    XDefineCursor(dpy, win, cursors[i]);
    XFlush(dpy);
}

/* F11: fullscreen on / off (asks the window manager) */
static void toggle_fullscreen(void) {
    XEvent e = {0};
    e.xclient.type = ClientMessage;
    e.xclient.window = win;
    e.xclient.message_type = a_state;
    e.xclient.format = 32;
    e.xclient.data.l[0] = 2; /* _NET_WM_STATE_TOGGLE */
    e.xclient.data.l[1] = (long)a_fullscreen;
    e.xclient.data.l[3] = 1;
    XSendEvent(dpy, DefaultRootWindow(dpy), False, SubstructureRedirectMask | SubstructureNotifyMask, &e);
    XFlush(dpy);
}

static bool script_resize(int w, int h) {
    XResizeWindow(dpy, win, (unsigned)lround(w * S), (unsigned)lround(h * S));
    XFlush(dpy);
    return false; /* ConfigureNotify follows */
}

static bool script_shot(const char *path) {
    if (!back) return false;
    cairo_surface_flush(back);
    return cairo_surface_write_to_png(back, path) == CAIRO_STATUS_SUCCESS;
}

static Value ev(const char *type);
static void evset(Value e, const char *k, Value v);

static void evq_push(Value e) {
    if (!evq_rooted) { phpn_gc_add_root(evq, sizeof evq); evq_rooted = true; }
    if (evq_n < (int)(sizeof evq / sizeof evq[0])) evq[evq_n++] = e;
}

static Value evq_pop(void) {
    if (evq_n == 0) return PHPN_NULL;
    Value e = evq[0];
    memmove(evq, evq + 1, sizeof(Value) * (size_t)(evq_n - 1));
    evq_n--;
    evq[evq_n] = PHPN_NULL;
    return e;
}

/* ---------- input method (XIM) ---------- */
static uint32_t preedit[256]; /* the composition, as code points */
static int preedit_n = 0, preedit_caret = 0;

static size_t utf8_put(char *o, uint32_t c) {
    if (c < 0x80) { o[0] = (char)c; return 1; }
    if (c < 0x800) { o[0] = (char)(0xC0 | c >> 6); o[1] = (char)(0x80 | (c & 0x3F)); return 2; }
    if (c < 0x10000) { o[0] = (char)(0xE0 | c >> 12); o[1] = (char)(0x80 | ((c >> 6) & 0x3F)); o[2] = (char)(0x80 | (c & 0x3F)); return 3; }
    o[0] = (char)(0xF0 | c >> 18); o[1] = (char)(0x80 | ((c >> 12) & 0x3F)); o[2] = (char)(0x80 | ((c >> 6) & 0x3F)); o[3] = (char)(0x80 | (c & 0x3F));
    return 4;
}

static void compose_event(void) {
    char buf[256 * 4 + 1];
    size_t n = 0;
    for (int i = 0; i < preedit_n; i++) n += utf8_put(buf + n, preedit[i]);
    Value e = ev("compose");
    evset(e, "text", phpn_str(buf, n));
    evset(e, "caret", phpn_int(preedit_caret));
    evq_push(e);
}

static int pe_start(XIC ic, XPointer cd, XPointer d) { (void)ic; (void)cd; (void)d; preedit_n = preedit_caret = 0; return -1; }
static void pe_done(XIC ic, XPointer cd, XPointer d) {
    (void)ic; (void)cd; (void)d;
    if (preedit_n) { preedit_n = preedit_caret = 0; compose_event(); }
}
/* the input method changed part of the composition: chg_first, chg_length replaced by text */
static void pe_draw(XIC ic, XPointer cd, XIMPreeditDrawCallbackStruct *d) {
    (void)ic; (void)cd;
    uint32_t ins[256];
    int ni = 0;
    if (d->text) {
        if (d->text->encoding_is_wchar) {
            for (int i = 0; i < d->text->length && ni < 256; i++) ins[ni++] = (uint32_t)d->text->string.wide_char[i];
        } else if (d->text->string.multi_byte) {
            wchar_t w[256];
            size_t k = mbstowcs(w, d->text->string.multi_byte, 256);
            for (size_t i = 0; k != (size_t)-1 && i < k && ni < 256; i++) ins[ni++] = (uint32_t)w[i];
        }
    }
    int first = d->chg_first < 0 ? 0 : d->chg_first > preedit_n ? preedit_n : d->chg_first;
    int len = d->chg_length < 0 ? 0 : first + d->chg_length > preedit_n ? preedit_n - first : d->chg_length;
    int tail = preedit_n - first - len;
    if (first + ni + tail > 256) ni = 256 - first - tail;
    memmove(preedit + first + ni, preedit + first + len, sizeof(uint32_t) * (size_t)tail);
    memcpy(preedit + first, ins, sizeof(uint32_t) * (size_t)ni);
    preedit_n = first + ni + tail;
    preedit_caret = d->caret < 0 ? 0 : d->caret > preedit_n ? preedit_n : d->caret;
    compose_event();
}
static void pe_caret(XIC ic, XPointer cd, XIMPreeditCaretCallbackStruct *d) {
    (void)ic; (void)cd;
    if (d->direction == XIMAbsolutePosition) preedit_caret = d->position;
    else if (d->direction == XIMForwardChar && preedit_caret < preedit_n) preedit_caret++;
    else if (d->direction == XIMBackwardChar && preedit_caret > 0) preedit_caret--;
    else if (d->direction == XIMLineStart) preedit_caret = 0;
    else if (d->direction == XIMLineEnd) preedit_caret = preedit_n;
    d->position = preedit_caret;
    compose_event();
}

/* the app's caret rect (logical px): the over-the-spot preedit / candidate window goes there */
static void ime_rect(int x, int y, int w, int h) {
    (void)w;
    if (!xic) return;
    if (h <= 0) { XUnsetICFocus(xic); return; }
    XSetICFocus(xic);
    ime_x = (int)lround(x * S);
    ime_y = (int)lround(y * S);
    ime_h = (int)lround(h * S);
    if (im_style & XIMPreeditPosition) {
        XPoint spot = {(short)ime_x, (short)(ime_y + ime_h)};
        XVaNestedList a = XVaCreateNestedList(0, XNSpotLocation, &spot, NULL);
        XSetICValues(xic, XNPreeditAttributes, a, NULL);
        XFree(a);
    }
}

static void open_im(void) {
    const char *cur = setlocale(LC_CTYPE, NULL);
    if (!cur || !strcmp(cur, "C") || !strcmp(cur, "POSIX"))
        if (!setlocale(LC_CTYPE, "")) setlocale(LC_CTYPE, "C.UTF-8");
    if (XSupportsLocale()) XSetLocaleModifiers("");
    xim = XOpenIM(dpy, NULL, NULL, NULL);
    if (!xim) { XSetLocaleModifiers("@im=none"); xim = XOpenIM(dpy, NULL, NULL, NULL); }
    if (!xim) return;
    XIMStyles *styles = NULL;
    XGetIMValues(xim, XNQueryInputStyle, &styles, NULL);
    /* preferred: on-the-spot (the app draws the preedit), then over-the-spot, then root window */
    XIMStyle want[] = {XIMPreeditCallbacks | XIMStatusNothing, XIMPreeditPosition | XIMStatusNothing,
                       XIMPreeditNothing | XIMStatusNothing};
    for (int w = 0; w < 3 && !im_style && styles; w++)
        for (int i = 0; i < styles->count_styles; i++)
            if (styles->supported_styles[i] == want[w]) { im_style = want[w]; break; }
    if (styles) XFree(styles);
    if (!im_style) im_style = XIMPreeditNothing | XIMStatusNothing;
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] xim style: %s\n", im_style & XIMPreeditCallbacks ? "callbacks" : im_style & XIMPreeditPosition ? "position" : "nothing");
    if (im_style & XIMPreeditCallbacks) {
        static XIMCallback cb_start, cb_done, cb_draw, cb_caret;
        cb_start.callback = (XIMProc)(void (*)(void))(int (*)(XIC, XPointer, XPointer))pe_start;
        cb_done.callback = (XIMProc)pe_done;
        cb_draw.callback = (XIMProc)pe_draw;
        cb_caret.callback = (XIMProc)pe_caret;
        XVaNestedList a = XVaCreateNestedList(0, XNPreeditStartCallback, &cb_start, XNPreeditDoneCallback, &cb_done,
                                              XNPreeditDrawCallback, &cb_draw, XNPreeditCaretCallback, &cb_caret, NULL);
        xic = XCreateIC(xim, XNInputStyle, im_style, XNClientWindow, win, XNFocusWindow, win, XNPreeditAttributes, a, NULL);
        XFree(a);
    } else if (im_style & XIMPreeditPosition) {
        XPoint spot = {0, 0};
        XVaNestedList a = XVaCreateNestedList(0, XNSpotLocation, &spot, NULL);
        xic = XCreateIC(xim, XNInputStyle, im_style, XNClientWindow, win, XNFocusWindow, win, XNPreeditAttributes, a, NULL);
        XFree(a);
    }
    if (!xic) {
        im_style = XIMPreeditNothing | XIMStatusNothing;
        xic = XCreateIC(xim, XNInputStyle, im_style, XNClientWindow, win, XNFocusWindow, win, NULL);
    }
    if (xic) {
        long mask = 0;
        XGetICValues(xic, XNFilterEvents, &mask, NULL);
        if (mask) {
            XWindowAttributes wa;
            XGetWindowAttributes(dpy, win, &wa);
            XSelectInput(dpy, win, wa.your_event_mask | mask);
        }
        ui_ime_hook = ime_rect;
    }
}

/* ---------- files dropped from other apps (XDND, protocol version 5) ---------- */
static void dnd_init(void) {
    a_xdnd_aware = XInternAtom(dpy, "XdndAware", False);
    a_xdnd_enter = XInternAtom(dpy, "XdndEnter", False);
    a_xdnd_position = XInternAtom(dpy, "XdndPosition", False);
    a_xdnd_status = XInternAtom(dpy, "XdndStatus", False);
    a_xdnd_leave = XInternAtom(dpy, "XdndLeave", False);
    a_xdnd_drop = XInternAtom(dpy, "XdndDrop", False);
    a_xdnd_finished = XInternAtom(dpy, "XdndFinished", False);
    a_xdnd_selection = XInternAtom(dpy, "XdndSelection", False);
    a_xdnd_copy = XInternAtom(dpy, "XdndActionCopy", False);
    a_uri_list = XInternAtom(dpy, "text/uri-list", False);
    a_xdnd_prop = XInternAtom(dpy, "PHPN_XDND", False);
    Atom version = 5;
    XChangeProperty(dpy, win, a_xdnd_aware, XA_ATOM, 32, PropModeReplace, (unsigned char *)&version, 1);
}

static void dnd_send(Window to, Atom type, long l1, long l2, long l3, long l4) {
    XEvent e = {0};
    e.xclient.type = ClientMessage;
    e.xclient.window = to;
    e.xclient.message_type = type;
    e.xclient.format = 32;
    e.xclient.data.l[0] = (long)win;
    e.xclient.data.l[1] = l1;
    e.xclient.data.l[2] = l2;
    e.xclient.data.l[3] = l3;
    e.xclient.data.l[4] = l4;
    XSendEvent(dpy, to, False, NoEventMask, &e);
    XFlush(dpy);
}

static int hexv(int c) { return c >= '0' && c <= '9' ? c - '0' : c >= 'a' && c <= 'f' ? c - 'a' + 10 : c >= 'A' && c <= 'F' ? c - 'A' + 10 : -1; }

/* text/uri-list -> list of local paths (file:// URIs, percent-decoded; comments and other schemes skipped) */
static Value uri_paths(const char *d, size_t n) {
    Value list = phpn_arr(4);
    size_t i = 0;
    while (i < n) {
        size_t j = i;
        while (j < n && d[j] != '\r' && d[j] != '\n') j++;
        if (j > i && d[i] != '#') {
            const char *u = d + i;
            size_t un = j - i;
            if (un > 7 && !strncmp(u, "file://", 7)) {
                u += 7; un -= 7;
                const char *sl = memchr(u, '/', un); /* skip the host part (file://host/path) */
                if (sl) { un -= (size_t)(sl - u); u = sl; }
                char *path = malloc(un + 1);
                size_t k = 0;
                for (size_t q = 0; q < un; q++) {
                    if (u[q] == '%' && q + 2 < un && hexv(u[q + 1]) >= 0 && hexv(u[q + 2]) >= 0) {
                        path[k++] = (char)(hexv(u[q + 1]) * 16 + hexv(u[q + 2]));
                        q += 2;
                    } else path[k++] = u[q];
                }
                phpn_arr_push(list.a, phpn_str(path, k));
                free(path);
            }
        }
        i = j + 1;
    }
    return list;
}

static Value pointer_ev(const char *type, int x, int y);

/* XDND client messages; returns an event or PHPN_NULL */
static Value dnd_message(XClientMessageEvent *m) {
    if (m->message_type == a_xdnd_enter) {
        dnd_source = (Window)m->data.l[0];
        dnd_has_uris = false;
        if (m->data.l[1] & 1) { /* more than 3 types: in the XdndTypeList property */
            Atom type;
            int fmt;
            unsigned long items, after;
            unsigned char *data = NULL;
            if (XGetWindowProperty(dpy, dnd_source, XInternAtom(dpy, "XdndTypeList", False), 0, 1024, False, XA_ATOM,
                                   &type, &fmt, &items, &after, &data) == Success && data) {
                for (unsigned long i = 0; i < items; i++) if (((Atom *)data)[i] == a_uri_list) dnd_has_uris = true;
                XFree(data);
            }
        } else {
            for (int i = 2; i <= 4; i++) if ((Atom)m->data.l[i] == a_uri_list) dnd_has_uris = true;
        }
        return PHPN_NULL;
    }
    if (m->message_type == a_xdnd_position) {
        int rx = (int)((m->data.l[2] >> 16) & 0xFFFF), ry = (int)(m->data.l[2] & 0xFFFF);
        Window child;
        XTranslateCoordinates(dpy, DefaultRootWindow(dpy), win, rx, ry, &dnd_x, &dnd_y, &child);
        dnd_source = (Window)m->data.l[0];
        /* accept (bit 0) and ask for positions everywhere (empty rectangle), copy action */
        dnd_send(dnd_source, a_xdnd_status, dnd_has_uris ? 1 : 0, 0, 0, dnd_has_uris ? (long)a_xdnd_copy : None);
        return dnd_has_uris ? pointer_ev("dragover", dnd_x, dnd_y) : PHPN_NULL;
    }
    if (m->message_type == a_xdnd_leave) {
        dnd_source = None;
        return ev("dragleave");
    }
    if (m->message_type == a_xdnd_drop) {
        dnd_source = (Window)m->data.l[0];
        if (!dnd_has_uris) { dnd_send(dnd_source, a_xdnd_finished, 0, None, 0, 0); return ev("dragleave"); }
        XConvertSelection(dpy, a_xdnd_selection, a_uri_list, a_xdnd_prop, win, (Time)m->data.l[2]);
        XFlush(dpy);
        return PHPN_NULL; /* the "drop" event follows with the SelectionNotify */
    }
    return PHPN_NULL;
}

/* the dropped data arrived */
static Value dnd_data(XSelectionEvent *se) {
    Value r = PHPN_NULL;
    if (se->property != None) {
        Atom type;
        int fmt;
        unsigned long items, after;
        unsigned char *data = NULL;
        if (XGetWindowProperty(dpy, win, a_xdnd_prop, 0, 1 << 24, True, AnyPropertyType, &type, &fmt, &items, &after, &data) == Success && data) {
            r = pointer_ev("drop", dnd_x, dnd_y);
            evset(r, "paths", uri_paths((const char *)data, items));
            XFree(data);
        }
    }
    if (dnd_source != None) dnd_send(dnd_source, a_xdnd_finished, r.t != T_NULL ? 1 : 0, r.t != T_NULL ? (long)a_xdnd_copy : None, 0, 0);
    dnd_source = None;
    return r.t != T_NULL ? r : ev("dragleave");
}

PHPN_BUILTIN(__ui_open) {
    (void)self_; (void)argc;
    Value title = S(argv[0]);
    W = (int)phpn_to_int(argv[1]);
    H = (int)phpn_to_int(argv[2]);
    dpy = XOpenDisplay(NULL);
    if (!dpy) phpn_throwf(&cls_Error, "UI: failed to open X11 display (is DISPLAY set?)");
    int scr = DefaultScreen(dpy);
    S = ui_scale = screen_scale();
    ui_image_cache_free = (void (*)(void *))cairo_surface_destroy;
    PW = (int)lround(W * S);
    PH = (int)lround(H * S);
    win = XCreateSimpleWindow(dpy, RootWindow(dpy, scr), 0, 0, (unsigned)PW, (unsigned)PH, 0, 0, 0xFFFFFF);
    char *t = phpn_alloc_atomic(title.len + 1);
    memcpy(t, title.s->data, title.len);
    t[title.len] = 0;
    /* the smallest window: up to 320x240 logical pixels (less if the app asked for a smaller one) */
    XSizeHints *sh = XAllocSizeHints();
    sh->flags = PMinSize;
    sh->min_width = (int)lround((W < 320 ? W : 320) * S);
    sh->min_height = (int)lround((H < 240 ? H : 240) * S);
    XClassHint ch = {t, "phpn"};
    Xutf8SetWMProperties(dpy, win, t, t, NULL, 0, sh, NULL, &ch);
    XFree(sh);
    XSelectInput(dpy, win, ExposureMask | KeyPressMask | ButtonPressMask | ButtonReleaseMask | PointerMotionMask |
                               LeaveWindowMask | StructureNotifyMask | FocusChangeMask);
    wm_delete = XInternAtom(dpy, "WM_DELETE_WINDOW", False);
    XSetWMProtocols(dpy, win, &wm_delete, 1);
    a_clipboard = XInternAtom(dpy, "CLIPBOARD", False);
    a_utf8 = XInternAtom(dpy, "UTF8_STRING", False);
    a_targets = XInternAtom(dpy, "TARGETS", False);
    a_prop = XInternAtom(dpy, "PHPN_CLIPBOARD", False);
    a_incr = XInternAtom(dpy, "INCR", False);
    a_state = XInternAtom(dpy, "_NET_WM_STATE", False);
    a_fullscreen = XInternAtom(dpy, "_NET_WM_STATE_FULLSCREEN", False);
    cursors[0] = XCreateFontCursor(dpy, XC_left_ptr);
    cursors[1] = XCreateFontCursor(dpy, XC_xterm);
    cursors[2] = XCreateFontCursor(dpy, XC_hand2);
    XDefineCursor(dpy, win, cursors[0]);
    ui_clipboard_set_hook = clip_set;
    ui_clipboard_get_hook = clip_get;
    ui_cursor_hook = set_cursor;
    open_im();
    dnd_init();
    XMapWindow(dpy, win);
    xsurf = cairo_xlib_surface_create(dpy, win, DefaultVisual(dpy, scr), PW, PH);
    ensure_backbuffer();
    const char *f = getenv("PHPN_UI_FONT");
    if (f) font_regular = f;
    XFlush(dpy);
    scripted = ui_script_start(&(UiScriptHost){.virtual_clock = false, .resize = script_resize, .shot = script_shot});
    return phpn_bool(true);
}

PHPN_BUILTIN(__ui_opacity) {
    (void)self_; (void)argc;
    double o = phpn_to_float(argv[0]);
    g_opacity = o < 0 ? 0 : o > 1 ? 1 : o;
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_clear) { (void)self_; (void)argc; ensure_backbuffer(); set_color(ui_color(argv[0])); cairo_paint(cr); return PHPN_NULL; }

static void rounded(double x, double y, double w, double h, double r) {
    if (r <= 0) { cairo_rectangle(cr, x, y, w, h); return; }
    if (r > w / 2) r = w / 2;
    if (r > h / 2) r = h / 2;
    cairo_new_sub_path(cr);
    cairo_arc(cr, x + w - r, y + r, r, -M_PI / 2, 0);
    cairo_arc(cr, x + w - r, y + h - r, r, 0, M_PI / 2);
    cairo_arc(cr, x + r, y + h - r, r, M_PI / 2, M_PI);
    cairo_arc(cr, x + r, y + r, r, M_PI, 3 * M_PI / 2);
    cairo_close_path(cr);
}

/* __ui_rect(x, y, w, h, color, radius = 0, border_color = -1, border_width = 1) */
PHPN_BUILTIN(__ui_rect) {
    (void)self_;
    double x = phpn_to_float(argv[0]), y = phpn_to_float(argv[1]), w = phpn_to_float(argv[2]), h = phpn_to_float(argv[3]);
    double r = argc > 5 ? phpn_to_float(argv[5]) : 0;
    int64_t fill = ui_color(argv[4]);
    rounded(x, y, w, h, r);
    if (fill >= 0) {
        set_color(fill);
        if (argc > 6 && ui_color(argv[6]) >= 0) cairo_fill_preserve(cr); else cairo_fill(cr);
    }
    if (argc > 6 && ui_color(argv[6]) >= 0) {
        if (fill < 0) { /* border only */ }
        set_color(ui_color(argv[6]));
        cairo_set_line_width(cr, argc > 7 ? phpn_to_float(argv[7]) : 1.0);
        cairo_stroke(cr);
    }
    cairo_new_path(cr);
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_line) {
    (void)self_;
    cairo_move_to(cr, phpn_to_float(argv[0]), phpn_to_float(argv[1]));
    cairo_line_to(cr, phpn_to_float(argv[2]), phpn_to_float(argv[3]));
    set_color(ui_color(argv[4]));
    cairo_set_line_width(cr, argc > 5 ? phpn_to_float(argv[5]) : 1.0);
    cairo_set_line_cap(cr, CAIRO_LINE_CAP_ROUND);
    cairo_set_line_join(cr, CAIRO_LINE_JOIN_ROUND);
    cairo_stroke(cr);
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_circle) {
    (void)self_; (void)argc;
    cairo_arc(cr, phpn_to_float(argv[0]), phpn_to_float(argv[1]), phpn_to_float(argv[2]), 0, 2 * M_PI);
    set_color(ui_color(argv[3]));
    cairo_fill(cr);
    return PHPN_NULL;
}

static void font(double size, bool bold) {
    cairo_select_font_face(cr, font_regular, CAIRO_FONT_SLANT_NORMAL, bold ? CAIRO_FONT_WEIGHT_BOLD : CAIRO_FONT_WEIGHT_NORMAL);
    cairo_set_font_size(cr, size);
}

static char *cs(Value v) {
    v = S(v);
    char *p = phpn_alloc_atomic(v.len + 1);
    memcpy(p, v.s->data, v.len);
    p[v.len] = 0;
    return p;
}

/* __ui_text(x, y, text, size, color, bold = false) — y: top edge of the text */
PHPN_BUILTIN(__ui_text) {
    (void)self_;
    double size = phpn_to_float(argv[3]);
    font(size, argc > 5 && phpn_truthy(argv[5]));
    cairo_font_extents_t fe;
    cairo_font_extents(cr, &fe);
    set_color(ui_color(argv[4]));
    cairo_move_to(cr, phpn_to_float(argv[0]), phpn_to_float(argv[1]) + fe.ascent);
    cairo_show_text(cr, cs(argv[2]));
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_text_width) {
    (void)self_;
    ensure_backbuffer();
    font(phpn_to_float(argv[1]), argc > 2 && phpn_truthy(argv[2]));
    cairo_text_extents_t te;
    cairo_text_extents(cr, cs(argv[0]), &te);
    return phpn_float(te.x_advance);
}

PHPN_BUILTIN(__ui_present) {
    (void)self_; (void)argc; (void)argv;
    cairo_surface_flush(back);
    cairo_t *c = cairo_create(xsurf);
    cairo_set_source_surface(c, back, 0, 0);
    cairo_paint(c);
    cairo_destroy(c);
    cairo_surface_flush(xsurf);
    XFlush(dpy);
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_save_png) {
    (void)self_; (void)argc;
    cairo_surface_flush(back);
    return phpn_bool(cairo_surface_write_to_png(back, cs(argv[0])) == CAIRO_STATUS_SUCCESS);
}

PHPN_BUILTIN(__ui_size) {
    (void)self_; (void)argc; (void)argv;
    ensure_backbuffer();
    Value r = phpn_arr(2);
    phpn_arr_push(r.a, phpn_int(W));
    phpn_arr_push(r.a, phpn_int(H));
    return r;
}

static Value ev(const char *type) {
    Value r = phpn_arr(8);
    phpn_arr_set(r.a, phpn_str_cstr("type"), phpn_str_cstr(type));
    return r;
}
static void evset(Value e, const char *k, Value v) { phpn_arr_set(e.a, phpn_str_cstr(k), v); }

static const char *key_name(KeySym ks) {
    switch (ks) {
    case XK_BackSpace: return "Backspace";
    case XK_Return: case XK_KP_Enter: return "Enter";
    case XK_Tab: case XK_ISO_Left_Tab: return "Tab";
    case XK_Page_Up: return "PageUp";
    case XK_Page_Down: return "PageDown";
    case XK_Escape: return "Escape";
    case XK_Left: return "Left";
    case XK_Right: return "Right";
    case XK_Up: return "Up";
    case XK_Down: return "Down";
    case XK_Delete: return "Delete";
    case XK_Home: return "Home";
    case XK_End: return "End";
    default: return NULL;
    }
}

/* __ui_poll(timeout_ms) — the next event (array) or null */
static Value pointer_ev(const char *type, int x, int y) {
    Value r = ev(type);
    evset(r, "x", phpn_float(x / S));
    evset(r, "y", phpn_float(y / S));
    return r;
}

PHPN_BUILTIN(__ui_poll) {
    (void)self_; (void)argc;
    int64_t timeout = phpn_to_int(argv[0]);
    if (evq_n) return evq_pop();
    Value pe = ui_pview_next_event(); /* platform views (none are native on X11, but scripts emit their events) */
    if (pe.t != T_NULL) return pe;
    if (scripted && !XPending(dpy)) {
        /* scripted input between the real events: the next step, or how long until it is due */
        int wait = 0;
        Value se = ui_script_poll((int)timeout, &wait);
        if (se.t != T_NULL) return se;
        if (ui_script_active()) timeout = timeout < 0 || wait < timeout ? wait : timeout;
        else scripted = false;
    }
    if (!XPending(dpy)) {
        int fd = ConnectionNumber(dpy);
        fd_set fds;
        FD_ZERO(&fds);
        FD_SET(fd, &fds);
        struct timeval tv = {timeout / 1000, (timeout % 1000) * 1000};
        if (select(fd + 1, &fds, NULL, NULL, timeout >= 0 ? &tv : NULL) <= 0) return PHPN_NULL;
        if (!XPending(dpy)) return PHPN_NULL;
    }
    XEvent e;
    XNextEvent(dpy, &e);
    if (XFilterEvent(&e, None)) return evq_pop(); /* the input method took it (preedit callbacks may have queued) */
    switch (e.type) {
    case Expose: return e.xexpose.count == 0 ? ev("expose") : PHPN_NULL;
    case ConfigureNotify:
        if (e.xconfigure.width != PW || e.xconfigure.height != PH) {
            PW = e.xconfigure.width;
            PH = e.xconfigure.height;
            W = (int)lround(PW / S);
            H = (int)lround(PH / S);
            ensure_backbuffer();
            Value r = ev("resize");
            evset(r, "w", phpn_int(W));
            evset(r, "h", phpn_int(H));
            return r;
        }
        return PHPN_NULL;
    case ClientMessage:
        if (e.xclient.message_type != a_xdnd_enter && e.xclient.message_type != a_xdnd_position &&
            e.xclient.message_type != a_xdnd_leave && e.xclient.message_type != a_xdnd_drop) {
            if ((Atom)e.xclient.data.l[0] == wm_delete) return ev("close");
            return PHPN_NULL;
        }
        return dnd_message(&e.xclient);
    case SelectionNotify:
        if (e.xselection.selection == a_xdnd_selection) return dnd_data(&e.xselection);
        return PHPN_NULL;
    case FocusIn:
        if (xic && ime_h > 0) XSetICFocus(xic);
        return PHPN_NULL;
    case FocusOut:
        if (xic) XUnsetICFocus(xic);
        return PHPN_NULL;
    case SelectionRequest: clip_answer(&e.xselectionrequest); return PHPN_NULL;
    case SelectionClear: return PHPN_NULL; /* another app owns the clipboard now */
    case LeaveNotify:
        /* the pointer left the window: no hover (not while a button is held — a drag goes on) */
        if (e.xcrossing.state & (Button1Mask | Button2Mask | Button3Mask)) return PHPN_NULL;
        return pointer_ev("move", -10000, -10000);
    case MotionNotify: return pointer_ev("move", e.xmotion.x, e.xmotion.y);
    case ButtonPress:
    case ButtonRelease: {
        unsigned b = e.xbutton.button;
        if (b >= 4 && b <= 7) { /* wheel: 4/5 up/down, 6/7 left/right (one notch each) */
            if (e.type == ButtonRelease) return PHPN_NULL;
            Value r = pointer_ev("scroll", e.xbutton.x, e.xbutton.y);
            evset(r, "dy", phpn_int(b == 4 ? -1 : b == 5 ? 1 : 0));
            evset(r, "dx", phpn_int(b == 6 ? -1 : b == 7 ? 1 : 0));
            return r;
        }
        Value r = pointer_ev(e.type == ButtonPress ? "down" : "up", e.xbutton.x, e.xbutton.y);
        evset(r, "button", phpn_int(b));
        evset(r, "shift", phpn_bool(e.xbutton.state & ShiftMask));
        return r;
    }
    case KeyPress: {
        char buf[64];
        KeySym ks = 0;
        Status st = 0;
        int n = xic ? Xutf8LookupString(xic, &e.xkey, buf, sizeof buf - 1, &ks, &st) : XLookupString(&e.xkey, buf, sizeof buf - 1, &ks, NULL);
        if (xic && st == XBufferOverflow) n = 0;
        if (xic && st == XLookupChars) ks = NoSymbol; /* committed text from the input method */
        if (ks == XK_F11) { toggle_fullscreen(); return PHPN_NULL; }
        bool ctrl = e.xkey.state & ControlMask, alt = e.xkey.state & Mod1Mask;
        const char *kn = key_name(ks);
        char letter[2] = {0, 0};
        if (!kn && ctrl && ks >= XK_a && ks <= XK_z) letter[0] = (char)('a' + (ks - XK_a)); /* shortcuts: key "c" */
        else if (!kn && ctrl && ks >= XK_A && ks <= XK_Z) letter[0] = (char)('a' + (ks - XK_A));
        if (letter[0]) kn = letter;
        Value r = ev("key");
        evset(r, "key", kn ? phpn_str_cstr(kn) : PHPN_NULL);
        evset(r, "ctrl", phpn_bool(ctrl));
        evset(r, "shift", phpn_bool(e.xkey.state & ShiftMask));
        evset(r, "alt", phpn_bool(alt));
        if (!kn && n > 0 && (unsigned char)buf[0] >= 32 && buf[0] != 127) evset(r, "text", phpn_str(buf, (size_t)n));
        else if (!kn) return PHPN_NULL; /* modifiers alone, function keys */
        return r;
    }
    }
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_close) {
    (void)self_; (void)argc; (void)argv;
    const char *shot = getenv("PHPN_UI_SHOT");
    if (shot) script_shot(shot);
    ui_script_stop();
    ui_pview_close_all();
    ui_clipboard_set_hook = NULL;
    ui_clipboard_get_hook = NULL;
    ui_cursor_hook = NULL;
    ui_ime_hook = NULL;
    if (xic) { XDestroyIC(xic); xic = NULL; }
    if (xim) { XCloseIM(xim); xim = NULL; }
    if (dpy) { XDestroyWindow(dpy, win); XCloseDisplay(dpy); dpy = NULL; }
    return PHPN_NULL;
}

/* the on-screen keyboard exists only on mobile platforms */
PHPN_BUILTIN(__ui_keyboard) { (void)self_; (void)argc; (void)argv; return PHPN_NULL; }

/* ---------- clipping and images (UI 2.0) ---------- */

PHPN_BUILTIN(__ui_clip) {
    (void)self_; (void)argc;
    ensure_backbuffer();
    ui_pview_clip_push(phpn_to_float(argv[0]), phpn_to_float(argv[1]), phpn_to_float(argv[2]), phpn_to_float(argv[3]));
    cairo_save(cr);
    cairo_rectangle(cr, phpn_to_float(argv[0]), phpn_to_float(argv[1]), phpn_to_float(argv[2]), phpn_to_float(argv[3]));
    cairo_clip(cr);
    return PHPN_NULL;
}

PHPN_BUILTIN(__ui_unclip) {
    (void)self_; (void)argc; (void)argv;
    ui_pview_clip_pop();
    cairo_restore(cr);
    return PHPN_NULL;
}

/* __ui_image(id, x, y, w, h, radius=0, alpha=1) */
PHPN_BUILTIN(__ui_image) {
    (void)self_;
    ensure_backbuffer();
    UiImage *im = ui_image_get(phpn_to_int(argv[0]));
    if (!im) return phpn_bool(false);
    if (!im->cache) { /* RGBA -> cairo ARGB32 (premultiplied) */
        cairo_surface_t *s = cairo_image_surface_create(CAIRO_FORMAT_ARGB32, im->w, im->h);
        unsigned char *d = cairo_image_surface_get_data(s);
        int stride = cairo_image_surface_get_stride(s);
        cairo_surface_flush(s);
        for (int y = 0; y < im->h; y++) {
            uint32_t *row = (uint32_t *)(d + (size_t)y * stride);
            for (int x = 0; x < im->w; x++) {
                const unsigned char *p = im->rgba + ((size_t)y * im->w + x) * 4;
                uint32_t a = p[3];
                row[x] = (a << 24) | ((p[0] * a / 255) << 16) | ((p[1] * a / 255) << 8) | (p[2] * a / 255);
            }
        }
        cairo_surface_mark_dirty(s);
        im->cache = s;
    }
    double x = phpn_to_float(argv[1]), y = phpn_to_float(argv[2]), w = phpn_to_float(argv[3]), h = phpn_to_float(argv[4]);
    double r = argc > 5 ? phpn_to_float(argv[5]) : 0, alpha = argc > 6 ? phpn_to_float(argv[6]) : 1.0;
    if (w <= 0 || h <= 0) return phpn_bool(true);
    cairo_save(cr);
    if (r > 0) rounded(x, y, w, h, r); else cairo_rectangle(cr, x, y, w, h);
    cairo_clip(cr);
    if (argc > 7 && phpn_truthy(argv[7])) { /* cover */
        double k = fmax(w / im->w, h / im->h);
        cairo_translate(cr, x + w / 2, y + h / 2);
        cairo_scale(cr, k, k);
        cairo_set_source_surface(cr, (cairo_surface_t *)im->cache, -im->w / 2.0, -im->h / 2.0);
    } else {
        cairo_translate(cr, x, y);
        cairo_scale(cr, w / im->w, h / im->h);
        cairo_set_source_surface(cr, (cairo_surface_t *)im->cache, 0, 0);
    }
    cairo_pattern_set_filter(cairo_get_source(cr), CAIRO_FILTER_GOOD);
    cairo_paint_with_alpha(cr, alpha * g_opacity);
    cairo_restore(cr);
    return phpn_bool(true);
}
