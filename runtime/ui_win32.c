/* phpn UI: Windows platforma qatlami — Win32 oyna + dasturiy renderer (ui_soft.c).
 * Kadr ARGB32 buferda chiziladi va SetDIBitsToDevice bilan oynaga ko'chiriladi (GDI, qo'shimcha kutubxonasiz).
 * Hodisalar: sichqoncha, g'ildirak, klaviatura (WM_CHAR -> UTF-8), o'lcham o'zgarishi, yopish.
 * Yuqori DPI: ekran zichligi (96 dpi = 1.0) ui_scale sifatida olinadi; PHPN_UI_SCALE bilan almashtiriladi. */
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>
#include <windowsx.h>

#include "ui_platform.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>

/* WndProc ichida PHP qiymatlari yaratilmaydi — oddiy C navbat, ui_plat_poll'da Value'ga aylanadi */
typedef struct {
    char type[8];
    double x, y, dy;
    const char *key;
    char text[8];
    bool ctrl;
} WinEv;

#define QMAX 256
static WinEv queue[QMAX];
static int q_head = 0, q_len = 0;
static HWND hwnd = NULL;
static bool closed = false;

static void push(WinEv e) {
    if (q_len == QMAX) { q_head = (q_head + 1) % QMAX; q_len--; } /* eng eskisini tashlaymiz */
    queue[(q_head + q_len) % QMAX] = e;
    q_len++;
}

static void push_simple(const char *type) {
    WinEv e = {0};
    strncpy(e.type, type, sizeof e.type - 1);
    push(e);
}

static void push_pointer(const char *type, double x, double y) {
    /* ketma-ket "move" hodisalarini birlashtiramiz (sekin kadrlar paytida navbat to'lib ketmasin) */
    if (!strcmp(type, "move") && q_len > 0) {
        WinEv *last = &queue[(q_head + q_len - 1) % QMAX];
        if (!strcmp(last->type, "move")) { last->x = x; last->y = y; return; }
    }
    WinEv e = {0};
    strncpy(e.type, type, sizeof e.type - 1);
    e.x = x;
    e.y = y;
    push(e);
}

static void push_key(const char *name, const char *text) {
    WinEv e = {0};
    strcpy(e.type, "key");
    e.key = name;
    if (text) strncpy(e.text, text, sizeof e.text - 1);
    e.ctrl = (GetKeyState(VK_CONTROL) & 0x8000) != 0;
    push(e);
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
    }
    return NULL;
}

static void blit(HDC dc) {
    if (!ui_px) return;
    BITMAPINFO bi = {0};
    bi.bmiHeader.biSize = sizeof bi.bmiHeader;
    bi.bmiHeader.biWidth = ui_pw;
    bi.bmiHeader.biHeight = -ui_ph; /* yuqoridan pastga */
    bi.bmiHeader.biPlanes = 1;
    bi.bmiHeader.biBitCount = 32;   /* 0xAARRGGBB xotirada B,G,R,A — DIB aynan shuni kutadi */
    bi.bmiHeader.biCompression = BI_RGB;
    SetDIBitsToDevice(dc, 0, 0, (DWORD)ui_pw, (DWORD)ui_ph, 0, 0, 0, (UINT)ui_ph, ui_px, &bi, DIB_RGB_COLORS);
}

static uint32_t hi_surrogate = 0;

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
    case WM_ERASEBKGND: return 1; /* miltillamasin */
    case WM_SIZE: {
        int w = LOWORD(lp), hh = HIWORD(lp);
        if (wp == SIZE_MINIMIZED || w <= 0 || hh <= 0) return 0;
        if (w != ui_pw || hh != ui_ph) {
            ui_resize(w, hh);
            push_simple("resize");
        }
        return 0;
    }
    case WM_MOUSEMOVE: push_pointer("move", GET_X_LPARAM(lp), GET_Y_LPARAM(lp)); return 0;
    case WM_LBUTTONDOWN: SetCapture(h); push_pointer("down", GET_X_LPARAM(lp), GET_Y_LPARAM(lp)); return 0;
    case WM_LBUTTONUP: ReleaseCapture(); push_pointer("up", GET_X_LPARAM(lp), GET_Y_LPARAM(lp)); return 0;
    case WM_MOUSELEAVE: push_pointer("move", -1000, -1000); return 0;
    case WM_MOUSEWHEEL: {
        POINT p = {GET_X_LPARAM(lp), GET_Y_LPARAM(lp)}; /* ekran koordinatalari */
        ScreenToClient(h, &p);
        WinEv e = {0};
        strcpy(e.type, "scroll");
        e.x = p.x;
        e.y = p.y;
        e.dy = -(double)GET_WHEEL_DELTA_WPARAM(wp) / WHEEL_DELTA; /* X11 bilan bir xil: pastga = +1 */
        push(e);
        return 0;
    }
    case WM_KEYDOWN: {
        const char *n = vk_name(wp);
        if (n) push_key(n, NULL);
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
        if (c < 32 || c == 127) return 0; /* Enter/Tab/Backspace — WM_KEYDOWN'da */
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

bool ui_plat_open(const char *title, int w, int h) {
    HMODULE user32 = GetModuleHandleW(L"user32.dll");
    BOOL(WINAPI * aware)(void) = user32 ? (BOOL(WINAPI *)(void))(void *)GetProcAddress(user32, "SetProcessDPIAware") : NULL;
    if (aware) aware();
    HDC sdc = GetDC(NULL);
    int dpi = GetDeviceCaps(sdc, LOGPIXELSX);
    ReleaseDC(NULL, sdc);
    const char *s = getenv("PHPN_UI_SCALE");
    ui_scale = s && atof(s) > 0 ? atof(s) : (dpi > 0 ? dpi / 96.0 : 1.0);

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

    int pw = (int)(w * ui_scale + 0.5), ph = (int)(h * ui_scale + 0.5);
    RECT r = {0, 0, pw, ph};
    DWORD style = WS_OVERLAPPEDWINDOW;
    AdjustWindowRect(&r, style, FALSE);
    wchar_t *wt = widen(title);
    hwnd = CreateWindowExW(0, L"PhpnWindow", wt, style, CW_USEDEFAULT, CW_USEDEFAULT, r.right - r.left, r.bottom - r.top,
                           NULL, NULL, inst, NULL);
    free(wt);
    if (!hwnd) return false;
    ui_resize(pw, ph);
    ShowWindow(hwnd, SW_SHOW);
    UpdateWindow(hwnd);
    q_len = 0; /* ochilishdagi WM_SIZE — boshlang'ich o'lcham allaqachon ma'lum */
    return true;
}

void ui_plat_present(void) {
    if (!hwnd) return;
    HDC dc = GetDC(hwnd);
    blit(dc);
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
    if (q_len == 0 && timeout_ms != 0) {
        MsgWaitForMultipleObjects(0, NULL, FALSE, timeout_ms < 0 ? INFINITE : (DWORD)timeout_ms, QS_ALLINPUT);
        pump();
    }
    if (q_len == 0) return PHPN_NULL;
    WinEv e = queue[q_head];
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
    if (hwnd) DestroyWindow(hwnd);
    hwnd = NULL;
}
