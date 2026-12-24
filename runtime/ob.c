/* phpn: output buffering (ob_*), error and exception handlers, register_shutdown_function(), ini_get()/ini_set() */
#define _GNU_SOURCE
#include "phpn.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <ctype.h>
#include <errno.h>
#include <stdint.h>

#define ARG(i) (argv[i])
#define HAS(i) (argc > (i) && argv[i].t != T_NULL)
#define S(v) ((v).t == T_STRING ? (v) : phpn_to_str(v))
#define FALSE_V phpn_bool(false)

/* ===================== output buffering ===================== */

enum { OB_START = 1, OB_CLEAN = 2, OB_FLUSH = 4, OB_FINAL = 8 };
#define OB_MAX 64
int phpn_ob_level = 0;
static Value ob_buf[OB_MAX];   /* contents (an owned string builder) */
static Value ob_cb[OB_MAX];    /* handler or null */
static int64_t ob_chunk[OB_MAX];
static bool ob_started[OB_MAX]; /* handler already called once (PHP_OUTPUT_HANDLER_START sent) */
static int ob_in_handler = 0;
static bool ob_roots;

static void ob_init_roots(void) {
    if (ob_roots) return;
    ob_roots = true;
    phpn_gc_add_root(ob_buf, sizeof ob_buf);
    phpn_gc_add_root(ob_cb, sizeof ob_cb);
}

static void raw_write(const char *s, size_t n);

/* passes data through level i's handler; returns what goes to the level below */
static Value ob_apply(int i, Value data, int mode) {
    if (ob_cb[i].t == T_NULL) return data;
    if (!ob_started[i]) { mode |= OB_START; ob_started[i] = true; }
    Value args[2] = {data, phpn_int(mode)};
    ob_in_handler++;
    Value r = phpn_call_value(ob_cb[i], 2, args);
    ob_in_handler--;
    if (r.t == T_BOOL && !r.i) return data;
    return S(r);
}

/* writes to level `lvl` (0 = the real output) */
static void ob_write_level(int lvl, const char *s, size_t n) {
    if (lvl == 0) { raw_write(s, n); return; }
    int i = lvl - 1;
    phpn_str_append_own(&ob_buf[i], s, n);
    if (ob_chunk[i] > 0 && (int64_t)ob_buf[i].len >= ob_chunk[i] && !ob_in_handler) {
        Value data = phpn_str_own_finish(ob_buf[i]);
        ob_buf[i] = phpn_str("", 0);
        Value out = ob_apply(i, data, OB_FLUSH);
        ob_write_level(lvl - 1, out.s->data, out.len);
    }
}

void phpn_ob_write(const char *s, size_t n) { ob_write_level(phpn_ob_level, s, n); }

static void raw_write(const char *s, size_t n) {
    int saved = phpn_ob_level;
    phpn_ob_level = 0;
    phpn_write(s, n);
    phpn_ob_level = saved;
}

static void ob_notice(const char *fn, const char *what) {
    char b[160];
    snprintf(b, sizeof b, "%s(): Failed to %s buffer. No buffer to %s", fn, what, what);
    phpn_error(8, b);
}

/* ends the top buffer: flush = pass its contents down, otherwise discard */
static Value ob_end(bool flush) {
    int i = phpn_ob_level - 1;
    Value data = phpn_str_own_finish(ob_buf[i]);
    Value out = ob_apply(i, data, flush ? OB_FINAL : (OB_CLEAN | OB_FINAL));
    phpn_ob_level--;
    ob_buf[i] = PHPN_NULL;
    ob_cb[i] = PHPN_NULL;
    if (flush) ob_write_level(phpn_ob_level, out.s->data, out.len);
    return data;
}

void phpn_ob_end_all(void) {
    while (phpn_ob_level > 0) ob_end(true);
}
void phpn_ob_discard_all(void) {
    if (ob_in_handler) return;
    while (phpn_ob_level > 0) ob_end(false);
}

