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
FLIP_NAME="voting_ui_flip_$$.php"
FLIP_FILE="$ROOT/public_html/$FLIP_NAME"
VOTE_NAME="voting_ui_vote_$$.php"
VOTE_FILE="$ROOT/public_html/$VOTE_NAME"
LAYOUT_NAME="voting_ui_layout_$$.html"
LAYOUT_FILE="$ROOT/public_html/$LAYOUT_NAME"
LAYOUT_STATE_NAME="voting_ui_layout_state_$$.php"
LAYOUT_STATE_FILE="$ROOT/public_html/$LAYOUT_STATE_NAME"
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
    rm -f "$HARNESS_FILE" "$POLL_FILE" "$FLIP_FILE" "$VOTE_FILE" \
        "$LAYOUT_FILE" "$LAYOUT_STATE_FILE"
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
    $countFile = $dir . '/state-count';
    $count = (int) @file_get_contents($countFile);
    @file_put_contents($countFile, (string) ($count + 1));
    $scenarioFile = $dir . '/scenario.json';
    if ($count > 0 && is_file($dir . '/scenario2.json')) {
        $scenarioFile = $dir . '/scenario2.json';
    }
    $scenario = @file_get_contents($scenarioFile);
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
        . '"open":true,"category":"Demo compo","current":9,"coming":null,"end":null,"works":[{'
        . '"id":9,"title":"Kill Switch Work",'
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
    VOTING_TEST_FORCE_VISIBLE=1 \
    VOTING_TEST_POLL_MS=500 \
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

reset_run() {
    rm -rf "$TMP/voting" "$TMP/state-count"
}

write_baseline() {
    cat >"$TMP/scenario.json" <<'JSON'
{"open":false,"category":null,"coming":null,"end":null,"works":[]}
JSON
}

# --- Scenario 1: initial load, guest, text safety ----------------------------
# A current work is on stage from the first state, so the popup shows it
# immediately; the offcanvas still lists the work and renders its title as
# text.

cat >"$TMP/scenario.json" <<'JSON'
{"open":true,"category":"Demo compo","coming":null,"end":null,"current":1,"works":[{"id":1,"title":"<b>Pilot</b> &amp; <img src=x onerror=alert(1)>","startedAt":100,"competitionTitle":"Demo compo","position":1,"screenshot":"","options":[1,2,3,4,5,6,7,8,9,10]}]}
JSON
reset_run
run_dom "$BASE" 2500 "1280,720" "$TMP/dom-work.html" work

if grep -Eq 'id="voting-popup"[^>]*[[:space:]]hidden' "$TMP/dom-work.html"; then
    fail 'popup must show the current work on page load'
fi
popup_title "$TMP/dom-work.html" | grep -q 'Pilot'     || fail 'the popup title is not the current work'
grep -Eq 'id="nav-voting"[^>]*[^>]*' "$TMP/dom-work.html"     || fail 'the voting nav item is missing'
if grep -Eq 'id="nav-voting"[^>]*[[:space:]]hidden' "$TMP/dom-work.html"; then
    fail 'the voting nav item must be visible when the state is open'
fi
grep -q 'Pilot' "$TMP/dom-work.html"     || fail 'the work title is missing from the offcanvas'
if grep -q '<img src=x' "$TMP/dom-work.html"; then
    fail 'title was injected as HTML'
fi
grep -q 'id="voting-panel-guest"' "$TMP/dom-work.html"     || fail 'the offcanvas guest call to action is missing'
grep -q 'Log in via events' "$TMP/dom-work.html"     || fail 'the guest login link is missing'
ok 'initial load shows the current work, lists it as text and shows the guest CTA'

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
    }, 6000);
  });
})();
</script>
</body>
</html>
HTML
reset_run
run_url "$BASE/$(basename "$HARNESS_FILE")" 12000 "1280,720" \
    "$TMP/dom-panel.html" panel
