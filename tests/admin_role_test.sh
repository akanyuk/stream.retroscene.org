#!/usr/bin/env bash
# Role separation in /admin: owner keeps full access, operator gets Recordings,
# Chat and Game plus read-only Branding, and never Settings. Runs against a
# throwaway config file through STREAM_ADMIN_CONFIG.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${ADMIN_ROLE_TEST_PORT:-8151}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
SRV=""
cleanup() { [ -n "$SRV" ] && kill "$SRV" 2>/dev/null || true; rm -rf "$TMP"; }
trap cleanup EXIT

CONFIG="$TMP/site-config.php"
cat >"$CONFIG" <<'PHP'
<?php
return array(
        'password' => 'owner-secret',
        'operatorEnabled' => true,
        'operatorPassword' => 'operator-secret',
        'titlePrefix' => 'Role Test',
        'header' => 'Role Test',
        'icon' => '',
        'iconLink' => '',
        'gameTitle' => 'TEST',
        'gameDayTimezone' => 'Europe/Moscow',
        'chatEnabled' => true,
        'chatSsoSecret' => 'deadbeef',
);
PHP

STREAM_ADMIN_CONFIG="$CONFIG" RESTREAM_DIR="$TMP/restream" \
        php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" "$ROOT/router.php" \
        >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do curl -fsS "$BASE/" >/dev/null 2>&1 && break; sleep 0.05; done

fail() { echo "not ok - $*"; exit 1; }
ok() { echo "ok - $*"; }

expect_contains() { # body needle name
        case "$1" in
                *"$2"*) ok "$3" ;;
                *) fail "$3 (missing: $2)" ;;
        esac
}
expect_missing() { # body needle name
        case "$1" in
                *"$2"*) fail "$3 (unexpected: $2)" ;;
                *) ok "$3" ;;
        esac
}
expect_status() { # got want name
        if [ "$1" = "$2" ]; then ok "$3"; else fail "$3 (expected $2, got $1)"; fi
}
expect_match() { # body regex name
        if printf '%s' "$1" | grep -Eq "$2"; then ok "$3"; else fail "$3 (no match: $2)"; fi
}

