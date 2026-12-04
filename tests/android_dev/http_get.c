/* tests/android_dev: runtime/android/dev_http.h as a command (built for Linux and, statically, for android-arm64 / qemu):
 *   http_get <host> <port> <path> [out-file]   -> "status <n> bytes <n>" (body printed when no out-file) */
#include "../../runtime/android/dev_http.h"

#include <sys/stat.h>

#if defined(__ANDROID__) && defined(__aarch64__)
/* a static ARM64 bionic binary needs a TLS segment aligned to 64 bytes (as in runtime/phpn.c) */
__attribute__((used, aligned(64))) __thread char tls_align[64];
#endif

int main(int argc, char **argv) {
    if (argc < 4) return 2;
    if (argc > 4) {
        int fd = open(argv[4], O_WRONLY | O_CREAT | O_TRUNC, 0600);
        int st = phpn_dev_get(argv[1], atoi(argv[2]), argv[3], 1000, fd, NULL, 0);
        close(fd);
        struct stat s;
        stat(argv[4], &s);
        printf("status %d bytes %lld\n", st, (long long)s.st_size);
        return 0;
    }
    char buf[4096], build[96] = "";
    int st = phpn_dev_get(argv[1], atoi(argv[2]), argv[3], 1000, -1, buf, sizeof buf);
    phpn_dev_json_str(buf, "build", build, sizeof build);
    printf("status %d build %s\n", st, build);
    return 0;
}