grep -q 'data-popup-before="visible"' "$TMP/dom-panel.html" \
    || fail 'the popup must show the current work before the offcanvas opens'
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

# --- No current work hides the popup ----------------------------------------
# Works exist but none is on stage; the offcanvas lists them without a card.

cat >"$TMP/scenario.json" <<'JSON'
{"open":true,"category":"Demo compo","coming":null,"end":null,"current":null,"works":[{"id":1,"title":"Waiting Work","startedAt":100,"competitionTitle":"Demo compo","position":1,"screenshot":"","options":[1,2,3,4,5,6,7,8,9,10]}]}
JSON
reset_run
run_dom "$BASE" 2500 "1280,720" "$TMP/dom-nocurrent.html" nocurrent
grep -Eq 'id="voting-popup"[^>]*[[:space:]]hidden' "$TMP/dom-nocurrent.html" \
    || fail 'popup must stay hidden when no work is current'
grep -q 'Waiting Work' "$TMP/dom-nocurrent.html" \
    || fail 'the offcanvas must still list the waiting work'
ok 'no current work keeps the popup hidden'

# --- A plaque shows on the first state --------------------------------------
# The category is a small line and the title is fixed; the announcement strings
# from events are not rendered.

cat >"$TMP/scenario.json" <<'JSON'
{"open":true,"category":"Demo compo","coming":{"title":"Secret soon","description":"hidden description"},"end":null,"current":null,"works":[]}
JSON
reset_run
run_dom "$BASE" 2500 "1280,720" "$TMP/dom-plaque.html" plaque
if grep -Eq 'id="voting-popup"[^>]*[[:space:]]hidden' "$TMP/dom-plaque.html"; then
    fail 'popup must show a coming plaque on page load'
fi
if grep -Eq 'id="voting-popup-category"[^>]*[[:space:]]hidden' "$TMP/dom-plaque.html"; then
    fail 'the plaque category line is hidden'
fi
grep -q '>Demo compo<' "$TMP/dom-plaque.html" \
    || fail 'the plaque is missing the category text'
pill_text="$(sed -n 's/.*<div id="voting-popup-pill"[^>]*>\([^<]*\)<\/div>.*/\1/p' \
    "$TMP/dom-plaque.html" | head -n 1)"
test "$pill_text" = "COMING UP" || fail "the plaque pill is not COMING UP (got $pill_text)"
title_text="$(popup_title "$TMP/dom-plaque.html")"
test "$title_text" = "COMING UP" || fail "the plaque title is not COMING UP (got $title_text)"
if grep -q 'Secret soon' "$TMP/dom-plaque.html"; then
    fail 'the announcement title leaked into the page'
fi
ok 'a coming plaque shows on the first state with the fixed label'

# --- Close, then a current change reopens the card --------------------------
# The iframe clicks the close button, verifies the card stays hidden, then
# flips the stub to another current id; the next poll must show the new title.
cat >"$FLIP_FILE" <<'PHP'
<?php
$scenario = '{"open":true,"category":"Demo compo","coming":null,"end":null,"current":2,"works":[{"id":1,"title":"First Pilot","startedAt":100,"competitionTitle":"Demo compo","position":1,"screenshot":"","options":[1,2,3,4,5,6,7,8,9,10]},{"id":2,"title":"Second Pilot","startedAt":200,"competitionTitle":"Demo compo","position":2,"screenshot":"","options":[1,2,3,4,5,6,7,8,9,10]}]}';
$state = json_decode($scenario, true);
$cacheDir = '__TMPDIR__/voting';
@mkdir($cacheDir, 0775, true);
// Publish the new state to the stream cache too: the headless page runs
// faster than the real-time cache TTL, so a poll would otherwise keep
// returning the old state for the rest of the run.
@file_put_contents($cacheDir . '/state.json', json_encode(array(
    'alias' => 'demo',
    'fetched_at' => time(),
    'state' => $state,
)));
@file_put_contents('__TMPDIR__/scenario2.json', $scenario);
header('Content-Type: application/json');
echo '{"ok":true}';
PHP
sed -i "s|__TMPDIR__|$TMP|" "$FLIP_FILE"

