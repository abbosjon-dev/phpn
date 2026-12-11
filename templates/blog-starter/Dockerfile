# syntax=docker/dockerfile:1
# __APP_TITLE__ as a container: phpn compiles the blog in the first stage; the second runs the single binary on a
# distroless image (glibc, no shell, no package manager) as an unprivileged user.
#
#   docker build -t __APP_NAME__ .
#   docker run -d --name __APP_NAME__ -p 8080:8080 -v __APP_NAME__-data:/data -e APP_KEY=$(sed -n 's/^APP_KEY=//p' .env) __APP_NAME__
#                                     # APP_ENV=production below: no start without APP_KEY
#   docker logs __APP_NAME__          # the admin password, on the first start
#
# phpn comes from GitHub. To build with a local checkout instead: docker build --build-context phpn=/path/to/phpn ...

FROM scratch AS phpn
ADD https://github.com/abbosjon-dev/phpn.git#main /

# ---- build: PHP (runs the compiler), a C compiler and the headers of the libraries the binary links
FROM debian:bookworm-slim AS build
RUN apt-get update \
 && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
      php-cli php-mbstring gcc libc6-dev libpcre2-dev libsqlite3-dev ca-certificates \
 && rm -rf /var/lib/apt/lists/*
COPY --from=phpn / /opt/phpn
WORKDIR /src
COPY . .
# the binary, plus the shared libraries it needs beyond what the distroless image has (SQLite, PCRE2 ...)
RUN set -e; \
    mkdir -p /out/app /out/data; \
    php /opt/phpn/bin/phpn build main.php -o /out/app/__APP_NAME__; \
    strip /out/app/__APP_NAME__; \
    lib=/out/usr/lib/$(gcc -dumpmachine); mkdir -p "$lib"; \
    ldd /out/app/__APP_NAME__ | awk '$2 == "=>" && $3 ~ /^\// {print $1, $3}' | while read -r so path; do \
      case "$so" in libc.so*|libm.so*|ld-linux*|libpthread.so*|libdl.so*|librt.so*|libssl.so*|libcrypto.so*) continue;; esac; \
      cp -L "$path" "$lib/$so"; \
    done

# ---- run
FROM gcr.io/distroless/base-debian12:nonroot
COPY --from=build /out/usr /usr
COPY --from=build /out/app /app
# owned by the user the blog runs as (nonroot, 65532), so a new named volume starts writable
COPY --from=build --chown=65532:65532 /out/data /data
WORKDIR /data
ENV HOST=0.0.0.0 \
    PORT=8080 \
    APP_ENV=production \
    DATABASE_PATH=/data/blog.db
EXPOSE 8080
VOLUME ["/data"]
USER nonroot
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 CMD ["/app/__APP_NAME__", "health"]
# `serve` migrates the database on the volume, creates the first admin, then listens
ENTRYPOINT ["/app/__APP_NAME__"]
CMD ["serve"]
