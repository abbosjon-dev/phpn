#!/usr/bin/env bash
# The blog's container image (examples/blog/Dockerfile), end to end against a real Docker engine:
#
#   tests/blog-docker.sh --build                  # build phpn-blog:test from this checkout, then check it
#   tests/blog-docker.sh --image phpn-blog:ci     # check an image built before
#
# Checks: `migrate` and `seed` on a named volume, the server answering /, a post page, /api/health, /feed.xml, /atom.xml,
# /sitemap.xml, /robots.txt, an author page, the default link preview image (/og-image.png) and
# an API write from the host, every process running as user 65532 (not root), the Docker health check turning
# healthy, `docker exec <c> blog ...`, data surviving `docker restart` and a new container on the same volume, a
# clean exit on SIGTERM, and a fresh root-owned volume (the way Fly.io mounts one) being handed to the blog user.
# The application key: the image runs with APP_ENV=production, so the server refuses to start without APP_KEY;
# `blog key:generate --show` in the image makes one, which every container below gets with -e APP_KEY.
# Image uploads: logging in to the admin, uploading a PNG (stored in /data/uploads on the volume, served back with
# its type), a wider PNG getting a resized copy (phpn's image module, in the distroless image), an SVG being
# refused, and the images surviving the restart and the new container. Drafts and scheduling: a post scheduled a few
# seconds ahead with a cover image (multipart), hidden until then but shown in the admin preview, live by itself
# afterwards with its cover; a reader's view counted on the statistics page with its SVG chart. A gallery upload
# (several files, the SVG refused) with the lightbox, the author's feed, an export imported back, and a bulk unpublish
# with its confirmation step (419 without the CSRF token). ETag / 304 on the sitemap, `blog mail:test` with the log
# driver writing an .eml file to /data/mail, and `blog queue:work --once`.
#
# Options: --build, --image NAME (default phpn-blog:test), --port N (default 18080; N+1 is used too), --keep
# (leave the containers and volumes for inspection). BLOG_DOCKER_BUILD_ARGS adds `docker build` arguments, e.g.
# BLOG_DOCKER_BUILD_ARGS="--network host --build-arg HTTPS_PROXY=$HTTPS_PROXY --secret id=ca,src=/path/ca.crt".
# Needs docker and curl.
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
image=phpn-blog:test
port=18080
build=0
keep=0
while [ $# -gt 0 ]; do
  case "$1" in
    --build) build=1 ;;
    --image) image=$2; shift ;;
    --port) port=$2; shift ;;
    --keep) keep=1 ;;
    -h|--help) sed -n '2,17p' "$0"; exit 0 ;;
    *) echo "unknown option: $1" >&2; exit 2 ;;
  esac
  shift
done

id=blogtest-$$
vol=$id-data
flyvol=$id-fly
c=$id-web
fly=$id-fly
token=$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')
appkey=
password=docker-smoke-$(head -c 6 /dev/urandom | od -An -tx1 | tr -d ' \n')
tmp=$(mktemp -d)
passed=0

cleanup() {
  status=$?
  if [ $status -ne 0 ]; then
    for name in "$c" "$fly"; do
      if docker container inspect "$name" > /dev/null 2>&1; then
        echo "---- docker logs $name"
        docker logs --tail 40 "$name" 2>&1 || true
      fi
    done
  fi
  if [ $keep -eq 0 ]; then
    docker rm -f "$c" "$fly" > /dev/null 2>&1 || true
    docker volume rm -f "$vol" "$flyvol" > /dev/null 2>&1 || true
  else
    echo "kept: containers $c $fly, volumes $vol $flyvol"
  fi
  rm -rf "$tmp"
  exit $status
}
trap cleanup EXIT

ok() { passed=$((passed + 1)); echo "ok $passed - $*"; }
fail() { echo "not ok - $*" >&2; exit 1; }