cat >"$HARNESS_FILE" <<'HTML'
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Voting close harness</title></head>
<body data-popup-before="unknown" data-popup-after-close="unknown"
      data-popup-after-change="unknown" data-title-after-change="unknown"
      data-more-in-title="unknown">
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
        var title = doc.getElementById('voting-popup-title');
        if (!popup || !title) {
          document.body.setAttribute('data-popup-before', 'missing');
          return;
        }
        var close = popup.querySelector('.voting-popup-close');
        if (!close) {
          document.body.setAttribute('data-popup-before', 'missing');
          return;
        }
        document.body.setAttribute('data-popup-before', state(popup));
        var more = title.querySelector('.voting-popup-more-link');
        document.body.setAttribute(
          'data-more-in-title',
          more && title.textContent.indexOf('+1 more work') !== -1 ? 'yes' : 'no'
        );
        close.click();
        window.setTimeout(function () {
          document.body.setAttribute('data-popup-after-close', state(popup));
          // Flip twice: a poll already in flight when the first call lands
          // could otherwise republish the previous state in the cache.
          win.fetch('/__FLIP__', { cache: 'no-store' }).catch(function () {
            return null;
          }).then(function () {
            window.setTimeout(function () {
              win.fetch('/__FLIP__', { cache: 'no-store' }).catch(function () {
                return null;
              }).then(function () {
                window.setTimeout(function () {
                  document.body.setAttribute(
                    'data-popup-after-change', state(popup)
                  );
                  document.body.setAttribute(
                    'data-title-after-change',
                    title.firstChild ? title.firstChild.textContent : title.textContent
                  );
                }, 1300);
              });
            }, 300);
          });
        }, 200);
      } catch (error) {
        document.body.setAttribute('data-popup-before', 'error');
      }
    }, 6000);
  });
})();
</script>
</body>
</html>
HTML
sed -i "s|__FLIP__|$FLIP_NAME|" "$HARNESS_FILE"

cat >"$TMP/scenario.json" <<'JSON'
{"open":true,"category":"Demo compo","coming":null,"end":null,"current":1,"works":[{"id":1,"title":"First Pilot","startedAt":100,"competitionTitle":"Demo compo","position":1,"screenshot":"","options":[1,2,3,4,5,6,7,8,9,10]},{"id":2,"title":"Second Pilot","startedAt":200,"competitionTitle":"Demo compo","position":2,"screenshot":"","options":[1,2,3,4,5,6,7,8,9,10]}]}
JSON
rm -f "$TMP/scenario2.json"
reset_run
run_url "$BASE/$(basename "$HARNESS_FILE")" 12000 "1280,720" \
    "$TMP/dom-close.html" close
grep -q 'data-popup-before="visible"' "$TMP/dom-close.html" \
    || fail 'the popup must show the current work before the close click'
grep -q 'data-more-in-title="yes"' "$TMP/dom-close.html" \
    || fail 'the +N more link is not inline in the work title'
grep -q 'data-popup-after-close="hidden"' "$TMP/dom-close.html" \
    || fail 'the close button did not hide the current card'
grep -q 'data-popup-after-change="visible"' "$TMP/dom-close.html" \
    || fail 'the card did not reopen on the new current work'
grep -q 'data-title-after-change="Second Pilot"' "$TMP/dom-close.html" \
    || fail 'the reopened card has the old title'
ok 'close hides the card and a new current reopens it'

# --- An optimistic vote closes the card, a failure toasts, focus syncs mine --
# A same-origin harness runs the real voting.js against a test endpoint that
# answers state with a signed-in viewer, mine with the viewer's votes and a
# 503 for the first vote. The popup must disappear on the click itself, the
# toast must explain the failure, a window focus must re-fetch mine, and a
# panel vote (after the endpoint stops failing) must record the returned vote.
cat >"$VOTE_FILE" <<'PHP'
<?php
$dir = '__VOTEDIR__';
header('Content-Type: application/json');
header('Cache-Control: no-store');

