#!/usr/bin/env bash
# Roles in /admin: the owner keeps the password and Settings; an operator is an
# events user with a live `op` grant in the signed chat cookie. Runs against a
# throwaway config file through STREAM_ADMIN_CONFIG.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${ADMIN_ROLE_TEST_PORT:-8153}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
SRV=""
cleanup() { [ -n "$SRV" ] && kill "$SRV" 2>/dev/null || true; rm -rf "$TMP"; }
trap cleanup EXIT

SECRET="role-test-secret-0123456789"
CONFIG="$TMP/site-config.php"
cat >"$CONFIG" <<PHP
<?php
return array(
        'password' => 'owner-secret',
        'titlePrefix' => 'Role Test',
        'header' => 'Role Test',
        'icon' => '',
        'iconLink' => '',
        'gameTitle' => 'TEST',
        'gameDayTimezone' => 'Europe/Moscow',
        'eventAlias' => 'role-test',
        'chatEventsUrl' => 'http://127.0.0.1:1',
        'chatEnabled' => true,
        'chatSsoSecret' => '$SECRET',
);
PHP

GAME_DATA_DIR="$TMP/game" ROOT="$ROOT" php -r '
        require getenv("ROOT") . "/includes/game_store.php";
        $dir = getenv("GAME_DATA_DIR");
        @mkdir($dir . "/daily", 0775, true);
        $row = json_encode(["uid" => 1, "name" => "Alice", "score" => 100, "ts" => time()], JSON_UNESCAPED_SLASHES) . "\n";
        file_put_contents($dir . "/alltime.jsonl", $row);
        $day = gameDayKey(time(), "Europe/Moscow");
        file_put_contents($dir . "/daily/" . $day . ".jsonl", $row);
'

write_stat_fixture() {
        cat >"$TMP/rtmp-stat.xml" <<'XML'
<?xml version="1.0" encoding="utf-8" ?>
<rtmp>
<nginx_rtmp_version>9.9.9-test</nginx_rtmp_version>
<uptime>3600</uptime>
<server>
<application>
<name>live-123</name>
<live>
<stream>
<name>main</name>
<time>65000</time>
<bw_in>2500000</bw_in>
<bw_out>120000</bw_out>
<bytes_in>1048576</bytes_in>
<bytes_out>2048</bytes_out>
<nclients>3</nclients>
<client><id>1</id><address>203.0.113.5</address><time>65000</time><flashver>FMLE-test</flashver><publishing/><active/></client>
<client><id>2</id><address>127.0.0.1</address><time>5000</time><flashver>restream-test</flashver><active/></client>
<client><id>3</id><address>127.0.0.2</address><time>4000</time><flashver>recorder-test</flashver><active/></client>
<publishing/>
<active/>
</stream>
</live>
</application>
</server>
</rtmp>
XML
}
write_stat_fixture

printf '{"test":%s}\n' "$(( $(date +%s) + 300 ))" >"$TMP/viewers.json"

STREAM_ADMIN_CONFIG="$CONFIG" RESTREAM_DIR="$TMP/restream" CHAT_DATA_DIR="$TMP/chat" GAME_DATA_DIR="$TMP/game" RTMP_STAT_URL="file://$TMP/rtmp-stat.xml" VIEWERS_FILE="$TMP/viewers.json" VIEWERS_URL="http://127.0.0.1:1/views" \
        php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" "$ROOT/router.php" \
        >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do curl -fsS "$BASE/" >/dev/null 2>&1 && break; sleep 0.05; done

fail() { echo "not ok - $*"; exit 1; }
ok() { echo "ok - $*"; }

expect_contains() {
        case "$1" in
                *"$2"*) ok "$3" ;;
                *) fail "$3 (missing: $2)" ;;
        esac
}
expect_missing() {
        case "$1" in
                *"$2"*) fail "$3 (unexpected: $2)" ;;
                *) ok "$3" ;;
        esac
}
expect_status() {
        if [ "$1" = "$2" ]; then ok "$3"; else fail "$3 (expected $2, got $1)"; fi
}
expect_match() {
        if printf '%s' "$1" | grep -Eq "$2"; then ok "$3"; else fail "$3 (no match: $2)"; fi
}
pos() {
        printf '%s' "$1" | grep -boF "$2" | cut -d: -f1 | sed -n 1p
}
expect_before() { # body first second name
        local a b
        a="$(pos "$1" "$2")"
        b="$(pos "$1" "$3")"
        if [ -n "$a" ] && [ -n "$b" ] && [ "$a" -lt "$b" ]; then ok "$4"; else fail "$4 ($a/$b)"; fi
}

