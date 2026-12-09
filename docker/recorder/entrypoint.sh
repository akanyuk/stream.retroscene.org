#!/bin/sh
set -u

REC_DIR=/rec
PID_FILE=/tmp/ffmpeg.pid
OUT=/tmp/current.mp4
INTERVAL=${RECORD_INTERVAL:-3600}

case "$INTERVAL" in
        ''|*[!0-9]*) INTERVAL=3600 ;;
esac

mkdir -p "$REC_DIR"
echo "recording interval: ${INTERVAL}s"

cleanup() {
        if [ -n "${ffpid:-}" ] && kill -0 "$ffpid" 2>/dev/null; then
                kill -INT "$ffpid" 2>/dev/null || true
                wait "$ffpid" 2>/dev/null || true
        fi
        exit 0
}
trap cleanup TERM INT

while true; do
        rm -f "$OUT"

        # Record the live RTMP stream without re-encoding; -t rotates automatically.
        # The flashver label lets /admin -> Stream name this RTMP subscriber.
        ffmpeg -hide_banner -loglevel warning -nostdin \
                -rtmp_flashver recorder \
                -i rtmp://rtmp/live-123/main \
                -t "$INTERVAL" \
                -c copy -avoid_negative_ts make_zero -movflags +faststart \
                -y "$OUT" &
        ffpid=$!
        echo "$ffpid" > "$PID_FILE"

        wait "$ffpid" || true
        rm -f "$PID_FILE"

        if [ -s "$OUT" ]; then
                name="test-$(date +%Y-%m-%d-%H-%M-%S).mp4"
                while [ -e "$REC_DIR/$name" ]; do
                        sleep 1
                        name="test-$(date +%Y-%m-%d-%H-%M-%S).mp4"
                done
                mv "$OUT" "$REC_DIR/$name"
                echo "saved $name"
        else
                rm -f "$OUT"
        fi

        sleep 1
done
