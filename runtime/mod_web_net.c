/* phpn module (web target): the http() and ws() transports on top of the browser APIs.
 *
 * __fetch_web(method, url, headers "k: v\n...", body|null, timeout) -> [status, [name => value], body] | string (error)
 *   fetch() with ASYNCIFY (or JSPI): the wasm stack is suspended while JS awaits the response, so the PHP code blocks as with sockets.
 *   Works in the browser (CORS applies) and in node 18+ (global fetch; used by the tests).
 * __ws_web_op(op, id, data) — the browser WebSocket for Phpn\Net\Ws:
 *   'open' (data = url) -> id | 0, 'poll' -> [[type, data], ...] (1 open, 2 text, 3 binary, 4 closed, 5 error),
 *   'send' (data = text) -> bool, 'close' -> null, 'sleep' (id = ms) — yields to the browser (emscripten_sleep).
 * Results travel through Module.phpnNet.buf (a list of Uint8Array) and are copied into the wasm heap. */
#include "phpn.h"

#include <emscripten.h>
#include <stdlib.h>
#include <string.h>

#define ARG(i) (argv[i])
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))

/* buf[0] = response headers, buf[1] = body, buf[2] = error message; returns the status (0 — network error) */
EM_ASYNC_JS(int, web_fetch_js, (const char *method, const char *url, const char *hdrs, const char *body, int body_len,
                                int has_body, int timeout_ms), {
    var net = Module['phpnNet'] || (Module['phpnNet'] = {'buf': [], 'ws': {}, 'n': 0});
    var enc = new TextEncoder();
    var m = UTF8ToString(method), u = UTF8ToString(url), hl = UTF8ToString(hdrs).split('\n');
    var h = {};
    for (var i = 0; i < hl.length; i++) {
        var c = hl[i].indexOf(':');
        var k = c > 0 ? hl[i].slice(0, c).trim() : '';
        // the browser sets User-Agent itself (a custom one would only add a CORS preflight)
        if (k && k.toLowerCase() != 'user-agent') h[k] = hl[i].slice(c + 1).trim();
    }
    var init = {'method': m, 'headers': h, 'redirect': 'follow'};
    if (has_body) init['body'] = HEAPU8.slice(body, body + body_len);
    var ctl = typeof AbortController != 'undefined' ? new AbortController() : null;
    var timer = 0;
    if (ctl && timeout_ms > 0) {
        init['signal'] = ctl['signal'];
        timer = setTimeout(function () { ctl['abort'](); }, timeout_ms);
    }
    try {
        var r = await fetch(u, init);
        var data = new Uint8Array(await r['arrayBuffer']());
        var hs = '';
        r['headers']['forEach'](function (v, k) { hs += k + ': ' + v + '\n'; });
        net['buf'] = [enc.encode(hs), data, new Uint8Array(0)];
        return r['status'] || 0;
    } catch (e) {
        var msg = e && e['name'] == 'AbortError' ? 'timed out' : String((e && (e['cause'] && e['cause']['message'] || e['message'])) || e);
        net['buf'] = [new Uint8Array(0), new Uint8Array(0), enc.encode(msg)];
        return 0;
    } finally {
        if (timer) clearTimeout(timer);
    }
});

EM_JS(int, web_buf_len, (int i), {
    var b = Module['phpnNet'] && Module['phpnNet']['buf'][i];
    return b ? b.length : 0;
});

EM_JS(void, web_buf_copy, (int i, char *dst), {
    var b = Module['phpnNet']['buf'][i];
    if (b && b.length) HEAPU8.set(b, dst);
});

static Value buf_value(int i) {
    int n = web_buf_len(i);
    if (n <= 0) return phpn_str("", 0);
    char *p = malloc((size_t)n);
    web_buf_copy(i, p);
    Value v = phpn_str(p, (size_t)n);
    free(p);
    return v;
}

PHPN_BUILTIN(__fetch_web) {
    (void)self_; (void)argc;
    Value m = S(ARG(0)), u = S(ARG(1)), h = S(ARG(2));
    char *ms = strndup(m.s->data, m.len), *us = strndup(u.s->data, u.len), *hs = strndup(h.s->data, h.len);
    int has_body = ARG(3).t != T_NULL;
    Value b = has_body ? S(ARG(3)) : phpn_str("", 0);
    double tmo = phpn_to_float(ARG(4));
    int status = web_fetch_js(ms, us, hs, has_body ? b.s->data : NULL, has_body ? (int)b.len : 0, has_body,
                              tmo > 0 ? (int)(tmo * 1000) : 0);
    free(ms); free(us); free(hs);
    if (status == 0) {
        Value e = buf_value(2);
        return e.len ? e : phpn_str_cstr("Network error");
    }
    Value raw = buf_value(0);
    PArr *hd = phpn_arr_new(8);
    const char *p = raw.s->data, *end = p + raw.len;
    while (p < end) {
        const char *nl = memchr(p, '\n', (size_t)(end - p));
        if (!nl) nl = end;
        const char *c = memchr(p, ':', (size_t)(nl - p));
        if (c) {
            const char *v = c + 1;
            while (v < nl && *v == ' ') v++;
            phpn_arr_set(hd, phpn_str(p, (size_t)(c - p)), phpn_str(v, (size_t)(nl - v)));
        }
        p = nl + 1;
    }
    PArr *r = phpn_arr_new(3);
    phpn_arr_push(r, phpn_int(status));
    phpn_arr_push(r, phpn_arr_value(hd));
    phpn_arr_push(r, buf_value(1));
    return phpn_arr_value(r);
}

