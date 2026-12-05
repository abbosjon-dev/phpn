#!/bin/sh
# tests/deploy.php: stands in for ssh — skips the options and the host, runs the remote command locally
while [ $# -gt 0 ]; do
    case "$1" in
        -p|-i|-o|-l|-F|-J) shift 2 ;;
        -*) shift ;;
        *) break ;;
    esac
done
shift # user@host
exec sh -c "$1"