function votingHarnessCount($dir, $name) {
    $file = $dir . '/' . $name;
    $count = (int) @file_get_contents($file);
    @file_put_contents($file, (string) ($count + 1));
    return $count + 1;
}

$action = isset($_GET['action']) ? $_GET['action'] : '';

if ($action === 'mine') {
    votingHarnessCount($dir, 'mine-count');
    echo '{"ok":true,"voted":{"1":3}}';
    exit;
}

if ($action === 'vote') {
    votingHarnessCount($dir, 'vote-count');
    if (is_file($dir . '/vote-fail')) {
        http_response_code(503);
        echo '{"error":"unavailable"}';
        exit;
    }
    $input = json_decode(file_get_contents('php://input'), true);
    $workID = is_array($input) && isset($input['workID'])
        ? (string) $input['workID']
        : '';
    $vote = is_array($input) && isset($input['vote']) ? (int) $input['vote'] : 0;
    if (!ctype_digit($workID) || $vote < 0) {
        http_response_code(400);
        echo '{"error":"Invalid request"}';
        exit;
    }
    echo '{"ok":true,"voted":{"' . $workID . '":' . $vote . '}}';
    exit;
}

if ($action === 'counts') {
    echo json_encode(array(
        'mine' => (int) @file_get_contents($dir . '/mine-count'),
        'vote' => (int) @file_get_contents($dir . '/vote-count'),
    ));
    exit;
}

if ($action === 'unfail') {
    @unlink($dir . '/vote-fail');
    echo '{"ok":true}';
    exit;
}

echo '{"enabled":true,"open":true,"stale":false,"user":{"name":"Pilot"},"state":{'
    . '"open":true,"category":"Demo","current":1,"coming":null,"end":null,"works":['
    . '{"id":1,"title":"Pilot One","startedAt":100,"competitionTitle":"Demo",'
    . '"position":1,"screenshot":"","options":[1,2,3,4,5]},'
    . '{"id":2,"title":"Pilot Two","startedAt":200,"competitionTitle":"Demo",'
    . '"position":2,"screenshot":"","options":[1,2,3,4,5]}]}}';
PHP
sed -i "s|__VOTEDIR__|$TMP|" "$VOTE_FILE"
: >"$TMP/vote-fail"

cat >"$HARNESS_FILE" <<'HTML'
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Voting sync harness</title></head>
<body data-popup-before="unknown" data-popup-after-click="unknown"
      data-toast-visible="unknown" data-toast-text="unknown"
      data-mine-before="unknown" data-mine-after="unknown"
      data-panel-pressed="unknown">
<div id="nav-voting" hidden></div>
<div id="votingPanel" style="display: none">
  <div id="voting-panel-note"></div>
  <div id="voting-panel-list"></div>
  <div id="voting-panel-guest" hidden></div>
</div>
<div id="recordingsPanel"></div>
<div id="offline-panel" hidden></div>
<div id="voting-toast" class="voting-toast" role="status" aria-live="polite" hidden></div>
<div id="voting-popup" hidden>
  <div id="voting-popup-card">
    <div id="voting-popup-category" hidden></div>
    <button type="button" class="voting-popup-close"></button>
    <div id="voting-popup-pill"></div>
    <div id="voting-popup-title"></div>
    <div id="voting-popup-author"></div>
    <div id="voting-popup-scale"></div>
    <div id="voting-popup-more" hidden></div>
    <div id="voting-popup-status"></div>
    <div id="voting-popup-guest" hidden></div>
  </div>
