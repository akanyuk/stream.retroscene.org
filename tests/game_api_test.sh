#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
export ROOT
PORT="${GAME_TEST_PORT:-8123}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
SRV=""
cleanup() { [ -n "$SRV" ] && kill "$SRV" 2>/dev/null || true; rm -rf "$TMP"; }
trap cleanup EXIT

SECRET="$(php -r '$c=@include getenv("ROOT") . "/site-config.php"; echo is_array($c) && isset($c["chatSsoSecret"]) ? $c["chatSsoSecret"] : "";' )"
if [ -z "$SECRET" ]; then echo "skip - site-config.php has no chatSsoSecret"; exit 0; fi
COOKIE="$(ROOT="$ROOT" SECRET="$SECRET" php -r '
  require getenv("ROOT") . "/public_html/includes/chat_token.php";
  echo chatCookieEncode(["uid"=>7,"name"=>"Test Pilot","exp"=>time()+3600], getenv("SECRET"));
')"

GAME_DATA_DIR="$TMP" GAME_SKIP_ANNOUNCE=1 php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do curl -fsS "$BASE/game/api.php?action=boards" >/dev/null 2>&1 && break; sleep 0.05; done

json() { php -r '$d=json_decode(stream_get_contents(STDIN), true); echo json_encode($d);' ; }
BOARDS="$(curl -fsS "$BASE/game/api.php?action=boards")"
echo "$BOARDS" | grep -q '"ok":true'
echo "$BOARDS" | grep -q '"today"'
echo "$BOARDS" | grep -q '"alltime"'
echo "ok - boards are public"

STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/game/api.php?action=start" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest")"
test "$STATUS" = "401"
echo "ok - start needs a session"

STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/game/api.php?action=start" -H "Origin: http://evil.example" -H "X-Requested-With: XMLHttpRequest" -H "Cookie: stream_chat=$COOKIE")"
test "$STATUS" = "403"
echo "ok - foreign origin is rejected"

TOKEN="$(GAME_DATA_DIR="$TMP" php -r '
  require getenv("ROOT") . "/public_html/includes/game_token.php";
  echo gameTokenIssue(getenv("GAME_DATA_DIR"), 7, time()-10);
')"
FINISH="$(curl -fsS -X POST "$BASE/game/api.php?action=finish" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest" -H "Content-Type: application/json" -H "Cookie: stream_chat=$COOKIE" --data "{\"token\":\"$TOKEN\",\"score\":120}")"
echo "$FINISH" | grep -q '"today":1'
echo "$FINISH" | grep -q '"alltime":1'
echo "$FINISH" | grep -q '"improved"'
echo "ok - authenticated finish saves a score"

STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/game/api.php?action=finish" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest" -H "Content-Type: application/json" -H "Cookie: stream_chat=$COOKIE" --data "{\"token\":\"$TOKEN\",\"score\":120}")"
test "$STATUS" = "400"
echo "ok - replayed token is rejected"

BAD="$(GAME_DATA_DIR="$TMP" php -r '
  require getenv("ROOT") . "/public_html/includes/game_token.php";
  echo gameTokenIssue(getenv("GAME_DATA_DIR"), 7, time()-10);
')"
STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/game/api.php?action=finish" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest" -H "Content-Type: application/json" -H "Cookie: stream_chat=$COOKIE" --data "{\"token\":\"$BAD\",\"score\":125}")"
test "$STATUS" = "400"
echo "ok - impossible score is rejected"

BOARDS="$(curl -fsS "$BASE/game/api.php?action=boards")"
echo "$BOARDS" | grep -q 'Test Pilot'
echo "ok - saved score appears on the board"

MYBOARDS="$(curl -fsS "$BASE/game/api.php?action=boards" -H "Cookie: stream_chat=$COOKIE")"
echo "$MYBOARDS" | grep -q '"me":{"today":{"score":120,"rank":1}'
if echo "$MYBOARDS" | grep -q '"uid"'; then
  echo "not ok - own board leaks uid"
  exit 1
fi
echo "ok - signed-in player gets own best without uid"

# Bash 5.3 does not run an EXIT trap when the script simply falls off the end;
# exit explicitly so the server is always stopped.
exit 0
