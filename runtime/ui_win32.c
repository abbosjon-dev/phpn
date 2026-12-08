/* phpn UI: Windows platform layer — Win32 window + software renderer (ui_soft.c).
 * The frame is drawn into an ARGB32 buffer and copied to the window with StretchDIBits at 1:1 (GDI, no extra
 * libraries); a frame copies only its damaged rectangles (ui_damage), WM_PAINT the whole buffer.
 * Events: mouse, wheel (vertical, horizontal, precision touchpads: smooth), keyboard (WM_CHAR -> UTF-8; Ctrl+letter
 * shortcuts as key "c" with ctrl), resize, close.
 * High DPI: per-monitor aware — the monitor's density (96 dpi = 1.0) is ui_scale, and it follows the window to
 * another monitor (WM_DPICHANGED); overridden by PHPN_UI_SCALE.
 * Desktop: live relayout while the window edge is dragged (the sizing loop is modal: __ui_live), minimum size,
 * F11 fullscreen, clipboard (CF_UNICODETEXT), cursors (arrow, I-beam, hand), scripted input (PHPN_UI_SCRIPT),
 * right / middle buttons (button 3 / 2: context menus), files dropped from Explorer (WM_DROPFILES -> "drop"), input
 * methods (WM_IME_COMPOSITION -> "compose" events drawn by the app; the candidate window at the reported caret).
 * Platform views (ui_pview.c): {webview} is a Microsoft Edge WebView2 when WebView2Loader.dll and the WebView2 Runtime
 * are there (ui_webview2.c, loaded at run time); otherwise, and for videos, the app draws its fallback, whose
 * "Open in browser" goes through ShellExecuteW. The web views are child windows: the window clips its children
 * (WS_CLIPCHILDREN), so the blits never paint over them; a click on the app's own surface takes the keyboard focus
 * back from a web view. */
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>
#include <windowsx.h>
#include <imm.h>
#include <shellapi.h>

#include "ui_platform.h"
#include "ui_image.h"
#include "ui_script.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>

/* No PHP values are created inside WndProc — a plain C queue, converted to Values in ui_plat_poll */
#ifndef WM_DPICHANGED
#define WM_DPICHANGED 0x02E0
#endif
#ifndef WM_MOUSEHWHEEL
#define WM_MOUSEHWHEEL 0x020E
#endif

typedef struct {
    char type[12];
    double x, y, dx, dy;
    const char *key;
    char text[8];
    bool ctrl, shift, alt, smooth;
    int button;  /* pointer: 1 left, 2 middle, 3 right; compose: the caret */
    char *big;   /* malloc'd: compose / commit text, dropped paths ('\n'-separated) */
} WinEv;

#define QMAX 256
static WinEv queue[QMAX];
static int q_head = 0, q_len = 0;
static HWND hwnd = NULL;
static bool closed = false;
static bool scripted = false;
static bool fixed_scale = false; /* PHPN_UI_SCALE: ignore monitor density changes */
static bool sizing = false;      /* inside the modal sizing loop (an edge is being dragged) */
static bool tracking = false;    /* WM_MOUSELEAVE requested */
static HCURSOR cursor = NULL;
static int min_w = 320, min_h = 240; /* logical */
static bool fullscreen = false;
static WINDOWPLACEMENT placement = {sizeof(WINDOWPLACEMENT)};
static DWORD style = WS_OVERLAPPEDWINDOW | WS_CLIPCHILDREN;
static UINT(WINAPI *dpi_for_window)(HWND) = NULL;

static void push(WinEv e) {
    if (q_len == QMAX) { free(queue[q_head].big); q_head = (q_head + 1) % QMAX; q_len--; } /* drop the oldest */
    queue[(q_head + q_len) % QMAX] = e;
    q_len++;
}

static void push_simple(const char *type) {
    WinEv e = {0};
    strncpy(e.type, type, sizeof e.type - 1);
    push(e);
}

