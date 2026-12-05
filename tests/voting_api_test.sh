#!/usr/bin/env bash
# End-to-end test for the stream `/api/voting` endpoint.
#
# Self-contained: a temporary STREAM_CONFIG, a stub events server on its own
# port (it verifies the HMAC over the raw body and counts requests), and a
# second stream server with voting disabled. No Docker or database needed.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${VOTING_API_TEST_PORT:-8150}"
STUB_PORT="${VOTING_API_STUB_PORT:-8151}"
DISABLED_PORT="${VOTING_API_DISABLED_PORT:-8152}"
BASE="http://127.0.0.1:$PORT"
STUB_BASE="http://127.0.0.1:$STUB_PORT"
DISABLED_BASE="http://127.0.0.1:$DISABLED_PORT"
TMP="$(mktemp -d)"
SECRET="voting-test-secret"
SRV=""
STUB_SRV=""
DISABLED_SRV=""
cleanup() {
    for pid in "$SRV" "$STUB_SRV" "$DISABLED_SRV"; do
        if [ -n "$pid" ]; then
            kill "$pid" 2>/dev/null || true
            wait "$pid" 2>/dev/null || true
        fi
    done
    rm -rf "$TMP"
}
trap cleanup EXIT

fail() {
    echo "not ok - $*"
    exit 1
}
ok() {
    echo "ok - $*"
}
status() {
    curl -s -o /dev/null -w '%{http_code}' "$@"
}

# --- Temporary configs -------------------------------------------------------

cat >"$TMP/config-enabled.php" <<PHP
<?php
return array(
    'chatEnabled' => true,
    'chatSsoSecret' => '$SECRET',
    'chatEventsUrl' => 'http://127.0.0.1:1',
    'votingEventAlias' => 'demo',
    'votingEnabled' => true,
);
PHP

cat >"$TMP/config-disabled.php" <<PHP
<?php
return array(
    'chatEnabled' => true,
    'chatSsoSecret' => '$SECRET',
    'chatEventsUrl' => 'http://127.0.0.1:1',
    'votingEventAlias' => 'demo',
    'votingEnabled' => false,
);
PHP

# --- Stub events server ------------------------------------------------------

cat >"$TMP/stub.php" <<'PHP'
<?php
// Throwaway stand-in for POST /api/stream/live-voting. It verifies the
// signature over the raw body, counts every accepted request and records the
// raw bodies so the test can inspect client_ip/user_agent.
$secret = getenv('VOTING_TEST_SECRET');
$dir = getenv('VOTING_TEST_STUB_DIR');
$raw = file_get_contents('php://input');
$signature = isset($_SERVER['HTTP_X_STREAM_SIGNATURE'])
    ? trim((string) $_SERVER['HTTP_X_STREAM_SIGNATURE'])
    : '';
$expected = hash_hmac('sha256', "stream-live-voting\n" . (string) $raw, (string) $secret);
header('Content-Type: application/json');
if ($secret === '' || $raw === '' || !hash_equals($expected, $signature)) {
    http_response_code(403);
    echo '{"errors":{"general":"Invalid signature"}}';
    exit;
}

$handle = fopen($dir . '/stub-count', 'c+');
flock($handle, LOCK_EX);
$count = (int) stream_get_contents($handle);
ftruncate($handle, 0);
rewind($handle);
fwrite($handle, (string) ($count + 1));
fflush($handle);
flock($handle, LOCK_UN);
fclose($handle);
file_put_contents($dir . '/stub-bodies.log', $raw . "\n", FILE_APPEND | LOCK_EX);

$payload = json_decode($raw, true);
$action = is_array($payload) && isset($payload['action']) ? $payload['action'] : '';
if ($action === 'state') {
    echo json_encode(array(
        'open' => true,
        'category' => 'Demo',
        'current' => 2,
        'coming' => null,
        'end' => null,
        'works' => array(
            array(
                'id' => 1,
                'title' => 'First Work',
                'author' => 'Author A',
                'competitionTitle' => 'Demo',
                'position' => 1,
                'screenshot' => '',
                'options' => array(1, 7, 10),
            ),
            array(
                'id' => 2,
                'title' => 'Second Work',
                'author' => 'Author B',
                'competitionTitle' => 'Demo',
                'position' => 2,
                'screenshot' => 'https://events.example/2.png',
                'options' => array(1, 7, 10),
            ),
        ),
    ));
    exit;
}
if ($action === 'myVotes') {
    // A missing uid would mean the stream forgot to forward the session.
    $uid = isset($payload['uid']) && is_int($payload['uid']) ? $payload['uid'] : 0;
    if ($uid <= 0) {
        http_response_code(400);
        echo '{"errors":{"general":"Invalid user"}}';
        exit;
    }
    // Distinct users must get distinct maps; a shared map would hide a leak.
    if ($uid === 9) {
        echo '{"ok":true,"voted":{"2":9}}';
        exit;
    }
    echo '{"ok":true,"voted":{"1":7}}';
    exit;
}
if ($action === 'vote') {
    $uid = isset($payload['uid']) && is_int($payload['uid']) ? $payload['uid'] : 0;
    if ($uid <= 0) {
        http_response_code(400);
        echo '{"errors":{"general":"Invalid user"}}';
        exit;
    }
    $workID = isset($payload['workID']) ? (int) $payload['workID'] : 0;
    $vote = isset($payload['vote']) ? (int) $payload['vote'] : -1;
    if ($workID !== 1) {
        http_response_code(400);
        echo '{"errors":{"general":"Invalid work"}}';
        exit;
    }
    echo json_encode(array('ok' => true, 'voted' => array((string) $workID => $vote)));
    exit;
}
http_response_code(400);
echo '{"errors":{"general":"Unknown action"}}';
PHP

