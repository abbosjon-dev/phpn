/* phpn Android qatlami: Java'dan (JNI) PHP dasturini ishga tushiradi va uning chiqishini qaytaradi. */
#include <fcntl.h>
#include <jni.h>
#include <setjmp.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

extern int phpn_app_main(int argc, char **argv);
extern jmp_buf *phpn_exit_jmp;
extern int phpn_exit_code;

static char *cached;
static size_t cached_len;

/* Dastur bir jarayonda faqat bir marta ishga tushadi (runtime holati global) */
JNIEXPORT jbyteArray JNICALL Java_uz_phpn_app_MainActivity_runPhpn(JNIEnv *env, jclass cls, jstring dir) {
    (void)cls;
    if (!cached) {
        const char *d = (*env)->GetStringUTFChars(env, dir, NULL);
        char path[1024];
        snprintf(path, sizeof path, "%s/phpn_out.txt", d);
        setenv("TMPDIR", d, 1); /* sys_get_temp_dir() ilovaning shaxsiy papkasini qaytarsin */
        (*env)->ReleaseStringUTFChars(env, dir, d);

        /* stdout/stderr'ni faylga yo'naltiramiz */
        fflush(stdout);
        fflush(stderr);
        int saved_out = dup(1), saved_err = dup(2);
        int fd = open(path, O_CREAT | O_TRUNC | O_RDWR, 0600);
        dup2(fd, 1);
        dup2(fd, 2);
        jmp_buf jb;
        phpn_exit_jmp = &jb;
        if (setjmp(jb) == 0) {
            char *argv[] = {"phpn-app", NULL};
            phpn_app_main(1, argv);
        }
        phpn_exit_jmp = NULL;
        fflush(stdout);
        fflush(stderr);
        dup2(saved_out, 1);
        dup2(saved_err, 2);
        close(saved_out);
        close(saved_err);

        off_t n = lseek(fd, 0, SEEK_END);
        lseek(fd, 0, SEEK_SET);
        cached = malloc((size_t)n + 1);
        cached_len = (size_t)read(fd, cached, (size_t)n);
        close(fd);
    }
    jbyteArray out = (*env)->NewByteArray(env, (jsize)cached_len);
    (*env)->SetByteArrayRegion(env, out, 0, (jsize)cached_len, (const jbyte *)cached);
    return out;
}
