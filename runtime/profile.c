/*
 * Sampling profiler: PHPN_PROFILE=out.folded ./program
 *
 * Every PHP function already pushes a frame on phpn_frames (stack traces), so a SIGPROF timer only has to read that
 * array: the handler walks the current stack into a call tree kept in memory mapped at startup, and at exit the tree
 * is written as folded stacks ("{main};handle;render 42" — flamegraph.pl / speedscope / phpn profile) plus
 * out.folded.lines (samples per PHP source line).
 *
 * Off (no PHPN_PROFILE): one getenv() at startup, nothing else — no timer, no memory, no per-call work.
 * PHPN_PROFILE_HZ: sampling rate (default 997 per second of CPU time).
 */
#include "phpn.h"

#if !defined(_WIN32) && !defined(__EMSCRIPTEN__)
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <sys/mman.h>
#include <sys/time.h>

#define PROF_NODES 65536   /* call tree nodes */
#define PROF_LINES 8192    /* source line table (power of 2) */
#define PROF_MAX_DEPTH 512 /* deeper stacks are cut at the outermost 512 frames */

typedef struct { const PFnInfo *fi; int parent, child, sibling; unsigned self; } ProfNode;
typedef struct { int line; const PFnInfo *fi; unsigned n; } ProfLine;

static ProfNode *prof_nodes;
static ProfLine *prof_lines;
static int prof_n = 1;  /* node 0 = {main} */
static volatile unsigned long prof_samples, prof_lost;
static const char *prof_out;

static void prof_tick(int sig) {
    (void)sig;
    int depth = phpn_depth;
    if (depth > PROF_MAX_DEPTH) depth = PROF_MAX_DEPTH;
    int cur = 0;
    for (int d = 0; d < depth; d++) {
        const PFnInfo *fi = phpn_frames[d].fi;
        int c = prof_nodes[cur].child;
        while (c && prof_nodes[c].fi != fi) c = prof_nodes[c].sibling;
        if (!c) {
            if (prof_n >= PROF_NODES) { prof_lost++; break; }
            c = prof_n++;
            prof_nodes[c].fi = fi;
            prof_nodes[c].parent = cur;
            prof_nodes[c].sibling = prof_nodes[cur].child;
            prof_nodes[cur].child = c;
        }
        cur = c;
    }
    prof_nodes[cur].self++;
    prof_samples++;
    /* per line: the innermost frame's current statement */
    int line = phpn_line;
    const PFnInfo *fi = depth > 0 ? phpn_frames[depth - 1].fi : NULL;
    unsigned h = ((unsigned)line * 2654435761u) & (PROF_LINES - 1);
    for (int i = 0; i < PROF_LINES; i++, h = (h + 1) & (PROF_LINES - 1)) {
        if (prof_lines[h].n == 0) { prof_lines[h].line = line; prof_lines[h].fi = fi; prof_lines[h].n = 1; break; }
        if (prof_lines[h].line == line && prof_lines[h].fi == fi) { prof_lines[h].n++; break; }
    }
}

static void prof_name(FILE *f, const PFnInfo *fi) {
    if (!fi) { fputs("{main}", f); return; }
    if (fi->cls) fprintf(f, "%s%s", fi->cls, fi->type ? fi->type : "::");
    fputs(fi->fn ? fi->fn : "?", f);
}

static void prof_path(FILE *f, int n) {
    if (n == 0) { fputs("{main}", f); return; }
    prof_path(f, prof_nodes[n].parent);
    fputc(';', f);
    prof_name(f, prof_nodes[n].fi);
}

static void prof_write(void) {
    struct itimerval off = {{0, 0}, {0, 0}};
    setitimer(ITIMER_PROF, &off, NULL);
    signal(SIGPROF, SIG_IGN);
    FILE *f = fopen(prof_out, "w");
    if (!f) { fprintf(stderr, "phpn: cannot write profile %s\n", prof_out); return; }
    for (int i = 0; i < prof_n; i++) {
        if (!prof_nodes[i].self) continue;
        prof_path(f, i);
        fprintf(f, " %u\n", prof_nodes[i].self);
    }
    fclose(f);
    size_t len = strlen(prof_out);
    char *lp = malloc(len + 7);
    if (!lp) return;
    memcpy(lp, prof_out, len);
    memcpy(lp + len, ".lines", 7);
    f = fopen(lp, "w");
    free(lp);
    if (!f) return;
    fprintf(f, "# samples=%lu lost=%lu hz=%s\n", prof_samples, prof_lost, getenv("PHPN_PROFILE_HZ") ? getenv("PHPN_PROFILE_HZ") : "997");
    for (int i = 0; i < PROF_LINES; i++) {
        if (!prof_lines[i].n) continue;
        int fidx = (int)PHPN_LOC_FILE(prof_lines[i].line), ln = PHPN_LOC_LINE(prof_lines[i].line);
        fprintf(f, "%u\t", prof_lines[i].n);
        prof_name(f, prof_lines[i].fi);
        fprintf(f, "\t%s:%d\n", phpn_files[fidx], ln);
    }
    fclose(f);
}

__attribute__((constructor)) static void prof_start(void) {
    const char *out = getenv("PHPN_PROFILE");
    if (!out || !*out) return;
    prof_nodes = mmap(NULL, sizeof(ProfNode) * PROF_NODES, PROT_READ | PROT_WRITE, MAP_PRIVATE | MAP_ANONYMOUS, -1, 0);
    prof_lines = mmap(NULL, sizeof(ProfLine) * PROF_LINES, PROT_READ | PROT_WRITE, MAP_PRIVATE | MAP_ANONYMOUS, -1, 0);
    if (prof_nodes == MAP_FAILED || prof_lines == MAP_FAILED) return;
    prof_out = out;
    int hz = getenv("PHPN_PROFILE_HZ") ? atoi(getenv("PHPN_PROFILE_HZ")) : 997;
    if (hz < 1) hz = 997;
    struct sigaction sa;
    memset(&sa, 0, sizeof sa);
    sa.sa_handler = prof_tick;
    sa.sa_flags = SA_RESTART;
    sigemptyset(&sa.sa_mask);
    sigaction(SIGPROF, &sa, NULL);
    atexit(prof_write);
    struct itimerval it;
    it.it_interval.tv_sec = 0;
    it.it_interval.tv_usec = 1000000 / hz;
    if (it.it_interval.tv_usec == 0) it.it_interval.tv_usec = 1;
    it.it_value = it.it_interval;
    setitimer(ITIMER_PROF, &it, NULL);
}
#endif