PHPN_BUILTIN(ob_start) {
    (void)self_;
    ob_init_roots();
    if (phpn_ob_level >= OB_MAX) return FALSE_V;
    if (HAS(0) && !phpn_is_callable_value(ARG(0))) {
        phpn_warn("ob_start(): no array or string given");
        return FALSE_V;
    }
    int i = phpn_ob_level++;
    ob_buf[i] = phpn_str("", 0);
    ob_cb[i] = HAS(0) ? ARG(0) : PHPN_NULL;
    ob_chunk[i] = argc > 1 ? phpn_to_int(ARG(1)) : 0;
    ob_started[i] = false;
    return phpn_bool(true);
}
PHPN_BUILTIN(ob_get_contents) {
    (void)self_; (void)argc; (void)argv;
    if (!phpn_ob_level) return FALSE_V;
    Value b = ob_buf[phpn_ob_level - 1];
    return phpn_str(b.s->data, b.len);
}
PHPN_BUILTIN(ob_get_length) {
    (void)self_; (void)argc; (void)argv;
    return phpn_ob_level ? phpn_int(ob_buf[phpn_ob_level - 1].len) : FALSE_V;
}
PHPN_BUILTIN(ob_get_level) { (void)self_; (void)argc; (void)argv; return phpn_int(phpn_ob_level); }
PHPN_BUILTIN(ob_end_clean) {
    (void)self_; (void)argc; (void)argv;
    if (!phpn_ob_level) { ob_notice("ob_end_clean", "delete"); return FALSE_V; }
    ob_end(false);
    return phpn_bool(true);
}
PHPN_BUILTIN(ob_end_flush) {
    (void)self_; (void)argc; (void)argv;
    if (!phpn_ob_level) { ob_notice("ob_end_flush", "delete and flush"); return FALSE_V; }
    ob_end(true);
    return phpn_bool(true);
}
PHPN_BUILTIN(ob_get_clean) {
    (void)self_; (void)argc; (void)argv;
    if (!phpn_ob_level) return FALSE_V;
    Value b = ob_buf[phpn_ob_level - 1];
    Value copy = phpn_str(b.s->data, b.len);
    ob_end(false);
    return copy;
}
PHPN_BUILTIN(ob_get_flush) {
    (void)self_; (void)argc; (void)argv;
    if (!phpn_ob_level) { ob_notice("ob_get_flush", "delete and flush"); return FALSE_V; }
    Value b = ob_buf[phpn_ob_level - 1];
    Value copy = phpn_str(b.s->data, b.len);
    ob_end(true);
    return copy;
}
PHPN_BUILTIN(ob_flush) {
    (void)self_; (void)argc; (void)argv;
    if (!phpn_ob_level) { ob_notice("ob_flush", "flush"); return FALSE_V; }
    int i = phpn_ob_level - 1;
    Value data = phpn_str_own_finish(ob_buf[i]);
    ob_buf[i] = phpn_str("", 0);
    Value out = ob_apply(i, data, OB_FLUSH);
    ob_write_level(i, out.s->data, out.len);
    return phpn_bool(true);
}
PHPN_BUILTIN(ob_clean) {
    (void)self_; (void)argc; (void)argv;
    if (!phpn_ob_level) { ob_notice("ob_clean", "delete"); return FALSE_V; }
    int i = phpn_ob_level - 1;
    Value data = phpn_str_own_finish(ob_buf[i]);
    ob_buf[i] = phpn_str("", 0);
    ob_apply(i, data, OB_CLEAN);
    return phpn_bool(true);
}
PHPN_BUILTIN(ob_implicit_flush) { (void)self_; (void)argc; (void)argv; return PHPN_NULL; }
PHPN_BUILTIN(ob_list_handlers) {
    (void)self_; (void)argc; (void)argv;
    Value r = phpn_arr((uint32_t)phpn_ob_level);
    for (int i = 0; i < phpn_ob_level; i++) {
        Value cb = ob_cb[i];
        Value name;
        if (cb.t == T_NULL) name = phpn_str_cstr("default output handler");
        else if (cb.t == T_STRING) name = cb;
        else if (cb.t == T_CLOSURE) name = phpn_str_cstr("Closure::__invoke");
        else if (cb.t == T_ARRAY && cb.a->count == 2) {
            Value o = phpn_dim_get(cb, phpn_int(0)), m = S(phpn_dim_get(cb, phpn_int(1)));
            Value cn = o.t == T_OBJECT ? phpn_str_cstr(o.o->cls->name) : S(o);
            Value parts[3] = {cn, phpn_str("::", 2), m};
            name = phpn_concat_n(3, parts);
        } else if (cb.t == T_OBJECT) {
            Value parts[2] = {phpn_str_cstr(cb.o->cls->name), phpn_str("::__invoke", 10)};
            name = phpn_concat_n(2, parts);
        } else name = phpn_str_cstr("???");
        phpn_arr_push(r.a, name);
    }
    return r;
}
PHPN_BUILTIN(ob_get_status) {
    (void)self_;
    bool full = argc > 0 && phpn_truthy(ARG(0));
    Value r = phpn_arr(4);
    for (int i = 0; i < phpn_ob_level; i++) {
        if (!full && i != phpn_ob_level - 1) continue;
        Value e = phpn_arr(8);
        Value hn = ob_cb[i].t == T_NULL ? phpn_str_cstr("default output handler") : ob_cb[i].t == T_STRING ? ob_cb[i] : phpn_str_cstr("Closure::__invoke");
        phpn_arr_set(e.a, phpn_str_cstr("name"), hn);
        phpn_arr_set(e.a, phpn_str_cstr("type"), phpn_int(ob_cb[i].t == T_NULL ? 0 : 1));
        phpn_arr_set(e.a, phpn_str_cstr("flags"), phpn_int(112 | (ob_started[i] ? 0x1000 : 0)));
        phpn_arr_set(e.a, phpn_str_cstr("level"), phpn_int(i));
        phpn_arr_set(e.a, phpn_str_cstr("chunk_size"), phpn_int(ob_chunk[i]));
        phpn_arr_set(e.a, phpn_str_cstr("buffer_size"), phpn_int(ob_chunk[i] > 1 ? ob_chunk[i] : 16384));
        phpn_arr_set(e.a, phpn_str_cstr("buffer_used"), phpn_int(ob_buf[i].len));
        if (!full) return e;
        phpn_arr_push(r.a, e);
    }
    return r;
}
PHPN_BUILTIN(flush) { (void)self_; (void)argc; (void)argv; if (!phpn_ob_level) fflush(stdout); return PHPN_NULL; }
PHPN_BUILTIN(output_add_rewrite_var) { (void)self_; (void)argc; (void)argv; return FALSE_V; }