/* WebSocket: events are queued in JS and drained by 'poll' every frame */
EM_JS(int, web_ws_open, (const char *url), {
    var net = Module['phpnNet'] || (Module['phpnNet'] = {'buf': [], 'ws': {}, 'n': 0});
    if (typeof WebSocket == 'undefined') return 0;
    var s;
    try { s = new WebSocket(UTF8ToString(url)); } catch (e) { return 0; }
    s['binaryType'] = 'arraybuffer';
    var id = ++net['n'], q = [];
    net['ws'][id] = {'s': s, 'q': q};
    s['onopen'] = function () { q.push([1, '']); };
    s['onmessage'] = function (e) { q.push(typeof e['data'] == 'string' ? [2, e['data']] : [3, new Uint8Array(e['data'])]); };
    s['onerror'] = function () { q.push([5, 'cannot connect']); };
    s['onclose'] = function (e) { q.push([4, 'closed (' + e['code'] + ')']); };
    return id;
});

/* next event: its type (0 — none), the data goes to buf[0] */
EM_JS(int, web_ws_next, (int id), {
    var w = Module['phpnNet']['ws'][id];
    if (!w || !w['q'].length) return 0;
    var ev = w['q'].shift();
    Module['phpnNet']['buf'] = [typeof ev[1] == 'string' ? new TextEncoder().encode(ev[1]) : ev[1]];
    return ev[0];
});

EM_JS(int, web_ws_send, (int id, const char *data, int len), {
    var w = Module['phpnNet'] && Module['phpnNet']['ws'][id];
    if (!w || w['s']['readyState'] != 1) return 0;
    w['s']['send'](new TextDecoder().decode(HEAPU8.subarray(data, data + len)));
    return 1;
});

EM_JS(void, web_ws_close, (int id), {
    var w = Module['phpnNet'] && Module['phpnNet']['ws'][id];
    if (!w) return;
    delete Module['phpnNet']['ws'][id];
    w['s']['onopen'] = w['s']['onmessage'] = w['s']['onerror'] = w['s']['onclose'] = null;
    try { w['s']['close'](1000); } catch (e) {}
});

PHPN_BUILTIN(__ws_web_op) {
    (void)self_; (void)argc;
    Value op = S(ARG(0));
    int id = (int)phpn_to_int(ARG(1));
    Value d = S(ARG(2));
    if (op.len == 4 && !memcmp(op.s->data, "open", 4)) {
        char *u = strndup(d.s->data, d.len);
        int r = web_ws_open(u);
        free(u);
        return phpn_int(r);
    }
    if (op.len == 4 && !memcmp(op.s->data, "poll", 4)) {
        PArr *r = phpn_arr_new(4);
        int t;
        while ((t = web_ws_next(id)) != 0) {
            PArr *ev = phpn_arr_new(2);
            phpn_arr_push(ev, phpn_int(t));
            phpn_arr_push(ev, buf_value(0));
            phpn_arr_push(r, phpn_arr_value(ev));
        }
        return phpn_arr_value(r);
    }
    if (op.len == 4 && !memcmp(op.s->data, "send", 4)) return phpn_bool(web_ws_send(id, d.s->data, (int)d.len) != 0);
    if (op.len == 5 && !memcmp(op.s->data, "close", 5)) { web_ws_close(id); return PHPN_NULL; }
    if (op.len == 5 && !memcmp(op.s->data, "sleep", 5)) { emscripten_sleep(id > 0 ? (unsigned)id : 0); return PHPN_NULL; }
    return PHPN_NULL;
}

/* ---- async requests for http()->async(): fetch() starts at once and its result is stored in Module.phpnNet.req;
 * the event loop polls it every frame (no ASYNCIFY wait, so the page keeps drawing).
 * __fetch_web_start(method, url, headers, body|null, timeout) -> id
 * __fetch_web_poll(id) -> null (in flight) | [status, [name => value], body] | string (error)  (the entry is then freed)
 * __fetch_web_cancel(id) — aborts the fetch() */
