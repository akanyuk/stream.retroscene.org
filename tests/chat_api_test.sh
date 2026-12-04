#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
export ROOT
PORT="${CHAT_TEST_PORT:-8142}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
SRV=""
cleanup() { [ -n "$SRV" ] && kill "$SRV" 2>/dev/null || true; rm -rf "$TMP"; }
trap cleanup EXIT

ENABLED="$(php -r '$c=include getenv("ROOT") . "/includes/const.php"; echo !empty($c["chatEnabled"]) ? "1" : "0";')"
SECRET="$(php -r '$c=@include getenv("ROOT") . "/site-config.php"; echo is_array($c) && isset($c["chatSsoSecret"]) ? $c["chatSsoSecret"] : "";')"
if [ "$ENABLED" != "1" ] || [ -z "$SECRET" ]; then
  echo "skip - chat is disabled or site-config.php has no chatSsoSecret"
  exit 0
fi

COOKIE="$(ROOT="$ROOT" SECRET="$SECRET" php -r '
  require getenv("ROOT") . "/includes/chat_token.php";
  echo chatCookieEncode(["uid" => 7, "name" => "Test Pilot", "exp" => time() + 3600], getenv("SECRET"));
')"

CHAT_DATA_DIR="$TMP/chat" php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" "$ROOT/router.php" \
  >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do curl -fsS "$BASE/api/chat?action=history&after_id=0" >/dev/null 2>&1 && break; sleep 0.05; done

status() { curl -s -o /dev/null -w '%{http_code}' "$@"; }

# The fresh temp store starts with no online users.
HISTORY="$(curl -fsS "$BASE/api/chat?action=history&after_id=0")"
printf '%s' "$HISTORY" | php -r '$d=json_decode(stream_get_contents(STDIN), true); exit(is_array($d) && isset($d["online"]) && $d["online"] === [] ? 0 : 1);'
echo "ok - fresh history has an empty online list"

STATUS="$(status -X POST "$BASE/api/chat?action=presence" -H "X-Requested-With: XMLHttpRequest")"
test "$STATUS" = "403"
echo "ok - presence without Origin is rejected"

STATUS="$(status -X POST "$BASE/api/chat?action=presence" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest")"
test "$STATUS" = "401"
echo "ok - presence without a chat cookie is rejected"

STATUS="$(status -X POST "$BASE/api/chat?action=presence" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest" -H "Cookie: stream_chat=$COOKIE")"
test "$STATUS" = "204"
echo "ok - presence accepts a signed chat cookie"

# A signed-in viewer is marked as me; a guest sees the same name without me.
HISTORY="$(curl -fsS "$BASE/api/chat?action=history&after_id=0" -H "Cookie: stream_chat=$COOKIE")"
printf '%s' "$HISTORY" | php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  $u = $d["online"][0] ?? null;
  if (!is_array($u) || ($u["name"] ?? "") !== "Test Pilot" || ($u["me"] ?? null) !== true
      || !is_int($u["since"] ?? null) || !array_key_exists("last_post", $u) || $u["last_post"] !== null) {
    exit(1);
  }
'
echo "ok - history lists the user and marks me"

GUEST="$(curl -fsS "$BASE/api/chat?action=history&after_id=0")"
printf '%s' "$GUEST" | php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  $u = $d["online"][0] ?? null;
  exit(is_array($u) && ($u["name"] ?? "") === "Test Pilot" && ($u["me"] ?? null) === false ? 0 : 1);
'
echo "ok - guests see the online list without me"

# Posting updates last_post.
STATUS="$(status -X POST "$BASE/api/chat?action=post" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest" -H "Content-Type: application/json" -H "Cookie: stream_chat=$COOKIE" --data '{"text":"hello"}')"
test "$STATUS" = "200"
echo "ok - a message is accepted"

HISTORY="$(curl -fsS "$BASE/api/chat?action=history&after_id=0" -H "Cookie: stream_chat=$COOKIE")"
printf '%s' "$HISTORY" | php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  $u = $d["online"][0] ?? null;
  exit(is_array($u) && is_int($u["last_post"] ?? null) && $u["last_post"] > 0 && $u["last_post"] >= $u["since"] ? 0 : 1);
'
echo "ok - posting updates last_post"

STATUS="$(status -X POST "$BASE/api/chat?action=presence" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest" -H "Cookie: stream_chat=$COOKIE")"
test "$STATUS" = "204"
echo "ok - duplicate heartbeat is coalesced"

exit 0