VOTING_TEST_SECRET="$SECRET" VOTING_TEST_STUB_DIR="$TMP" \
    php -S 127.0.0.1:"$STUB_PORT" "$TMP/stub.php" >"$TMP/stub.log" 2>&1 &
STUB_SRV=$!
for _ in $(seq 1 100); do
    curl -s -o /dev/null "http://127.0.0.1:$STUB_PORT/" && break
    sleep 0.05
done

# --- Stream servers ----------------------------------------------------------

STREAM_CONFIG="$TMP/config-enabled.php" \
    VOTING_EVENTS_URL="$STUB_BASE" \
    VOTING_DATA_DIR="$TMP/voting" \
    php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" "$ROOT/router.php" \
    >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do
    curl -s -o /dev/null "$BASE/" && break
    sleep 0.05
done

STREAM_CONFIG="$TMP/config-disabled.php" \
    VOTING_EVENTS_URL="$STUB_BASE" \
    VOTING_DATA_DIR="$TMP/voting-disabled" \
    php -S 127.0.0.1:"$DISABLED_PORT" -t "$ROOT/public_html" "$ROOT/router.php" \
    >"$TMP/disabled-server.log" 2>&1 &
DISABLED_SRV=$!
for _ in $(seq 1 100); do
    curl -s -o /dev/null "$DISABLED_BASE/" && break
    sleep 0.05
done

# --- A signed chat session ---------------------------------------------------

COOKIE="$(ROOT="$ROOT" SECRET="$SECRET" php -r '
    require getenv("ROOT") . "/includes/chat_token.php";
    echo chatCookieEncode(
        array("uid" => 7, "name" => "Test Pilot", "exp" => time() + 3600),
        getenv("SECRET")
    );
')"
[ -n "$COOKIE" ] || fail "could not build a chat cookie"

COOKIE2="$(ROOT="$ROOT" SECRET="$SECRET" php -r '
    require getenv("ROOT") . "/includes/chat_token.php";
    echo chatCookieEncode(
        array("uid" => 9, "name" => "Second Pilot", "exp" => time() + 3600),
        getenv("SECRET")
    );
')"
[ -n "$COOKIE2" ] || fail "could not build a second chat cookie"

# --- Public state ------------------------------------------------------------

STATE="$(curl -fsS -D "$TMP/state-headers" "$BASE/api/voting")"

# Keep the two GETs back-to-back so the TTL window is just two local curls;
# the counter is read before any further processing can widen it.
SECOND="$(curl -fsS "$BASE/api/voting")"
test "$(cat "$TMP/stub-count")" = "1" || fail "state was fetched more than once"

grep -qi '^Cache-Control: no-store' "$TMP/state-headers" || fail "state is not no-store"
grep -qi '^Vary: Cookie' "$TMP/state-headers" || fail "state does not vary on Cookie"
printf '%s' "$STATE" | grep -q '"enabled":true' || fail "state is not enabled"
printf '%s' "$STATE" | grep -q '"open":true' || fail "state is not open"
printf '%s' "$STATE" | grep -q '"current":2' || fail "state has no current work"
printf '%s' "$STATE" | grep -q '"stale":false' || fail "fresh state is stale"
printf '%s' "$STATE" | grep -q '"title":"First Work"' || fail "state has no works"
printf '%s' "$STATE" | grep -q '"user":null' || fail "guest state has a user"
if printf '%s' "$STATE" | grep -q '"voted"'; then
    fail "public state leaks voted"
fi
printf '%s' "$SECOND" | grep -q '"open":true' || fail "cached state is not open"
ok "GET state returns the public state"

ok "state is cached"

# --- myVotes -----------------------------------------------------------------

test "$(status "$BASE/api/voting?action=mine")" = "401" || fail "mine does not need a session"
ok "mine needs a session"

MINE="$(curl -fsS "$BASE/api/voting?action=mine" -H "Cookie: stream_chat=$COOKIE")"
printf '%s' "$MINE" | grep -q '"ok":true' || fail "mine is not ok"
printf '%s' "$MINE" | grep -q '"voted":{"1":7}' || fail "mine has no voted map"
ok "mine returns the viewer's votes"

