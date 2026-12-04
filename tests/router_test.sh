#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${ROUTER_TEST_PORT:-8141}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
SRV=""
cleanup() { [ -n "$SRV" ] && kill "$SRV" 2>/dev/null || true; rm -rf "$TMP"; }
trap cleanup EXIT

GAME_DATA_DIR="$TMP/game" GAME_SKIP_ANNOUNCE=1 \
        php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" "$ROOT/router.php" \
        >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do curl -fsS "$BASE/" >/dev/null 2>&1 && break; sleep 0.05; done

status() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
expect_status() {
        local want="$1" method="$2" path="$3"
        local got
        got="$(status -X "$method" "$BASE$path")"
        if [ "$got" != "$want" ]; then
                echo "not ok - $method $path: expected $want, got $got"
                exit 1
        fi
        echo "ok - $method $path -> $got"
}

# Pages and APIs routed through index.php.
expect_status 200 GET '/'
expect_status 200 GET '/game'
expect_status 200 GET '/game/'
expect_status 200 GET '/api/stats'
expect_status 200 GET '/api/game?action=boards'
expect_status 403 POST '/api/game?action=start'

for path in '/admin' '/api/chat?action=history' '/api/voting'; do
        got="$(status "$BASE$path")"
        if [ "$got" = "404" ]; then
                echo "not ok - $path is not routed"
                exit 1
        fi
        echo "ok - $path routed ($got)"
done

# The old /recordings controller redirects and keeps the query string.
LOCATION="$(curl -s -D - -o /dev/null "$BASE/recordings?file=test.mp4" | tr -d '\r' | sed -n 's/^Location: //p' | head -1)"
test "$LOCATION" = '/?file=test.mp4'
echo "ok - /recordings redirects to $LOCATION"
expect_status 301 GET '/recordings/'

# The game page is served by the router, not by a directory index.
curl -fsS "$BASE/game/" | grep -q 'id="game-stage"'
echo "ok - /game/ renders the game shell"

# Static assets bypass the router.
expect_status 200 GET '/assets/game/game.css'
expect_status 200 GET '/assets/css/cover.css'
expect_status 200 GET '/assets/js/live.js'

# Old script names and files outside the docroot are gone.
for path in \
        '/chat.php' '/stats.php' '/game/api.php' '/admin.php' \
        '/index.php' '/game/index.php' '/recordings.php' \
        '/includes/chat_token.php' '/includes/pages/admin.php' \
        '/api/nope' '/nope'
do
        expect_status 404 GET "$path"
        BODY="$(curl -s "$BASE$path")"
        test "$BODY" = 'Not found'
done
echo "ok - unknown paths return the plain 404"

# Writes still carry their body and headers through the router.
STATUS="$(status -X POST "$BASE/api/game?action=start" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest")"
case "$STATUS" in
        401|503) echo "ok - POST /api/game reaches the API ($STATUS)" ;;
        *) echo "not ok - POST /api/game: unexpected $STATUS"; exit 1 ;;
esac

exit 0
