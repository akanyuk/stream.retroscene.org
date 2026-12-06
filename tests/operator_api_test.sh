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

# Moderation: an operator may delete and purge; a viewer may not.
VIEWER_COOKIE="$(cookie_from_headers)"
POST_JSON="$(curl -s -X POST "$BASE/api/chat?action=post" \
  -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' \
  -H "Cookie: stream_chat=$OP_COOKIE" --data '{"text":"moderate me"}')"
MSG_ID="$(printf '%s' "$POST_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN), true); echo $d["message"]["id"] ?? 0;')"
[ "$MSG_ID" -gt 0 ] || { echo "not ok - operator can post a message"; exit 1; }
echo "ok - operator can post a message"

STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/api/chat?action=delete" \
  -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' \
  -H "Cookie: stream_chat=$VIEWER_COOKIE" --data "{\"id\":$MSG_ID}")"
[ "$STATUS" = "403" ] || { echo "not ok - a viewer cannot delete (got $STATUS)"; exit 1; }
echo "ok - a viewer cannot delete"

STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/api/chat?action=delete" \
  -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' \
  --data "{\"id\":$MSG_ID}")"
[ "$STATUS" = "401" ] || { echo "not ok - delete needs a session (got $STATUS)"; exit 1; }
echo "ok - delete needs a session"

STATUS="$(curl -s -o /dev/null -w '%{http_code}' "$BASE/api/chat?action=delete")"
[ "$STATUS" = "405" ] || { echo "not ok - GET delete is rejected (got $STATUS)"; exit 1; }
echo "ok - GET delete is rejected"

STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/api/chat?action=delete" \
  -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' \
  -H "Cookie: stream_chat=$OP_COOKIE" --data '{"id":0}')"
[ "$STATUS" = "400" ] || { echo "not ok - an invalid id is rejected (got $STATUS)"; exit 1; }
echo "ok - an invalid id is rejected"

STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/api/chat?action=delete" \
  -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' \
  -H "Cookie: stream_chat=$OP_COOKIE" --data '{"id":99999}')"
[ "$STATUS" = "404" ] || { echo "not ok - an unknown message is rejected (got $STATUS)"; exit 1; }
echo "ok - an unknown message is rejected"

DELETE_JSON="$(curl -s -X POST "$BASE/api/chat?action=delete" \
  -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' \
  -H "Cookie: stream_chat=$OP_COOKIE" --data "{\"id\":$MSG_ID}")"
printf '%s' "$DELETE_JSON" | php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  exit(is_array($d) && ($d["ok"] ?? null) === true && (int)($d["id"] ?? 0) > 0 && ($d["deleted_by"] ?? "") === "Pilot" ? 0 : 1);
' || { echo "not ok - operator deletes with the actor name ($DELETE_JSON)"; exit 1; }
echo "ok - operator deletes with the actor name"

HISTORY="$(curl -fsS "$BASE/api/chat?action=history&after_id=0" -H "Cookie: stream_chat=$OP_COOKIE")"
printf '%s' "$HISTORY" | php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  $hit = null;
  foreach ($d["deleted"] ?? [] as $row) {
    if (is_array($row) && (int)($row["id"] ?? 0) > 0 && ($row["by"] ?? "") === "Pilot") { $hit = $row; }
  }
  exit($hit === null ? 1 : 0);
' || { echo "not ok - history carries the tombstone actor"; exit 1; }
echo "ok - history carries the tombstone actor"

# A live message cannot be purged; the tombstone can, and the epoch changes.
POST_JSON="$(curl -s -X POST "$BASE/api/chat?action=post" \
  -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' \
  -H "Cookie: stream_chat=$OP_COOKIE" --data '{"text":"purge me later"}')"
LIVE_ID="$(printf '%s' "$POST_JSON" | php -r '$d=json_decode(stream_get_contents(STDIN), true); echo $d["message"]["id"] ?? 0;')"
STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/api/chat?action=purge" \
  -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' \
  -H "Cookie: stream_chat=$OP_COOKIE" --data "{\"id\":$LIVE_ID}")"
