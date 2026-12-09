#!/bin/sh
# Wait until the local nginx-rtmp stat endpoint answers, then publish the test
# loop into it. The HTTP probe implies the RTMP listener is already up.
set -eu

i=0
while [ "$i" -lt 60 ]; do
    if wget -q -O /dev/null http://rtmp:8099/stat 2>/dev/null; then
        break
    fi
    i=$((i + 1))
    sleep 0.5
done

exec ffmpeg "$@"