operator_cookie() { # alias op_exp_delta
        ROOT="$ROOT" SECRET="$SECRET" ALIAS="$1" TTL="$2" php -r '
                require getenv("ROOT") . "/includes/chat_token.php";
                echo chatCookieEncode([
                        "uid" => 42, "name" => "Event Manager", "exp" => time() + 3600,
                        "op" => 1, "op_alias" => getenv("ALIAS"),
                        "op_exp" => time() + (int) getenv("TTL"),
                ], getenv("SECRET"));
        '
}

csrf() { # jar
        curl -s -b "$1" -c "$1" "$BASE/admin" | php -r '
                $html = stream_get_contents(STDIN);
                echo preg_match("/name=\"csrf\" value=\"([^\"]*)\"/", $html, $m) ? $m[1] : "";
        '
}

login() { # jar password
        local jar="$1" pw="$2" token
        token="$(csrf "$jar")"
        [ -n "$token" ] || fail "no csrf token before login"
        curl -s -o /dev/null -b "$jar" -c "$jar" -X POST "$BASE/admin" \
                --data-urlencode 'action=login' \
                --data-urlencode "csrf=$token" \
                --data-urlencode "password=$pw"
}

dashboard() { curl -s -b "$1" -c "$1" "$BASE/admin"; }

# Writes a cookie jar that already carries a signed stream_chat value.
operator_jar() { # path cookie
        printf '# Netscape HTTP Cookie File\n127.0.0.1\tFALSE\t/\tFALSE\t0\tstream_chat\t%s\n' "$2" >"$1"
}

post() { # jar action [extra curl args...]
        local jar="$1" action="$2"
        shift 2
        local token
        token="$(csrf "$jar")"
        curl -s -o /dev/null -w '%{http_code}' -b "$jar" -c "$jar" -X POST "$BASE/admin" \
                --data-urlencode "action=$action" \
                --data-urlencode "csrf=$token" "$@"
}



OWNER="$TMP/owner.jar"
OPJAR="$TMP/operator.jar"
EXPIREDJAR="$TMP/expired.jar"
FOREIGNJAR="$TMP/foreign.jar"
operator_jar "$OPJAR" "$(operator_cookie role-test 300)"
operator_jar "$EXPIREDJAR" "$(operator_cookie role-test -1)"
operator_jar "$FOREIGNJAR" "$(operator_cookie another-event 300)"

