#!/usr/bin/env bash
# Operator access through the chat session: auth, history and presence refresh.
#
# Boots a stub events endpoint that verifies the admin-access signature and a
# throwaway stream server. No local events database is needed.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STREAM_PORT="${OPERATOR_STREAM_PORT:-8157}"
EVENTS_PORT="${OPERATOR_EVENTS_PORT:-8158}"
BASE="http://127.0.0.1:$STREAM_PORT"
EVENTS="http://127.0.0.1:$EVENTS_PORT"
SECRET="operator-test-secret-0123456789"
TMP="$(mktemp -d)"
STREAM_SRV=""
EVENTS_SRV=""
cleanup() {
  [ -n "$STREAM_SRV" ] && kill "$STREAM_SRV" 2>/dev/null || true
  [ -n "$EVENTS_SRV" ] && kill "$EVENTS_SRV" 2>/dev/null || true
  [ -n "$STREAM_SRV" ] && wait "$STREAM_SRV" 2>/dev/null || true
  [ -n "$EVENTS_SRV" ] && wait "$EVENTS_SRV" 2>/dev/null || true
  rm -rf "$TMP"
}
trap cleanup EXIT

cat >"$TMP/events.php" <<'PHP'
<?php
$secret = getenv('STUB_SECRET');
$body = file_get_contents('php://input');
$signature = isset($_SERVER['HTTP_X_STREAM_SIGNATURE']) ? $_SERVER['HTTP_X_STREAM_SIGNATURE'] : '';
$expected = hash_hmac('sha256', "stream-admin-access\n" . $body, $secret);
header('Content-Type: application/json');
if ($signature === '' || !hash_equals($expected, $signature)) {
    http_response_code(403);
    echo '{"ok":false}';
    exit;
}
$payload = json_decode($body, true);
$uid = is_array($payload) && isset($payload['uid']) ? (int) $payload['uid'] : 0;
$modeFile = getenv('STUB_MODE');
$mode = is_file($modeFile) ? json_decode(file_get_contents($modeFile), true) : array();
$operator = is_array($mode) && !empty($mode[(string) $uid]);
echo json_encode(array('ok' => true, 'operator' => $operator));
PHP

cat >"$TMP/config.php" <<PHP
<?php
return array(
    'password' => 'owner-secret',
    'chatEnabled' => true,
    'chatSsoSecret' => '$SECRET',
    'chatEventsUrl' => '$EVENTS',
    'eventAlias' => 'demo',
);
PHP

echo '{"42":true,"7":false}' >"$TMP/mode.json"

STUB_SECRET="$SECRET" STUB_MODE="$TMP/mode.json" php -S 127.0.0.1:"$EVENTS_PORT" "$TMP/events.php" >"$TMP/events.log" 2>&1 &
EVENTS_SRV=$!
STREAM_CONFIG="$TMP/config.php" CHAT_DATA_DIR="$TMP/chat" php -S 127.0.0.1:"$STREAM_PORT" -t "$ROOT/public_html" "$ROOT/router.php" >"$TMP/stream.log" 2>&1 &
STREAM_SRV=$!
for _ in $(seq 1 100); do
  curl -fsS "$BASE/api/chat?action=history&after_id=0" >/dev/null 2>&1 && break
  sleep 0.05
done

token() {
  ROOT="$ROOT" SECRET="$SECRET" EVENTS="$EVENTS" USER_ID="$1" php -r '
    require getenv("ROOT") . "/includes/chat_token.php";
    echo chatJwtSign([
      "iss" => getenv("EVENTS"), "aud" => "stream", "sub" => (int) getenv("USER_ID"),
      "realname" => "Pilot", "iat" => time(), "exp" => time() + 300,
    ], getenv("SECRET"));
  '
}

auth() {
  curl -s -D "$TMP/headers" -X POST "$BASE/api/chat?action=auth" \
    -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' \
    --data "{\"token\":\"$(token "$1")\"}"
}

cookie_from_headers() {
  grep -i '^set-cookie: stream_chat=' "$TMP/headers" | sed 's/^[Ss]et-[Cc]ookie: stream_chat=//' | cut -d';' -f1 | tr -d '\r' | tail -1
}

cookie_claim() { # value key expected
  ROOT="$ROOT" COOKIE="$1" SECRET="$SECRET" KEY="$2" EXPECTED="$3" php -r '
    require getenv("ROOT") . "/includes/chat_token.php";
    $c = chatCookieDecode(getenv("COOKIE"), getenv("SECRET"), time());
    $actual = is_array($c) && array_key_exists(getenv("KEY"), $c) ? $c[getenv("KEY")] : null;
    exit($actual === (int) getenv("EXPECTED") ? 0 : 1);
  '
}

json_flag() {
  php -r '$d=json_decode(stream_get_contents(STDIN), true); exit(!empty($d["operator"]) ? 0 : 1);'
}

