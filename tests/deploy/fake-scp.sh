#!/bin/sh
# tests/deploy.php: stands in for scp — "file host:/path" becomes a local copy to /path
while [ $# -gt 2 ]; do shift; done
src="$1"
dst="${2#*:}"
cp "$src" "$dst"