static bool down(int vk) { return (GetKeyState(vk) & 0x8000) != 0; }

static void push_pointer(const char *type, double x, double y) {
    /* coalesce consecutive "move" events (so the queue doesn't overflow during slow frames) */
    if (!strcmp(type, "move") && q_len > 0) {
        WinEv *last = &queue[(q_head + q_len - 1) % QMAX];
        if (!strcmp(last->type, "move")) { last->x = x; last->y = y; return; }
    }
    WinEv e = {0};
    strncpy(e.type, type, sizeof e.type - 1);
    e.x = x;
    e.y = y;
    e.shift = down(VK_SHIFT);
    push(e);
}

static void push_button(const char *type, double x, double y, int button) {
    push_pointer(type, x, y);
    queue[(q_head + q_len - 1) % QMAX].button = button;
}

/* UTF-16 -> malloc'd UTF-8 */
static char *narrow(const wchar_t *w, int n) {
    int k = WideCharToMultiByte(CP_UTF8, 0, w, n, NULL, 0, NULL, NULL);
    char *s = malloc((size_t)(k > 0 ? k : 0) + 1);
    if (k > 0) WideCharToMultiByte(CP_UTF8, 0, w, n, s, k, NULL, NULL);
    s[k > 0 ? k : 0] = 0;
    return s;
}

/* input method: the composition string (preedit) and its caret; "" — the composition ended */
static void push_compose(char *text, int caret) {
    WinEv e = {0};
    strcpy(e.type, "compose");
    e.big = text;
    e.button = caret;
    push(e);
}

static void push_key(const char *name, const char *text) {
    WinEv e = {0};
    strcpy(e.type, "key");
    e.key = name;
    if (text) strncpy(e.text, text, sizeof e.text - 1);
    e.ctrl = down(VK_CONTROL);
    e.shift = down(VK_SHIFT);
    e.alt = down(VK_MENU);
    push(e);
}

static const char *const letters[26] = {"a", "b", "c", "d", "e", "f", "g", "h", "i", "j", "k", "l", "m",
                                        "n", "o", "p", "q", "r", "s", "t", "u", "v", "w", "x", "y", "z"};

/* window size for a client area of the logical size w x h at the current scale */
static void window_size(int w, int h, int *ww, int *wh) {
    RECT r = {0, 0, (LONG)(w * ui_scale + 0.5), (LONG)(h * ui_scale + 0.5)};
    AdjustWindowRect(&r, style, FALSE);
    *ww = r.right - r.left;
    *wh = r.bottom - r.top;
}

/* F11: borderless fullscreen on the window's monitor, and back */
static void toggle_fullscreen(HWND h) {
    if (!fullscreen) {
        MONITORINFO mi = {sizeof mi};
        if (!GetWindowPlacement(h, &placement) || !GetMonitorInfoW(MonitorFromWindow(h, MONITOR_DEFAULTTOPRIMARY), &mi)) return;
        SetWindowLongW(h, GWL_STYLE, (LONG)((style & ~WS_OVERLAPPEDWINDOW) | WS_POPUP | WS_VISIBLE));
        SetWindowPos(h, HWND_TOP, mi.rcMonitor.left, mi.rcMonitor.top, mi.rcMonitor.right - mi.rcMonitor.left,
                     mi.rcMonitor.bottom - mi.rcMonitor.top, SWP_NOOWNERZORDER | SWP_FRAMECHANGED);
    } else {
        SetWindowLongW(h, GWL_STYLE, (LONG)(style | WS_VISIBLE));
        SetWindowPlacement(h, &placement);
        SetWindowPos(h, NULL, 0, 0, 0, 0, SWP_NOMOVE | SWP_NOSIZE | SWP_NOZORDER | SWP_NOOWNERZORDER | SWP_FRAMECHANGED);
    }
    fullscreen = !fullscreen;
}