csrf() { # jar
        curl -s -b "$1" -c "$1" "$BASE/admin" \
                | sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' | head -1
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
OPERATOR="$TMP/operator.jar"

# The owner keeps the full panel, including the new Settings tab.
login "$OWNER" owner-secret
OWNER_BODY="$(dashboard "$OWNER")"
expect_contains "$OWNER_BODY" 'data-admin-tab="settings"' 'owner sees the Settings tab'
expect_contains "$OWNER_BODY" 'value="save"' 'owner keeps the Branding save form'
expect_contains "$OWNER_BODY" 'value="chat_toggle"' 'owner gets the chat toggle in Settings'
expect_contains "$OWNER_BODY" 'value="operator_toggle"' 'owner gets the operator toggle'
expect_contains "$OWNER_BODY" 'value="operator_password"' 'owner gets the operator password form'
expect_contains "$OWNER_BODY" 'id="operator-current-password"' 'owner can reveal the current operator password'
expect_match "$OWNER_BODY" 'type="password"[^>]*id="operator-current-password"|id="operator-current-password"[^>]*type="password"' 'current operator password is masked'
expect_contains "$OWNER_BODY" 'data-admin-tab="voting"' 'owner sees the Voting tab'
expect_contains "$OWNER_BODY" 'value="voting_toggle"' 'owner gets the voting toggle'
expect_contains "$OWNER_BODY" 'data-admin-tab="restream"' 'owner sees the Restream tab'
expect_contains "$OWNER_BODY" 'value="restream_save"' 'owner gets the restream form'
expect_contains "$OWNER_BODY" 'id="restreamKey"' 'owner can see the stream key field'
expect_contains "$OWNER_BODY" "activate('branding', false)" 'owner lands on Branding by default'

# The operator sees Recordings, Chat and Game, but no Settings and no writes.
login "$OPERATOR" operator-secret
OPERATOR_BODY="$(dashboard "$OPERATOR")"
expect_contains "$OPERATOR_BODY" 'data-admin-tab="recordings"' 'operator sees Recordings'
expect_contains "$OPERATOR_BODY" 'data-admin-tab="game"' 'operator sees Game'
expect_contains "$OPERATOR_BODY" 'data-admin-tab="voting"' 'operator sees the Voting tab'
expect_contains "$OPERATOR_BODY" 'value="voting_toggle"' 'operator gets the voting toggle'
expect_contains "$OPERATOR_BODY" 'data-admin-tab="restream"' 'operator sees the Restream tab'
expect_contains "$OPERATOR_BODY" 'value="restream_save"' 'operator gets the restream form'
expect_contains "$OPERATOR_BODY" 'id="restreamKey"' 'operator can see the stream key field'
expect_missing "$OPERATOR_BODY" 'data-admin-tab="settings"' 'operator has no Settings tab'
expect_missing "$OPERATOR_BODY" 'value="save"' 'operator has no Branding save form'
expect_missing "$OPERATOR_BODY" 'value="chat_toggle"' 'operator has no chat toggle'
expect_missing "$OPERATOR_BODY" 'value="operator_toggle"' 'operator has no operator toggle'
expect_missing "$OPERATOR_BODY" 'value="operator_password"' 'operator has no operator password form'
expect_match "$OPERATOR_BODY" 'id="titlePrefix"[^>]*readonly' 'operator Branding is read-only'
expect_missing "$OPERATOR_BODY" 'Chat is <strong>' 'operator sees no chat status line'
expect_missing "$OPERATOR_BODY" 'chatSsoSecret</code>' 'operator sees no SSO warning'
expect_contains "$OPERATOR_BODY" "activate('recordings', false)" 'operator lands on Recordings by default'

# Allowed moderation passes the role gate (missing file ends in a flash redirect).
STATUS="$(post "$OPERATOR" delete --data-urlencode 'file=missing.mp4')"
expect_status "$STATUS" 303 'operator may use recording actions'

STATUS="$(post "$OPERATOR" voting_toggle)"
expect_status "$STATUS" 303 'operator may toggle live voting'

STATUS="$(post "$OPERATOR" restream_save --data-urlencode 'restreamUrl=rtmp://127.0.0.1/live' --data-urlencode 'restreamKey=live_test')"
expect_status "$STATUS" 303 'operator may save restream settings'
expect_status "$(head -n 1 "$TMP/restream/config" 2>/dev/null)" 0 'saved restream stays disabled by default'
expect_status "$(sed -n 3p "$TMP/restream/config" 2>/dev/null)" live_test 'saved stream key is stored'

STATUS="$(post "$OPERATOR" restream_save --data-urlencode 'restreamEnabled=1' --data-urlencode 'restreamUrl=rtmp://127.0.0.1/live')"
expect_status "$STATUS" 303 'enabling without a key is refused'
expect_contains "$(dashboard "$OPERATOR")" 'Set a stream key first.' 'missing key is reported'
expect_status "$(head -n 1 "$TMP/restream/config")" 0 'config stays disabled without a key'

STATUS="$(post "$OPERATOR" restream_save --data-urlencode 'restreamEnabled=1' --data-urlencode 'restreamUrl=rtmp://127.0.0.1/live' --data-urlencode 'restreamKey=live_test')"
expect_status "$STATUS" 303 'operator may enable restream'
expect_status "$(head -n 1 "$TMP/restream/config")" 1 'config records the enabled flag'

mkdir -p "$TMP/restream"
printf 'running\n4242\n%s\n%s\nffmpeg: connection lost\n' "$(date +%s)" "$(date +%s)" > "$TMP/restream/state"
RESTREAM_BODY="$(dashboard "$OPERATOR")"
expect_contains "$RESTREAM_BODY" 'Restreaming' 'admin shows the running restream state'
expect_contains "$RESTREAM_BODY" 'ffmpeg: connection lost' 'admin shows the last restream error'

STATUS="$(post "$OPERATOR" save --data-urlencode 'titlePrefix=x' --data-urlencode 'header=x' --data-urlencode 'gameTitle=x')"
expect_status "$STATUS" 403 'operator still cannot save branding'

# Every owner-only action is refused straight away.
for ACTION in save chat_toggle operator_toggle operator_password; do
        STATUS="$(post "$OPERATOR" "$ACTION")"
        expect_status "$STATUS" 403 "operator is refused: $ACTION"
done

# Changing the operator password invalidates the live operator session.
STATUS="$(post "$OWNER" operator_password --data-urlencode 'operatorPassword=new-secret')"
expect_status "$STATUS" 303 'owner changes the operator password'
OPERATOR_BODY="$(dashboard "$OPERATOR")"
expect_contains "$OPERATOR_BODY" 'Operator access is no longer available.' 'password change kills the operator session'
expect_contains "$OPERATOR_BODY" 'name="password"' 'killed operator session shows the login form'
login "$OPERATOR" operator-secret
expect_contains "$(dashboard "$OPERATOR")" 'Wrong password.' 'old operator password is rejected'
login "$OPERATOR" new-secret
expect_contains "$(dashboard "$OPERATOR")" 'data-admin-tab="recordings"' 'new operator password works'

# Disabling the operator locks the panel even for a valid password.
STATUS="$(post "$OWNER" operator_toggle)"
expect_status "$STATUS" 303 'owner disables the operator'
OPERATOR_BODY="$(dashboard "$OPERATOR")"
expect_contains "$OPERATOR_BODY" 'Operator access is no longer available.' 'disable kills the operator session'
login "$OPERATOR" new-secret
expect_contains "$(dashboard "$OPERATOR")" 'Wrong password.' 'disabled operator cannot log in'

# The owner session is untouched by operator changes.
OWNER_BODY="$(dashboard "$OWNER")"
expect_contains "$OWNER_BODY" 'data-admin-tab="settings"' 'owner stays signed in'

exit 0
