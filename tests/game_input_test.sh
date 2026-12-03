#!/usr/bin/env bash
# Keyboard-input regression test for the offline game iframe.
# Boots php -S, drives headless Chromium over CDP and checks that a click on
# the canvas returns keyboard focus to the game after the parent page took it,
# that the 2 s post-crash pause rejects restarts, and that opening the
# recordings panel keeps the game open.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${GAME_INPUT_PORT:-8139}"
CDP_PORT="${GAME_INPUT_CDP_PORT:-9339}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
SRV=""
CHROME=""
cleanup() {
  [ -n "$CHROME" ] && kill "$CHROME" 2>/dev/null || true
  [ -n "$SRV" ] && kill "$SRV" 2>/dev/null || true
  rm -rf "$TMP"
}
trap cleanup EXIT

php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" "$ROOT/router.php" >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do
  curl -fsS "$BASE/" >/dev/null 2>&1 && break
  sleep 0.05
done
curl -fsS "$BASE/" >/dev/null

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

cat >"$TMP/input_test.mjs" <<'JS'
import { setTimeout as sleep } from 'node:timers/promises';

const BASE = process.env.BASE;
const CDP_PORT = process.env.CDP_PORT;
let failures = 0;

function ok(name, pass) {
  if (pass) {
    console.log('ok - ' + name);
  } else {
    console.log('not ok - ' + name);
    failures++;
  }
}

async function cdpJson(path) {
  const res = await fetch(`http://127.0.0.1:${CDP_PORT}${path}`);
  if (!res.ok) throw new Error('CDP HTTP ' + res.status);
  return res.json();
}

const targets = await cdpJson('/json/list');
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
  const result = await send('Runtime.evaluate', {
    expression,
    returnByValue: true,
    awaitPromise: true,
  });
  if (result.exceptionDetails) {
    throw new Error(result.exceptionDetails.exception
      ? result.exceptionDetails.exception.description
      : result.exceptionDetails.text);
  }
  return result.result.value;
}

async function press(code, key, keyCode) {
  await send('Input.dispatchKeyEvent', {
    type: 'rawKeyDown', code, key, windowsVirtualKeyCode: keyCode, nativeVirtualKeyCode: keyCode,
  });
  await send('Input.dispatchKeyEvent', {
    type: 'keyUp', code, key, windowsVirtualKeyCode: keyCode, nativeVirtualKeyCode: keyCode,
  });
}

async function click(x, y) {
  await send('Input.dispatchMouseEvent', { type: 'mousePressed', x, y, button: 'left', clickCount: 1 });
  await send('Input.dispatchMouseEvent', { type: 'mouseReleased', x, y, button: 'left', clickCount: 1 });
}

async function waitFor(expression, timeout = 5000) {
  const end = Date.now() + timeout;
  while (Date.now() < end) {
    try {
      if (await ev(expression)) return true;
    } catch (error) {}
    await sleep(50);
  }
  return false;
}

async function waitState(wanted, timeout = 5000) {
  const end = Date.now() + timeout;
  while (Date.now() < end) {
    try {
      if ((await ev(STATE)) === wanted) return true;
    } catch (error) {}
    await sleep(50);
  }
  return false;
}

const STATE = `(function () {
  var f = document.getElementById('offline-game-frame');
  return f && f.contentWindow && f.contentWindow.__diag ? f.contentWindow.__diag.state() : null;
})()`;
const READY = `(function () {
  var f = document.getElementById('offline-game-frame');
  return !!(f && f.contentWindow && f.contentWindow.__diag);
})()`;

await send('Page.enable');
await send('Runtime.enable');
await send('Page.navigate', { url: BASE });
await waitFor(`document.readyState === 'complete'`, 10000);
await waitFor(`!!document.getElementById('offline-play')`);

await ev(`document.getElementById('offline-play').click()`);
ok('game iframe loads from the offline panel', await waitFor(READY));

await ev(`document.getElementById('offline-game-close').focus()`);
ok('the parent page can hold keyboard focus', (await ev(`document.activeElement && document.activeElement.id`)) === 'offline-game-close');

const rect = await ev(`(function () {
  var r = document.getElementById('offline-game-frame').getBoundingClientRect();
  return { x: r.x, y: r.y, w: r.width, h: r.height };
})()`);
await click(rect.x + rect.w / 2, rect.y + rect.h / 2);
await sleep(150);
ok('a canvas click starts the run', (await ev(STATE)) === 'play');

await press('Escape', 'Escape', 27);
await sleep(150);
ok('a canvas click returns keyboard focus to the game', (await ev(STATE)) === 'paused');

await press('Escape', 'Escape', 27);
ok('the resumed run crashes', await waitState('dead', 3000));
await press('Space', ' ', 32);
await sleep(250);
ok('restart is blocked during the 2s pause', (await ev(STATE)) === 'dead');
await sleep(2200);
await press('Space', ' ', 32);
await sleep(250);
ok('restart works after the 2s pause', (await ev(STATE)) === 'play');

await ev(`document.getElementById('nav-recordings').click()`);
await sleep(300);
ok('opening the recordings panel keeps the game open', (await ev(`document.getElementById('offline-game').hidden`)) === false);

ws.close();
process.exit(failures ? 1 : 0);
JS

BASE="$BASE" CDP_PORT="$CDP_PORT" node "$TMP/input_test.mjs"
