/* A stand-in for the app library (libphpnapp.so) in tests/android_dev: behaves like ui_android.c towards the dev
 * loader — registers callbacks in onCreate, its "program" runs on its own thread, restores and saves a counter in
 * PHPN_DEV_STATE (taps = onWindowFocusChanged), and finishes shortly after onDestroy. Built as v1, v2, v3 (-DNAME). */
#include <android/native_activity.h>
#include <pthread.h>
#include <stdbool.h>
#include <stdio.h>
#include <stdlib.h>
#include <unistd.h>

static int creates; /* fresh for every load of the library */
static int taps;
static bool destroyed, finished;
static pthread_mutex_t mu = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t cv = PTHREAD_COND_INITIALIZER;

#define SAY(...) do { printf(NAME ": " __VA_ARGS__); printf("\n"); fflush(stdout); } while (0)

static void save(void) {
    FILE *f = fopen(getenv("PHPN_DEV_STATE"), "w");
    if (f) { fprintf(f, "%d", taps); fclose(f); }
}

static void *program(void *arg) {
    (void)arg;
    FILE *f = fopen(getenv("PHPN_DEV_STATE"), "r");
    if (f) { if (fscanf(f, "%d", &taps) != 1) taps = 0; fclose(f); }
    SAY("program starts, taps=%d", taps);
    pthread_mutex_lock(&mu);
    while (!destroyed) pthread_cond_wait(&cv, &mu);
    pthread_mutex_unlock(&mu);
    usleep(50000); /* "close" handled, state saved, runtime shut down */
    save();
    SAY("program ends, taps=%d", taps);
    finished = true;
    return NULL;
}

static void on_resume(ANativeActivity *a) { (void)a; SAY("resume"); }
static void on_focus(ANativeActivity *a, int f) { (void)a; (void)f; taps++; save(); SAY("tap, taps=%d", taps); }
static void on_win(ANativeActivity *a, ANativeWindow *w) { (void)a; SAY("window %p", (void *)w); }
static void on_win_gone(ANativeActivity *a, ANativeWindow *w) { (void)a; SAY("window gone %p", (void *)w); }
static void on_rect(ANativeActivity *a, const ARect *r) { (void)a; SAY("rect %d,%d,%d,%d", r->left, r->top, r->right, r->bottom); }
static void on_queue(ANativeActivity *a, AInputQueue *q) { (void)a; SAY("queue %p", (void *)q); }
static void on_queue_gone(ANativeActivity *a, AInputQueue *q) { (void)a; SAY("queue gone %p", (void *)q); }
static void on_destroy(ANativeActivity *a) {
    (void)a;
    SAY("destroy");
    pthread_mutex_lock(&mu);
    destroyed = true;
    pthread_cond_signal(&cv);
    pthread_mutex_unlock(&mu);
}

bool phpn_dev_finished(void) { return finished; }

void ANativeActivity_onCreate(ANativeActivity *a, void *saved, size_t n) {
    (void)saved; (void)n;
    a->callbacks->onResume = on_resume;
    a->callbacks->onWindowFocusChanged = on_focus;
    a->callbacks->onNativeWindowCreated = on_win;
    a->callbacks->onNativeWindowDestroyed = on_win_gone;
    a->callbacks->onInputQueueCreated = on_queue;
    a->callbacks->onInputQueueDestroyed = on_queue_gone;
    a->callbacks->onDestroy = on_destroy;
    a->callbacks->onContentRectChanged = on_rect;
    SAY("create #%d", ++creates);
    if (creates > 1) return;
    pthread_t t;
    pthread_create(&t, NULL, program, NULL);
    pthread_detach(t);
}