/* ---------- clipboard (CF_UNICODETEXT) ---------- */
static void clip_set(const char *s, size_t n) {
    if (!OpenClipboard(hwnd)) return;
    EmptyClipboard();
    int wn = MultiByteToWideChar(CP_UTF8, 0, s, (int)n, NULL, 0);
    HGLOBAL g = GlobalAlloc(GMEM_MOVEABLE, sizeof(wchar_t) * (size_t)(wn + 1));
    if (g) {
        wchar_t *w = GlobalLock(g);
        if (wn > 0) MultiByteToWideChar(CP_UTF8, 0, s, (int)n, w, wn);
        w[wn > 0 ? wn : 0] = 0;
        GlobalUnlock(g);
        if (!SetClipboardData(CF_UNICODETEXT, g)) GlobalFree(g);
    }
    CloseClipboard();
}

static char *clip_get(size_t *n) {
    if (!OpenClipboard(hwnd)) return NULL;
    char *r = NULL;
    HANDLE g = GetClipboardData(CF_UNICODETEXT);
    const wchar_t *w = g ? GlobalLock(g) : NULL;
    if (w) {
        int len = WideCharToMultiByte(CP_UTF8, 0, w, -1, NULL, 0, NULL, NULL);
        if (len > 0) {
            r = malloc((size_t)len);
            WideCharToMultiByte(CP_UTF8, 0, w, -1, r, len, NULL, NULL);
            *n = (size_t)len - 1;
            /* Windows line ends: \r\n -> \n */
            size_t j = 0;
            for (size_t i = 0; i < *n; i++)
                if (!(r[i] == '\r' && i + 1 < *n && r[i + 1] == '\n')) r[j++] = r[i];
            *n = j;
        }
        GlobalUnlock(g);
    }
    CloseClipboard();
    return r;
}

static void set_cursor(const char *name) {
    LPCWSTR id = !strcmp(name, "text") ? (LPCWSTR)IDC_IBEAM : !strcmp(name, "pointer") ? (LPCWSTR)IDC_HAND : (LPCWSTR)IDC_ARROW;
    cursor = LoadCursorW(NULL, id);
    POINT p;
    RECT r;
    if (hwnd && GetCursorPos(&p) && ScreenToClient(hwnd, &p) && GetClientRect(hwnd, &r) && PtInRect(&r, p)) SetCursor(cursor);
}

static const char *vk_name(WPARAM vk) {
    switch (vk) {
    case VK_BACK: return "Backspace";
    case VK_RETURN: return "Enter";
    case VK_TAB: return "Tab";
    case VK_ESCAPE: return "Escape";
    case VK_LEFT: return "Left";
    case VK_RIGHT: return "Right";
    case VK_UP: return "Up";
    case VK_DOWN: return "Down";
    case VK_DELETE: return "Delete";
    case VK_HOME: return "Home";
    case VK_END: return "End";
    case VK_PRIOR: return "PageUp";
    case VK_NEXT: return "PageDown";
    }
    return NULL;
}

/* copies the rectangle x0 y0 x1 y1 (physical pixels, end exclusive) of ui_px to the same place in the window */
static void blit_rect(HDC dc, int x0, int y0, int x1, int y1) {
    if (!ui_px) return;
    if (x0 < 0) x0 = 0;
    if (y0 < 0) y0 = 0;
    if (x1 > ui_pw) x1 = ui_pw;
    if (y1 > ui_ph) y1 = ui_ph;
    if (x1 <= x0 || y1 <= y0) return;
    /* the DIB is just the rows y0..y1 (stride ui_pw), so the source rectangle spans its whole height: where a
     * top-down DIB's source y is measured from (top or bottom: GDI and wine disagree) does not matter */
    BITMAPINFO bi = {0};
    bi.bmiHeader.biSize = sizeof bi.bmiHeader;
    bi.bmiHeader.biWidth = ui_pw;
    bi.bmiHeader.biHeight = -(y1 - y0); /* top-down */
    bi.bmiHeader.biPlanes = 1;
    bi.bmiHeader.biBitCount = 32; /* 0xAARRGGBB is B,G,R,A in memory — exactly what DIB expects */
    bi.bmiHeader.biCompression = BI_RGB;
    StretchDIBits(dc, x0, y0, x1 - x0, y1 - y0, x0, 0, x1 - x0, y1 - y0, ui_px + (size_t)y0 * (size_t)ui_pw, &bi,
                  DIB_RGB_COLORS, SRCCOPY);
}