/* ===================== error handlers ===================== */

#define EH_MAX 64
static Value eh_cb[EH_MAX];
static int64_t eh_mask[EH_MAX];
static int eh_n = 0; /* stack depth; the active handler is eh_cb[eh_n - 1] (null = PHP's own) */
static int eh_busy = 0;
static Value xh_cb[EH_MAX];
static int xh_n = 0;
static Value sd_cb[256];
static Value sd_args[256];
static int sd_n = 0;
static bool eh_roots;
static int last_err_type, last_err_loc;
static Value last_err_msg, last_err_trace;
static bool last_err_rooted;
int64_t phpn_error_level = 30719; /* E_ALL: PHP 8.4 dropped E_STRICT from it */
static int display_errors = 1;

static void eh_init_roots(void) {
    if (eh_roots) return;
    eh_roots = true;
    phpn_gc_add_root(eh_cb, sizeof eh_cb);
    phpn_gc_add_root(xh_cb, sizeof xh_cb);
    phpn_gc_add_root(sd_cb, sizeof sd_cb);
    phpn_gc_add_root(sd_args, sizeof sd_args);
}

static const char *level_name(int level) {
    switch (level) {
    case 1: case 16: case 64: case 256: case 4096: return "Fatal error";
    case 8: case 1024: return "Notice";
    case 8192: case 16384: return "Deprecated";
    default: return "Warning";
    }
}

void phpn_error_last_set(int level, const char *msg, size_t len, int loc, Value trace) {
    if (!last_err_rooted) {
        last_err_rooted = true;
        phpn_gc_add_root(&last_err_msg, sizeof(Value));
        phpn_gc_add_root(&last_err_trace, sizeof(Value));
    }
    last_err_type = level;
    last_err_msg = phpn_str(msg, len);
    last_err_loc = loc;
    last_err_trace = trace;
}

/* An error/warning/notice: the user's handler (set_error_handler) gets it first.
 * Returns 2 if the handler took it, 1 if it must not be shown (@, error_reporting, display_errors), 0 to print it.
 * loc: phpn_line-style location (file << PHPN_LOC_SHIFT | line). */
int phpn_error_dispatch(int level, const char *msg, size_t len, int loc) {
    if (eh_n > 0 && eh_cb[eh_n - 1].t != T_NULL && (eh_mask[eh_n - 1] & level) && !eh_busy) {
        Value args[4] = {phpn_int(level), phpn_str(msg, len), phpn_str_cstr(phpn_files[PHPN_LOC_FILE(loc)]), phpn_int(PHPN_LOC_LINE(loc))};
        Value cb = eh_cb[eh_n - 1];
        eh_busy++;
        PTry tr;
        PHPN_TRY(tr);
        if (PHPN_SETJMP(tr.jb) == 0) {
            Value r = phpn_call_value(cb, 4, args);
            phpn_try_top = tr.prev;
            eh_busy--;
            if (!(r.t == T_BOOL && r.i == 0)) return 2;
        } else {
            /* the handler threw (ErrorException pattern): rethrow to the caller's try */
            phpn_try_top = tr.prev;
            eh_busy--;
            phpn_throw(phpn_exception);
        }
    }
    /* error_get_last(): an error no handler took, shown or not */
    phpn_error_last_set(level, msg, len, loc, PHPN_NULL);
    if (phpn_silence && level != 256) return 1;
    if (!(phpn_error_level & level) || !display_errors) return 1;
    return 0;
}