EM_JS(int, web_afetch_start, (const char *method, const char *url, const char *hdrs, const char *body, int body_len,
                              int has_body, int timeout_ms), {
    var net = Module['phpnNet'] || (Module['phpnNet'] = {'buf': [], 'ws': {}, 'n': 0});
    var reqs = net['req'] || (net['req'] = {});
    var enc = new TextEncoder();
    var m = UTF8ToString(method), u = UTF8ToString(url), hl = UTF8ToString(hdrs).split('\n');
    var h = {};
    for (var i = 0; i < hl.length; i++) {
        var c = hl[i].indexOf(':');
        var k = c > 0 ? hl[i].slice(0, c).trim() : '';
        if (k && k.toLowerCase() != 'user-agent') h[k] = hl[i].slice(c + 1).trim();
    }
    var init = {'method': m, 'headers': h, 'redirect': 'follow'};
    if (has_body) init['body'] = HEAPU8.slice(body, body + body_len);
    var id = ++net['n'];
    var q = {'done': false, 'status': 0, 'buf': null, 'ctl': null, 'timer': 0, 'timedOut': false};
    reqs[id] = q;
    if (typeof AbortController != 'undefined') {
        q['ctl'] = new AbortController();
        init['signal'] = q['ctl']['signal'];
        if (timeout_ms > 0) q['timer'] = setTimeout(function () { q['timedOut'] = true; q['ctl']['abort'](); }, timeout_ms);
    }
    var finish = function (status, bufs) {
        if (q['timer']) clearTimeout(q['timer']);
        q['status'] = status; q['buf'] = bufs; q['done'] = true;
    };
    fetch(u, init).then(function (r) {
        return r['arrayBuffer']().then(function (ab) {
            var hs = '';
            r['headers']['forEach'](function (v, k) { hs += k + ': ' + v + '\n'; });
            finish(r['status'] || 0, [enc.encode(hs), new Uint8Array(ab), new Uint8Array(0)]);
        });
    }).catch(function (e) {
        var msg = q['timedOut'] ? 'timed out' : String((e && (e['cause'] && e['cause']['message'] || e['message'])) || e);
        finish(0, [new Uint8Array(0), new Uint8Array(0), enc.encode(msg)]);
    });
    return id;
});

/* -1 — in flight; otherwise the status (0 — network error) and the buffers are moved to Module.phpnNet.buf */
EM_JS(int, web_afetch_poll, (int id), {
    var net = Module['phpnNet'];
    var q = net && net['req'] && net['req'][id];
    if (!q) { net && (net['buf'] = [new Uint8Array(0), new Uint8Array(0), new TextEncoder().encode('request not found')]); return 0; }
    if (!q['done']) return -1;
    delete net['req'][id];
    net['buf'] = q['buf'];
    return q['status'];
});

EM_JS(void, web_afetch_cancel, (int id), {
    var net = Module['phpnNet'];
    var q = net && net['req'] && net['req'][id];
    if (!q) return;
    delete net['req'][id];
    if (q['timer']) clearTimeout(q['timer']);
    if (!q['done'] && q['ctl']) { try { q['ctl']['abort'](); } catch (e) {} }
});

static Value web_result(int status) {
    if (status == 0) {
        Value e = buf_value(2);
        return e.len ? e : phpn_str_cstr("Network error");
    }
    Value raw = buf_value(0);
    PArr *hd = phpn_arr_new(8);
    const char *p = raw.s->data, *end = p + raw.len;
    while (p < end) {
        const char *nl = memchr(p, '\n', (size_t)(end - p));
        if (!nl) nl = end;
        const char *c = memchr(p, ':', (size_t)(nl - p));
        if (c) {
            const char *v = c + 1;
            while (v < nl && *v == ' ') v++;
            phpn_arr_set(hd, phpn_str(p, (size_t)(c - p)), phpn_str(v, (size_t)(nl - v)));
        }
        p = nl + 1;
    }
    PArr *r = phpn_arr_new(3);
    phpn_arr_push(r, phpn_int(status));
    phpn_arr_push(r, phpn_arr_value(hd));
    phpn_arr_push(r, buf_value(1));
    return phpn_arr_value(r);
}

PHPN_BUILTIN(__fetch_web_start) {
    (void)self_; (void)argc;
    Value m = S(ARG(0)), u = S(ARG(1)), h = S(ARG(2));
    char *ms = strndup(m.s->data, m.len), *us = strndup(u.s->data, u.len), *hs = strndup(h.s->data, h.len);
    int has_body = ARG(3).t != T_NULL;
    Value b = has_body ? S(ARG(3)) : phpn_str("", 0);
    double tmo = phpn_to_float(ARG(4));
    int id = web_afetch_start(ms, us, hs, has_body ? b.s->data : NULL, has_body ? (int)b.len : 0, has_body,
                              tmo > 0 ? (int)(tmo * 1000) : 0);
    free(ms); free(us); free(hs);
    return phpn_int(id);
}

PHPN_BUILTIN(__fetch_web_poll) {
    (void)self_; (void)argc;
    int st = web_afetch_poll((int)phpn_to_int(ARG(0)));
    if (st < 0) return PHPN_NULL;
    return web_result(st);
}

PHPN_BUILTIN(__fetch_web_cancel) {
    (void)self_; (void)argc;
    web_afetch_cancel((int)phpn_to_int(ARG(0)));
    return PHPN_NULL;
}
