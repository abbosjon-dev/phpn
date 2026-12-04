/* tests/android_dev: drives runtime/android/dev_loader.c on Linux (mock NDK headers in mock/) like the Android
 * framework would — the main thread delivers activity callbacks and runs the looper callback; commands on stdin:
 *   start | window | tap | wait <build> | ls | quit */
#include "../../runtime/android/dev_loader.c"

#include <poll.h>
#include <sys/time.h>

static int looper_fd = -1;
static ALooper_callbackFunc looper_cb;
ALooper *ALooper_forThread(void) { return (ALooper *)&looper_fd; }
int ALooper_addFd(ALooper *l, int fd, int ident, int events, ALooper_callbackFunc cb, void *data) {
    (void)l; (void)ident; (void)events; (void)data;
    looper_fd = fd;
    looper_cb = cb;
    return 1;
}
void ANativeActivity_finish(ANativeActivity *a) { (void)a; printf("finish\n"); fflush(stdout); }

static double now(void) {
    struct timeval tv;
    gettimeofday(&tv, NULL);
    return tv.tv_sec + tv.tv_usec / 1e6;
}

int main(int argc, char **argv) {
    if (argc < 2) return 2;
    static ANativeActivityCallbacks cbs;
    static ANativeActivity act;
    act.callbacks = &cbs;
    act.internalDataPath = argv[1];
    setvbuf(stdout, NULL, _IOLBF, 0);
    char line[256];
    while (fgets(line, sizeof line, stdin)) {
        line[strcspn(line, "\n")] = 0;
        if (!strcmp(line, "start")) {
            ANativeActivity_onCreate(&act, NULL, 0);
            cbs.onResume(&act);
            cbs.onInputQueueCreated(&act, (AInputQueue *)0x51);
            cbs.onNativeWindowCreated(&act, (ANativeWindow *)0x77);
            ARect r = {0, 66, 1080, 2208}; /* below the status bar, above the navigation bar */
            cbs.onContentRectChanged(&act, &r);
        } else if (!strcmp(line, "tap")) {
            cbs.onWindowFocusChanged(&act, 1);
        } else if (!strncmp(line, "wait ", 5)) {
            /* the main thread's looper: until the given build runs (or 10 s) */
            double end = now() + 10;
            for (;;) {
                pthread_mutex_lock(&mu);
                bool done = !strcmp(cur_build, line + 5) || !strcmp(bad_build, line + 5);
                pthread_mutex_unlock(&mu);
                if (done || now() > end) break;
                struct pollfd p = {looper_fd, POLLIN, 0};
                if (looper_fd >= 0 && poll(&p, 1, 50) == 1) looper_cb(looper_fd, ALOOPER_EVENT_INPUT, NULL);
                else if (looper_fd < 0) usleep(50000);
            }
            printf("running %s\n", cur_build);
        } else if (!strcmp(line, "ls")) {
            DIR *d = opendir(dev_dir);
            struct dirent *e;
            char names[1024] = "";
            while (d && (e = readdir(d))) {
                if (e->d_name[0] == '.') continue;
                strcat(names, " ");
                strcat(names, e->d_name);
            }
            if (d) closedir(d);
            printf("files:%s\n", names);
        } else if (!strcmp(line, "quit")) {
            break;
        }
        printf("ok %s\n", line);
    }
    return 0;
}
