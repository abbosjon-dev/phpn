# syntax=docker/dockerfile:1
# The blog as a container: phpn compiles it in the first stage, the second runs the single binary on a slim image.
#
#   docker build -t phpn-blog examples/blog
#   docker run -p 8080:8080 -v blog-data:/data -e API_TOKEN=change-me phpn-blog
#
# phpn itself comes from GitHub. To build with a local checkout instead:
#   docker build --build-context phpn=/path/to/phpn -t phpn-blog examples/blog

FROM scratch AS phpn
ADD https://github.com/abbosjon-dev/phpn.git#main /

# ---- build: PHP (to run the compiler), a C compiler and the headers of the libraries the binary links
FROM debian:bookworm-slim AS build
RUN apt-get update \
    && apt-get install -y --no-install-recommends php-cli php-mbstring gcc libc6-dev libpcre2-dev libsqlite3-dev libpq-dev ca-certificates \
    && rm -rf /var/lib/apt/lists/*
COPY --from=phpn / /opt/phpn
WORKDIR /src
COPY . .
RUN php /opt/phpn/bin/phpn build blog.php -o /out/blog && /out/blog help > /dev/null

# ---- run: only the binary and its shared libraries (SQLite, PCRE2, libpq for PostgreSQL)
FROM debian:bookworm-slim
RUN apt-get update \
    && apt-get install -y --no-install-recommends libsqlite3-0 libpcre2-8-0 libpq5 ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --system --uid 10001 --home-dir /data --shell /usr/sbin/nologin blog \
    && mkdir -p /data && chown blog:blog /data
COPY --from=build /out/blog /usr/local/bin/blog
USER blog
WORKDIR /data
# SQLite on the volume by default; set DATABASE_URL=postgres://... to use PostgreSQL instead
ENV HOST=0.0.0.0 \
    PORT=8080 \
    DATABASE_URL=sqlite:/data/blog.db
EXPOSE 8080
VOLUME ["/data"]
# SIGTERM: the server stops accepting, finishes the requests in progress and exits
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 CMD ["blog", "health"]
# pending migrations run before the server starts (the SQLite file lives on the volume, so they must run here)
CMD ["blog", "serve", "--migrate"]