</div>
<script>
window.streamIsOnline = true;
window.streamVoting = {
  enabled: true,
  stateUrl: '/__VOTE__',
  ssoUrl: '',
  pollMs: 60000,
  forceVisible: true
};
</script>
<script src="/assets/js/voting.js"></script>
<script>
(function () {
  var endpoint = '/__VOTE__';

  function set(name, value) {
    document.body.setAttribute(name, value);
  }

  function visible(el) {
    return el.hidden ? 'hidden' : 'visible';
  }

  function wait(ms) {
    return new Promise(function (resolve) {
      window.setTimeout(resolve, ms);
    });
  }

  function counts() {
    return fetch(endpoint + '?action=counts', { cache: 'no-store' })
      .then(function (response) {
        return response.json();
      });
  }

  window.setTimeout(function () {
    var popup = document.getElementById('voting-popup');
    var toast = document.getElementById('voting-toast');
    set('data-popup-before', visible(popup));
    var button = popup.querySelector(
      '#voting-popup-scale button[data-vote="5"]'
    );
    var mineBefore = 0;
    counts().then(function (start) {
      mineBefore = start.mine;
      set('data-mine-before', String(mineBefore));
      if (!button) {
        set('data-popup-after-click', 'missing');
        return null;
      }
      button.click();
      // The optimistic close happens in the click itself, before the request.
      set('data-popup-after-click', visible(popup));
      return wait(400);
    }).then(function () {
      set('data-toast-visible', toast.hidden ? 'no' : 'yes');
      set('data-toast-text', toast.textContent);
      window.dispatchEvent(new Event('focus'));
      return wait(400);
    }).then(counts).then(function (after) {
      set('data-mine-after', String(after.mine));
      return fetch(endpoint + '?action=unfail', { cache: 'no-store' });
    }).then(function () {
      var panelButton = document.querySelector(
        '#voting-panel-list .voting-panel-scale'
        + ' button[data-work-id="2"][data-vote="4"]'
      );
      if (!panelButton) {
        set('data-panel-pressed', 'missing');
        return null;
      }
      panelButton.click();
      return wait(400);
    }).then(function () {
      var pressed = document.querySelector(
        '#voting-panel-list .voting-panel-scale'
        + ' button[data-work-id="2"][aria-pressed="true"]'
      );
      set('data-panel-pressed', pressed
        ? pressed.getAttribute('data-vote')
        : 'none');
    }).catch(function () {
      set('data-popup-before', 'error');
    });
  }, 800);
})();
</script>
</body>
</html>
HTML
sed -i "s|__VOTE__|$VOTE_NAME|" "$HARNESS_FILE"
rm -f "$TMP/mine-count" "$TMP/vote-count"
run_url "$BASE/$(basename "$HARNESS_FILE")" 12000 "1280,720" \
    "$TMP/dom-vote.html" vote
grep -q 'data-popup-before="visible"' "$TMP/dom-vote.html" \
    || fail 'the popup must show the current work before the vote'
grep -q 'data-popup-after-click="hidden"' "$TMP/dom-vote.html" \
    || fail 'the popup did not close optimistically on the vote click'
grep -q 'data-toast-visible="yes"' "$TMP/dom-vote.html" \
    || fail 'a failed vote did not show the toast'
grep -q 'data-toast-text="Vote failed. Try again."' "$TMP/dom-vote.html" \
    || fail 'the failure toast has the wrong text'
mine_before="$(grep -o 'data-mine-before="[0-9]*"' "$TMP/dom-vote.html" \
    | head -n 1 | cut -d'"' -f2)"
mine_after="$(grep -o 'data-mine-after="[0-9]*"' "$TMP/dom-vote.html" \
    | head -n 1 | cut -d'"' -f2)"
test -n "$mine_before" || fail 'the mine call count before focus is missing'
test -n "$mine_after" || fail 'the mine call count after focus is missing'
test "$mine_after" -gt "$mine_before" \
    || fail "window.focus() did not refresh mine ($mine_before -> $mine_after)"
grep -q 'data-panel-pressed="4"' "$TMP/dom-vote.html" \
    || fail 'a panel vote did not record the vote returned by the server'