# The owner keeps the password, Settings and the alias field.
login "$OWNER" owner-secret
OWNER_BODY="$(dashboard "$OWNER")"
expect_contains "$OWNER_BODY" 'data-admin-tab="settings"' 'owner sees the Settings tab'
expect_contains "$OWNER_BODY" 'value="save_settings"' 'owner gets the Settings save form'
expect_contains "$OWNER_BODY" 'id="eventAlias"' 'owner edits the event alias in Settings'
expect_contains "$OWNER_BODY" 'value="chat_toggle"' 'owner gets the chat toggle in Settings'
expect_contains "$OWNER_BODY" 'value="chat_clear"' 'owner gets Clear chat in Settings'
expect_contains "$OWNER_BODY" 'Logged as <strong>administrator' 'the owner is logged as administrator'
expect_contains "$OWNER_BODY" 'value="save"' 'owner keeps the Branding save form'
expect_missing "$OWNER_BODY" 'value="operator_toggle"' 'the operator toggle is gone'
expect_missing "$OWNER_BODY" 'value="operator_password"' 'the operator password form is gone'
expect_missing "$OWNER_BODY" 'id="operator-current-password"' 'the operator password is never shown'
expect_contains "$OWNER_BODY" 'data-admin-tab="voting"' 'owner sees the Voting tab'
expect_contains "$OWNER_BODY" 'data-admin-tab="restream"' 'owner sees the Restream tab'
expect_contains "$OWNER_BODY" 'data-admin-tab="stream"' 'owner sees the Stream tab'
expect_contains "$OWNER_BODY" 'id="admin-panel-stream"' 'the Stream panel exists'
expect_missing "$OWNER_BODY" 'data-admin-tab="chat"' 'the Chat tab is gone'
expect_missing "$OWNER_BODY" 'admin-panel-chat' 'the Chat panel is gone'
expect_before "$OWNER_BODY" 'data-admin-tab="stream"' 'data-admin-tab="restream"' 'Stream precedes Restream'
expect_before "$OWNER_BODY" 'data-admin-tab="restream"' 'data-admin-tab="recordings"' 'Restream precedes Recordings'
expect_before "$OWNER_BODY" 'data-admin-tab="recordings"' 'data-admin-tab="voting"' 'Recordings precedes Voting'
expect_before "$OWNER_BODY" 'data-admin-tab="voting"' 'data-admin-tab="game"' 'Voting precedes Game'
expect_before "$OWNER_BODY" 'data-admin-tab="game"' 'data-admin-tab="branding"' 'Game precedes Branding'
expect_before "$OWNER_BODY" 'data-admin-tab="branding"' 'data-admin-tab="settings"' 'Branding precedes Settings'
expect_contains "$OWNER_BODY" 'Stream is <strong>Live</strong>' 'the owner sees the live publisher'
expect_before "$OWNER_BODY" 'Stream is <strong>Live</strong>' 'HLS viewers: <strong>1</strong>' 'the stream status precedes HLS viewers'
expect_contains "$OWNER_BODY" 'HLS viewers: <strong>1</strong>' 'the owner sees the HLS viewer count'
expect_contains "$OWNER_BODY" 'page-ping fallback' 'the viewer count names the fallback source'
expect_contains "$OWNER_BODY" 'Publishing for' 'the stream summary is shown'
expect_contains "$OWNER_BODY" '203.0.113.5' 'the publisher address is shown'
expect_contains "$OWNER_BODY" 'FMLE-test' 'the publisher flash version is shown'
expect_contains "$OWNER_BODY" 'restream-test' 'the player flash version is shown'
expect_contains "$OWNER_BODY" '>Restream<' 'the restream subscriber is labelled'
expect_contains "$OWNER_BODY" '>Recorder<' 'the recorder subscriber is labelled'
expect_contains "$OWNER_BODY" 'text-bg-success' 'the subscriber badge is green'
expect_contains "$OWNER_BODY" 'id="stream-refresh"' 'the Stream Refresh button exists'
expect_contains "$OWNER_BODY" '9.9.9-test' 'the nginx-rtmp version is shown'
expect_contains "$OWNER_BODY" 'name="board" value="alltime"' 'owner may delete all-time rows'
expect_missing "$OWNER_BODY" 'value="game_clear"' 'the clear buttons are gone'
expect_contains "$OWNER_BODY" 'class="admin-tab active" id="admin-tab-stream"' 'Stream is the initial active tab'
expect_missing "$OWNER_BODY" 'class="admin-tab active" id="admin-tab-branding"' 'Branding is not initially active'
expect_contains "$OWNER_BODY" "activate('stream', false)" 'owner lands on Stream by default'

