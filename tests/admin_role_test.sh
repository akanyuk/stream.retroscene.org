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

STREAM_ADMIN_CONFIG="$CONFIG" RESTREAM_DIR="$TMP/restream" \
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
expect_contains "$OWNER_BODY" 'value="save"' 'owner keeps the Branding save form'
expect_missing "$OWNER_BODY" 'value="operator_toggle"' 'the operator toggle is gone'
expect_missing "$OWNER_BODY" 'value="operator_password"' 'the operator password form is gone'
expect_missing "$OWNER_BODY" 'id="operator-current-password"' 'the operator password is never shown'
expect_contains "$OWNER_BODY" 'data-admin-tab="voting"' 'owner sees the Voting tab'
expect_contains "$OWNER_BODY" 'data-admin-tab="restream"' 'owner sees the Restream tab'
expect_contains "$OWNER_BODY" "activate('branding', false)" 'owner lands on Branding by default'

# An events manager with a live op grant gets the operator panel.
OPERATOR_BODY="$(dashboard "$OPJAR")"
expect_contains "$OPERATOR_BODY" 'data-admin-tab="recordings"' 'operator sees Recordings'
expect_contains "$OPERATOR_BODY" 'data-admin-tab="chat"' 'operator sees Chat'
expect_contains "$OPERATOR_BODY" 'data-admin-tab="game"' 'operator sees Game'
expect_contains "$OPERATOR_BODY" 'data-admin-tab="voting"' 'operator sees the Voting tab'
expect_contains "$OPERATOR_BODY" 'data-admin-tab="restream"' 'operator sees the Restream tab'
expect_contains "$OPERATOR_BODY" 'value="save"' 'operator may edit Branding'
expect_contains "$OPERATOR_BODY" 'value="voting_toggle"' 'operator gets the voting toggle'
expect_contains "$OPERATOR_BODY" 'value="restream_save"' 'operator gets the restream form'
expect_contains "$OPERATOR_BODY" 'Event: <strong>role-test' 'operator sees the event alias read-only'
expect_match "$OPERATOR_BODY" 'id="titlePrefix"[^>]*value=' 'operator Branding is editable'
expect_missing "$OPERATOR_BODY" 'data-admin-tab="settings"' 'operator has no Settings tab'
expect_missing "$OPERATOR_BODY" 'value="save_settings"' 'operator has no alias form'
expect_missing "$OPERATOR_BODY" 'value="chat_toggle"' 'operator has no chat toggle'
expect_contains "$OPERATOR_BODY" "activate('branding', false)" 'operator lands on Branding by default'

STATUS="$(post "$OPJAR" save --data-urlencode 'titlePrefix=Op' --data-urlencode 'header=Op header' --data-urlencode 'gameTitle=OP' --data-urlencode 'eventAlias=hijack')"
expect_status "$STATUS" 303 'operator may save Branding'
grep -q "'titlePrefix' => 'Op'" "$CONFIG" || fail "operator Branding was not saved"
grep -q "'eventAlias' => 'role-test'" "$CONFIG" || fail "operator save changed the event alias"
ok "operator save leaves the event alias alone"

STATUS="$(post "$OPJAR" delete --data-urlencode 'file=missing.mp4')"
expect_status "$STATUS" 303 'operator may use recording actions'

STATUS="$(post "$OPJAR" voting_toggle)"
expect_status "$STATUS" 303 'operator may toggle live voting'

STATUS="$(post "$OPJAR" restream_save --data-urlencode 'restreamUrl=rtmp://127.0.0.1/live' --data-urlencode 'restreamKey=live_test')"
expect_status "$STATUS" 303 'operator may save restream settings'

for ACTION in chat_toggle save_settings; do
        STATUS="$(post "$OPJAR" "$ACTION")"
        expect_status "$STATUS" 403 "operator is refused: $ACTION"
done

# Expired or foreign-event grants are not operators.
EXPIRED_BODY="$(dashboard "$EXPIREDJAR")"
expect_contains "$EXPIRED_BODY" 'name="password"' 'an expired grant shows the login form'
expect_contains "$EXPIRED_BODY" 'id="admin-events-login"' 'the login form offers events login'
expect_contains "$EXPIRED_BODY" 'Log in via events' 'the events login button is labelled'
FOREIGN_BODY="$(dashboard "$FOREIGNJAR")"
expect_contains "$FOREIGN_BODY" 'name="password"' 'a grant for another event shows the login form'

# Operator logout also clears the chat grant.
LOGOUT_TOKEN="$(csrf "$OPJAR")"
LOGOUT_HEADERS="$(curl -s -D - -o /dev/null -b "$OPJAR" -c "$OPJAR" -X POST "$BASE/admin" \
        --data-urlencode 'action=logout' --data-urlencode "csrf=$LOGOUT_TOKEN")"
expect_match "$(printf '%s' "$LOGOUT_HEADERS" | head -1)" '303' 'operator logs out'
expect_match "$LOGOUT_HEADERS" 'stream_chat=deleted' 'operator logout expires the chat cookie'
expect_match "$LOGOUT_HEADERS" 'Location: http://127.0.0.1:1/\?action=logout' 'operator logout ends the events session'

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