static void blit(HDC dc) { blit_rect(dc, 0, 0, ui_pw, ui_ph); }

static uint32_t hi_surrogate = 0;

void ui_webview2_install(HWND window); /* ui_webview2.c */

static LRESULT CALLBACK wndproc(HWND h, UINT msg, WPARAM wp, LPARAM lp) {
    switch (msg) {
    case WM_CLOSE: push_simple("close"); return 0;
    case WM_PAINT: {
        PAINTSTRUCT ps;
        HDC dc = BeginPaint(h, &ps);
        blit(dc);
        EndPaint(h, &ps);
        return 0;
    }
    case WM_ERASEBKGND: return 1; /* no flicker */
    case WM_ENTERSIZEMOVE: sizing = true; return 0;
    case WM_EXITSIZEMOVE: sizing = false; return 0;
    case WM_GETMINMAXINFO: {
        MINMAXINFO *mm = (MINMAXINFO *)lp;
        int ww, wh;
        window_size(min_w, min_h, &ww, &wh);
        mm->ptMinTrackSize.x = ww;
        mm->ptMinTrackSize.y = wh;
        return 0;
    }
    case WM_DPICHANGED: {
        /* moved to a monitor with another density: new scale, the suggested window rectangle */
        if (!fixed_scale) ui_scale = HIWORD(wp) / 96.0;
        RECT *r = (RECT *)lp;
        SetWindowPos(h, NULL, r->left, r->top, r->right - r->left, r->bottom - r->top, SWP_NOZORDER | SWP_NOACTIVATE);
        RECT c;
        GetClientRect(h, &c);
        if (c.right > 0 && c.bottom > 0) {
            ui_resize(c.right, c.bottom);
            push_simple("resize");
        }
        return 0;
    }
    case WM_SETCURSOR:
        if (LOWORD(lp) == HTCLIENT && cursor) { SetCursor(cursor); return TRUE; }
        break;
    case WM_SIZE: {
        int w = LOWORD(lp), hh = HIWORD(lp);
        if (wp == SIZE_MINIMIZED || w <= 0 || hh <= 0) return 0;
        if (w != ui_pw || hh != ui_ph) {
            ui_resize(w, hh);
            push_simple("resize");
            if (sizing) {
                /* the sizing loop does not return to the app's event loop: relayout and repaint now */
                int lw, lh;
                ui_logical_size(&lw, &lh);
                Value e = ui_event("resize");
                ui_event_set(e, "w", phpn_int(lw));
                ui_event_set(e, "h", phpn_int(lh));
                ui_live_event(e);
            }
        }
        return 0;
    }
    case WM_MOUSEMOVE:
        if (!tracking) {
            TRACKMOUSEEVENT t = {sizeof t, TME_LEAVE, h, 0};
            tracking = TrackMouseEvent(&t);
        }
        push_pointer("move", GET_X_LPARAM(lp), GET_Y_LPARAM(lp));
        return 0;
    case WM_LBUTTONDOWN:
        if (GetFocus() != h) SetFocus(h); /* from a web view (a child window) back to the app */
        SetCapture(h);
        push_pointer("down", GET_X_LPARAM(lp), GET_Y_LPARAM(lp)); return 0;
    case WM_LBUTTONUP: ReleaseCapture(); push_pointer("up", GET_X_LPARAM(lp), GET_Y_LPARAM(lp)); return 0;
    case WM_RBUTTONDOWN: push_button("down", GET_X_LPARAM(lp), GET_Y_LPARAM(lp), 3); return 0;
    case WM_RBUTTONUP: push_button("up", GET_X_LPARAM(lp), GET_Y_LPARAM(lp), 3); return 0;
    case WM_MBUTTONDOWN: push_button("down", GET_X_LPARAM(lp), GET_Y_LPARAM(lp), 2); return 0;
    case WM_MBUTTONUP: push_button("up", GET_X_LPARAM(lp), GET_Y_LPARAM(lp), 2); return 0;
    case WM_DROPFILES: { /* files dropped from Explorer */
        HDROP d = (HDROP)wp;
        POINT p = {0, 0};
        DragQueryPoint(d, &p);
        UINT n = DragQueryFileW(d, 0xFFFFFFFF, NULL, 0);
        size_t cap = 1, len = 0;
        char *all = calloc(1, 1);
        for (UINT i = 0; i < n; i++) {
            UINT k = DragQueryFileW(d, i, NULL, 0);
            wchar_t *w = malloc(sizeof(wchar_t) * (k + 1));
            DragQueryFileW(d, i, w, k + 1);
            char *u = narrow(w, (int)k);
            free(w);
            size_t ul = strlen(u);
            cap = len + ul + 2;
            all = realloc(all, cap);
            if (len) all[len++] = '\n';
            memcpy(all + len, u, ul + 1);
            len += ul;
            free(u);
        }
        DragFinish(d);
        WinEv e = {0};
        strcpy(e.type, "drop");
        e.x = p.x;
        e.y = p.y;
        e.big = all;
        push(e);
        return 0;
    }
    case WM_IME_STARTCOMPOSITION: return 0; /* the app draws the composition at its caret */
    case WM_IME_COMPOSITION: {
        HIMC imc = ImmGetContext(h);
        if (!imc) break;
        if (lp & GCS_RESULTSTR) { /* committed: typed text */
            LONG bytes = ImmGetCompositionStringW(imc, GCS_RESULTSTR, NULL, 0);
            wchar_t *w = malloc((size_t)bytes + sizeof(wchar_t));
            ImmGetCompositionStringW(imc, GCS_RESULTSTR, w, (DWORD)bytes);
            WinEv e = {0};
            strcpy(e.type, "commit");
            e.big = narrow(w, (int)(bytes / sizeof(wchar_t)));
            free(w);
            push(e);
        }
        if (lp & GCS_COMPSTR) {
            LONG bytes = ImmGetCompositionStringW(imc, GCS_COMPSTR, NULL, 0);
            wchar_t *w = malloc((size_t)(bytes > 0 ? bytes : 0) + sizeof(wchar_t));
            if (bytes > 0) ImmGetCompositionStringW(imc, GCS_COMPSTR, w, (DWORD)bytes);
            int caret = (lp & GCS_CURSORPOS) ? (int)ImmGetCompositionStringW(imc, GCS_CURSORPOS, NULL, 0) : -1;
            push_compose(narrow(w, (int)(bytes > 0 ? bytes / sizeof(wchar_t) : 0)), caret);
            free(w);
        }
        ImmReleaseContext(h, imc);
        return 0;
    }
    case WM_IME_ENDCOMPOSITION: push_compose(calloc(1, 1), 0); return 0;
    case WM_MOUSELEAVE:
        tracking = false;
        if (GetCapture() != h) push_pointer("move", -10000, -10000);
        return 0;
    case WM_MOUSEWHEEL:
    case WM_MOUSEHWHEEL: {
        POINT p = {GET_X_LPARAM(lp), GET_Y_LPARAM(lp)}; /* screen coordinates */
        ScreenToClient(h, &p);
        WinEv e = {0};
        strcpy(e.type, "scroll");
        e.x = p.x;
        e.y = p.y;
        int d = GET_WHEEL_DELTA_WPARAM(wp);
        if (msg == WM_MOUSEWHEEL) e.dy = -(double)d / WHEEL_DELTA; /* same as X11: down = +1 */
        else e.dx = (double)d / WHEEL_DELTA;                          /* right = +1 */
        e.smooth = d % WHEEL_DELTA != 0; /* precision touchpads send small deltas */
        push(e);
        return 0;
    }
    case WM_SYSKEYDOWN:
    case WM_KEYDOWN: {
        if (wp == VK_F11 && msg == WM_KEYDOWN) { toggle_fullscreen(h); return 0; }
        if (wp == VK_F4 && msg == WM_SYSKEYDOWN) break; /* Alt+F4: closes (WM_CLOSE) */
        const char *n = vk_name(wp);
        /* Ctrl+letter shortcuts (not AltGr = Ctrl+Alt, which types characters) */
        if (!n && wp >= 'A' && wp <= 'Z' && down(VK_CONTROL) && !down(VK_MENU)) n = letters[wp - 'A'];
        if (n) push_key(n, NULL);
        if (msg == WM_SYSKEYDOWN) break;
        return 0;
    }
    case WM_CHAR: {
        uint32_t c = (uint32_t)wp;
        if (c >= 0xD800 && c < 0xDC00) { hi_surrogate = c; return 0; }
        if (c >= 0xDC00 && c < 0xE000) {
            if (!hi_surrogate) return 0;
            c = 0x10000 + ((hi_surrogate - 0xD800) << 10) + (c - 0xDC00);
            hi_surrogate = 0;
        }
        if (c < 32 || c == 127) return 0; /* Enter/Tab/Backspace — in WM_KEYDOWN */
        char t[5] = {0};
        if (c < 0x80) t[0] = (char)c;
        else if (c < 0x800) { t[0] = (char)(0xC0 | (c >> 6)); t[1] = (char)(0x80 | (c & 63)); }
        else if (c < 0x10000) { t[0] = (char)(0xE0 | (c >> 12)); t[1] = (char)(0x80 | ((c >> 6) & 63)); t[2] = (char)(0x80 | (c & 63)); }
        else { t[0] = (char)(0xF0 | (c >> 18)); t[1] = (char)(0x80 | ((c >> 12) & 63)); t[2] = (char)(0x80 | ((c >> 6) & 63)); t[3] = (char)(0x80 | (c & 63)); }
        push_key(NULL, t);
        return 0;
    }
    }
    return DefWindowProcW(h, msg, wp, lp);
}

