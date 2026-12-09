#!/bin/bash
# RTMP restreamer for stream.retroscene.org.
#
# systemd runs this as www-data. It reads var/restream/config (enabled, url,
# key, one per line), pulls the live source with ffmpeg, pushes it with
# -c copy (no transcoding) and writes var/restream/state for /admin.
#
# The local ingest URL is not stored in the repository: production sets
# RESTREAM_SOURCE in /etc/default/stream-restream (see the systemd unit).
# The stream key never reaches the log: log lines carry the base URL only.
set -u

DIR="${RESTREAM_DIR:-/data/retroscene/stream.retroscene.org/var/restream}"
SOURCE="${RESTREAM_SOURCE:-}"
CONFIG="$DIR/config"
STATE="$DIR/state"
LOG="$DIR/restream.log"
RAWERR="$DIR/ffmpeg.err"
LOG_MAX="${RESTREAM_LOG_MAX:-1048576}"
BACKOFF_MAX="${RESTREAM_BACKOFF_MAX:-30}"

mkdir -p -- "$DIR" 2>/dev/null || true
rm -f -- "$RAWERR" 2>/dev/null || true

enabled=0
url=""
key=""
ffpid=""
ff_key=""
ff_since=0
last_error=""
last_error_at=0
stop_requested=0

trap 'stop_requested=1' TERM INT

log() {
    printf '%s %s\n' "$(date '+%F %T')" "$*"
}

if [ -z "$SOURCE" ]; then
    log "RESTREAM_SOURCE is not set; define it in /etc/default/stream-restream"
    exit 1
fi

# Fixed line order so the PHP side needs no JSON parser.
write_state() {
    local tmp="$STATE.tmp.$$"
    printf '%s\n%s\n%s\n%s\n%s\n' "$1" "$2" "$3" "$4" "$5" > "$tmp" 2>/dev/null || return 0
    mv -f -- "$tmp" "$STATE" 2>/dev/null || rm -f -- "$tmp"
}

# Replaces every literal occurrence of the stream key with REDACTED; the key
# must never reach the log or state. ENVIRON avoids awk -v escape handling.
redact_stream() {
    if [ -n "${redact_key:-}" ]; then
        KEY="$redact_key" awk 'BEGIN { key = ENVIRON["KEY"] } {
            out = ""
            s = $0
            while ((i = index(s, key)) > 0) {
                out = out substr(s, 1, i - 1) "REDACTED"
                s = substr(s, i + length(key))
            }
            print out s
        }'
    else
        cat
    fi
}

last_line() {
    local line
    redact_key="${ff_key:-}"
    line=$(tail -n 1 -- "$RAWERR" 2>/dev/null | tr -d '\r' | redact_stream | cut -c1-400)
    printf '%s' "$line"
}

# Moves the current ffmpeg stderr into the log, with the key removed.
flush_errors() {
    [ -s "$RAWERR" ] || return 0
    redact_key="${ff_key:-}"
    cat -- "$RAWERR" 2>/dev/null | redact_stream >> "$LOG"
    : > "$RAWERR"
}

read_config() {
    enabled=0
    url=""
    key=""
    [ -r "$CONFIG" ] || return 0
    {
        IFS= read -r enabled || true
        IFS= read -r url || true
        IFS= read -r key || true
    } < "$CONFIG"
    enabled="${enabled%$'\r'}"
    url="${url%$'\r'}"
    key="${key%$'\r'}"
    if [ "$enabled" = "1" ]; then
        enabled=1
    else
        enabled=0
    fi
}

stop_ffmpeg() {
    local waited
    [ -n "$ffpid" ] || return 0
    if kill -0 "$ffpid" 2>/dev/null; then
        kill -INT "$ffpid" 2>/dev/null || true
        waited=0
        while kill -0 "$ffpid" 2>/dev/null && [ "$waited" -lt 100 ]; do
            sleep 0.1
            waited=$((waited + 1))
        done
        if kill -0 "$ffpid" 2>/dev/null; then
            kill -KILL "$ffpid" 2>/dev/null || true
        fi
    fi
    wait "$ffpid" 2>/dev/null || true
    flush_errors
    ffpid=""
    ff_key=""
}