PHPN_BUILTIN(error_get_last) {
    (void)self_; (void)argc; (void)argv;
    if (!last_err_type) return PHPN_NULL;
    Value r = phpn_arr(4);
    phpn_arr_set(r.a, phpn_str_cstr("type"), phpn_int(last_err_type));
    phpn_arr_set(r.a, phpn_str_cstr("message"), last_err_msg);
    phpn_arr_set(r.a, phpn_str_cstr("file"), phpn_str_cstr(phpn_files[PHPN_LOC_FILE(last_err_loc)]));
    phpn_arr_set(r.a, phpn_str_cstr("line"), phpn_int(PHPN_LOC_LINE(last_err_loc)));
    if (last_err_trace.t == T_ARRAY) phpn_arr_set(r.a, phpn_str_cstr("trace"), last_err_trace); /* fatal_error_backtraces */
    return r;
}
PHPN_BUILTIN(error_clear_last) {
    (void)self_; (void)argc; (void)argv;
    last_err_type = 0;
    last_err_msg = last_err_trace = PHPN_NULL;
    return PHPN_NULL;
}

void phpn_error(int level, const char *msg) {
    if (phpn_error_dispatch(level, msg, strlen(msg), phpn_line)) return;
    if (level & 4433) { phpn_print_fatal(level, msg, strlen(msg), phpn_line); return; } /* E_ERROR, E_USER_ERROR, ... */
    phpn_print_error_loc(level_name(level), msg, strlen(msg), phpn_line);
}

PHPN_BUILTIN(set_error_handler) {
    (void)self_;
    eh_init_roots();
    Value prev = eh_n > 0 ? eh_cb[eh_n - 1] : PHPN_NULL;
    if (HAS(0) && !phpn_is_callable_value(ARG(0)))
        phpn_throwf(&cls_TypeError, "set_error_handler(): Argument #1 ($callback) must be a valid callback or null");
    if (eh_n >= EH_MAX) memmove(eh_cb, eh_cb + 1, sizeof(Value) * (--eh_n)), memmove(eh_mask, eh_mask + 1, sizeof(int64_t) * eh_n);
    eh_cb[eh_n] = HAS(0) ? ARG(0) : PHPN_NULL;
    eh_mask[eh_n] = argc > 1 ? phpn_to_int(ARG(1)) : 30719;
    eh_n++;
    return prev;
}
PHPN_BUILTIN(restore_error_handler) {
    (void)self_; (void)argc; (void)argv;
    if (eh_n > 0) { eh_n--; eh_cb[eh_n] = PHPN_NULL; }
    return phpn_bool(true);
}
PHPN_BUILTIN(set_exception_handler) {
    (void)self_;
    eh_init_roots();
    Value prev = xh_n > 0 ? xh_cb[xh_n - 1] : PHPN_NULL;
    if (HAS(0) && !phpn_is_callable_value(ARG(0)))
        phpn_throwf(&cls_TypeError, "set_exception_handler(): Argument #1 ($callback) must be a valid callback or null");
    if (xh_n >= EH_MAX) memmove(xh_cb, xh_cb + 1, sizeof(Value) * (--xh_n));
    xh_cb[xh_n++] = HAS(0) ? ARG(0) : PHPN_NULL;
    return prev;
}
PHPN_BUILTIN(restore_exception_handler) {
    (void)self_; (void)argc; (void)argv;
    if (xh_n > 0) { xh_n--; xh_cb[xh_n] = PHPN_NULL; }
    return phpn_bool(true);
}

/* get_error_handler() / get_exception_handler() (PHP 8.5): the active handler or null */
PHPN_BUILTIN(get_error_handler) {
    (void)self_; (void)argc; (void)argv;
    return eh_n > 0 ? eh_cb[eh_n - 1] : PHPN_NULL;
}
PHPN_BUILTIN(get_exception_handler) {
    (void)self_; (void)argc; (void)argv;
    return xh_n > 0 ? xh_cb[xh_n - 1] : PHPN_NULL;
}

/* an exception nobody caught: the handler from set_exception_handler(), if any; true if it ran */
bool phpn_uncaught_handler(Value ex) {
    if (xh_n == 0 || xh_cb[xh_n - 1].t == T_NULL) return false;
    Value cb = xh_cb[xh_n - 1];
    xh_cb[xh_n - 1] = PHPN_NULL; /* an exception thrown by the handler is fatal */
    phpn_call_value(cb, 1, &ex);
    return true;
}

PHPN_BUILTIN(register_shutdown_function) {
    (void)self_;
    eh_init_roots();
    if (!phpn_is_callable_value(ARG(0)))
        phpn_throwf(&cls_TypeError, "register_shutdown_function(): Argument #1 ($callback) must be a valid callback");
    if (sd_n >= 256) return FALSE_V;
    Value args = phpn_arr((uint32_t)(argc > 1 ? argc - 1 : 0));
    for (int i = 1; i < argc; i++) phpn_arr_push(args.a, ARG(i));
    sd_cb[sd_n] = ARG(0);
    sd_args[sd_n] = args;
    sd_n++;
    return PHPN_NULL;
}