# A second session must get its own map, and both requests must forward uid.
MINE2="$(curl -fsS "$BASE/api/voting?action=mine" -H "Cookie: stream_chat=$COOKIE2")"
printf '%s' "$MINE2" | grep -q '"ok":true' || fail "second mine is not ok"
printf '%s' "$MINE2" | grep -q '"voted":{"2":9}' || fail "second mine has the wrong map"
test "$MINE" != "$MINE2" || fail "myVotes leaked across users"
grep -Eq '"action":"myVotes"[^}]*"uid":7' "$TMP/stub-bodies.log" || fail "mine did not forward uid 7"
grep -Eq '"action":"myVotes"[^}]*"uid":9' "$TMP/stub-bodies.log" || fail "mine did not forward uid 9"
ok "myVotes is per user and forwards uid"

# --- Votes -------------------------------------------------------------------

test "$(status -X POST "$BASE/api/voting?action=vote" \
    -H 'Content-Type: application/json' --data '{"workID":1,"vote":7}')" = "403" \
    || fail "vote without Origin is not rejected"
ok "vote without Origin is rejected"

test "$(status -X POST "$BASE/api/voting?action=vote" \
    -H 'Origin: http://evil.example' -H 'X-Requested-With: XMLHttpRequest' \
    -H "Cookie: stream_chat=$COOKIE" \
    -H 'Content-Type: application/json' --data '{"workID":1,"vote":7}')" = "403" \
    || fail "foreign Origin is not rejected"
ok "foreign Origin is rejected"

test "$(status -X POST "$BASE/api/voting?action=vote" \
    -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' \
    -H 'Content-Type: application/json' --data '{"workID":1,"vote":7}')" = "401" \
    || fail "unauthenticated vote is not rejected"
ok "unauthenticated vote is rejected"

VOTE="$(curl -fsS -X POST "$BASE/api/voting?action=vote" \
    -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' \
    -H "Cookie: stream_chat=$COOKIE" \
    -H 'User-Agent: voting-test-agent' \
    -H 'Content-Type: application/json' --data '{"workID":1,"vote":7}')"
printf '%s' "$VOTE" | grep -q '"ok":true' || fail "vote is not ok"
printf '%s' "$VOTE" | grep -q '"voted":{"1":7}' || fail "vote result has no map"
grep -q '"action":"vote"' "$TMP/stub-bodies.log" || fail "stub saw no vote request"
grep -Eq '"action":"vote"[^}]*"uid":7' "$TMP/stub-bodies.log" || fail "vote request did not forward uid"
grep -q '"workID":1' "$TMP/stub-bodies.log" || fail "vote request has no workID"
grep -q '"vote":7' "$TMP/stub-bodies.log" || fail "vote request has no vote"
grep -q '"client_ip":"127.0.0.1"' "$TMP/stub-bodies.log" || fail "vote request has no client_ip"
grep -q '"user_agent":"voting-test-agent"' "$TMP/stub-bodies.log" || fail "vote request has no user_agent"
ok "a valid vote is forwarded with the real client metadata"

REJECTED="$(curl -s -o "$TMP/rejected-body" -w '%{http_code}' -X POST "$BASE/api/voting?action=vote" \
    -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' \
    -H "Cookie: stream_chat=$COOKIE" \
    -H 'Content-Type: application/json' --data '{"workID":999,"vote":7}')"
test "$REJECTED" = "400" || fail "a vote for an unknown work is not rejected (got $REJECTED)"
grep -q '"error":"Vote rejected"' "$TMP/rejected-body" || fail "rejected vote has no error"
ok "a vote for an unknown work is rejected"

# --- Methods and actions -----------------------------------------------------

test "$(status -X PUT "$BASE/api/voting")" = "405" || fail "PUT is not 405"
ok "PUT is not allowed"

test "$(status "$BASE/api/voting?action=bogus")" = "400" || fail "unknown action is not 400"
ok "an unknown action is a 400"

# --- Disabled kill switch ----------------------------------------------------

DIS_COUNT_BEFORE="$(cat "$TMP/stub-count")"
DIS_STATUS="$(curl -s -o "$TMP/disabled-body" -w '%{http_code}' "$DISABLED_BASE/api/voting")"
DIS_COUNT_AFTER="$(cat "$TMP/stub-count")"
test "$DIS_STATUS" = "503" || fail "disabled voting is not 503 (got $DIS_STATUS)"
grep -q '"enabled":false' "$TMP/disabled-body" || fail "disabled voting has no enabled:false"
test "$DIS_COUNT_AFTER" = "$DIS_COUNT_BEFORE" || fail "disabled voting called events"
ok "votingEnabled=false answers 503 enabled:false"

# Bash does not always run an EXIT trap when the script falls off the end.
exit 0
