# syntax=docker/dockerfile:1
# The blog as a container: phpn compiles it in the first stage, the second runs the single binary on a distroless
# image (glibc and CA certificates, no shell, no package manager), about 40 MB in all.
#
#   docker build -t phpn-blog examples/blog
#   docker run --rm phpn-blog key:generate --show          # the application key (APP_KEY): keep it, do not lose it
#   docker run -d -p 8080:8080 -v blog-data:/data -e APP_KEY=base64:... -e API_TOKEN=change-me phpn-blog
#   docker exec <container> blog seed
#
# phpn itself comes from GitHub. To build with a local checkout instead (what CI does):
#   docker build --build-context phpn=/path/to/phpn -t phpn-blog examples/blog
#
# Behind a TLS-intercepting proxy, pass its CA certificate as a build secret: --secret id=ca,src=/path/to/ca.crt
# (and the proxy itself with --build-arg HTTPS_PROXY=...).

FROM scratch AS phpn
ADD https://github.com/abbosjon-dev/phpn.git#main /

# ---- build: PHP (to run the compiler), a C compiler and the headers of the libraries the binary links
FROM debian:bookworm-slim AS build
RUN --mount=type=secret,id=ca,required=false \
    set -e; ca=""; \
    if [ -s /run/secrets/ca ]; then install -m 644 /run/secrets/ca /tmp/build-ca.crt; ca="-o Acquire::https::CAInfo=/tmp/build-ca.crt"; fi; \
    apt-get $ca update \
 && DEBIAN_FRONTEND=noninteractive apt-get $ca install -y --no-install-recommends \
      php-cli php-mbstring gcc libc6-dev libpcre2-dev libsqlite3-dev libpq-dev ca-certificates \
 && rm -rf /var/lib/apt/lists/* /tmp/build-ca.crt
COPY --from=phpn / /opt/phpn
WORKDIR /src
COPY . .
# the blog binary; the shared libraries it needs beyond glibc and OpenSSL (which the distroless image has) are
# copied next to it: SQLite, PCRE2, libpq and libpq's own dependencies (Kerberos, LDAP, SASL ...)
RUN set -e; \
    mkdir -p /out/app /out/usr/local/bin /out/data/uploads; \
    php /opt/phpn/bin/phpn build blog.php -o /out/app/blog; \
    /out/app/blog help > /dev/null; \
    gcc -O2 -Wall -Wextra -Werror -o /out/usr/local/bin/blog docker/entrypoint.c; \
    strip /out/app/blog /out/usr/local/bin/blog; \
    lib=/out/usr/lib/$(gcc -dumpmachine); mkdir -p "$lib"; \
    ldd /out/app/blog | awk '$2 == "=>" && $3 ~ /^\// {print $1, $3}' | while read -r so path; do \
      case "$so" in libc.so*|libm.so*|ld-linux*|libpthread.so*|libdl.so*|librt.so*|libssl.so*|libcrypto.so*) continue;; esac; \
      cp -L "$path" "$lib/$so"; \
    done; \
    ls "$lib"

# ---- run: distroless + the libraries copied above + the binary
FROM gcr.io/distroless/base-debian12
COPY --from=build /out/usr /usr
COPY --from=build /out/app /app
# owned by the user the blog runs as, so a new named volume starts writable for it (uploads/ included)
COPY --from=build --chown=65532:65532 /out/data /data
WORKDIR /data
# SQLite and the uploaded images on the volume by default; set DATABASE_URL=postgres://... to use PostgreSQL instead
# (the images stay in UPLOAD_DIR: with several machines, mount shared storage there)
# APP_ENV=production: the server refuses to start without APP_KEY (set it with -e or as a Fly secret)
ENV HOST=0.0.0.0 \
    PORT=8080 \
    APP_ENV=production \
    DATABASE_URL=sqlite:/data/blog.db \
    UPLOAD_DIR=/data/uploads \
    MAIL_DIR=/data/mail \
    HOME=/data
EXPOSE 8080
VOLUME ["/data"]
# The container starts as root only so that /usr/local/bin/blog (docker/entrypoint.c) can hand a root-owned
# volume (Fly.io mounts fresh volumes that way) to user 65532; it then drops root and runs /app/blog as that user.
# `docker exec <container> blog ...` goes through it too. `docker run --user 65532:65532` skips the hand-over.
USER root
# SIGTERM: the server stops accepting, finishes the requests in progress and exits
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --start-interval=2s --retries=3 CMD ["/app/blog", "health"]
# pending migrations run before the server starts (the SQLite file lives on the volume, so they must run here)
ENTRYPOINT ["/usr/local/bin/blog"]
CMD ["serve", "--migrate"]