/* end of the script (normal end, exit(), uncaught exception): shutdown functions, then output buffers */
static int shutting_down = 0;
void phpn_run_shutdown(void) {
    if (shutting_down) return;
    shutting_down = 1;
    for (int i = 0; i < sd_n; i++) {
        Value a = sd_args[i];
        phpn_call_value(sd_cb[i], (int)a.a->count, phpn_args_buf(a));
    }
}

PHPN_BUILTIN(error_reporting) {
    (void)self_;
    int64_t old = phpn_error_level;
    /* inside a handler for an @-silenced error PHP reports only the fatal levels */
    if (phpn_silence) old &= 4437;
    if (argc > 0 && ARG(0).t != T_NULL) {
        phpn_error_level = phpn_to_int(ARG(0));
        if (phpn_silence) { phpn_silence = 0; phpn_silence_epoch++; }
    }
    return phpn_int(old);
}

/* ===================== ini_get / ini_set (a few settings) ===================== */

/* def: the starting value; value: what ini_set() put there (malloc'd), NULL while it is the starting value */
static struct { const char *name; const char *def; char *value; } INI[] = {
    {"display_errors", "1"}, {"error_reporting", "30719"}, {"date.timezone", "UTC"}, {"precision", "14"},
    {"serialize_precision", "-1"}, {"memory_limit", "-1"}, {"max_execution_time", "0"}, {"default_charset", "UTF-8"},
    {"output_buffering", "0"}, {"implicit_flush", "1"}, {"zend.assertions", "-1"}, {"log_errors", "0"},
    {"html_errors", "0"}, {"default_socket_timeout", "60"}, {"user_agent", ""}, {"error_log", ""},
    {"short_open_tag", "0"}, {"auto_detect_line_endings", "0"}, {"mbstring.language", "neutral"},
    {"session.save_handler", "files"}, {"upload_max_filesize", "2M"}, {"post_max_size", "8M"}, {"allow_url_fopen", "1"},
    {"assert.active", "1"}, {"pcre.backtrack_limit", "1000000"}, {"pcre.jit", "1"}, {"unserialize_max_depth", "4096"},
    {"zend.exception_ignore_args", "1"}, {"zend.exception_string_param_max_len", "0"}, {"assert.exception", "1"},
    {"assert.warning", "1"}, {"assert.bail", "0"}, {"assert.callback", ""}, {"fiber.stack_size", ""},
    {"include_path", ".:/usr/share/php"},
    {"internal_encoding", ""}, {"input_encoding", ""}, {"output_encoding", ""}, {"mbstring.internal_encoding", ""},
    {"mbstring.substitute_character", ""}, {"mbstring.detect_order", ""}, {"mbstring.http_input", ""},
    {"mbstring.http_output", ""}, {"mbstring.strict_detection", "0"}, {"mbstring.encoding_translation", "0"},
    {"mbstring.http_output_conv_mimetypes", "^(text/|application/xhtml\\+xml)"}, {"mbstring.regex_stack_limit", "100000"},
    {"mbstring.regex_retry_limit", "1000000"}, {"fatal_error_backtraces", "1"},
};

/* "8M", "512K", "1G" or bytes, as PHP reads a size setting */
static size_t ini_bytes(const char *v) {
    char *end;
    double n = strtod(v, &end);
    while (*end == ' ') end++;
    switch (*end) {
    case 'k': case 'K': n *= 1024; break;
    case 'm': case 'M': n *= 1024 * 1024; break;
    case 'g': case 'G': n *= 1024.0 * 1024 * 1024; break;
    }
    return n > 0 ? (size_t)n : 0;
}

static const char *ini_val(size_t i) { return INI[i].value ? INI[i].value : INI[i].def; }
static void ini_store(size_t i, const char *s, size_t n) {
    char *p = realloc(INI[i].value, n + 1);
    if (!p) return;
    memcpy(p, s, n);
    p[n] = 0;
    INI[i].value = p;
}

