#!/usr/bin/env bash
# The Recordings offcanvas trigger must not look active after the panel closes.
# Bootstrap returns focus to the trigger, and the generic :focus underline used
# to stay visible; the trigger keeps only the bright colour while focused.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${NAV_RECORDINGS_PORT:-8137}"
CDP_PORT="${NAV_RECORDINGS_CDP_PORT:-9337}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
SRV=""
CHROME=""
REC=""
cleanup() {
  [ -n "$CHROME" ] && kill "$CHROME" 2>/dev/null || true
  [ -n "$SRV" ] && kill "$SRV" 2>/dev/null || true
  [ -n "$REC" ] && rm -f "$REC"
  rm -rf "$TMP"
}
trap cleanup EXIT

# A finalized recording makes the Recordings nav genuinely active.
REC="$ROOT/rec/test-nav-recordings.mp4"
: >"$REC"
touch -d '2 minutes ago' "$REC"

php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" "$ROOT/router.php" >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do
  curl -fsS "$BASE/" >/dev/null 2>&1 && break
  sleep 0.05
done

chromium \
  --headless=new --no-sandbox --disable-gpu --disable-dev-shm-usage \
  --no-first-run --no-default-browser-check \
  --remote-debugging-port="$CDP_PORT" \
  --user-data-dir="$TMP/profile" --window-size=1280,720 \
  about:blank >"$TMP/chrome.log" 2>&1 &
CHROME=$!
for _ in $(seq 1 100); do
  curl -fsS "http://127.0.0.1:$CDP_PORT/json/version" >/dev/null 2>&1 && break
  sleep 0.05
done

cat >"$TMP/nav_test.mjs" <<'JS'
import { setTimeout as sleep } from 'node:timers/promises';

const BASE = process.env.BASE;
const CDP_PORT = process.env.CDP_PORT;
let failures = 0;

function ok(name, pass, detail = '') {
  if (pass) {
    console.log('ok - ' + name);
  } else {
    console.log('not ok - ' + name + (detail ? ' (' + detail + ')' : ''));
    failures++;
  }
}

const targets = await (await fetch(`http://127.0.0.1:${CDP_PORT}/json/list`)).json();
const page = targets.find((target) => target.type === 'page');
if (!page) throw new Error('no page target');
const ws = new WebSocket(page.webSocketDebuggerUrl);
await new Promise((resolve, reject) => {
  ws.onopen = resolve;
  ws.onerror = () => reject(new Error('CDP websocket failed'));
});

let nextId = 1;
const waiting = new Map();
ws.onmessage = (event) => {
  const message = JSON.parse(event.data);
  if (!message.id || !waiting.has(message.id)) return;
  const entry = waiting.get(message.id);
  waiting.delete(message.id);
  if (message.error) entry.reject(new Error(JSON.stringify(message.error)));
  else entry.resolve(message.result);
};
function send(method, params = {}) {
  const id = nextId++;
  ws.send(JSON.stringify({ id, method, params }));
  return new Promise((resolve, reject) => waiting.set(id, { resolve, reject }));
}
async function ev(expression) {
  const result = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
  return result.result.value;
}
async function probe() {
  return ev(`(() => {
    const n = document.getElementById('nav-recordings');
    const cs = getComputedStyle(n);
    return {
      active: n.classList.contains('active'),
      focus: document.activeElement ? document.activeElement.id : '',
      border: cs.borderBottomColor,
      color: cs.color,
      shown: document.getElementById('recordingsPanel').classList.contains('show')
    };
  })()`);
}

await send('Page.enable');
await send('Page.navigate', { url: BASE + '/' });
await sleep(1200);

await ev(`document.getElementById('nav-recordings').click()`);
await sleep(400);
const opened = await probe();
ok('the offcanvas opens', opened.shown);

await ev(`document.querySelector('#recordingsPanel .btn-close').click()`);
await sleep(500);
await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: 10, y: 400 });
await sleep(200);
const closed = await probe();
ok('closing returns focus to the trigger', closed.focus === 'nav-recordings', JSON.stringify(closed));
ok('the trigger is not the active page', closed.active === false, JSON.stringify(closed));
ok('the trigger keeps no focus underline', closed.border === 'rgba(0, 0, 0, 0)', JSON.stringify(closed));
ok('the trigger stays legible while focused', closed.color === 'rgb(255, 255, 255)', JSON.stringify(closed));

// A recording is the Recordings page: its active underline must survive focus.
await send('Page.navigate', { url: BASE + '/?file=test-nav-recordings.mp4' });
await sleep(1200);
await ev(`document.getElementById('nav-recordings').focus()`);
await sleep(150);
const playing = await probe();
ok('a recording marks Recordings active', playing.active === true, JSON.stringify(playing));
ok('an active Recordings link keeps its underline on focus', playing.border === 'rgb(255, 255, 255)', JSON.stringify(playing));

ws.close();
process.exit(failures === 0 ? 0 : 1);
JS

BASE="$BASE" CDP_PORT="$CDP_PORT" node "$TMP/nav_test.mjs"