static wchar_t *widen(const char *s) {
    int n = MultiByteToWideChar(CP_UTF8, 0, s, -1, NULL, 0);
    wchar_t *w = malloc(sizeof(wchar_t) * (size_t)(n > 0 ? n : 1));
    if (n > 0) MultiByteToWideChar(CP_UTF8, 0, s, -1, w, n);
    else w[0] = 0;
    return w;
}

/* __ui_open_url: the default browser (or the URL's handler); scripted runs open nothing */
static bool open_url(const char *url) {
    if (scripted) return true;
    wchar_t *w = widen(url);
    HINSTANCE r = ShellExecuteW(NULL, L"open", w, NULL, NULL, SW_SHOWNORMAL);
    free(w);
    return (INT_PTR)r > 32;
}

/* the app's caret rect (logical px): the IME candidate window opens below it, the composition window at it */
static void ime_rect(int x, int y, int w, int h) {
    if (!hwnd) return;
    HIMC imc = ImmGetContext(hwnd);
    if (!imc) return;
    if (h > 0) {
        LONG px = (LONG)(x * ui_scale + 0.5), py = (LONG)(y * ui_scale + 0.5), ph = (LONG)(h * ui_scale + 0.5);
        COMPOSITIONFORM cf = {CFS_POINT, {px, py}, {0, 0, 0, 0}};
        ImmSetCompositionWindow(imc, &cf);
        CANDIDATEFORM cand = {0, CFS_EXCLUDE, {px, py + ph}, {px, py, px + (LONG)(w * ui_scale + 1), py + ph}};
        ImmSetCandidateWindow(imc, &cand);
    }
    ImmReleaseContext(hwnd, imc);
}