[ "$STATUS" = "400" ] || { echo "not ok - a live message cannot be purged (got $STATUS)"; exit 1; }
echo "ok - a live message cannot be purged"

BEFORE_EPOCH="$(curl -fsS "$BASE/api/chat?action=history&after_id=0" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["epoch"] ?? "";')"
PURGE_JSON="$(curl -s -X POST "$BASE/api/chat?action=purge" \
  -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' \
  -H "Cookie: stream_chat=$OP_COOKIE" --data "{\"id\":$MSG_ID}")"
printf '%s' "$PURGE_JSON" | php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  exit(is_array($d) && ($d["ok"] ?? null) === true && is_string($d["epoch"] ?? null) && $d["epoch"] !== "" ? 0 : 1);
' || { echo "not ok - operator purges a tombstone ($PURGE_JSON)"; exit 1; }
echo "ok - operator purges a tombstone"

AFTER_EPOCH="$(curl -fsS "$BASE/api/chat?action=history&after_id=0" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["epoch"] ?? "";')"
[ "$BEFORE_EPOCH" != "$AFTER_EPOCH" ] || { echo "not ok - purge issues a new epoch"; exit 1; }
echo "ok - purge issues a new epoch"

HISTORY="$(curl -fsS "$BASE/api/chat?action=history&after_id=0")"
printf '%s' "$HISTORY" | MSG_ID="$MSG_ID" php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  foreach ($d["messages"] ?? [] as $m) {
    if ((int)($m["id"] ?? 0) === (int)getenv("MSG_ID")) exit(1);
  }
  exit(0);
' || { echo "not ok - purge removes the message"; exit 1; }
echo "ok - purge removes the message"

# Service messages are removed at once, without a tombstone.
SYS_ID="$(ROOT="$ROOT" CHAT_DATA_DIR="$TMP/chat" php -r '
  require getenv("ROOT") . "/includes/chat_store.php";
  chatStoreAppend(chatStoreDir(), [
    "uid" => 0, "name" => "ZEPPELIN RUN", "text" => "TROPHY TEST", "posted" => time(), "system" => true,
  ], time());
  $data = chatStoreRead(chatStoreDir(), time());
  foreach ($data["messages"] as $message) {
    if (!empty($message["system"])) { echo $message["id"]; break; }
  }
')"
[ -n "$SYS_ID" ] || { echo "not ok - a service message is seeded"; exit 1; }
SYS_EPOCH="$(curl -fsS "$BASE/api/chat?action=history&after_id=0" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["epoch"] ?? "";')"
SYS_JSON="$(curl -s -X POST "$BASE/api/chat?action=delete" \
  -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json' \
  -H "Cookie: stream_chat=$OP_COOKIE" --data "{\"id\":$SYS_ID}")"
printf '%s' "$SYS_JSON" | php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  exit(is_array($d) && ($d["ok"] ?? null) === true && ($d["purged"] ?? null) === true && is_string($d["epoch"] ?? null) ? 0 : 1);
' || { echo "not ok - a service message is purged at once ($SYS_JSON)"; exit 1; }
echo "ok - a service message is purged at once"
HISTORY="$(curl -fsS "$BASE/api/chat?action=history&after_id=0")"
printf '%s' "$HISTORY" | SYS_ID="$SYS_ID" php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  foreach ($d["messages"] ?? [] as $m) {
    if ((int)($m["id"] ?? 0) === (int)getenv("SYS_ID")) exit(1);
  }
  foreach ($d["deleted"] ?? [] as $row) {
    if ((int)($row["id"] ?? 0) === (int)getenv("SYS_ID")) exit(1);
  }
  exit(0);
' || { echo "not ok - a service message leaves no tombstone"; exit 1; }
echo "ok - a service message leaves no tombstone"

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