# Sleeps while rewriting the state, so a long backoff never makes /admin show
# a stale "service not running"; returns early when the toggle changes.
sleep_state() {
    local seconds="$1" state="$2" pid="$3" since="$4" err_at="$5" err="$6" i=0
    while [ "$i" -lt "$seconds" ] && [ "$stop_requested" = 0 ]; do
        write_state "$state" "$pid" "$since" "$err_at" "$err"
        sleep 1
        i=$((i + 1))
        read_config
        [ "$enabled" = 1 ] && [ "$key" != "" ] || return 0
    done
}

start_ffmpeg() {
    local now out size
    now=$(date +%s)
    out="${url%/}/$key"

    if [ -f "$LOG" ]; then
        size=$(stat -c %s -- "$LOG" 2>/dev/null || echo 0)
        [ "$size" -gt "$LOG_MAX" ] && : > "$LOG"
    fi
    (umask 077; : > "$RAWERR") 2>/dev/null
    chmod 600 "$RAWERR" 2>/dev/null

    local args=()
    args=(-hide_banner -loglevel warning -nostdin)
    case "$SOURCE" in
        rtmp://*|rtmps://*) args+=(-rtmp_flashver restream) ;;
    esac
    case "$SOURCE" in
        http://*|https://*) args+=(-re -live_start_index -1) ;;
    esac
    args+=(-i "$SOURCE" -c copy -f flv "$out")

    log "connecting to ${url%/}"
    ffmpeg "${args[@]}" > /dev/null 2> "$RAWERR" &
    ffpid=$!
    ff_key="$key"
    ff_since=$now
    last_error=""
    last_error_at=0
    write_state running "$ffpid" "$ff_since" 0 ""
}

prev_url=""
prev_key=""
backoff=2

while :; do
    if [ "$stop_requested" = 1 ]; then
        stop_ffmpeg
        exit 0
    fi

    read_config

    if [ "$enabled" != 1 ]; then
        if [ -n "$ffpid" ]; then
            stop_ffmpeg
            log "disabled, stopped"
        fi
        backoff=2
        prev_url=""
        prev_key=""
        write_state off 0 0 0 ""
        sleep 2
        continue
    fi

    if [ -z "$key" ]; then
        if [ -n "$ffpid" ]; then
            stop_ffmpeg
        fi
        write_state error 0 0 "$(date +%s)" "no stream key"
        sleep_state 5 error 0 0 "$(date +%s)" "no stream key"
        continue
    fi

    if [ -n "$ffpid" ] && kill -0 "$ffpid" 2>/dev/null; then
        if [ "$url" != "$prev_url" ] || [ "$key" != "$prev_key" ]; then
            log "settings changed, reconnecting"
            stop_ffmpeg
            backoff=2
        else
            write_state running "$ffpid" "$ff_since" "$last_error_at" "$last_error"
            sleep 1
            continue
        fi
    fi

    if [ -n "$ffpid" ]; then
        line=""
        ff_status=0
        wait "$ffpid" 2>/dev/null || ff_status=$?
        ran=$(( $(date +%s) - ff_since ))
        line=$(last_line)
        flush_errors
        ffpid=""
        ff_key=""
        last_error=""
        last_error_at=0
        if [ "$ff_status" -eq 0 ]; then
            # The publisher ended normally (end of file or unpublish).
            state=waiting
        else
            case "$line" in
                *StreamNotFound*|*Unpublish*|*"Stream not found"*|*"End of file"*|*404*|*"No such file"*)
                    state=waiting
                    ;;
                *)
                    state=error
                    last_error="${line:-ffmpeg exited with status $ff_status}"
                    last_error_at=$(date +%s)
                    ;;
            esac
        fi
        if [ "$ran" -ge 10 ]; then
            backoff=2
        fi
        retry="$backoff"
        [ "$retry" -gt "$BACKOFF_MAX" ] && retry="$BACKOFF_MAX"
        log "ffmpeg exited, retry in ${retry}s"
        sleep_state "$retry" "$state" 0 0 "$last_error_at" "$last_error"
        case "$backoff" in
            2) backoff=5 ;;
            5) backoff=10 ;;
            10) backoff=30 ;;
            *) backoff="$BACKOFF_MAX" ;;
        esac
        continue
    fi

    prev_url="$url"
    prev_key="$key"
    start_ffmpeg
    sleep 1
done