static bool script_resize(int w, int h) {
    int ww, wh;
    window_size(w, h, &ww, &wh);
    SetWindowPos(hwnd, NULL, 0, 0, ww, wh, SWP_NOMOVE | SWP_NOZORDER | SWP_NOACTIVATE);
    return false; /* WM_SIZE follows */
}

bool ui_plat_open(const char *title, int w, int h) {
    HMODULE user32 = GetModuleHandleW(L"user32.dll");
    /* per-monitor DPI awareness (v2, Windows 10 1703+), else system-wide */
    BOOL(WINAPI * ctx)(HANDLE) = user32 ? (BOOL(WINAPI *)(HANDLE))(void *)GetProcAddress(user32, "SetProcessDpiAwarenessContext") : NULL;
    BOOL(WINAPI * aware)(void) = user32 ? (BOOL(WINAPI *)(void))(void *)GetProcAddress(user32, "SetProcessDPIAware") : NULL;
    if (!(ctx && ctx((HANDLE)(intptr_t)-4)) && aware) aware();
    dpi_for_window = user32 ? (UINT(WINAPI *)(HWND))(void *)GetProcAddress(user32, "GetDpiForWindow") : NULL;
    HDC sdc = GetDC(NULL);
    int dpi = GetDeviceCaps(sdc, LOGPIXELSX);
    ReleaseDC(NULL, sdc);
    const char *s = getenv("PHPN_UI_SCALE");
    fixed_scale = s && atof(s) > 0;
    ui_scale = fixed_scale ? atof(s) : (dpi > 0 ? dpi / 96.0 : 1.0);
    if (w < min_w) min_w = w;
    if (h < min_h) min_h = h;
    cursor = LoadCursorW(NULL, (LPCWSTR)IDC_ARROW);

    HINSTANCE inst = GetModuleHandleW(NULL);
    WNDCLASSEXW wc = {0};
    wc.cbSize = sizeof wc;
    wc.style = CS_HREDRAW | CS_VREDRAW;
    wc.lpfnWndProc = wndproc;
    wc.hInstance = inst;
    wc.hCursor = LoadCursorW(NULL, (LPCWSTR)IDC_ARROW);
    wc.hIcon = LoadIconW(NULL, (LPCWSTR)IDI_APPLICATION);
    wc.lpszClassName = L"PhpnWindow";
    RegisterClassExW(&wc);

    int ww, wh;
    window_size(w, h, &ww, &wh);
    wchar_t *wt = widen(title);
    hwnd = CreateWindowExW(0, L"PhpnWindow", wt, style, CW_USEDEFAULT, CW_USEDEFAULT, ww, wh, NULL, NULL, inst, NULL);
    free(wt);
    if (!hwnd) return false;
    /* the monitor the window opened on may have another density than the primary one */
    UINT wdpi = dpi_for_window && !fixed_scale ? dpi_for_window(hwnd) : 0;
    if (wdpi > 0 && wdpi / 96.0 != ui_scale) {
        ui_scale = wdpi / 96.0;
        window_size(w, h, &ww, &wh);
        SetWindowPos(hwnd, NULL, 0, 0, ww, wh, SWP_NOMOVE | SWP_NOZORDER | SWP_NOACTIVATE);
    }
    ui_resize((int)(w * ui_scale + 0.5), (int)(h * ui_scale + 0.5));
    ShowWindow(hwnd, SW_SHOW);
    UpdateWindow(hwnd);
    q_len = 0; /* WM_SIZE on open — the initial size is already known */
    ui_clipboard_set_hook = clip_set;
    ui_clipboard_get_hook = clip_get;
    ui_cursor_hook = set_cursor;
    ui_ime_hook = ime_rect;
    ui_open_url_hook = open_url;
    ui_webview2_install(hwnd);
    DragAcceptFiles(hwnd, TRUE);
    scripted = ui_script_start(&(UiScriptHost){.virtual_clock = false, .resize = script_resize, .shot = ui_write_png});
    return true;
}

