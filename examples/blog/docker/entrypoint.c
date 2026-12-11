// The container's `blog` command (/usr/local/bin/blog): runs the blog binary (/app/blog) as the unprivileged
// user 65532 ("nonroot" of the distroless image) whatever user the container or `docker exec` starts with.
//
// Started as root (Fly.io, `docker exec`, `fly ssh console`): hands the data directory (/data, or BLOG_DATA) and
// the entries directly in it (blog.db, blog.db-wal, blog.db-shm, the uploads/ directory) to that user, drops every
// group and the root user, then runs the blog. Fly.io mounts a fresh volume owned by root; without this the server could not
// create its SQLite database there, and a `blog seed` run as root would leave files the server cannot write.
// Started as any other user (`docker run --user 65532:65532`): runs the blog directly.
//
// The runtime image has no shell, so this is a few lines of C instead of an entrypoint script.
#define _GNU_SOURCE
#include <dirent.h>
#include <grp.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <unistd.h>

#define BLOG_BIN "/app/blog"
#define BLOG_UID 65532
#define BLOG_GID 65532

static void own(const char *path)
{
    struct stat st;
    if (lstat(path, &st) == 0 && (st.st_uid != BLOG_UID || st.st_gid != BLOG_GID) && !S_ISLNK(st.st_mode)
        && lchown(path, BLOG_UID, BLOG_GID) != 0) {
        perror(path);
    }
}

int main(int argc, char **argv)
{
    (void)argc;
    if (geteuid() == 0) {
        const char *data = getenv("BLOG_DATA");
        if (data == NULL || *data == '\0') {
            data = "/data";
        }
        DIR *dir = opendir(data);
        if (dir != NULL) {
            own(data);
            struct dirent *e;
            char path[4096];
            while ((e = readdir(dir)) != NULL) {
                if (strcmp(e->d_name, ".") != 0 && strcmp(e->d_name, "..") != 0
                    && snprintf(path, sizeof path, "%s/%s", data, e->d_name) < (int)sizeof path) {
                    own(path);
                }
            }
            closedir(dir);
        }
        if (setgroups(0, NULL) != 0 || setgid(BLOG_GID) != 0 || setuid(BLOG_UID) != 0) {
            perror("blog: cannot drop root");
            return 1;
        }
        if (setuid(0) == 0) {
            fputs("blog: still root after dropping privileges\n", stderr);
            return 1;
        }
        // root's HOME would point at a directory this user cannot read
        setenv("HOME", data, 1);
    }
    argv[0] = BLOG_BIN;
    execv(BLOG_BIN, argv);
    perror("blog: " BLOG_BIN);
    return 127;
}