# An events manager with a live op grant gets the operator panel.
OPERATOR_BODY="$(dashboard "$OPJAR")"
expect_contains "$OPERATOR_BODY" 'data-admin-tab="recordings"' 'operator sees Recordings'
expect_contains "$OPERATOR_BODY" 'data-admin-tab="game"' 'operator sees Game'
expect_contains "$OPERATOR_BODY" 'Logged as <strong>Event Manager' 'the operator name is in the header'
expect_missing "$OPERATOR_BODY" 'data-admin-tab="chat"' 'operator has no Chat tab'
expect_missing "$OPERATOR_BODY" 'name="board" value="alltime"' 'operator has no all-time delete'
expect_missing "$OPERATOR_BODY" 'value="game_clear"' 'operator has no clear buttons'
expect_contains "$OPERATOR_BODY" 'data-admin-tab="voting"' 'operator sees the Voting tab'
expect_contains "$OPERATOR_BODY" 'data-admin-tab="restream"' 'operator sees the Restream tab'
expect_contains "$OPERATOR_BODY" 'data-admin-tab="stream"' 'operator sees the Stream tab'
expect_contains "$OPERATOR_BODY" 'id="admin-panel-stream"' 'operator gets the Stream panel'
expect_contains "$OPERATOR_BODY" 'Stream is <strong>Live</strong>' 'the operator sees the live publisher'
expect_contains "$OPERATOR_BODY" 'value="save"' 'operator may edit Branding'
expect_contains "$OPERATOR_BODY" 'value="voting_toggle"' 'operator gets the voting toggle'
expect_contains "$OPERATOR_BODY" 'value="restream_save"' 'operator gets the restream form'
expect_contains "$OPERATOR_BODY" 'Event: <strong>role-test' 'operator sees the event alias read-only'
expect_match "$OPERATOR_BODY" 'id="titlePrefix"[^>]*value=' 'operator Branding is editable'
expect_missing "$OPERATOR_BODY" 'data-admin-tab="settings"' 'operator has no Settings tab'
expect_missing "$OPERATOR_BODY" 'value="save_settings"' 'operator has no alias form'
expect_missing "$OPERATOR_BODY" 'value="chat_toggle"' 'operator has no chat toggle'
expect_contains "$OPERATOR_BODY" "activate('stream', false)" 'operator lands on Stream by default'

STATUS="$(post "$OPJAR" save --data-urlencode 'titlePrefix=Op' --data-urlencode 'header=Op header' --data-urlencode 'gameTitle=OP' --data-urlencode 'eventAlias=hijack')"
expect_status "$STATUS" 303 'operator may save Branding'
grep -q "'titlePrefix' => 'Op'" "$CONFIG" || fail "operator Branding was not saved"
grep -q "'eventAlias' => 'role-test'" "$CONFIG" || fail "operator save changed the event alias"
ok "operator save leaves the event alias alone"

STATUS="$(post "$OPJAR" delete --data-urlencode 'file=missing.mp4')"
expect_status "$STATUS" 303 'operator may use recording actions'

STATUS="$(post "$OPJAR" voting_toggle)"
expect_status "$STATUS" 303 'operator may toggle live voting'

RESTREAM_CONFIG="$TMP/restream/config"
STATUS="$(post "$OPJAR" restream_save --data-urlencode 'restreamUrl=rtmp://127.0.0.1/live' --data-urlencode 'restreamKey=live_test')"
expect_status "$STATUS" 303 'operator may save restream settings'
[ "$(sed -n 3p "$RESTREAM_CONFIG")" = 'live_test' ] && ok 'the saved key is written' || fail 'the saved key was not written'

OP_BODY="$(dashboard "$OPJAR")"
expect_contains "$OP_BODY" '…test' 'operator sees only the masked key'
expect_missing "$OP_BODY" 'live_test' 'operator HTML has no full key'
expect_missing "$OP_BODY" 'id="restream-key-show"' 'the Show button is gone'
expect_missing "$OP_BODY" 'id="restream-key-copy"' 'the Copy button is gone'
expect_contains "$OP_BODY" 'id="restream-refresh"' 'the Restream Refresh button exists'
expect_contains "$OP_BODY" 'window.location.reload()' 'Refresh reloads the page'
expect_missing "$OP_BODY" 'href="/admin#restream"' 'the old same-hash Refresh link is gone'
expect_contains "$OP_BODY" 'value="restream_reset"' 'the reset action is visible while a key exists'

# An empty key field keeps the saved key.
STATUS="$(post "$OPJAR" restream_save --data-urlencode 'restreamUrl=rtmp://127.0.0.1/live2')"
expect_status "$STATUS" 303 'operator may save the URL without a key'
[ "$(sed -n 2p "$RESTREAM_CONFIG")" = 'rtmp://127.0.0.1/live2' ] && ok 'the URL was updated' || fail 'the URL was not updated'
[ "$(sed -n 3p "$RESTREAM_CONFIG")" = 'live_test' ] && ok 'an empty key keeps the saved key' || fail 'an empty key cleared the saved key'