ok 'a vote closes the popup optimistically, failure toasts and focus syncs mine'

# --- Placement, contrast and the 360 px chat breakpoint ----------------------
# A controlled fixture links the real stylesheet and runs the real voting.js
# against a signed-in state, so the scale is visible. A same-origin iframe host
# then gives it the exact viewport of each case and reads resolved styles.
cat >"$LAYOUT_STATE_FILE" <<'PHP'
<?php
header('Content-Type: application/json');
header('Cache-Control: no-store');
$action = isset($_GET['action']) ? $_GET['action'] : '';
if ($action === 'mine') {
    echo '{"ok":true,"voted":{}}';
    exit;
}
if ($action === 'vote') {
    echo '{"ok":true,"voted":{}}';
    exit;
}
echo '{"enabled":true,"open":true,"stale":false,'
    . '"user":{"name":"Pilot"},"state":{'
    . '"open":true,"category":"Demo","current":1,"coming":null,"end":null,'
    . '"works":[{"id":1,"title":"Layout Pilot","startedAt":100,'
    . '"competitionTitle":"Demo","position":1,"screenshot":"",'
    . '"options":[1,2,3,4,5,6,7,8,9,10]}]}}';
PHP

cat >"$LAYOUT_FILE" <<'HTML'
<!doctype html>
<html lang="en" class="has-chat">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Voting layout fixture</title>
<link rel="stylesheet" href="/assets/css/cover.css">
<style>html, body { margin: 0; }</style>
</head>
<body>
<div class="live-layout">
  <div class="live-video"></div>
  <div class="live-chat">
    <section id="chat-panel" class="chat-panel" aria-label="Live chat">
      <div class="chat-head"></div>
      <div id="chat-messages" class="chat-messages"></div>
    </section>
    <div id="voting-popup" class="voting-popup" hidden>
      <div id="voting-popup-card" class="voting-popup-card" role="dialog" aria-labelledby="voting-popup-title">
        <div id="voting-popup-category" class="voting-popup-category" hidden></div>
        <button type="button" class="voting-popup-close" aria-label="Dismiss voting card">&times;</button>
        <div id="voting-popup-pill" class="voting-popup-pill"></div>
        <div id="voting-popup-title" class="voting-popup-title"></div>
        <div id="voting-popup-author" class="voting-popup-author"></div>
        <div id="voting-popup-scale" class="voting-popup-scale"></div>
        <div id="voting-popup-more" class="voting-popup-more" hidden></div>
        <div id="voting-popup-status" class="voting-popup-status" role="status"></div>
        <div id="voting-popup-guest" class="voting-popup-guest" hidden></div>
      </div>
    </div>
  </div>
</div>
<div id="nav-voting" hidden></div>
<div id="votingPanel" style="display: none">
  <div id="voting-panel-note"></div>
  <div id="voting-panel-list"></div>
  <div id="voting-panel-guest" hidden></div>
</div>
<div id="offline-panel" hidden></div>
<div id="voting-toast" class="voting-toast" role="status" aria-live="polite" hidden></div>
<script>
window.__pagePointerdowns = 0;
window.__pageClicks = 0;
document.addEventListener('pointerdown', function () {
  window.__pagePointerdowns += 1;
});
document.addEventListener('click', function () {
  window.__pageClicks += 1;
});
window.streamIsOnline = true;
window.streamVoting = {
  enabled: true,
  stateUrl: '/__STATE__',
  ssoUrl: '',
  pollMs: 60000,
  forceVisible: true
};
</script>
<script src="/assets/js/voting.js"></script>
</body>
</html>
HTML
sed -i "s|__STATE__|$LAYOUT_STATE_NAME|" "$LAYOUT_FILE"

cat >"$HARNESS_FILE" <<'HTML'
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Voting layout harness</title>
<style>html, body { margin: 0; } iframe { border: 0; display: block; }
</style></head>
<body data-popup-position="unknown" data-popup-top="unknown"
      data-card-bg="unknown" data-card-border="unknown"
      data-scale-display="unknown" data-scale-columns="unknown"
      data-compact="unknown" data-chat-width="unknown"
      data-popup-centered="unknown" data-page-pointerdowns="unknown"
      data-page-clicks="unknown">
