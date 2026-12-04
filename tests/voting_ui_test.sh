#!/usr/bin/env bash
# Headless UI smoke test for the live voting popup.
#
# Self-contained: a temporary STREAM_CONFIG, a stub events server on its own
# port, a throwaway HLS playlist so live.js reports the stream online, and
# Chromium --dump-dom runs with virtual time. No Docker, no database and no
# running local stand.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${VOTING_UI_TEST_PORT:-8160}"
STUB_PORT="${VOTING_UI_TEST_STUB_PORT:-8161}"
DISABLED_PORT="${VOTING_UI_TEST_DISABLED_PORT:-8162}"
BASE="http://127.0.0.1:$PORT"
STUB_BASE="http://127.0.0.1:$STUB_PORT"
DISABLED_BASE="http://127.0.0.1:$DISABLED_PORT"
CHROMIUM="${CHROMIUM:-chromium}"
SECRET="voting-ui-secret"
TMP="$(mktemp -d)"
SRV=""
STUB_SRV=""
DISABLED_SRV=""
HLS_FILE="$ROOT/public_html/hls/main.m3u8"
HLS_CREATED=0
HARNESS_FILE="$ROOT/public_html/voting_ui_harness_$$.html"
POLL_NAME="voting_ui_poll_$$.php"
POLL_FILE="$ROOT/public_html/$POLL_NAME"
cleanup() {
    for pid in "$SRV" "$STUB_SRV" "$DISABLED_SRV"; do
        if [ -n "$pid" ]; then
            kill "$pid" 2>/dev/null || true
            wait "$pid" 2>/dev/null || true
        fi
    done
    if [ "$HLS_CREATED" = 1 ]; then
        rm -f "$HLS_FILE"
        rmdir "$ROOT/public_html/hls" 2>/dev/null || true
    fi
    rm -f "$HARNESS_FILE" "$POLL_FILE"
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

# --- Temporary configs -------------------------------------------------------

cat >"$TMP/config-enabled.php" <<PHP
<?php
return array(
    'chatEnabled' => true,
    'chatSsoSecret' => '$SECRET',
    'chatEventsUrl' => '$STUB_BASE',
    'votingEventAlias' => 'demo',
    'votingEnabled' => true,
);
PHP

cat >"$TMP/config-disabled.php" <<PHP
<?php
return array(
    'chatEnabled' => true,
    'chatSsoSecret' => '$SECRET',
    'chatEventsUrl' => '$STUB_BASE',
    'votingEventAlias' => 'demo',
    'votingEnabled' => false,
);
PHP

# --- Stub events server ------------------------------------------------------
# The stream signs every state request; this throwaway stand-in only needs to
# answer with the scenario file the test writes for each run.
cat >"$TMP/stub.php" <<'PHP'
<?php
$dir = getenv('VOTING_UI_STUB_DIR');
$raw = file_get_contents('php://input');
header('Content-Type: application/json');
$payload = json_decode($raw, true);
$action = is_array($payload) && isset($payload['action']) ? $payload['action'] : '';
if ($action === 'state') {
    $scenario = @file_get_contents($dir . '/scenario.json');
    if (!is_string($scenario) || $scenario === '') {
        http_response_code(500);
        echo '{"error":"No scenario"}';
        exit;
    }
    echo $scenario;
    exit;
}
if ($action === 'myVotes') {
    http_response_code(401);
    echo '{"error":"Not authenticated"}';
    exit;
}
if ($action === 'vote') {
    http_response_code(401);
    echo '{"error":"Not authenticated"}';
    exit;
}
http_response_code(400);
echo '{"error":"Unknown action"}';
PHP

# --- Stream and stub servers -------------------------------------------------

# A test-only poll endpoint for the kill-switch harness: the first poll is a
# normal open state, later polls answer the real 503 {"enabled":false}.
cat >"$POLL_FILE" <<'PHP'
<?php
$dir = '__COUNTDIR__';
$count = (int) @file_get_contents($dir . '/poll-count');
@file_put_contents($dir . '/poll-count', (string) ($count + 1));
header('Content-Type: application/json');
header('Cache-Control: no-store');
if ($count < 1) {
    echo '{"enabled":true,"open":true,"stale":false,"user":null,"state":{'
        . '"open":true,"category":"Demo compo","coming":null,"end":null,"works":[{'
        . '"id":9,"title":"Kill Switch Work","author":"Author K",'
        . '"competitionTitle":"Demo compo","position":1,"screenshot":"",'
        . '"options":[1,2,3,4,5,6,7,8,9,10]}]}}';
    exit;
}
http_response_code(503);
echo '{"enabled":false}';
PHP
sed -i "s|__COUNTDIR__|$TMP|" "$POLL_FILE"

VOTING_UI_STUB_DIR="$TMP" \
    php -S 127.0.0.1:"$STUB_PORT" "$TMP/stub.php" >"$TMP/stub.log" 2>&1 &
STUB_SRV=$!
for _ in $(seq 1 100); do
    curl -s -o /dev/null "$STUB_BASE/" && break
    sleep 0.05
done

# A playlist makes live.js consider the stream online in headless Chromium.
if [ ! -e "$HLS_FILE" ]; then
    mkdir -p "$(dirname "$HLS_FILE")"
    printf '#EXTM3U\n#EXT-X-VERSION:3\n' >"$HLS_FILE"
    HLS_CREATED=1
fi

STREAM_CONFIG="$TMP/config-enabled.php" \
    VOTING_EVENTS_URL="$STUB_BASE" \
    VOTING_DATA_DIR="$TMP/voting" \
    php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" "$ROOT/router.php" \
    >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do
    curl -fsS "$BASE/" >/dev/null 2>&1 && break
    sleep 0.05
done

STREAM_CONFIG="$TMP/config-disabled.php" \
    VOTING_EVENTS_URL="$STUB_BASE" \
    VOTING_DATA_DIR="$TMP/voting-disabled" \
    php -S 127.0.0.1:"$DISABLED_PORT" -t "$ROOT/public_html" "$ROOT/router.php" \
    >"$TMP/disabled.log" 2>&1 &
DISABLED_SRV=$!
for _ in $(seq 1 100); do
    curl -fsS "$DISABLED_BASE/" >/dev/null 2>&1 && break
    sleep 0.05
done

run_url() {
    local url="$1"
    local budget="$2"
    local size="$3"
    local out="$4"
    local tag="$5"
    timeout -k 5 60 "$CHROMIUM" --headless=new --no-sandbox --disable-gpu \
        --disable-dev-shm-usage --no-first-run --no-default-browser-check \
        --user-data-dir="$TMP/profile-$tag" --window-size="$size" \
        --virtual-time-budget="$budget" --dump-dom "$url" \
        >"$out" 2>"$TMP/chrome-$tag.log"
}

run_dom() {
    run_url "$1/" "$2" "$3" "$4" "$5"
}

popup_title() {
    sed -n 's/.*<div id="voting-popup-title"[^>]*>\([^<]*\)<\/div>.*/\1/p' \
        "$1" | head -n 1
}

reset_state_cache() {
    rm -rf "$TMP/voting"
}

# --- Scenario 1: one work, guest, text safety --------------------------------

cat >"$TMP/scenario.json" <<'JSON'
{
  "open": true,
  "category": "Demo compo",
  "coming": null,
  "end": null,
  "works": [
    {
      "id": 1,
      "title": "<b>Pilot</b> &amp; <img src=x onerror=alert(1)>",
      "author": "A & B",
      "competitionTitle": "Demo compo",
      "position": 1,
      "screenshot": "",
      "options": [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]
    }
  ]
}
JSON
reset_state_cache
run_dom "$BASE" 2500 "1280,720" "$TMP/dom-work.html" work

grep -q 'id="voting-popup"' "$TMP/dom-work.html" \
    || fail 'the popup markup is missing'
if grep -Eq 'id="voting-popup"[^>]*[[:space:]]hidden' "$TMP/dom-work.html"; then
    fail 'popup stayed hidden'
fi
grep -q 'Pilot' "$TMP/dom-work.html" \
    || fail 'the work title is missing from the popup'
if grep -q '<img src=x' "$TMP/dom-work.html"; then
    fail 'title was injected as HTML'
fi
grep -q 'voting-popup-guest' "$TMP/dom-work.html" \
    || fail 'the guest call to action is missing'
grep -q 'Log in via events' "$TMP/dom-work.html" \
    || fail 'the guest login link is missing'
if grep -Eq 'id="voting-popup-guest"[^>]*[[:space:]]hidden' "$TMP/dom-work.html"; then
    fail 'the guest call to action stayed hidden'
fi
ok 'one work renders the popup title as text with the guest CTA'

# --- Mobile pill and desktop card --------------------------------------------

run_dom "$BASE" 2500 "375,667" "$TMP/dom-mobile.html" mobile
grep -q 'voting-popup-pill' "$TMP/dom-mobile.html" \
    || fail 'the mobile pill element is missing'
grep -Eq 'id="voting-popup-pill"[^>]*>[^<]*Pilot' "$TMP/dom-mobile.html" \
    || fail 'the mobile pill does not show the work title'
grep -Eq 'id="voting-popup"[^>]*is-compact' "$TMP/dom-mobile.html" \
    || fail 'the mobile popup did not start collapsed'
ok '375x667 renders the collapsed pill'

run_dom "$BASE" 2500 "1280,720" "$TMP/dom-desktop.html" desktop
if grep -Eq 'id="voting-popup"[^>]*is-compact' "$TMP/dom-desktop.html"; then
    fail 'the desktop popup must not use the collapsed pill'
fi
grep -q 'id="voting-popup-card"' "$TMP/dom-desktop.html" \
    || fail 'the desktop card is missing'
ok '1280x720 renders the full card'

# --- Opening an offcanvas hides the popup immediately -----------------------
# A same-origin iframe harness lets the page itself open the panel through
# Bootstrap, so the --dump-dom run can observe the state right after the
# show.bs.offcanvas event (Bootstrap fires it before adding .show), after the
# transition, and while switching from Voting to Recordings.
cat >"$HARNESS_FILE" <<'HTML'
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Voting panel harness</title></head>
<body data-popup-before="unknown" data-popup-after-open="unknown"
      data-popup-after-transition="unknown" data-popup-switch-immediate="unknown"
      data-popup-switch-settled="unknown" data-voting-open="unknown"
      data-voting-after-switch="unknown" data-recordings-open="unknown">
<iframe id="voting-frame" src="/" width="1280" height="720"></iframe>
<script>
(function () {
  var frame = document.getElementById('voting-frame');

  function state(popup) {
    return popup.hidden ? 'hidden' : 'visible';
  }

  frame.addEventListener('load', function () {
    window.setTimeout(function () {
      try {
        var doc = frame.contentDocument;
        var win = frame.contentWindow;
        var popup = doc.getElementById('voting-popup');
        var panel = doc.getElementById('votingPanel');
        var recordings = doc.getElementById('recordingsPanel');
        if (!popup || !panel || !recordings || !win.bootstrap) {
          document.body.setAttribute('data-popup-before', 'missing');
          return;
        }
        document.body.setAttribute('data-popup-before', state(popup));
        win.bootstrap.Offcanvas.getOrCreateInstance(panel).show();

        window.setTimeout(function () {
          document.body.setAttribute(
            'data-popup-after-open', state(popup)
          );
        }, 100);

        window.setTimeout(function () {
          document.body.setAttribute(
            'data-popup-after-transition', state(popup)
          );
          document.body.setAttribute(
            'data-voting-open',
            panel.classList.contains('show') ? 'yes' : 'no'
          );

          // Switch panels while Voting is open: the old panel hides and the
          // new one shows, so the popup must stay hidden throughout.
          win.bootstrap.Offcanvas.getOrCreateInstance(recordings).show();

          window.setTimeout(function () {
            document.body.setAttribute(
              'data-popup-switch-immediate', state(popup)
            );
          }, 100);

          window.setTimeout(function () {
            document.body.setAttribute(
              'data-popup-switch-settled', state(popup)
            );
            document.body.setAttribute(
              'data-recordings-open',
              recordings.classList.contains('show') ? 'yes' : 'no'
            );
            document.body.setAttribute(
              'data-voting-after-switch',
              panel.classList.contains('show') ? 'open' : 'closed'
            );
          }, 600);
        }, 600);
      } catch (error) {
        document.body.setAttribute('data-popup-before', 'error');
      }
    }, 2500);
  });
})();
</script>
</body>
</html>
HTML
run_url "$BASE/$(basename "$HARNESS_FILE")" 8000 "1280,720" \
    "$TMP/dom-panel.html" panel
grep -q 'data-popup-before="visible"' "$TMP/dom-panel.html" \
    || fail 'the popup was not visible before the offcanvas opened'
grep -q 'data-popup-after-open="hidden"' "$TMP/dom-panel.html" \
    || fail 'the popup stayed visible right after the offcanvas opened'
grep -q 'data-popup-after-transition="hidden"' "$TMP/dom-panel.html" \
    || fail 'the popup reappeared after the offcanvas transition'
grep -q 'data-voting-open="yes"' "$TMP/dom-panel.html" \
    || fail 'the voting panel did not finish opening'
grep -q 'data-popup-switch-immediate="hidden"' "$TMP/dom-panel.html" \
    || fail 'the popup reappeared during the Voting/Recordings switch'
grep -q 'data-popup-switch-settled="hidden"' "$TMP/dom-panel.html" \
    || fail 'the popup reappeared after the Voting/Recordings switch'
grep -q 'data-recordings-open="yes"' "$TMP/dom-panel.html" \
    || fail 'the recordings panel did not open during the switch'
grep -q 'data-voting-after-switch="closed"' "$TMP/dom-panel.html" \
    || fail 'the voting panel stayed open during the switch'
ok 'the popup stays hidden while an offcanvas opens, settles and switches'

# --- Scenario 2: announcement priority and 5 s auto-hide --------------------

cat >"$TMP/scenario.json" <<'JSON'
{
  "open": true,
  "category": "Demo compo",
  "coming": {
    "title": "Next Up Soon",
    "description": "The next compo starts soon."
  },
  "end": null,
  "works": [
    {
      "id": 2,
      "title": "Pilot Work",
      "author": "Author B",
      "competitionTitle": "Demo compo",
      "position": 1,
      "screenshot": "",
      "options": [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]
    }
  ]
}
JSON
reset_state_cache
run_dom "$BASE" 2500 "1280,720" "$TMP/dom-ann-early.html" ann-early
EARLY_TITLE="$(popup_title "$TMP/dom-ann-early.html")"
[ "$EARLY_TITLE" = "Next Up Soon" ] \
    || fail "expected the announcement title at 2.5 s, got '$EARLY_TITLE'"

run_dom "$BASE" 7000 "1280,720" "$TMP/dom-ann-late.html" ann-late
LATE_TITLE="$(popup_title "$TMP/dom-ann-late.html")"
[ "$LATE_TITLE" = "Pilot Work" ] \
    || fail "expected the work title after the 5 s announcement, got '$LATE_TITLE'"
ok 'the announcement takes priority for 5 s, then the work card appears'

# --- Voting disabled ---------------------------------------------------------

run_dom "$DISABLED_BASE" 2500 "1280,720" "$TMP/dom-disabled.html" disabled
if grep -q 'id="voting-popup"' "$TMP/dom-disabled.html"; then
    fail 'disabled voting must not render the popup'
fi
if grep -q 'voting.js' "$TMP/dom-disabled.html"; then
    fail 'disabled voting must not load voting.js'
fi
ok 'voting disabled renders no popup after 2.5 s'

# --- Kill switch reaches an already open page -------------------------------
# A same-origin harness runs the real voting.js with a first poll that is a
# normal open state and later polls that answer 503 {"enabled":false}; the
# popup and nav must disappear without a reload. pollMs is shortened so the
# transition is deterministic under --dump-dom virtual time.
cat >"$HARNESS_FILE" <<'HTML'
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Voting kill switch harness</title></head>
<body data-popup-before="unknown" data-nav-before="unknown"
      data-popup-after="unknown" data-nav-after="unknown">
<div id="nav-voting" hidden></div>
<div id="votingPanel"></div>
<div id="offline-panel" hidden></div>
<div id="voting-popup" hidden>
  <div id="voting-popup-card">
    <button type="button" class="voting-popup-close"></button>
    <div id="voting-popup-pill" class="voting-popup-pill"></div>
    <div id="voting-popup-title" class="voting-popup-title"></div>
    <div id="voting-popup-author" class="voting-popup-author"></div>
    <div id="voting-popup-scale" class="voting-popup-scale"></div>
    <div id="voting-popup-more" class="voting-popup-more" hidden></div>
    <div id="voting-popup-status" class="voting-popup-status"></div>
    <div id="voting-popup-guest" class="voting-popup-guest" hidden></div>
  </div>
</div>
<script>
window.streamIsOnline = true;
window.streamVoting = {
  enabled: true,
  stateUrl: '/__POLL__',
  ssoUrl: '',
  pollMs: 500
};
(function () {
  function flag(name, visible) {
    document.body.setAttribute(name, visible ? 'visible' : 'hidden');
  }

  window.setTimeout(function () {
    flag('data-popup-before', !document.getElementById('voting-popup').hidden);
    flag('data-nav-before', !document.getElementById('nav-voting').hidden);
  }, 250);

  window.setTimeout(function () {
    flag('data-popup-after', !document.getElementById('voting-popup').hidden);
    flag('data-nav-after', !document.getElementById('nav-voting').hidden);
  }, 2000);
})();
</script>
<script src="/assets/js/voting.js"></script>
</body>
</html>
HTML
sed -i "s|__POLL__|$POLL_NAME|" "$HARNESS_FILE"
run_url "$BASE/voting_ui_harness_$$.html" 4000 "1280,720" \
    "$TMP/dom-killswitch.html" killswitch
grep -q 'data-popup-before="visible"' "$TMP/dom-killswitch.html" \
    || fail 'the popup was not visible before the kill switch'
grep -q 'data-nav-before="visible"' "$TMP/dom-killswitch.html" \
    || fail 'the nav item was not visible before the kill switch'
grep -q 'data-popup-after="hidden"' "$TMP/dom-killswitch.html" \
    || fail 'the popup stayed visible after the 503 kill switch'
grep -q 'data-nav-after="hidden"' "$TMP/dom-killswitch.html" \
    || fail 'the nav item stayed visible after the 503 kill switch'
ok 'an open page clears the popup and nav on a 503 kill switch'

echo "ok - live voting UI test passed"
exit 0