/* the settings phpn's runtime reads: the C variables behind them */
static void ini_apply(int i) {
    const char *name = INI[i].name, *val = ini_val((size_t)i);
    bool on = !(val[0] == 0 || strcmp(val, "0") == 0 || strcasecmp(val, "off") == 0 || strcasecmp(val, "false") == 0
                || strcasecmp(val, "no") == 0 || strcasecmp(val, "none") == 0);
    if (strcmp(name, "display_errors") == 0) display_errors = on;
    else if (strcmp(name, "precision") == 0) phpn_precision = atoi(val);
    else if (strcmp(name, "serialize_precision") == 0) phpn_serialize_precision = atoi(val);
    else if (strcmp(name, "zend.exception_ignore_args") == 0) phpn_exception_ignore_args = on;
    else if (strcmp(name, "zend.exception_string_param_max_len") == 0) phpn_exception_string_param_max_len = atoi(val);
    else if (strcmp(name, "zend.assertions") == 0) phpn_assertions = atoi(val);
    else if (strcmp(name, "fiber.stack_size") == 0) phpn_fiber_stack_size = ini_bytes(val);
    else if (strcmp(name, "fatal_error_backtraces") == 0) phpn_fatal_backtraces = on;
}
/* the starting values of the settings the build decides (zend.assertions, see CodeGen) */
static void ini_init(void) {
    static bool done;
    if (done) return;
    done = true;
    for (size_t i = 0; i < sizeof INI / sizeof *INI; i++) {
        char b[32];
        b[0] = 0;
        if (strcmp(INI[i].name, "zend.exception_ignore_args") == 0) strcpy(b, phpn_exception_ignore_args ? "1" : "0");
        else if (strcmp(INI[i].name, "zend.exception_string_param_max_len") == 0) snprintf(b, sizeof b, "%d", phpn_exception_string_param_max_len);
        else if (strcmp(INI[i].name, "zend.assertions") == 0) snprintf(b, sizeof b, "%d", phpn_assertions);
        else if (strcmp(INI[i].name, "fiber.stack_size") == 0 && phpn_fiber_stack_size) snprintf(b, sizeof b, "%zu", phpn_fiber_stack_size);
        else if (strcmp(INI[i].name, "fatal_error_backtraces") == 0) strcpy(b, phpn_fatal_backtraces ? "1" : "0");
        if (b[0]) { char *d = strdup(b); if (d) INI[i].def = d; }
    }
}

/* the current value of a setting of the table (NULL if it has none) */
const char *phpn_ini_str(const char *name) {
    ini_init();
    for (size_t i = 0; i < sizeof INI / sizeof *INI; i++)
        if (strcmp(INI[i].name, name) == 0) return ini_val(i);
    return NULL;
}

static int ini_find(Value n) {
    ini_init();
    for (size_t i = 0; i < sizeof INI / sizeof *INI; i++)
        if (strlen(INI[i].name) == n.len && memcmp(INI[i].name, n.s->data, n.len) == 0) return (int)i;
    return -1;
}
PHPN_BUILTIN(date_default_timezone_get);
PHPN_BUILTIN(date_default_timezone_set);

PHPN_BUILTIN(ini_get) {
    (void)self_; (void)argc;
    Value n = S(ARG(0));
    int i = ini_find(n);
    if (i < 0) return FALSE_V;
    if (strcmp(INI[i].name, "error_reporting") == 0) {
        char b[32];
        snprintf(b, sizeof b, "%lld", (long long)phpn_error_level);
        return phpn_str_cstr(b);
    }
    return phpn_str_cstr(ini_val((size_t)i));
}
PHPN_BUILTIN(ini_set) {
    (void)self_; (void)argc;
    Value n = S(ARG(0));
    int i = ini_find(n);
    if (i < 0) return FALSE_V;
    Value old = phpn_b_ini_get(NULL, 1, argv);
    Value v = ARG(1).t == T_BOOL ? phpn_str_cstr(ARG(1).i ? "1" : "") : ARG(1).t == T_NULL ? phpn_str("", 0) : S(ARG(1));
    const char *name = INI[i].name;
    if (strcmp(name, "zend.assertions") == 0) {
        char nb[32];
        snprintf(nb, sizeof nb, "%.*s", (int)(v.len < 31 ? v.len : 31), v.s->data);
        if ((phpn_assertions < 0) != (atoi(nb) < 0)) {
            /* compiled in or out when the program was built, as PHP compiles at startup */
            phpn_warn("zend.assertions may be completely enabled or disabled only in php.ini");
            return FALSE_V;
        }
    }
    if (strcmp(name, "memory_limit") == 0) {
        char nb[64];
        snprintf(nb, sizeof nb, "%.*s", (int)(v.len < 63 ? v.len : 63), v.s->data);
        double d = strtod(nb, NULL);
        size_t lim = d < 0 ? SIZE_MAX : ini_bytes(nb);
        if (!phpn_gc_set_limit(lim)) {
            phpn_warn("Failed to set memory limit to %zu bytes (Current memory usage is %zu bytes)", lim, phpn_gc_live());
            return FALSE_V;
        }
    }
    if (strcmp(name, "mbstring.encoding_translation") == 0) return FALSE_V; /* PHP_INI_SYSTEM | PHP_INI_PERDIR */
    char *prev = INI[i].value;
    INI[i].value = NULL;
    ini_store((size_t)i, v.s->data, v.len);
    if ((strncmp(name, "mbstring.", 9) == 0 || strcmp(name, "internal_encoding") == 0 || strcmp(name, "input_encoding") == 0
         || strcmp(name, "output_encoding") == 0 || strcmp(name, "default_charset") == 0)
        && !phpn_mb_ini_set(name, v.s->data, v.len)) {
        free(INI[i].value);
        INI[i].value = prev; /* refused: the old value stays */
        return FALSE_V;
    }
    free(prev);
    ini_apply(i);
    if (strcmp(name, "error_reporting") == 0) {
        phpn_error_level = phpn_to_int(v);
    } else if (strcmp(name, "date.timezone") == 0) {
        Value a[1] = {v};
        phpn_b_date_default_timezone_set(NULL, 1, a);
    }
    return old;
}
static bool ini_on(const char *name) {
    for (size_t i = 0; i < sizeof INI / sizeof *INI; i++)
        if (strcmp(INI[i].name, name) == 0) {
            const char *v = ini_val(i);
            return !(v[0] == 0 || strcmp(v, "0") == 0 || strcasecmp(v, "off") == 0 || strcasecmp(v, "false") == 0);
        }
    return false;
}