<iframe id="voting-frame" src="/__LAYOUT__" width="__W__" height="__H__"></iframe>
<script>
(function () {
  var frame = document.getElementById('voting-frame');

  function set(name, value) {
    document.body.setAttribute(name, value);
  }

  frame.addEventListener('load', function () {
    window.setTimeout(function () {
      try {
        var doc = frame.contentDocument;
        var win = frame.contentWindow;
        var popup = doc.getElementById('voting-popup');
        var card = doc.getElementById('voting-popup-card');
        var scale = doc.getElementById('voting-popup-scale');
        var chat = doc.getElementById('chat-panel');
        if (!popup || !card || !scale) {
          set('data-popup-position', 'missing');
          return;
        }
        var popupStyle = win.getComputedStyle(popup);
        var cardStyle = win.getComputedStyle(card);
        var scaleStyle = win.getComputedStyle(scale);
        set('data-popup-position', popupStyle.position);
        set('data-popup-top', popupStyle.top);
        set('data-card-bg', cardStyle.backgroundColor);
        set('data-card-border', cardStyle.borderTopColor);
        set('data-scale-display', scaleStyle.display);
        set('data-scale-columns', scaleStyle.gridTemplateColumns);
        set('data-compact',
          popup.classList.contains('is-compact') ? 'yes' : 'no');
        set('data-chat-width', chat ? String(chat.clientWidth) : 'none');

        var video = doc.querySelector('.live-video');
        if (video) {
          var popupRect = popup.getBoundingClientRect();
          var videoRect = video.getBoundingClientRect();
          var popupCenter = popupRect.left + popupRect.width / 2;
          var videoCenter = videoRect.left + videoRect.width / 2;
          set('data-popup-centered',
            Math.abs(popupCenter - videoCenter) <= 1.5 ? 'yes' : 'no');
        }

        var pill = doc.getElementById('voting-popup-pill');
        if (pill) {
          pill.dispatchEvent(new win.PointerEvent('pointerdown', {
            bubbles: true
          }));
          pill.dispatchEvent(new win.MouseEvent('click', {
            bubbles: true
          }));
        }
        set('data-page-pointerdowns', String(win.__pagePointerdowns));
        set('data-page-clicks', String(win.__pageClicks));
      } catch (error) {
        set('data-popup-position', 'error');
      }
    }, 1500);
  });
})();
</script>
</body>
</html>
HTML
sed -i "s|__LAYOUT__|$LAYOUT_NAME|" "$HARNESS_FILE"
sed -i "s|__W__|1280|; s|__H__|720|" "$HARNESS_FILE"

run_url "$BASE/$(basename "$HARNESS_FILE")" 8000 "1280,720" \
    "$TMP/dom-layout-desktop.html" layoutdesktop
grep -q 'data-popup-position="fixed"' "$TMP/dom-layout-desktop.html" \
    || fail 'the desktop popup is not fixed'
grep -q 'data-popup-top="8px"' "$TMP/dom-layout-desktop.html" \
    || fail 'the desktop popup is not pinned 8px from the top'
grep -q 'data-card-bg="rgb(20, 20, 20)"' "$TMP/dom-layout-desktop.html" \
    || fail 'the desktop card is not opaque #141414'
grep -q 'data-card-border="rgb(255, 209, 102)"' "$TMP/dom-layout-desktop.html" \
    || fail 'the desktop card border is not gold'
grep -q 'data-scale-display="flex"' "$TMP/dom-layout-desktop.html" \
    || fail 'the desktop scale is not a single flex row'
grep -q 'data-compact="no"' "$TMP/dom-layout-desktop.html" \
    || fail 'the desktop card must not be compact'