# GET (or other method) <url> [curl args...] -> body in $tmp/body, status code in $code
http() {
  local url=$1; shift
  code=$(curl -sS -o "$tmp/body" -w '%{http_code}' "$@" "$url") || code=000
}
expect() { # <status> <text in the body> <what>
  [ "$code" = "$1" ] || fail "$3: HTTP $code, expected $1 ($(head -c 300 "$tmp/body"))"
  grep -qF -- "$2" "$tmp/body" || fail "$3: the response has no '$2' ($(head -c 300 "$tmp/body"))"
  ok "$3"
}
wait_health() { # <port> <what>
  for _ in $(seq 1 60); do
    if curl -fsS -o /dev/null "http://127.0.0.1:$1/api/health" 2> /dev/null; then ok "$2"; return; fi
    sleep 0.5
  done
  fail "$2: /api/health did not answer within 30 s"
}
# the user ids of every process in a container (docker top runs ps on the host)
uids() { docker top "$1" -eo pid,uid,comm | awk 'NR > 1 {print $2}' | sort -u | tr '\n' ' '; }

if [ $build -eq 1 ]; then
  echo "# docker build -t $image --build-context phpn=$root $root/examples/blog"
  # shellcheck disable=SC2086 # BLOG_DOCKER_BUILD_ARGS is a list of arguments
  docker build ${BLOG_DOCKER_BUILD_ARGS:-} --build-context "phpn=$root" -t "$image" "$root/examples/blog"
fi
docker image inspect "$image" > /dev/null || fail "no image $image (build it, or pass --build)"
size=$(docker image inspect "$image" --format '{{.Size}}')
echo "# image $image: $((size / 1000 / 1000)) MB ($size bytes)"
[ "$size" -lt 120000000 ] || fail "the image is larger than 120 MB"
ok "image size $((size / 1000 / 1000)) MB"

docker volume create "$vol" > /dev/null

# ---- the application key: required in production (the image's APP_ENV)
appkey=$(docker run --rm "$image" key:generate --show)
[[ "$appkey" =~ ^base64:[A-Za-z0-9+/]{43}=$ ]] || fail "blog key:generate --show: '$appkey'"
ok "blog key:generate --show in the image"
if docker run --rm -v "$vol:/data" "$image" serve > "$tmp/nokey" 2>&1; then
  fail "the server started without APP_KEY"
fi
grep -q 'APP_KEY is not set (APP_ENV=production): refusing to start' "$tmp/nokey" || { cat "$tmp/nokey"; fail "no APP_KEY: wrong message"; }
ok "without APP_KEY the server refuses to start (production)"

# ---- migrate and seed on the volume, each in a one-off container
docker run --rm -v "$vol:/data" -e APP_KEY="$appkey" "$image" migrate > "$tmp/migrate" 2>&1 || { cat "$tmp/migrate"; fail "blog migrate"; }
grep -q '^Migrated: ' "$tmp/migrate" || { cat "$tmp/migrate"; fail "blog migrate ran no migration"; }
ok "blog migrate: $(grep -o '^Migrated: .*' "$tmp/migrate" | tr ',' '\n' | wc -l) migrations"
docker run --rm -v "$vol:/data" -e ADMIN_PASSWORD="$password" "$image" seed > "$tmp/seed" 2>&1 || { cat "$tmp/seed"; fail "blog seed"; }
grep -q '^Seeded' "$tmp/seed" || { cat "$tmp/seed"; fail "blog seed did not seed"; }
ok "blog seed: $(head -1 "$tmp/seed")"

# ---- the server
docker run -d --name "$c" -p "127.0.0.1:$port:8080" -v "$vol:/data" -e API_TOKEN="$token" -e APP_KEY="$appkey" -e VIEW_FLUSH_SECONDS=0 "$image" > /dev/null
wait_health "$port" "server answers /api/health"
base=http://127.0.0.1:$port

http "$base/api/health"
expect 200 '"status":"ok"' "GET /api/health"
grep -qF '"database":"sqlite"' "$tmp/body" || fail "/api/health: not on SQLite"
posts_before=$(sed -n 's/.*"posts":\([0-9]*\).*/\1/p' "$tmp/body")
[ "${posts_before:-0}" -gt 0 ] || fail "/api/health: no posts after seed"

http "$base/api/posts?per_page=1"
expect 200 '"slug"' "GET /api/posts"
slug=$(grep -o '"slug":"[^"]*"' "$tmp/body" | head -1 | cut -d'"' -f4)
title=$(grep -o '"title":"[^"]*"' "$tmp/body" | head -1 | cut -d'"' -f4)
[ -n "$slug" ] || fail "no post slug in /api/posts"

