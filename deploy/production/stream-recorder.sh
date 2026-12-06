#!/bin/bash
set -u

PLAYLIST="${HLS_PLAYLIST:-/data/retroscene/stream.retroscene.org/hls/main.m3u8}"
REC_DIR="${REC_DIR:-/data/retroscene/stream.retroscene.org/rec}"
INTERVAL="${RECORD_INTERVAL:-3600}"
PREFIX="${REC_PREFIX:-stream}"
STALE="${HLS_STALE:-20}"

ffpid=""

log() {
    printf '%s %s\n' "$(date '+%F %T')" "$*"
}

stream_alive() {
    [ -s "$PLAYLIST" ] || return 1
    local mtime
    mtime=$(stat -c %Y -- "$PLAYLIST" 2>/dev/null) || return 1
    [ $(( $(date +%s) - mtime )) -le "$STALE" ]
}

valid_file() {
    local file="$1" size
    [ -s "$file" ] || return 1
    size=$(stat -c %s -- "$file" 2>/dev/null || echo 0)
    [ "$size" -gt 4096 ]
}

next_name() {
    local name
    name="${PREFIX}-$(date +%Y-%m-%d-%H-%M-%S).mp4"
    while [ -e "$REC_DIR/$name" ]; do
        sleep 1
        name="${PREFIX}-$(date +%Y-%m-%d-%H-%M-%S).mp4"
    done
    printf '%s\n' "$name"
}

cleanup_invalid() {
    local file now mtime
    now=$(date +%s)
    shopt -s nullglob
    for file in "$REC_DIR/$PREFIX"-*.mp4; do
        mtime=$(stat -c %Y -- "$file" 2>/dev/null || echo "$now")
        [ $((now - mtime)) -gt 60 ] || continue
        if ! valid_file "$file"; then
            log "removing invalid ${file##*/}"
            rm -f -- "$file"
        fi
    done
    shopt -u nullglob
}

mkdir -p -- "$REC_DIR"
cleanup_invalid

while :; do
    while ! stream_alive; do
        sleep 2
    done

    OUT="$REC_DIR/$(next_name)"
    log "recording ${OUT##*/}"

    rec_cmd=(
        ffmpeg -hide_banner -loglevel warning -nostdin
        -re -live_start_index -1 -i "$PLAYLIST"
        -t "$INTERVAL"
        -c copy -avoid_negative_ts make_zero -movflags +faststart
        -y "$OUT"
    )
    "${rec_cmd[@]}" &
    ffpid=$!

    while kill -0 "$ffpid" 2>/dev/null; do
        sleep 2
        if ! stream_alive; then
            sleep 2
            if ! stream_alive; then
                log "stream ended, finalizing"
                kill -INT "$ffpid" 2>/dev/null
                break
            fi
        fi
    done

    wait "$ffpid" 2>/dev/null
    ffpid=""

    if valid_file "$OUT"; then
        log "saved ${OUT##*/}"
    else
        log "discarding empty fragment"
        rm -f -- "$OUT"
    fi
    sleep 1
done