# A new key replaces the saved one.
STATUS="$(post "$OPJAR" restream_save --data-urlencode 'restreamUrl=rtmp://127.0.0.1/live2' --data-urlencode 'restreamKey=live_newkey')"
expect_status "$STATUS" 303 'operator may replace the stream key'
[ "$(sed -n 3p "$RESTREAM_CONFIG")" = 'live_newkey' ] && ok 'the new key replaced the saved key' || fail 'the new key was not saved'
OP_BODY="$(dashboard "$OPJAR")"
expect_contains "$OP_BODY" '…wkey' 'the replacement key is identified by its mask'
expect_missing "$OP_BODY" 'live_newkey' 'the replacement key is not rendered in full'

# The owner sees the same mask and no full key.
OWNER_BODY="$(dashboard "$OWNER")"
expect_contains "$OWNER_BODY" '…wkey' 'owner sees only the masked key'
expect_missing "$OWNER_BODY" 'live_newkey' 'owner HTML has no full key'
expect_missing "$OWNER_BODY" 'id="restream-key-show"' 'owner has no Show button'
expect_missing "$OWNER_BODY" 'id="restream-key-copy"' 'owner has no Copy button'

# Reset clears the key and disables restream, keeping the URL.
STATUS="$(post "$OPJAR" restream_reset)"
expect_status "$STATUS" 303 'operator may clear the key and disable restream'
[ "$(sed -n 1p "$RESTREAM_CONFIG")" = '0' ] && ok 'reset disables restream' || fail 'reset did not disable restream'
[ "$(sed -n 2p "$RESTREAM_CONFIG")" = 'rtmp://127.0.0.1/live2' ] && ok 'reset keeps the RTMP URL' || fail 'reset changed the RTMP URL'
[ "$(sed -n 3p "$RESTREAM_CONFIG")" = '' ] && ok 'reset clears the key' || fail 'reset left the key saved'
OP_BODY="$(dashboard "$OPJAR")"
expect_contains "$OP_BODY" 'Not set' 'the cleared key is shown as not set'
expect_missing "$OP_BODY" 'value="restream_reset"' 'the reset button is hidden when nothing remains'

# Disabled config wins over a momentarily running state.
printf 'running\n123\n%s\n0\n\n' "$(date +%s)" >"$TMP/restream/state"
OP_BODY="$(dashboard "$OPJAR")"
expect_contains "$OP_BODY" 'Disabled (stopping)' 'a disabling config shows Disabled (stopping)'

# The Stream tab degrades to a short message when the stat endpoint fails.
printf '%s' '<rtmp><nginx_rtmp_version>9.9.9-test</nginx_rtmp_version><uptime>5</uptime><server/></rtmp>' >"$TMP/rtmp-stat.xml"
OFFLINE_BODY="$(dashboard "$OWNER")"
expect_contains "$OFFLINE_BODY" 'Stream is <strong>Offline</strong>' 'an idle server is reported offline'
expect_contains "$OFFLINE_BODY" 'No publisher connected' 'offline shows no publisher'
rm -f "$TMP/rtmp-stat.xml"
UNAVAILABLE_BODY="$(dashboard "$OWNER")"
expect_contains "$UNAVAILABLE_BODY" 'Stats endpoint unavailable' 'a missing endpoint is reported'
printf '<html><body>oops</body></html>' >"$TMP/rtmp-stat.xml"
INVALID_BODY="$(dashboard "$OWNER")"
expect_contains "$INVALID_BODY" 'Unexpected stats response' 'a non-XML response is reported'
write_stat_fixture

for ACTION in chat_toggle save_settings chat_clear; do
        STATUS="$(post "$OPJAR" "$ACTION")"
        expect_status "$STATUS" 403 "operator is refused: $ACTION"
done

