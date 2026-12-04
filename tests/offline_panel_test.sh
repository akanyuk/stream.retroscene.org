#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${OFFLINE_TEST_PORT:-8136}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
SRV=""
cleanup() { [ -n "$SRV" ] && kill "$SRV" 2>/dev/null || true; rm -rf "$TMP"; }
trap cleanup EXIT
php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" "$ROOT/router.php" >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do curl -fsS "$BASE/" >/dev/null 2>&1 && break; sleep 0.05; done
curl -fsS "$BASE/" | grep -q 'id="offline-play"'
curl -fsS "$BASE/" | grep -q 'id="offline-game-frame"'
curl -fsS "$BASE/" | grep -q 'id="offline-game-close"'
curl -fsS "$BASE/" | grep -q 'offline-game-close-mark'
curl -fsS "$BASE/" | grep -q 'offline-game-close-label'
curl -fsS "$BASE/" | grep -q 'id="offline-live"'
curl -fsS "$BASE/" | grep -q 'id="offline-user"'
PAGE="$(curl -fsS "$BASE/")"
printf '%s' "$PAGE" | grep -q 'id="nav-live"'
printf '%s' "$PAGE" | grep -q 'id="nav-live-count"'
printf '%s' "$PAGE" | grep -q 'class="nav-icon bi bi-broadcast"'
printf '%s' "$PAGE" | grep -q 'class="nav-icon bi bi-collection-play"'
printf '%s' "$PAGE" | grep -q 'aria-label="Recordings"'
printf '%s' "$PAGE" | grep -q 'class="nav-link nav-link-hls"'
IFRAME_TAG="$(curl -fsS "$BASE/" | grep 'id="offline-game-frame"')"
printf '%s' "$IFRAME_TAG" | grep -q 'data-src="/game/"'
if printf '%s' "$IFRAME_TAG" | grep -Eq '[[:space:]]src="'; then
  echo "lazy iframe must not carry a src attribute" >&2
  exit 1
fi
if printf '%s' "$PAGE" | grep -q 'while you wait'; then
  echo "the old 'Play ... while you wait' sentence must be gone" >&2
  exit 1
fi
printf '%s' "$PAGE" | grep -q 'class="offline-card offline-card-stream"'
printf '%s' "$PAGE" | grep -q 'class="offline-title"'
printf '%s' "$PAGE" | grep -q 'class="offline-icon"'
printf '%s' "$PAGE" | grep -q 'Stream is offline'
printf '%s' "$PAGE" | grep -q 'class="offline-card offline-card-game"'
PLAY_TAG="$(printf '%s' "$PAGE" | grep 'id="offline-play"')"
printf '%s' "$PLAY_TAG" | grep -q '<a '
printf '%s' "$PLAY_TAG" | grep -q 'href="/game/"'
printf '%s' "$PAGE" | grep -q 'class="offline-blimp"'
REC_TAG="$(printf '%s' "$PAGE" | grep 'id="offline-recording"' || true)"
if [ -n "$REC_TAG" ]; then
  printf '%s' "$REC_TAG" | grep -q 'class="offline-recording-link"'
  if printf '%s' "$REC_TAG" | grep -q 'btn-secondary'; then
    echo "the latest recording must be a link, not a button-styled control" >&2
    exit 1
  fi
fi
timeout -k 5 45 chromium --headless=new --no-sandbox --disable-gpu --disable-dev-shm-usage --no-first-run --no-default-browser-check --user-data-dir="$TMP/profile" --window-size=1280,720 --virtual-time-budget=3000 --dump-dom "$BASE/" >"$TMP/dom.html" 2>"$TMP/chrome.log"
grep -q 'id="offline-play"' "$TMP/dom.html"
grep -q 'id="offline-game-frame"' "$TMP/dom.html"
node --check "$ROOT/public_html/assets/js/live.js"
echo "ok - offline invitation, iframe hooks and nav icons are present"
exit 0
