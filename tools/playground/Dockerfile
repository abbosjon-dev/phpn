# syntax=docker/dockerfile:1
# The phpn playground service (`phpn playground`, docs/tools/playground.md) as a container.
#
#   docker build -f tools/playground/Dockerfile -t phpn-playground .        # from the repository root
#   docker compose -f tools/playground/docker-compose.yml up -d             # or: hardened run options below
#   docker run -d --name phpn-playground -p 127.0.0.1:8090:8090 \
#     --read-only --tmpfs /tmp:rw,size=512m,exec \
#     -v phpn-playground-data:/var/lib/phpn-playground/data \
#     --cap-drop ALL --security-opt no-new-privileges --pids-limit 256 --memory 3g --cpus 2 \
#     phpn-playground --origin https://YOUR-NAME.github.io
#
# The service compiles PHP -> C -> WebAssembly with emscripten and returns the .js/.wasm; programs run in the
# visitor's browser (and, with --run, in a sandboxed node process on the server). Pin EMSDK_VERSION to a release
# you have tested (docker build --build-arg EMSDK_VERSION=...).
#
# Behind a TLS-intercepting proxy, pass its CA certificate as a build secret:
#   docker build --secret id=ca,src=/path/to/ca.crt ...
ARG EMSDK_VERSION=latest
FROM emscripten/emsdk:${EMSDK_VERSION}

ARG PCRE2_VERSION=10.44
ARG SQLITE_ZIP=2024/sqlite-amalgamation-3460100.zip

RUN apt-get update \
 && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
      php-cli php-fpm php-mbstring caddy util-linux curl unzip ca-certificates fonts-dejavu-core tini \
 && rm -rf /var/lib/apt/lists/* \
 && useradd --create-home --uid 10001 --shell /usr/sbin/nologin play

ENV PHPN_CACHE=/var/lib/phpn-playground/cache

# preg_* and PDO (SQLite) compiled to WebAssembly once, into the service's cache (only the two build scripts are
# needed here, so editing phpn does not rebuild the libraries)
COPY tools/build-pcre2-android.sh tools/build-sqlite-android.sh /opt/phpn/tools/
RUN --mount=type=secret,id=ca,required=false \
    set -e; if [ -s /run/secrets/ca ]; then export CURL_CA_BUNDLE=/run/secrets/ca; fi; \
    mkdir -p /tmp/libs && cd /tmp/libs \
 && curl -fsSL "https://github.com/PCRE2Project/pcre2/releases/download/pcre2-${PCRE2_VERSION}/pcre2-${PCRE2_VERSION}.tar.gz" | tar xz \
 && curl -fsSL -o sqlite.zip "https://www.sqlite.org/${SQLITE_ZIP}" && unzip -q sqlite.zip \
 && PHPN_TARGET=web bash /opt/phpn/tools/build-pcre2-android.sh "pcre2-${PCRE2_VERSION}" \
 && PHPN_TARGET=web bash /opt/phpn/tools/build-sqlite-android.sh "$(ls -d sqlite-amalgamation-*/ | head -1)" \
 && cd / && rm -rf /tmp/libs

# only what the compiler needs (no tests, docs or examples: tools/playground/Dockerfile.dockerignore)
WORKDIR /opt/phpn
COPY bin/ bin/
COPY src/ src/
COPY lib/ lib/
COPY runtime/ runtime/
COPY tools/playground/ tools/playground/
COPY docs/assets/playground/ docs/assets/playground/

# emscripten's system libraries for every kind of program (as root: they go into the SDK's cache), then the
# service's own runtime cache, built the way the service builds (sandboxed, as the service user)
RUN php bin/phpn playground --warm-sdk \
 && rm -rf /tmp/phpn* \
 && mkdir -p /var/lib/phpn-playground/data/snippets /var/lib/phpn-playground/data/compiled \
 && chown -R play:play /var/lib/phpn-playground
USER play
RUN php bin/phpn playground --warmup-only --state /tmp/phpn-playground --cache /var/lib/phpn-playground/cache \
 && rm -rf /tmp/phpn-playground

EXPOSE 8090
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s CMD curl -fsS http://127.0.0.1:8090/api/health || exit 1
# php-fpm (a fixed pool of workers) behind caddy, both run by `phpn playground --server fpm`; tini reaps the
# compiler and runner processes and forwards SIGTERM (docker stop) to the service
ENTRYPOINT ["tini", "--", "php", "/opt/phpn/bin/phpn", "playground", "--host", "0.0.0.0", "--port", "8090", "--no-warmup", \
            "--server", "fpm", \
            "--state", "/tmp/phpn-playground", "--cache", "/var/lib/phpn-playground/cache", \
            "--snippets", "/var/lib/phpn-playground/data/snippets", "--compiled", "/var/lib/phpn-playground/data/compiled"]
CMD []
