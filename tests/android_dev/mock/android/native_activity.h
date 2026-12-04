/* Linux stand-in for the NDK header (tests/android_dev): the same callback table, opaque window and queue */
#pragma once
#include <stddef.h>
#include <stdint.h>
typedef struct ANativeWindow ANativeWindow;
typedef struct AInputQueue AInputQueue;
typedef struct ARect { int32_t left, top, right, bottom; } ARect;
struct ANativeActivity;
typedef struct ANativeActivityCallbacks {
    void (*onStart)(struct ANativeActivity *);
    void (*onResume)(struct ANativeActivity *);
    void *(*onSaveInstanceState)(struct ANativeActivity *, size_t *);
    void (*onPause)(struct ANativeActivity *);
    void (*onStop)(struct ANativeActivity *);
    void (*onDestroy)(struct ANativeActivity *);
    void (*onWindowFocusChanged)(struct ANativeActivity *, int);
    void (*onNativeWindowCreated)(struct ANativeActivity *, ANativeWindow *);
    void (*onNativeWindowResized)(struct ANativeActivity *, ANativeWindow *);
    void (*onNativeWindowRedrawNeeded)(struct ANativeActivity *, ANativeWindow *);
    void (*onNativeWindowDestroyed)(struct ANativeActivity *, ANativeWindow *);
    void (*onInputQueueCreated)(struct ANativeActivity *, AInputQueue *);
    void (*onInputQueueDestroyed)(struct ANativeActivity *, AInputQueue *);
    void (*onContentRectChanged)(struct ANativeActivity *, const ARect *);
    void (*onConfigurationChanged)(struct ANativeActivity *);
    void (*onLowMemory)(struct ANativeActivity *);
} ANativeActivityCallbacks;
typedef struct ANativeActivity {
    ANativeActivityCallbacks *callbacks;
    const char *internalDataPath;
} ANativeActivity;
void ANativeActivity_finish(ANativeActivity *activity);