STATUS="$(post "$OPJAR" game_delete --data-urlencode 'board=today' --data-urlencode 'uid=1')"
expect_status "$STATUS" 303 'operator may delete a today score'
STATUS="$(post "$OPJAR" game_delete --data-urlencode 'board=alltime' --data-urlencode 'uid=1')"
expect_status "$STATUS" 403 'operator cannot delete an all-time score'
STATUS="$(post "$OWNER" game_delete --data-urlencode 'board=alltime' --data-urlencode 'uid=1')"
expect_status "$STATUS" 303 'owner may delete an all-time score'
STATUS="$(post "$OWNER" chat_clear)"
expect_status "$STATUS" 303 'owner may clear the chat'
STATUS="$(post "$OWNER" game_clear --data-urlencode 'board=today')"
expect_status "$STATUS" 303 'the removed clear action falls through as unknown'

# Expired or foreign-event grants are not operators.
EXPIRED_BODY="$(dashboard "$EXPIREDJAR")"
expect_contains "$EXPIRED_BODY" 'name="password"' 'an expired grant shows the login form'
expect_contains "$EXPIRED_BODY" 'id="admin-events-login"' 'the login form offers events login'
expect_contains "$EXPIRED_BODY" 'Log in via events' 'the events login button is labelled'
expect_before "$EXPIRED_BODY" 'id="admin-events-login"' '<summary>Full access</summary>' 'events login precedes Full access'
expect_contains "$EXPIRED_BODY" '<details class="admin-card mt-3">' 'Full access is collapsible'
expect_missing "$EXPIRED_BODY" 'autofocus' 'the collapsed Full access form does not autofocus'
expect_contains "$EXPIRED_BODY" 'stream_admin_logout=; Max-Age=0' 'the events login clears the local marker'
FOREIGN_BODY="$(dashboard "$FOREIGNJAR")"
expect_contains "$FOREIGN_BODY" 'name="password"' 'a grant for another event shows the login form'

# Full access clears the local logout marker too.
MARKERJAR="$TMP/marker.jar"
printf '# Netscape HTTP Cookie File\n127.0.0.1\tFALSE\t/\tFALSE\t0\tstream_admin_logout\t1\n' >"$MARKERJAR"
login "$MARKERJAR" owner-secret
MARKER_BODY="$(dashboard "$MARKERJAR")"
expect_contains "$MARKER_BODY" 'data-admin-tab="branding"' 'owner login clears the logout marker'

# Operator logout also clears the chat grant.
LOGOUT_TOKEN="$(csrf "$OPJAR")"
LOGOUT_HEADERS="$(curl -s -D - -o /dev/null -b "$OPJAR" -c "$OPJAR" -X POST "$BASE/admin" \
        --data-urlencode 'action=logout' --data-urlencode "csrf=$LOGOUT_TOKEN")"
expect_match "$(printf '%s' "$LOGOUT_HEADERS" | head -1)" '303' 'operator logs out'
expect_match "$LOGOUT_HEADERS" 'stream_chat=deleted' 'operator logout expires the chat cookie'
expect_match "$LOGOUT_HEADERS" 'stream_admin_logout=1' 'operator logout sets the local marker'
expect_match "$LOGOUT_HEADERS" 'Location: /admin' 'operator logout returns to the admin login'
expect_missing "$LOGOUT_HEADERS" 'events.retroscene.org' 'operator logout does not touch events'
AFTER_LOGOUT="$(dashboard "$OPJAR")"
expect_contains "$AFTER_LOGOUT" 'name="password"' 'the marker suppresses operator auto-login'
expect_missing "$AFTER_LOGOUT" 'data-admin-tab="branding"' 'the logged-out operator sees the login page'

# The owner edits the alias; the config follows.
STATUS="$(post "$OWNER" save_settings --data-urlencode 'eventAlias=new-alias')"
expect_status "$STATUS" 303 'owner saves the event alias'
grep -q "'eventAlias' => 'new-alias'" "$CONFIG" || fail "the event alias was not saved"
ok "the event alias is written to site-config.php"

STATUS="$(post "$OWNER" save_settings --data-urlencode 'eventAlias=Bad Alias')"
expect_status "$STATUS" 303 'an invalid alias is rejected with a flash redirect'
grep -q "'eventAlias' => 'new-alias'" "$CONFIG" || fail "an invalid alias changed the config"
ok "an invalid alias leaves the config alone"


exit 0