Value phpn_assert(Value cond, Value desc) {
    if (!ini_on("assert.active")) return phpn_bool(true);
    static const PFnInfo fi = {"assert", NULL, NULL, 1};
    Value args[2] = {cond, desc};
    PHPN_BUILTIN_FRAME(&fi, 2, args);
    if (desc.t == T_OBJECT && !phpn_instanceof(desc, &cls_Throwable))
        phpn_throwf(&cls_TypeError, "assert(): Argument #2 ($description) must be of type Throwable|string|null, %s given", phpn_value_name(desc));
    if (phpn_truthy(cond)) return phpn_bool(true);
    if (desc.t == T_OBJECT) phpn_throw(desc);
    Value msg = desc.t == T_NULL ? phpn_str("", 0) : phpn_to_str(desc);
    if (ini_on("assert.exception")) {
        PClass *cls = phpn_class_find("AssertionError", 14);
        if (!cls) phpn_throwf(&cls_Error, "Class \"AssertionError\" not found");
        Value a[2] = {msg, phpn_int(1)}; /* code E_ERROR, as PHP */
        Value ex = phpn_new(cls);
        if (cls->ctor) cls->ctor(ex, cls, 2, a);
        phpn_throw(ex);
    }
    if (ini_on("assert.warning")) phpn_warn("assert(): %.*s failed", (int)msg.len, desc.t == T_NULL ? "Assertion" : msg.s->data);
    return phpn_bool(false);
}

