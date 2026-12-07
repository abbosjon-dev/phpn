#!/bin/sh
# Entry point of the playground image (tools/playground/Dockerfile), started by tini.
#
# docker-compose.yml and `docker run --user 10001:10001` start it as the unprivileged user `play` directly. Hosts
# that start the image as root and mount a fresh, root-owned volume (Fly.io) get here as root: the data volume is
# handed to `play`, then the service is started as `play` without any capabilities. The service itself never
# runs as root.
set -eu

DATA=/var/lib/phpn-playground/data

if [ "$(id -u)" = 0 ]; then
	mkdir -p "$DATA/snippets" "$DATA/compiled"
	# only what is not play's yet (a new volume: its root directory)
	find "$DATA" -xdev -path "$DATA/lost+found" -prune -o ! -user play -exec chown play:play {} +
	# php-fpm reopens its log as /proc/self/fd/2, so the container's stdout/stderr pipes must be play's to open
	# (chown's own fds 1 and 2 are those pipes: no redirection on this line)
	chown play:play /proc/self/fd/1 /proc/self/fd/2 || true
	exec setpriv --reuid=play --regid=play --init-groups --inh-caps=-all --bounding-set=-all --no-new-privs -- "$0" "$@"
fi

exec php /opt/phpn/bin/phpn playground --host 0.0.0.0 --port 8090 --no-warmup \
	--server fpm \
	--state /tmp/phpn-playground --cache /var/lib/phpn-playground/cache \
	--snippets "$DATA/snippets" --compiled "$DATA/compiled" "$@"
