# The phpn playground compile service (`phpn playground`, docs/tools/playground.md) as a container.
#
#   docker build -f tools/playground/Dockerfile -t phpn-playground .        # from the repository root
#   docker run -d --name phpn-playground -p 8090:8090 \
#     --read-only --tmpfs /tmp:rw,size=512m,exec \
#     -v phpn-playground-cache:/var/lib/phpn-playground \
#     --cap-drop ALL --security-opt no-new-privileges --pids-limit 256 --memory 3g --cpus 2 \
#     phpn-playground --origin https://YOUR-NAME.github.io
#
# The service only compiles (PHP -> C -> WebAssembly with emscripten) and returns the .js/.wasm; programs run in the
# visitor's browser. Pin EMSDK_VERSION to a release you have tested (docker build --build-arg EMSDK_VERSION=...).
ARG EMSDK_VERSION=latest
FROM emscripten/emsdk:${EMSDK_VERSION}

ARG PCRE2_URL=https://github.com/PCRE2Project/pcre2/releases/download/pcre2-10.44/pcre2-10.44.tar.gz
ARG SQLITE_URL=https://www.sqlite.org/2024/sqlite-amalgamation-3460100.zip

RUN apt-get update \
 && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
      php-cli php-mbstring util-linux curl unzip ca-certificates fonts-dejavu-core \
 && rm -rf /var/lib/apt/lists/* \
 && useradd --create-home --uid 10001 --shell /usr/sbin/nologin play

# only what the compiler needs (no tests, docs or examples)
WORKDIR /opt/phpn
COPY bin/ bin/
COPY src/ src/
COPY lib/ lib/
COPY runtime/ runtime/
COPY tools/playground/ tools/playground/
COPY tools/build-pcre2-android.sh tools/build-sqlite-android.sh tools/
COPY docs/assets/playground/ docs/assets/playground/

ENV PHPN_CACHE=/var/lib/phpn-playground/cache

# preg_* and PDO (SQLite) compiled to WebAssembly once, into the service's cache
RUN mkdir -p /tmp/libs && cd /tmp/libs \
 && curl -fsSL "$PCRE2_URL" | tar xz \
 && curl -fsSLO "$SQLITE_URL" && unzip -q sqlite-amalgamation-*.zip \
 && PHPN_TARGET=web bash /opt/phpn/tools/build-pcre2-android.sh pcre2-10.44 \
 && PHPN_TARGET=web bash /opt/phpn/tools/build-sqlite-android.sh sqlite-amalgamation-3460100 \
 && cd / && rm -rf /tmp/libs

# emscripten's system libraries for every kind of program (as root: they go into the SDK's cache), then the
# service's own runtime cache, built the way the service builds (sandboxed, as the service user)
RUN php bin/phpn playground --warm-sdk \
 && rm -rf /tmp/phpn* \
 && chown -R play:play /var/lib/phpn-playground
USER play
RUN php bin/phpn playground --warmup-only --state /tmp/phpn-playground --cache /var/lib/phpn-playground/cache \
 && rm -rf /tmp/phpn-playground

EXPOSE 8090
HEALTHCHECK --interval=30s --timeout=5s CMD curl -fsS http://127.0.0.1:8090/api/health || exit 1
ENTRYPOINT ["php", "/opt/phpn/bin/phpn", "playground", "--host", "0.0.0.0", "--port", "8090", "--no-warmup", \
            "--state", "/tmp/phpn-playground", "--cache", "/var/lib/phpn-playground/cache"]
CMD []