HISTORY="$(curl -fsS "$BASE/api/chat?action=history&after_id=0")"
printf '%s' "$HISTORY" | json_flag && { echo "not ok - a guest is not an operator"; exit 1; }
echo "ok - a guest is not an operator"

AUTH="$(auth 42)"
printf '%s' "$AUTH" | json_flag || { echo "not ok - a manager becomes an operator"; exit 1; }
echo "ok - a manager becomes an operator"
OP_COOKIE="$(cookie_from_headers)"
[ -n "$OP_COOKIE" ] || { echo "not ok - auth sets the chat cookie"; exit 1; }

HISTORY="$(curl -fsS "$BASE/api/chat?action=history&after_id=0" -H "Cookie: stream_chat=$OP_COOKIE")"
printf '%s' "$HISTORY" | json_flag || { echo "not ok - history reports the operator"; exit 1; }
echo "ok - history reports the operator"

AUTH="$(auth 7)"
if printf '%s' "$AUTH" | json_flag; then echo "not ok - a non-manager stays a viewer"; exit 1; fi
echo "ok - a non-manager stays a viewer"

# A near-expiry grant is rechecked by presence. A manager keeps op and gets a
# fresh op_exp; a revoked manager loses op. Both cases inspect the Set-Cookie
# the server actually sends, not a stale header file.
near_cookie() {
  ROOT="$ROOT" SECRET="$SECRET" php -r '
    require getenv("ROOT") . "/includes/chat_token.php";
    echo chatCookieEncode([
      "uid" => 42, "name" => "Pilot", "exp" => time() + 3600,
      "op" => 1, "op_alias" => "demo", "op_exp" => time() + 5,
    ], getenv("SECRET"));
  '
}
presence() { # cookie
  curl -s -o /dev/null -D "$TMP/headers" -w '%{http_code}' -X POST "$BASE/api/chat?action=presence" \
    -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H "Cookie: stream_chat=$1"
}

echo '{"42":true,"7":false}' >"$TMP/mode.json"
STATUS="$(presence "$(near_cookie)")"
[ "$STATUS" = "204" ] || { echo "not ok - presence refreshes the grant (got $STATUS)"; exit 1; }
NEW_COOKIE="$(cookie_from_headers)"
[ -n "$NEW_COOKIE" ] || { echo "not ok - presence reissues the cookie"; exit 1; }
[ "$NEW_COOKIE" != "$(near_cookie)" ] || { echo "not ok - presence sends a new cookie"; exit 1; }
cookie_claim "$NEW_COOKIE" op 1 || { echo "not ok - a manager keeps op after the refresh"; exit 1; }
echo "ok - a manager keeps the grant after the refresh"

echo '{"42":false,"7":false}' >"$TMP/mode.json"
STATUS="$(presence "$(near_cookie)")"
[ "$STATUS" = "204" ] || { echo "not ok - presence handles a revoked manager (got $STATUS)"; exit 1; }
NEW_COOKIE="$(cookie_from_headers)"
[ -n "$NEW_COOKIE" ] || { echo "not ok - presence reissues the cookie on revoke"; exit 1; }
if cookie_claim "$NEW_COOKIE" op 1; then echo "not ok - a revoked manager loses the grant"; exit 1; fi
HISTORY="$(curl -fsS "$BASE/api/chat?action=history&after_id=0" -H "Cookie: stream_chat=$NEW_COOKIE")"
if printf '%s' "$HISTORY" | json_flag; then echo "not ok - history reports the revoked manager"; exit 1; fi
echo "ok - a revoked manager loses the grant"

# An unreachable events site never grants operator rights and never blocks chat.
kill "$EVENTS_SRV" 2>/dev/null || true
EVENTS_SRV=""
AUTH="$(auth 42)"
printf '%s' "$AUTH" | json_flag && { echo "not ok - an unreachable events grants nothing"; exit 1; }
printf '%s' "$AUTH" | grep -q '"user"' || { echo "not ok - chat auth still succeeds without events"; exit 1; }
echo "ok - an unreachable events grants nothing and chat still works"

# The main page reads the flag from the history payload.
grep -q "data-operator" "$ROOT/public_html/assets/js/chat.js" || { echo "not ok - chat.js does not apply data-operator"; exit 1; }
grep -q "operator" "$ROOT/public_html/assets/js/chat.js" || { echo "not ok - chat.js does not read the operator flag"; exit 1; }
echo "ok - chat.js reads the operator flag"

[ -n "$STREAM_SRV" ] && kill "$STREAM_SRV" 2>/dev/null || true
[ -n "$EVENTS_SRV" ] && kill "$EVENTS_SRV" 2>/dev/null || true
STREAM_SRV=""
EVENTS_SRV=""
echo "operator api complete"
