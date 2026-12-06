#!/usr/bin/env bash
# Supervisor smoke test for stream-restream.sh.
#
# No nginx or Twitch needed: a 20-second HLS fixture is served over HTTP, and
# the restream pushes into a local `ffmpeg -listen 1` RTMP sink. Checks that a
# disabled restream stays idle, an enabled one really pushes bytes, disabling
# stops the child, and the stream key never reaches the log or state file.
set -uo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
RTMP_PORT="${RESTREAM_TEST_RTMP_PORT:-19355}"
HTTP_PORT="${RESTREAM_TEST_HTTP_PORT:-19356}"
TMP="$(mktemp -d)"
SCRIPT="$ROOT/deploy/production/stream-restream.sh"
SUP=""
SINK=""
WEB=""
cleanup() {
        [ -n "$SINK" ] && kill "$SINK" 2>/dev/null || true
        [ -n "$WEB" ] && kill "$WEB" 2>/dev/null || true
        [ -n "$SUP" ] && kill "$SUP" 2>/dev/null || true
        [ -n "$SUP" ] && pkill -P "$SUP" 2>/dev/null || true
        rm -rf "$TMP"
}
trap cleanup EXIT

fail() { echo "not ok - $*"; exit 1; }
ok() { echo "ok - $*"; }

command -v ffmpeg >/dev/null 2>&1 || { echo "skip - ffmpeg is not installed"; exit 0; }
[ -x "$SCRIPT" ] || fail "deploy/production/stream-restream.sh is missing or not executable"

mkdir -p "$TMP/hls" "$TMP/restream"

# One long HLS segment, so -live_start_index -1 still yields ~20 s of media.
ffmpeg -hide_banner -loglevel error \
        -f lavfi -i "testsrc=duration=20:size=160x90:rate=15" \
        -f lavfi -i "sine=frequency=440:duration=20" \
        -c:v libx264 -preset ultrafast -g 15 -pix_fmt yuv420p \
        -c:a aac -b:a 64k \
        -f hls -hls_time 20 -hls_list_size 0 \
        -hls_segment_filename "$TMP/hls/seg_%03d.ts" "$TMP/hls/main.m3u8" \
        || fail "could not build the HLS fixture"

php -S 127.0.0.1:"$HTTP_PORT" -t "$TMP/hls" >"$TMP/http.log" 2>&1 &
WEB=$!
for _ in $(seq 1 50); do
        curl -fsS "http://127.0.0.1:$HTTP_PORT/main.m3u8" >/dev/null 2>&1 && break
        sleep 0.1
done

printf '0\nrtmp://127.0.0.1:%s/live\nsecret-key\n' "$RTMP_PORT" > "$TMP/restream/config"

RESTREAM_DIR="$TMP/restream" \
RESTREAM_SOURCE="http://127.0.0.1:$HTTP_PORT/main.m3u8" \
RESTREAM_LOG_MAX=65536 RESTREAM_BACKOFF_MAX=1 \
        "$SCRIPT" >"$TMP/supervisor.log" 2>&1 &
SUP=$!
for _ in $(seq 1 50); do
        [ -f "$TMP/restream/state" ] && break
        sleep 0.1
done

state() { head -n 1 "$TMP/restream/state" 2>/dev/null; }

[ "$(state)" = "off" ] && ok "disabled restream writes off" || fail "state is '$(state)', expected off"
if pgrep -P "$SUP" -f ffmpeg >/dev/null 2>&1; then fail "ffmpeg runs while disabled"; else ok "no ffmpeg while disabled"; fi

ffmpeg -hide_banner -loglevel error -listen 1 \
        -i "rtmp://127.0.0.1:$RTMP_PORT/live/secret-key" -c copy -y "$TMP/out.flv" \
        >"$TMP/sink.log" 2>&1 &
SINK=$!
sleep 1

printf '1\nrtmp://127.0.0.1:%s/live\nsecret-key\n' "$RTMP_PORT" > "$TMP/restream/config"
for _ in $(seq 1 100); do
        [ -s "$TMP/out.flv" ] && break
        sleep 0.2
done
[ -s "$TMP/out.flv" ] && ok "enabled restream pushes to the RTMP sink" || fail "no bytes reached the RTMP sink"

for _ in $(seq 1 50); do
        [ "$(state)" = "running" ] && break
        sleep 0.1
done
[ "$(state)" = "running" ] && ok "state reports running" || fail "state is '$(state)', expected running"

printf '0\nrtmp://127.0.0.1:%s/live\nsecret-key\n' "$RTMP_PORT" > "$TMP/restream/config"
for _ in $(seq 1 100); do
        [ "$(state)" = "off" ] && break
        sleep 0.1