/* only the damaged rectangles (ui_soft.c): the rest of the window still shows the same pixels — the window keeps
 * them, and whatever it loses (uncovered, restored) comes back whole through WM_PAINT. A client area of another size
 * than the buffer (a resize on its way): everything. */
void ui_plat_present(void) {
    if (!hwnd) return;
    HDC dc = GetDC(hwnd);
    RECT c;
    bool full = ui_damage_n <= 0 || !GetClientRect(hwnd, &c) || c.right != ui_pw || c.bottom != ui_ph;
    if (full) blit(dc);
    else
        for (int i = 0; i < ui_damage_n; i++) blit_rect(dc, ui_damage[i][0], ui_damage[i][1], ui_damage[i][2], ui_damage[i][3]);
    GdiFlush();
    ReleaseDC(hwnd, dc);
}

void ui_plat_keyboard(bool show) { (void)show; }

static void pump(void) {
    MSG m;
    while (PeekMessageW(&m, NULL, 0, 0, PM_REMOVE)) {
        if (m.message == WM_QUIT) { push_simple("close"); continue; }
        TranslateMessage(&m);
        DispatchMessageW(&m);
    }
}

Value ui_plat_poll(int timeout_ms) {
    if (closed) return ui_event("close");
    pump();
    if (scripted && q_len == 0) {
        /* scripted input between the real events: the next step, or how long until it is due */
        int wait = 0;
        Value se = ui_script_poll(timeout_ms, &wait);
        if (se.t != T_NULL) return se;
        if (ui_script_active()) timeout_ms = timeout_ms < 0 || wait < timeout_ms ? wait : timeout_ms;
        else scripted = false;
    }
    if (q_len == 0 && timeout_ms != 0) {
        MsgWaitForMultipleObjects(0, NULL, FALSE, timeout_ms < 0 ? INFINITE : (DWORD)timeout_ms, QS_ALLINPUT);
        pump();
    }
    if (q_len == 0) return ui_pview_next_event(); /* a web view reported something while the messages were pumped */
    WinEv e = queue[q_head];
    q_head = (q_head + 1) % QMAX;
    q_len--;
    if (getenv("PHPN_UI_TRACE")) fprintf(stderr, "[ui] %s %.0f %.0f %s%s\n", e.type, e.x, e.y, e.key ? e.key : "", e.text);
    if (!strcmp(e.type, "move") || !strcmp(e.type, "down") || !strcmp(e.type, "up")) {
        Value p = ui_pointer_event(e.type, e.x, e.y);
        if (e.shift) ui_event_set(p, "shift", phpn_bool(true));
        if (e.button > 1) ui_event_set(p, "button", phpn_int(e.button));
        return p;
    }
    if (!strcmp(e.type, "drop")) {
        Value p = ui_pointer_event("drop", e.x, e.y);
        Value paths = phpn_arr(4);
        for (char *t = e.big, *nl; t && *t; t = nl ? nl + 1 : NULL) {
            nl = strchr(t, '\n');
            phpn_arr_push(paths.a, phpn_str(t, nl ? (size_t)(nl - t) : strlen(t)));
        }
        ui_event_set(p, "paths", paths);
        free(e.big);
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
    ui_pview_close_all();
    ui_pview_hooks = (UiPViewHooks){0};
    if (hwnd) DestroyWindow(hwnd);
    hwnd = NULL;
}