http "$base/"
expect 200 '</html>' "GET / (home page)"
grep -qF "/posts/$slug" "$tmp/body" || fail "the home page does not link /posts/$slug"

http "$base/posts/$slug"
expect 200 "$title" "GET /posts/$slug"

http "$base/feed.xml"
expect 200 '<rss version="2.0"' "GET /feed.xml"
http "$base/atom.xml"
expect 200 '<feed xmlns="http://www.w3.org/2005/Atom"' "GET /atom.xml"
grep -qF "/posts/$slug" "$tmp/body" || fail "the feed has no /posts/$slug"
http "$base/sitemap.xml"
expect 200 '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' "GET /sitemap.xml"
grep -qF '<xhtml:link rel="alternate" hreflang="uz" href="' "$tmp/body" || fail "the sitemap has no hreflang alternates of the translated posts"
grep -qF "/posts/$slug</loc><lastmod>" "$tmp/body" || fail "the sitemap has no /posts/$slug with <lastmod>"
grep -qF "/authors/admin</loc>" "$tmp/body" || fail "the sitemap has no /authors/admin"
http "$base/robots.txt"
expect 200 "Sitemap: $base/sitemap.xml" "GET /robots.txt names the sitemap"
# HTTP caching: ETag + Last-Modified, 304 for If-None-Match
etag=$(curl -sS -D - -o /dev/null "$base/sitemap.xml" | tr -d '\r' | sed -n 's/^[Ee][Tt]ag: //p')
[ -n "$etag" ] || fail "GET /sitemap.xml: no ETag"
rm -f "$tmp/body" # curl writes no file for an empty body
http "$base/sitemap.xml" -H "If-None-Match: $etag"
[ "$code" = 304 ] && [ ! -s "$tmp/body" ] || fail "GET /sitemap.xml with If-None-Match: HTTP $code"
ok "GET /sitemap.xml: ETag $etag, 304 for If-None-Match"
# mail: the log driver writes .eml files to MAIL_DIR (/data/mail in the image), the database queue is worked
docker exec -e MAIL_DRIVER=log "$c" blog mail:test reader@example.com > "$tmp/mail" 2>&1 || { cat "$tmp/mail"; fail "blog mail:test"; }
eml=$(sed -n 's/^Sent to reader@example.com: //p' "$tmp/mail")
case "$eml" in /data/mail/*.eml) ;; *) cat "$tmp/mail"; fail "blog mail:test: not written to /data/mail" ;; esac
docker cp "$c:$eml" "$tmp/test.eml" > /dev/null
grep -q '^Subject: ' "$tmp/test.eml" && grep -q 'reader@example.com' "$tmp/test.eml" || fail "the .eml file has no Subject / recipient"
ok "blog mail:test with MAIL_DRIVER=log: $eml on the volume"
docker exec -e MAIL_DRIVER=log -e MAIL_QUEUE=database "$c" blog queue:work --once > "$tmp/queue" 2>&1 || { cat "$tmp/queue"; fail "blog queue:work --once"; }
grep -q '^Sent 0, failed 0' "$tmp/queue" || { cat "$tmp/queue"; fail "blog queue:work --once: unexpected output"; }
ok "blog queue:work --once: $(head -1 "$tmp/queue")"
http "$base/authors/admin"
expect 200 '"@type": "Person"' "GET /authors/admin (author page with JSON-LD)"
type=$(curl -sS -o "$tmp/og.png" -w '%{content_type}' "$base/og-image.png")
[ "$type" = image/png ] && [ "$(head -c 8 "$tmp/og.png" | od -An -tx1 | tr -d ' \n')" = 89504e470d0a1a0a ] || fail "GET /og-image.png: $type"
ok "GET /og-image.png: a PNG drawn with the image module"

http "$base/assets/style.css"
expect 200 '{' "GET /assets/style.css (embedded in the binary)"

http "$base/api/posts" -X POST -H 'Content-Type: application/json' -d '{"title":"x"}'
[ "$code" = 401 ] || fail "POST /api/posts without a token: HTTP $code, expected 401"
ok "POST /api/posts without a token: 401"

http "$base/api/posts" -X POST -H "Authorization: Bearer $token" -H 'Content-Type: application/json' \
  -d '{"title":"Written in a container","body":"Stored on the **volume**.","tags":["docker"],"published":true}'
expect 201 '"slug":"written-in-a-container"' "POST /api/posts with the token: 201"

http "$base/posts/written-in-a-container"
expect 200 '<strong>volume</strong>' "GET /posts/written-in-a-container"

# ---- not root: the server (and its workers) run as 65532
[ "$(uids "$c")" = "65532 " ] || fail "processes run as uids $(uids "$c"), expected only 65532"
ok "every process runs as uid 65532"

# `docker exec` starts as root; /usr/local/bin/blog drops to 65532 before it touches the database
docker exec "$c" blog migrate:status > "$tmp/status" 2>&1 || { cat "$tmp/status"; fail "docker exec blog migrate:status"; }
ok "docker exec $c blog migrate:status"

# ---- translations, the scheduler command and the activity log
http "$base/uz"
expect 200 '<html lang="uz">' "GET /uz (the Uzbek home page: the seeded translations)"
grep -qF 'hreflang="x-default"' "$tmp/body" || fail "GET /uz: no hreflang x-default"
http "$base/uz/feed.xml"
expect 200 '<language>uz</language>' "GET /uz/feed.xml"
docker exec "$c" blog schedule:run > "$tmp/sched" 2>&1 || { cat "$tmp/sched"; fail "docker exec blog schedule:run"; }
grep -q '^Scheduled posts published: 0;' "$tmp/sched" || { cat "$tmp/sched"; fail "blog schedule:run: unexpected output"; }
ok "docker exec $c blog schedule:run: $(cat "$tmp/sched")"
docker exec "$c" blog activity:prune --days 30 > "$tmp/prune" 2>&1 || { cat "$tmp/prune"; fail "docker exec blog activity:prune"; }
grep -q '^Pruned 0 activity log entries older than 30 days.' "$tmp/prune" || { cat "$tmp/prune"; fail "blog activity:prune: unexpected output"; }
ok "docker exec $c blog activity:prune --days 30"

# ---- an image uploaded through the admin, stored in UPLOAD_DIR (/data/uploads) on the volume
# a 1x1 PNG
printf '%s' 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' | base64 -d > "$tmp/pixel.png"
printf '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' > "$tmp/evil.svg"
upload() { # <base url> <e-mail> <password> <file> <type> -> status in $code, answer in $tmp/body
  local jar=$tmp/cookies-$RANDOM csrf
  curl -sS -c "$jar" -b "$jar" -o "$tmp/page" "$1/login"
  csrf=$(grep -o 'name="_token" value="[0-9a-f]*"' "$tmp/page" | head -1 | cut -d'"' -f4)
  curl -sS -c "$jar" -b "$jar" -o /dev/null --data-urlencode "_token=$csrf" --data-urlencode "email=$2" \
    --data-urlencode "password=$3" "$1/login"
  curl -sS -c "$jar" -b "$jar" -o "$tmp/page" "$1/admin/posts/new"
  csrf=$(grep -o 'name="_token" value="[0-9a-f]*"' "$tmp/page" | head -1 | cut -d'"' -f4)
  [ -n "$csrf" ] || fail "upload: could not log in to $1"
  http "$1/admin/uploads" -b "$jar" -H "X-CSRF-Token: $csrf" -H 'Accept: application/json' \
    -F post=new -F "image=@$4;type=$5"
}
upload "$base" admin@example.com "$password" "$tmp/pixel.png" image/png
expect 201 '"type":"image/png"' "upload a PNG through the admin: 201"
upload_url=$(grep -o '"url":"[^"]*"' "$tmp/body" | cut -d'"' -f4)
[ -n "$upload_url" ] || fail "upload: no url in the answer"
type=$(curl -sS -o "$tmp/image" -w '%{content_type}' "$base$upload_url")
[ "$type" = image/png ] && cmp -s "$tmp/image" "$tmp/pixel.png" || fail "GET $upload_url: type $type, or other bytes"
ok "GET $upload_url: the same bytes, image/png"
upload "$base" admin@example.com "$password" "$tmp/evil.svg" image/png
expect 422 'Only JPEG, PNG, WebP and GIF' "upload an SVG: refused (422)"
# a 600x20 PNG: wider than 400, so it gets a 400x13 copy
printf '%s' 'iVBORw0KGgoAAAANSUhEUgAAAlgAAAAUCAIAAADeAdS1AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAXElEQVR42u3VQREAMAjAsDFLeEItorDBHYmEfhpZ/QDgqi8BAEYIAEYIAEYIAEYIAEYIAEYIAEYIAEYIAEYIAEYIAEYIAEYIAEYIAEYIAEYIAEYIAEYIAEYIAPsNyoYBjRE+BGIAAAAASUVORK5CYII=' | base64 -d > "$tmp/wide.png"
upload "$base" admin@example.com "$password" "$tmp/wide.png" image/png
expect 201 '"variants":["/uploads/' "upload a 600 px wide PNG: 201 with a resized copy"
copy_url=$(grep -o '"variants":\["[^"]*"' "$tmp/body" | cut -d'"' -f4)
type=$(curl -sS -o "$tmp/copy" -w '%{content_type}' "$base$copy_url")
size=$(od -An -tu1 -j16 -N8 "$tmp/copy" | tr -s ' ' | sed 's/^ //')
[ "$type" = image/png ] && [ "$size" = '0 0 1 144 0 0 0 13' ] || fail "GET $copy_url: type $type, IHDR size bytes $size (want 400x13)"
ok "GET $copy_url: a 400x13 PNG"

# ---- a scheduled post with a cover image, its preview, going live by itself; a view; the statistics page
login() { # <base url> <e-mail> <password> -> cookie jar in $jar, the admin's CSRF token in $csrf
  jar=$tmp/cookies-$RANDOM
  curl -sS -c "$jar" -b "$jar" -o "$tmp/page" "$1/login"
  csrf=$(grep -o 'name="_token" value="[0-9a-f]*"' "$tmp/page" | head -1 | cut -d'"' -f4)
  curl -sS -c "$jar" -b "$jar" -o /dev/null --data-urlencode "_token=$csrf" --data-urlencode "email=$2" \
    --data-urlencode "password=$3" "$1/login"
  curl -sS -c "$jar" -b "$jar" -o "$tmp/page" "$1/admin/posts/new"
  csrf=$(grep -o 'name="_token" value="[0-9a-f]*"' "$tmp/page" | head -1 | cut -d'"' -f4)
  [ -n "$csrf" ] || fail "could not log in to $1"
}
login "$base" admin@example.com "$password"
grep -qF 'name="cover"' "$tmp/page" && grep -qF 'type="datetime-local" name="publish_at"' "$tmp/page" || fail "editor: no cover image or schedule field"
ok "editor: cover image, status and schedule fields"
live_at=$(( $(date +%s) + 5 ))
location=$(curl -sS -b "$jar" -o /dev/null -w '%{redirect_url}' -F "_token=$csrf" -F 'title=Scheduled in a container' \
  -F 'body=Goes live **by itself**.' -F status=scheduled -F "publish_at=$(date -u -d "@$live_at" '+%Y-%m-%dT%H:%M:%S')" \
  -F "cover=@$tmp/wide.png;type=image/png" "$base/admin/posts")
post_id=$(printf '%s' "$location" | sed -n 's~.*/admin/posts/\([0-9]*\)/edit$~\1~p')
[ -n "$post_id" ] || fail "create a scheduled post with a cover: redirected to '$location'"
ok "create a scheduled post with a cover image (multipart): post $post_id"
http "$base/posts/scheduled-in-a-container"
[ "$code" = 404 ] || fail "scheduled post visible before its time: HTTP $code"
ok "scheduled post: 404 before its time"
http "$base/admin/posts/$post_id/preview" -b "$jar"
expect 200 'This post is scheduled for' "the admin preview of the scheduled post"
grep -qF '<figure class="cover">' "$tmp/body" || fail "preview: no cover image"
while [ "$(date +%s)" -le "$live_at" ]; do sleep 1; done
http "$base/posts/scheduled-in-a-container" -A 'Mozilla/5.0 (docker test reader)'
expect 200 '<strong>by itself</strong>' "after its time: the post is live without a cron job"
cover_url=$(tr '\n' ' ' < "$tmp/body" | grep -o '<figure class="cover"> *<img src="[^"]*"' | sed 's/.*src="//; s/"$//')
type=$(curl -sS -o "$tmp/cover" -w '%{content_type}' "$base$cover_url")
[ -n "$cover_url" ] && [ "$type" = image/png ] || fail "cover image '$cover_url': $type"
ok "the cover image: $cover_url ($type)"
http "$base/feed.xml"
grep -qF '/posts/scheduled-in-a-container<' "$tmp/body" || fail "the scheduled post is not in the feed after its time"
ok "the scheduled post is in the feed after its time"
http "$base/admin/stats" -b "$jar"
expect 200 '<svg class="chart"' "GET /admin/stats: the statistics with the SVG chart"
[ "$(grep -o '<rect class="bar' "$tmp/body" | wc -l)" = 30 ] || fail "statistics: not 30 bars"
tr '\n' ' ' < "$tmp/body" | grep -q 'href="/posts/scheduled-in-a-container">Scheduled in a container</a> *<span class="views">1 view</span>' \
  || fail "statistics: the reader's view is not counted"
ok "statistics: 30 days of comments, the reader's view counted"

# ---- the gallery and its lightbox, the author's feed, export / import, bulk actions
http "$base/admin/posts/$post_id/gallery" -b "$jar" -F "_token=$csrf" -F "images[]=@$tmp/wide.png;type=image/png;filename=Wide one.png" \
  -F "images[]=@$tmp/pixel.png;type=image/png;filename=Pixel.png" -F "images[]=@$tmp/evil.svg;type=image/svg+xml"
[ "$code" = 303 ] || fail "gallery upload: HTTP $code"
http "$base/posts/scheduled-in-a-container"
expect 200 '<section class="gallery"' "gallery: two pictures uploaded at once (the SVG refused), shown under the post"
grep -qF 'alt="Wide one"' "$tmp/body" && grep -qF 'alt="Pixel"' "$tmp/body" && grep -qF '/assets/gallery.js?v=' "$tmp/body" \
  || fail "gallery: alt texts or the lightbox script missing"
ok "gallery: alt texts and the lightbox script"
http "$base/authors/admin/feed.xml"
expect 200 '/posts/scheduled-in-a-container<' "the author's feed"
curl -sS -b "$jar" -o "$tmp/export.zip" -w '%{http_code} %{content_type}' --data-urlencode "_token=$csrf" "$base/admin/export" > "$tmp/status"
[ "$(cat "$tmp/status")" = '200 application/zip' ] && [ "$(head -c 4 "$tmp/export.zip" | od -An -tx1 | tr -d ' ')" = 504b0304 ] \
  && grep -qa 'posts/scheduled-in-a-container.md' "$tmp/export.zip" || fail "export: $(cat "$tmp/status")"
ok "export: a ZIP archive with the posts"
http "$base/admin/import" -b "$jar" -F "_token=$csrf" -F "archive=@$tmp/export.zip;type=application/zip"
expect 200 'Imported: 0 new,' "import of the export: every post updated, nothing new"
printf 'not a zip' > "$tmp/bad.zip"
http "$base/admin/import" -b "$jar" -F "_token=$csrf" -F "archive=@$tmp/bad.zip;type=application/zip"
expect 422 'not a ZIP archive' "import of a file that is not a ZIP archive: 422"
http "$base/admin/posts/bulk" -b "$jar" --data-urlencode "_token=$csrf" -d action=unpublish -d "ids[]=$post_id"
expect 200 'Take 1 post offline?' "bulk unpublish: the confirmation page"
http "$base/admin/posts/bulk" -b "$jar" --data-urlencode "_token=$csrf" -d action=unpublish -d confirm=1 -d "ids[]=$post_id"
[ "$code" = 303 ] || fail "bulk unpublish: HTTP $code"
http "$base/posts/scheduled-in-a-container"
[ "$code" = 404 ] || fail "bulk unpublish: the post is still public (HTTP $code)"
ok "bulk unpublish: the post is a draft again"
http "$base/admin/posts/bulk" -b "$jar" -d action=publish -d confirm=1 -d "ids[]=$post_id"
expect 419 '' "bulk action without the CSRF token: 419"

# the image's HEALTHCHECK (blog health)
for _ in $(seq 1 90); do
  health=$(docker inspect -f '{{.State.Health.Status}}' "$c")
  [ "$health" = healthy ] && break
  [ "$health" = unhealthy ] && fail "docker health check: unhealthy"
  sleep 1
done
[ "$health" = healthy ] || fail "docker health check: still $health after 90 s"
ok "docker health check: healthy"

# ---- persistence: restart the container, then replace it by a new one on the same volume
docker restart "$c" > /dev/null
wait_health "$port" "docker restart: server back"
http "$base/posts/written-in-a-container"
expect 200 'Written in a container' "after restart: the post written through the API is there"
http "$base/api/health"
expect 200 "\"posts\":$((posts_before + 2))" "after restart: $((posts_before + 2)) posts"
http "$base$cover_url"
[ "$code" = 200 ] && cmp -s "$tmp/body" "$tmp/cover" || fail "after restart: GET $cover_url: HTTP $code"
ok "after restart: the cover image is there"
http "$base$upload_url"
[ "$code" = 200 ] && cmp -s "$tmp/body" "$tmp/pixel.png" || fail "after restart: GET $upload_url: HTTP $code"
ok "after restart: the uploaded image is there"
http "$base$copy_url"
[ "$code" = 200 ] && cmp -s "$tmp/body" "$tmp/copy" || fail "after restart: GET $copy_url: HTTP $code"
ok "after restart: the resized copy is there"

start=$(date +%s)
docker stop "$c" > /dev/null
[ "$(docker inspect -f '{{.State.ExitCode}}' "$c")" = 0 ] || fail "SIGTERM: exit code $(docker inspect -f '{{.State.ExitCode}}' "$c")"
ok "docker stop: clean exit (code 0) in $(( $(date +%s) - start )) s"
docker rm "$c" > /dev/null
docker run -d --name "$c" -p "127.0.0.1:$port:8080" -v "$vol:/data" -e APP_KEY="$appkey" "$image" > /dev/null
wait_health "$port" "new container on the same volume"
http "$base/api/posts/written-in-a-container"
expect 200 '"title":"Written in a container"' "new container: the post is still there"
http "$base$upload_url"
[ "$code" = 200 ] && cmp -s "$tmp/body" "$tmp/pixel.png" || fail "new container: GET $upload_url: HTTP $code"
ok "new container: the uploaded image is still there (volume)"
docker run --rm -v "$vol:/data" "$image" seed > "$tmp/seed2" 2>&1
grep -q 'nothing seeded' "$tmp/seed2" || { cat "$tmp/seed2"; fail "second seed should do nothing"; }
ok "second blog seed: nothing seeded"

# ---- a fresh volume owned by root (as Fly.io mounts one): handed to 65532, migrated on start
# volume-nocopy: Docker does not copy the image's /data (owned by 65532) into it, the mount point stays root:root 755
docker volume create "$flyvol" > /dev/null
flymount="type=volume,src=$flyvol,dst=/data,volume-nocopy"
if docker run --rm --user 65532:65532 --mount "$flymount" --entrypoint /app/blog "$image" migrate > "$tmp/denied" 2>&1; then
  fail "the fresh volume should not be writable for 65532 before the hand-over"
fi
ok "fresh volume is root-owned: blog migrate as 65532 is refused"
docker run -d --name "$fly" -p "127.0.0.1:$((port + 1)):8080" --mount "$flymount" -e APP_KEY="$appkey" "$image" > /dev/null
wait_health "$((port + 1))" "root-owned fresh volume: server up (migrated on start)"
http "http://127.0.0.1:$((port + 1))/api/health"
expect 200 '"posts":0' "root-owned fresh volume: empty database created"
[ "$(uids "$fly")" = "65532 " ] || fail "fresh volume: processes run as uids $(uids "$fly")"
ok "root-owned fresh volume: every process runs as uid 65532"
docker exec -e BLOG_PASSWORD="$password" "$fly" blog user:create fly@example.com Fly > /dev/null
upload "http://127.0.0.1:$((port + 1))" fly@example.com "$password" "$tmp/pixel.png" image/png
expect 201 '"url":"/uploads/' "root-owned fresh volume: upload creates /data/uploads as 65532"

echo "# all $passed checks passed ($image)"