grep -q 'data-popup-centered="yes"' "$TMP/dom-layout-desktop.html" \
    || fail 'the desktop popup is not centered over the video column'
grep -q 'data-page-pointerdowns="0"' "$TMP/dom-layout-desktop.html" \
    || fail 'a popup pointerdown reached the page'
grep -q 'data-page-clicks="0"' "$TMP/dom-layout-desktop.html" \
    || fail 'a popup click reached the page'
ok 'desktop keeps a fixed, opaque gold card centered over the video with a one-row scale'

sed -i "s|width=\"1280\"|width=\"390\"|; s|height=\"720\"|height=\"844\"|" \
    "$HARNESS_FILE"
run_url "$BASE/$(basename "$HARNESS_FILE")" 8000 "390,844" \
    "$TMP/dom-layout-390.html" layout390
grep -q 'data-popup-position="absolute"' "$TMP/dom-layout-390.html" \
    || fail 'the 390px popup is not absolute inside the chat column'
grep -q 'data-popup-top="8px"' "$TMP/dom-layout-390.html" \
    || fail 'the 390px popup does not sit 8px below the chat top'
grep -q 'data-page-pointerdowns="0"' "$TMP/dom-layout-390.html" \
    || fail 'a popup pointerdown reached the page on mobile'
grep -q 'data-page-clicks="0"' "$TMP/dom-layout-390.html" \
    || fail 'a popup click reached the page on mobile'
grep -q 'data-scale-display="grid"' "$TMP/dom-layout-390.html" \
    || fail 'the 390px scale is not the 5-column grid'
columns="$(sed -n 's/.*data-scale-columns="\([^"]*\)".*/\1/p' \
    "$TMP/dom-layout-390.html" | head -n 1)"
test "$(printf '%s\n' "$columns" | wc -w)" -eq 5 \
    || fail "the mobile scale is not five columns (got: $columns)"
grep -q 'data-compact="no"' "$TMP/dom-layout-390.html" \
    || fail 'a 390px chat must not collapse to the pill'
grep -q 'data-chat-width="390"' "$TMP/dom-layout-390.html" \
    || fail 'the harness did not see a 390px chat column'
ok 'mobile 390x844 places the popup over the chat head with the 5x2 grid'

sed -i "s|width=\"390\"|width=\"320\"|; s|height=\"844\"|height=\"568\"|" \
    "$HARNESS_FILE"
run_url "$BASE/$(basename "$HARNESS_FILE")" 8000 "320,568" \
    "$TMP/dom-layout-320.html" layout320
grep -q 'data-compact="yes"' "$TMP/dom-layout-320.html" \
    || fail 'a chat narrower than 360px must collapse to the pill'
grep -q 'data-chat-width="320"' "$TMP/dom-layout-320.html" \
    || fail 'the harness did not see a 320px chat column'
grep -q 'data-popup-position="absolute"' "$TMP/dom-layout-320.html" \
    || fail 'the 320px popup is not absolute inside the chat column'
grep -q 'data-page-pointerdowns="0"' "$TMP/dom-layout-320.html" \
    || fail 'a popup pointerdown reached the page on a 320px screen'
grep -q 'data-page-clicks="0"' "$TMP/dom-layout-320.html" \
    || fail 'a popup click reached the page on a 320px screen'
ok 'a 320px chat collapses the card to the compact pill'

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
    || fail 'the popup must show the current work before the kill switch'
grep -q 'data-nav-before="visible"' "$TMP/dom-killswitch.html" \
    || fail 'the nav item was not visible before the kill switch'
grep -q 'data-popup-after="hidden"' "$TMP/dom-killswitch.html" \
    || fail 'the popup stayed visible after the 503 kill switch'
grep -q 'data-nav-after="hidden"' "$TMP/dom-killswitch.html" \
    || fail 'the nav item stayed visible after the 503 kill switch'
ok 'an open page clears the popup and nav on a 503 kill switch'

echo "ok - live voting UI test passed"
exit 0
