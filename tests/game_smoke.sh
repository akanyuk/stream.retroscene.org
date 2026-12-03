#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${GAME_SMOKE_PORT:-8137}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
SRV=""
cleanup() { [ -n "$SRV" ] && kill "$SRV" 2>/dev/null || true; rm -rf "$TMP"; }
trap cleanup EXIT
GAME_DATA_DIR="$TMP/game" GAME_SKIP_ANNOUNCE=1 php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" "$ROOT/router.php" >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do curl -fsS "$BASE/game/" >/dev/null 2>&1 && break; sleep 0.05; done
curl -fsS "$BASE/game/" | grep -q 'id="game-stage"'
echo "ok - /game/ renders"
grep -q 'window.gameConfig' <(curl -fsS "$BASE/game/")
echo "ok - config is injected"
PAGE="$(curl -fsS "$BASE/game/")"
SAVING="$(printf '%s' "$PAGE" | sed -n 's/.*"saving":\(true\|false\).*/\1/p' | head -1)"
test -n "$SAVING"
echo "ok - game reports saving capability ($SAVING)"
if printf '%s' "$PAGE" | grep -q 'id="game-status"'; then
  echo "not ok - bottom game status is still present"
  exit 1
fi
echo "ok - no bottom game status"
if printf '%s' "$PAGE" | grep -q 'Log in via events to save scores'; then
  echo "not ok - login prompt is still inside the game"
  exit 1
fi
echo "ok - no login prompt inside the game"
node --check "$ROOT/public_html/assets/game/game.js"
echo "ok - game.js parses"
timeout -k 5 45 chromium --headless=new --no-sandbox --disable-gpu --disable-dev-shm-usage --no-first-run --no-default-browser-check --user-data-dir="$TMP/profile" --window-size=1280,720 --virtual-time-budget=3000 --dump-dom "$BASE/game/" >"$TMP/dom.html" 2>"$TMP/chrome.log"
grep -q 'data-ready="1"' "$TMP/dom.html"
echo "ok - first frame rendered"
grep -q '"errors":\[\]' "$TMP/dom.html"
echo "ok - no JS errors"
timeout -k 5 45 chromium --headless=new --no-sandbox --disable-gpu --disable-dev-shm-usage --no-first-run --no-default-browser-check --user-data-dir="$TMP/profile2" --window-size=1280,720 --hide-scrollbars --virtual-time-budget=3000 --screenshot="$TMP/screen.png" "$BASE/game/" >"$TMP/shot.log" 2>&1
python3 - "$TMP/screen.png" <<'PY'
import sys
from PIL import Image

image = Image.open(sys.argv[1]).convert('RGB')
colours = image.getcolors(maxcolors=1 << 24)
if not colours or len(colours) <= 8:
    sys.exit('screenshot is blank ({} unique colours)'.format(0 if not colours else len(colours)))
unique = {colour for _, colour in colours}
# The status bar alone already has more than 8 antialiased colours, so also
# require an exact ZX Spectrum colour that only the rendered menu title draws.
if (255, 255, 0) not in unique:
    sys.exit('screenshot has no ZX bright yellow; the canvas did not render')
print('ok - screenshot has {} unique colours'.format(len(colours)))
PY
curl -fsS "$BASE/api/game?action=boards" | grep -q '"ok":true'
echo "ok - boards endpoint answers"
curl -fsS "$BASE/game/" | grep -q 'leaderboard.js'
echo "ok - leaderboard client is loaded"
node --check "$ROOT/public_html/assets/game/leaderboard.js"
echo "ok - leaderboard.js parses"
echo "ok - smoke complete"

exit 0
