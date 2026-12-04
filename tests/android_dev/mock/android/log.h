/* Linux stand-in for the NDK header (tests/android_dev): log lines go to stdout */
#pragma once
#include <stdarg.h>
#include <stdio.h>
enum { ANDROID_LOG_INFO = 4 };
static inline int __android_log_print(int prio, const char *tag, const char *fmt, ...) {
    (void)prio;
    va_list ap;
    va_start(ap, fmt);
    printf("log %s: ", tag);
    vprintf(fmt, ap);
    printf("\n");
    fflush(stdout);
    va_end(ap);
    return 0;
}