PHPN_BUILTIN(ini_restore) {
    (void)self_; (void)argc;
    int i = ini_find(S(ARG(0)));
    if (i >= 0 && strcmp(INI[i].name, "error_reporting") != 0 && strcmp(INI[i].name, "date.timezone") != 0) {
        free(INI[i].value);
        INI[i].value = NULL;
        ini_apply(i);
    }
    return PHPN_NULL;
}
/* ini_parse_quantity(): Zend/zend_ini.c zend_ini_parse_quantity() (signed), its warnings without a function name */
static void q_escape(Value *out, const char *s, size_t l) {
    for (size_t i = 0; i < l; i++) {
        unsigned char c = (unsigned char)s[i];
        char b[5];
        if (c < 32 || c == '\\' || c > 126) {
            const char *e = c == '\n' ? "\\n" : c == '\r' ? "\\r" : c == '\t' ? "\\t" : c == '\f' ? "\\f" : c == '\v' ? "\\v"
                          : c == '\\' ? "\\\\" : c == 27 ? "\\e" : NULL;
            if (!e) { snprintf(b, sizeof b, "\\x%X%X", c >> 4, c & 15); e = b; }
            phpn_concat_assign(out, phpn_str_cstr(e));
        } else phpn_concat_assign(out, phpn_str((const char *)&s[i], 1));
    }
}
static bool q_ws(char c) { return c == ' ' || c == '\t' || c == '\n' || c == '\r' || c == '\v' || c == '\f'; }
PHPN_BUILTIN(ini_parse_quantity) {
    (void)self_; (void)argc;
    Value v = S(phpn_deref(ARG(0)));
    char *str = phpn_alloc_atomic(v.len + 1);
    memcpy(str, v.s->data, v.len);
    str[v.len] = 0;
    const char *end = str + v.len, *digits = str;
    Value esc = phpn_str("", 0);
    q_escape(&esc, str, v.len);
#define QWARN(...) do { char m_[1024]; snprintf(m_, sizeof m_, __VA_ARGS__); phpn_error(2, m_); } while (0)
    while (digits < end && q_ws(*digits)) digits++;
    while (digits < end && q_ws(end[-1])) end--;
    if (digits == end) return phpn_int(0);
    bool neg = false, overflow = false;
    if (digits[0] == '+') digits++;
    else if (digits[0] == '-') { neg = true; digits++; }
    if (!isdigit((unsigned char)digits[0])) {
        QWARN("Invalid quantity \"%.*s\": no valid leading digits, interpreting as \"0\" for backwards compatibility", (int)esc.len, esc.s->data);
        return phpn_int(0);
    }
    int base = 0;
    if (digits[0] == '0' && !isdigit((unsigned char)digits[1])) {
        if (digits + 1 == end) return phpn_int(0);
        switch (digits[1]) {
        case 'g': case 'G': case 'm': case 'M': case 'k': case 'K': goto evaluation;
        case 'x': case 'X': base = 16; break;
        case 'o': case 'O': base = 8; break;
        case 'b': case 'B': base = 2; break;
        default:
            QWARN("Invalid prefix \"0%c\", interpreting as \"0\" for backwards compatibility", digits[1]);
                return phpn_int(0);
        }
        digits += 2;
        /* strtoull() would accept whitespace, a sign or another prefix here */
        if (digits == end || q_ws(*digits) || *digits == '+' || *digits == '-'
            || (digits[0] == '0' && (digits[1] == 'x' || digits[1] == 'X' || ((digits[1] == 'b' || digits[1] == 'B') && base != 16) || digits[1] == 'o' || digits[1] == 'O'))) {
            QWARN("Invalid quantity \"%.*s\": no digits after base prefix, interpreting as \"0\" for backwards compatibility", (int)esc.len, esc.s->data);
                return phpn_int(0);
        }
    }
evaluation:;
    char *dend;
    errno = 0;
    unsigned long long r = strtoull(digits, &dend, base);
    if (errno == ERANGE) overflow = true;
    else if (neg && r == (unsigned long long)INT64_MAX + 1) r = 0ull - r;
    else if ((int64_t)r < 0) overflow = true;
    else if (neg) r = 0ull - r;
    if (dend == digits) {
        QWARN("Invalid quantity \"%.*s\": no valid leading digits, interpreting as \"0\" for backwards compatibility", (int)esc.len, esc.s->data);
        return phpn_int(0);
    }
    const char *de = dend;
    while (de < end && q_ws(*de)) de++;
    if (de != end) {
        int64_t factor;
        switch (end[-1]) {
        case 'g': case 'G': factor = 1 << 30; break;
        case 'm': case 'M': factor = 1 << 20; break;
        case 'k': case 'K': factor = 1 << 10; break;
        default: {
            Value in = phpn_str("", 0), ch = phpn_str("", 0);
            q_escape(&in, str, (size_t)(de - str));
            q_escape(&ch, end - 1, 1);
            QWARN("Invalid quantity \"%.*s\": unknown multiplier \"%.*s\", interpreting as \"%.*s\" for backwards compatibility",
                  (int)esc.len, esc.s->data, (int)ch.len, ch.s->data, (int)in.len, in.s->data);
                return phpn_int((int64_t)r);
        }
        }
        if (!overflow) {
            int64_t sr = (int64_t)r;
            overflow = sr > 0 ? sr > INT64_MAX / factor : sr < INT64_MIN / factor;
        }
        r *= (unsigned long long)factor;
        if (de != end - 1) {
            Value in = phpn_str("", 0), ch = phpn_str("", 0);
            q_escape(&in, str, (size_t)(de - str));
            q_escape(&ch, end - 1, 1);
            QWARN("Invalid quantity \"%.*s\", interpreting as \"%.*s%.*s\" for backwards compatibility",
                  (int)esc.len, esc.s->data, (int)in.len, in.s->data, (int)ch.len, ch.s->data);
                return phpn_int((int64_t)r);
        }
    }
    if (overflow) {
        QWARN("Invalid quantity \"%.*s\": value is out of range, using overflow result for backwards compatibility", (int)esc.len, esc.s->data);
    }
#undef QWARN
    return phpn_int((int64_t)r);
}

PHPN_BUILTIN(get_include_path) {
    (void)self_; (void)argc; (void)argv;
    Value n = phpn_str_cstr("include_path");
    return phpn_b_ini_get(NULL, 1, &n);
}
PHPN_BUILTIN(set_include_path) {
    (void)self_; (void)argc;
    Value p = S(phpn_deref(ARG(0)));
    if (p.len == 0) return FALSE_V;
    Value a[2] = {phpn_str_cstr("include_path"), p};
    return phpn_b_ini_set(NULL, 2, a);
}
PHPN_BUILTIN(set_time_limit) { (void)self_; (void)argc; (void)argv; return phpn_bool(true); }
