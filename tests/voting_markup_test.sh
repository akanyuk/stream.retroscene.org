#!/usr/bin/env bash
# Markup test for the live voting nav item, popup skeleton, offcanvas and
# client config. Self-contained: temporary STREAM_CONFIG files and two
# throwaway PHP servers (voting enabled and voting disabled). No Docker.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${VOTING_MARKUP_TEST_PORT:-8155}"
DISABLED_PORT="${VOTING_MARKUP_DISABLED_PORT:-8156}"
BASE="http://127.0.0.1:$PORT"
DISABLED_BASE="http://127.0.0.1:$DISABLED_PORT"
TMP="$(mktemp -d)"
SECRET="voting-markup-secret"
SRV=""
DISABLED_SRV=""
cleanup() {
    for pid in "$SRV" "$DISABLED_SRV"; do
        if [ -n "$pid" ]; then
            kill "$pid" 2>/dev/null || true
            wait "$pid" 2>/dev/null || true
        fi
    done
    rm -rf "$TMP"
}
trap cleanup EXIT

ok() {
    echo "ok - $*"
}
fail() {
    echo "not ok - $*"
    exit 1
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

# --- Voting enabled ----------------------------------------------------------

STREAM_CONFIG="$TMP/config-enabled.php" php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" "$ROOT/router.php" >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do
    curl -fsS "$BASE/" >/dev/null 2>&1 && break
    sleep 0.05
done
PAGE="$(curl -fsS "$BASE/")"

printf '%s' "$PAGE" | grep -q 'id="nav-voting"' || fail 'enabled page is missing #nav-voting'
printf '%s' "$PAGE" | grep -q 'id="voting-popup"' || fail 'enabled page is missing #voting-popup'
printf '%s' "$PAGE" | grep -q 'id="votingPanel"' || fail 'enabled page is missing #votingPanel'
printf '%s' "$PAGE" | grep -q 'window.streamVoting' || fail 'enabled page is missing window.streamVoting'
printf '%s' "$PAGE" | grep -q 'assets/js/voting.js' || fail 'enabled page does not load voting.js'
printf '%s' "$PAGE" | grep -q 'window.streamEventsBase' || fail 'enabled page is missing window.streamEventsBase'
printf '%s' "$PAGE" | grep -q 'id="voting-panel-note"' || fail 'missing #voting-panel-note'
printf '%s' "$PAGE" | grep -q 'id="voting-panel-list"' || fail 'missing #voting-panel-list'
printf '%s' "$PAGE" | grep -q 'Live voting' || fail 'offcanvas title is not "Live voting"'

# The nav item and popup must start hidden until the state endpoint says otherwise.
NAV="$(printf '%s' "$PAGE" | grep 'id="nav-voting"')"
printf '%s' "$NAV" | grep -q 'hidden' || fail 'nav-voting must carry the hidden attribute'
printf '%s' "$NAV" | grep -q 'href="#votingPanel"' || fail 'nav-voting must target #votingPanel'
printf '%s' "$NAV" | grep -q 'class="nav-icon bi bi-check2-square"' || fail 'nav-voting icon is not bi-check2-square'
printf '%s' "$NAV" | grep -q 'class="nav-label">Voting<' || fail 'nav-voting label is not Voting'
printf '%s' "$NAV" | grep -q 'aria-label="Voting"' || fail 'nav-voting is missing aria-label'
POPUP="$(printf '%s' "$PAGE" | grep 'id="voting-popup"')"
printf '%s' "$POPUP" | grep -Eq 'id="voting-popup"[[:space:]]+hidden|id="voting-popup"[^>]*[[:space:]]hidden' \
    || fail 'voting-popup must render hidden'

for id in voting-popup-card voting-popup-pill voting-popup-title voting-popup-author \
    voting-popup-scale voting-popup-more voting-popup-status voting-popup-guest; do
    printf '%s' "$PAGE" | grep -q "id=\"$id\"" || fail "missing popup element #$id"
done

printf '%s' "$PAGE" | grep -q 'id="voting-popup-category"' || fail 'category line is missing'
printf '%s' "$PAGE" | grep -q 'id="voting-toast"' || fail 'vote toast is missing'
printf '%s' "$PAGE" | awk '/class="live-chat"/{chat=NR} /id="voting-popup"/{popup=NR} END{exit !(chat && popup && chat < popup)}' \
    || fail 'popup must live in the chat column'

ok 'enabled page renders nav, popup, offcanvas and config'

# --- Voting disabled ---------------------------------------------------------

STREAM_CONFIG="$TMP/config-disabled.php" php -S 127.0.0.1:"$DISABLED_PORT" -t "$ROOT/public_html" "$ROOT/router.php" >"$TMP/disabled.log" 2>&1 &
DISABLED_SRV=$!
for _ in $(seq 1 100); do
    curl -fsS "$DISABLED_BASE/" >/dev/null 2>&1 && break
    sleep 0.05
done
DISABLED_PAGE="$(curl -fsS "$DISABLED_BASE/")"

if printf '%s' "$DISABLED_PAGE" | grep -q 'id="nav-voting"'; then
    fail 'disabled page must not render #nav-voting'
fi
if printf '%s' "$DISABLED_PAGE" | grep -q 'id="voting-popup"'; then
    fail 'disabled page must not render #voting-popup'
fi
if printf '%s' "$DISABLED_PAGE" | grep -q 'id="votingPanel"'; then
    fail 'disabled page must not render #votingPanel'
fi
if printf '%s' "$DISABLED_PAGE" | grep -q 'voting.js'; then
    fail 'disabled page must not load voting.js'
fi
if printf '%s' "$DISABLED_PAGE" | grep -q 'window.streamVoting'; then
    fail 'disabled page must not emit window.streamVoting'
fi

ok 'disabled page omits all voting markup and config'
echo "ok - live voting markup test passed"
