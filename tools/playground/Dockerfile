# syntax=docker/dockerfile:1
# The phpn playground service (`phpn playground`, docs/tools/playground.md) as a container.
#
#   docker build -f tools/playground/Dockerfile -t phpn-playground .        # from the repository root
#   docker compose -f tools/playground/docker-compose.yml up -d             # or: hardened run options below
#   docker run -d --name phpn-playground -p 127.0.0.1:8090:8090 --user 10001:10001 \
#     --read-only --tmpfs /tmp:rw,size=512m,exec \
#     -v phpn-playground-data:/var/lib/phpn-playground/data \
#     --cap-drop ALL --security-opt no-new-privileges --pids-limit 256 --memory 3g --cpus 2 \
#     phpn-playground --origin https://YOUR-NAME.github.io
#
# The service compiles PHP -> C -> WebAssembly with emscripten and returns the .js/.wasm; programs run in the
# visitor's browser (and, with --run, in a sandboxed node process on the server).
#
# Reproducible: the emscripten image is pinned by version and digest (the same emscripten release as the CI
# workflows: mymindstorm/setup-emsdk `version:`), the Ubuntu packages come from a dated snapshot of the archive
# (snapshot.ubuntu.com) and the PCRE2/SQLite sources are checked against their SHA-256. To move to a newer
# emscripten, change EMSDK_VERSION and EMSDK_DIGEST together (and the CI workflows):
#   docker buildx imagetools inspect emscripten/emsdk:<version>      # "Digest:" of the multi-arch index
#
# Behind a TLS-intercepting proxy, pass its CA certificate as a build secret:
#   docker build --secret id=ca,src=/path/to/ca.crt ...
ARG EMSDK_VERSION=7.0.3
ARG EMSDK_DIGEST=sha256:703408bd4840c3e2be1a774b7887bd2f70371e4be59c797a3de04e5e09144a11
FROM emscripten/emsdk:${EMSDK_VERSION}@${EMSDK_DIGEST}

# the Ubuntu archive as it was at this time (snapshot.ubuntu.com): the same php, php-fpm, caddy and tini on every build
ARG UBUNTU_SNAPSHOT=20261201T000000Z
ARG PCRE2_VERSION=10.44
ARG PCRE2_SHA256=86b9cb0aa3bcb7994faa88018292bc704cdbb708e785f7c74352ff6ea7d3175b
ARG SQLITE_ZIP=2024/sqlite-amalgamation-3460100.zip
ARG SQLITE_SHA256=77823cb110929c2bcb0f5d48e4833b5c59a8a6e40cdea3936b99e199dbbe5784

LABEL org.opencontainers.image.title="phpn playground" \
      org.opencontainers.image.description="The phpn playground service: PHP -> WebAssembly compiles, share links, sandboxed runs" \
      org.opencontainers.image.licenses="Apache-2.0"

RUN --mount=type=secret,id=ca,required=false \
    set -e; ca=""; \
    if [ -s /run/secrets/ca ]; then install -m 644 /run/secrets/ca /tmp/build-ca.crt; ca="-o Acquire::https::CAInfo=/tmp/build-ca.crt"; fi; \
    sed -i -E "s#http://(archive|security)\.ubuntu\.com/ubuntu/?#https://snapshot.ubuntu.com/ubuntu/${UBUNTU_SNAPSHOT}/#; s#http://ports\.ubuntu\.com/ubuntu-ports/?#https://snapshot.ubuntu.com/ubuntu-ports/${UBUNTU_SNAPSHOT}/#" \
      /etc/apt/sources.list.d/ubuntu.sources \
 && apt-get $ca update \
 && DEBIAN_FRONTEND=noninteractive apt-get $ca install -y --no-install-recommends \
      php-cli php-fpm php-mbstring caddy util-linux curl unzip ca-certificates fonts-dejavu-core tini \
 && rm -rf /var/lib/apt/lists/* /tmp/build-ca.crt \
 && useradd --create-home --uid 10001 --shell /usr/sbin/nologin play

ENV PHPN_CACHE=/var/lib/phpn-playground/cache

# preg_* and PDO (SQLite) compiled to WebAssembly once, into the service's cache (only the two build scripts are
# needed here, so editing phpn does not rebuild the libraries)
COPY tools/build-pcre2-android.sh tools/build-sqlite-android.sh /opt/phpn/tools/
RUN --mount=type=secret,id=ca,required=false \
    set -e; if [ -s /run/secrets/ca ]; then export CURL_CA_BUNDLE=/run/secrets/ca; fi; \
    mkdir -p /tmp/libs && cd /tmp/libs \
 && curl -fsSL -o pcre2.tar.gz "https://github.com/PCRE2Project/pcre2/releases/download/pcre2-${PCRE2_VERSION}/pcre2-${PCRE2_VERSION}.tar.gz" \
 && curl -fsSL -o sqlite.zip "https://www.sqlite.org/${SQLITE_ZIP}" \
 && printf '%s  pcre2.tar.gz\n%s  sqlite.zip\n' "${PCRE2_SHA256}" "${SQLITE_SHA256}" | sha256sum -c - \
 && tar xzf pcre2.tar.gz && unzip -q sqlite.zip \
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

# The image starts as root only so that tools/playground/entrypoint.sh can hand a fresh, root-owned volume to
# `play` (Fly.io mounts volumes that way) before it drops to `play` with no capabilities. docker-compose.yml and
# the `docker run` line above start it as 10001:10001 directly.
USER root
EXPOSE 8090
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s CMD curl -fsS http://127.0.0.1:8090/api/health || exit 1
# php-fpm (a fixed pool of workers) behind caddy, both run by `phpn playground --server fpm`; tini reaps the
# compiler and runner processes and forwards SIGTERM (docker stop) to the service. Extra arguments (CMD, compose
# `command:`) are options of `phpn playground`, e.g. --trust-proxy or --run.
ENTRYPOINT ["tini", "--", "/opt/phpn/tools/playground/entrypoint.sh"]
CMD []