done
[ "$(state)" = "off" ] && ok "disabling writes off" || fail "state is '$(state)', expected off"
if pgrep -P "$SUP" -f ffmpeg >/dev/null 2>&1; then fail "ffmpeg survives disable"; else ok "ffmpeg stops on disable"; fi

if grep -q 'secret-key' "$TMP/restream/restream.log" "$TMP/restream/state" 2>/dev/null; then
        fail "the stream key leaked into the log or state"
else
        ok "the stream key is not logged"
fi

# An unreachable target must be reported, and the supervisor must keep looping.
printf '1\nrtmp://127.0.0.1:1/live\nsecret-key\n' > "$TMP/restream/config"
for _ in $(seq 1 100); do
        [ "$(state)" = "error" ] && break
        sleep 0.1
done
[ "$(state)" = "error" ] && ok "unreachable target is reported as error" || fail "state is '$(state)', expected error"
[ "$(sed -n 5p "$TMP/restream/state")" != "" ] && ok "the error line is recorded" || fail "no error line in state"
if kill -0 "$SUP" 2>/dev/null; then ok "supervisor keeps running on errors"; else fail "supervisor exited on an unreachable target"; fi

# ffmpeg prints the output URL on failure; the key must be redacted everywhere.
if grep -q 'secret-key' "$TMP/restream/restream.log" "$TMP/restream/state" 2>/dev/null; then
        fail "the stream key leaked into the log or state after an error"
else
        ok "the stream key stays out of the log and state after an error"
fi
if grep -q 'Connection refused' "$TMP/restream/restream.log" 2>/dev/null; then
        ok "ffmpeg stderr is recorded after redaction"
else
        fail "ffmpeg stderr was not recorded"
fi
if [ "$(stat -c %a "$TMP/restream/ffmpeg.err" 2>/dev/null)" = "600" ]; then
        ok "raw ffmpeg stderr is 0600"
else
        fail "raw ffmpeg stderr is not 0600"
fi

printf '0\nrtmp://127.0.0.1:1/live\nsecret-key\n' > "$TMP/restream/config"
for _ in $(seq 1 100); do
        [ "$(state)" = "off" ] && break
        sleep 0.1
done
[ "$(state)" = "off" ] && ok "disabling clears the error state" || fail "state is '$(state)', expected off"

# A normal end of the source (ffmpeg exit 0) must report waiting, not error.
ffmpeg -hide_banner -loglevel error \
        -f lavfi -i "testsrc=duration=2:size=160x90:rate=15" \
        -f lavfi -i "sine=frequency=440:duration=2" \
        -c:v libx264 -preset ultrafast -g 15 -pix_fmt yuv420p \
        -c:a aac -b:a 64k \
        -f hls -hls_time 2 -hls_list_size 0 \
        -hls_segment_filename "$TMP/hls/short_%03d.ts" "$TMP/hls/short.m3u8" \
        || fail "could not build the short HLS fixture"

kill "$SUP" 2>/dev/null; wait "$SUP" 2>/dev/null; SUP=""
kill "$SINK" 2>/dev/null; wait "$SINK" 2>/dev/null; SINK=""
ffmpeg -hide_banner -loglevel error -listen 1 \
        -i "rtmp://127.0.0.1:$RTMP_PORT/live/secret-key" -c copy -y "$TMP/short.flv" \
        >"$TMP/sink2.log" 2>&1 &
SINK=$!
printf '1\nrtmp://127.0.0.1:%s/live\nsecret-key\n' "$RTMP_PORT" > "$TMP/restream/config"
RESTREAM_DIR="$TMP/restream" \
RESTREAM_SOURCE="http://127.0.0.1:$HTTP_PORT/short.m3u8" \
RESTREAM_LOG_MAX=65536 RESTREAM_BACKOFF_MAX=1 \
        "$SCRIPT" >"$TMP/supervisor2.log" 2>&1 &
SUP=$!

for _ in $(seq 1 150); do
        [ "$(state)" = "waiting" ] && break
        sleep 0.1
done
[ "$(state)" = "waiting" ] && ok "a normal source end reports waiting" || fail "state is '$(state)', expected waiting"
[ "$(sed -n 5p "$TMP/restream/state")" = "" ] && ok "a normal source end has no error text" || fail "unexpected error text: $(sed -n 5p "$TMP/restream/state")"

kill "$SUP" 2>/dev/null; wait "$SUP" 2>/dev/null; SUP=""
kill "$SINK" 2>/dev/null; wait "$SINK" 2>/dev/null; SINK=""

exit 0
