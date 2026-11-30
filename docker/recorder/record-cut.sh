#!/bin/sh
set -u

PID_FILE=/tmp/ffmpeg.pid

if [ ! -f "$PID_FILE" ]; then
        echo "idle: recorder is not running"
        exit 1
fi

oldpid=$(cat "$PID_FILE" 2>/dev/null || true)
if [ -z "$oldpid" ] || ! kill -0 "$oldpid" 2>/dev/null; then
        echo "idle: recorder is not running"
        exit 1
fi

kill -INT "$oldpid" 2>/dev/null || true

# Wait until the recorder loop finalizes the file and starts a new ffmpeg.
i=0
while [ "$i" -lt 20 ]; do
        sleep 1
        newpid=$(cat "$PID_FILE" 2>/dev/null || true)
        if [ -n "$newpid" ] && [ "$newpid" != "$oldpid" ]; then
                file=$(ls -t /rec/*.mp4 2>/dev/null | head -n 1)
                if [ -n "$file" ]; then
                        echo "rotated: ${file##*/}"
                else
                        echo "rotated"
                fi
                exit 0
        fi
        i=$((i+1))
done

echo "rotation requested; new fragment will start shortly"
exit 0
