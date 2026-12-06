#!/usr/bin/env bash
# Moderation in the live chat: an operator sees Delete on a message and Remove
# on its tombstone; a viewer sees neither. Drives headless Chromium over CDP.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STREAM_PORT="${CHAT_MOD_STREAM_PORT:-8170}"
EVENTS_PORT="${CHAT_MOD_EVENTS_PORT:-8171}"
CDP_PORT="${CHAT_MOD_CDP_PORT:-9370}"
BASE="http://127.0.0.1:$STREAM_PORT"
EVENTS="http://127.0.0.1:$EVENTS_PORT"
SECRET="chat-moderation-secret-0123456789"
TMP="$(mktemp -d)"
STREAM_SRV=""
EVENTS_SRV=""
CHROME=""
kill_ports() {
  fuser -k "${STREAM_PORT}/tcp" "${EVENTS_PORT}/tcp" "${CDP_PORT}/tcp" 2>/dev/null || true
  pkill -f "php -S 127.0.0.1:$STREAM_PORT " 2>/dev/null || true
  pkill -f "php -S 127.0.0.1:$EVENTS_PORT " 2>/dev/null || true
  pkill -f "remote-debugging-port=$CDP_PORT" 2>/dev/null || true
}
cleanup() {
  kill_ports
  [ -n "$CHROME" ] && kill "$CHROME" 2>/dev/null || true
  [ -n "$STREAM_SRV" ] && kill "$STREAM_SRV" 2>/dev/null || true
  [ -n "$EVENTS_SRV" ] && kill "$EVENTS_SRV" 2>/dev/null || true
  rm -rf "$TMP"
}
kill_ports
trap cleanup EXIT

cat >"$TMP/events.php" <<'PHP'
<?php
$body = file_get_contents('php://input');
$signature = isset($_SERVER['HTTP_X_STREAM_SIGNATURE']) ? $_SERVER['HTTP_X_STREAM_SIGNATURE'] : '';
$expected = hash_hmac('sha256', "stream-admin-access\n" . $body, getenv('STUB_SECRET'));
header('Content-Type: application/json');
if ($signature === '' || !hash_equals($expected, $signature)) {
    http_response_code(403);
    echo '{"ok":false}';
    exit;
}
$payload = json_decode($body, true);
$uid = is_array($payload) ? (int) ($payload['uid'] ?? 0) : 0;
echo json_encode(array('ok' => true, 'operator' => $uid === 42));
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

STUB_SECRET="$SECRET" php -S 127.0.0.1:"$EVENTS_PORT" "$TMP/events.php" >"$TMP/events.log" 2>&1 &
EVENTS_SRV=$!
STREAM_CONFIG="$TMP/config.php" CHAT_DATA_DIR="$TMP/chat" php -S 127.0.0.1:"$STREAM_PORT" -t "$ROOT/public_html" "$ROOT/router.php" >"$TMP/stream.log" 2>&1 &
STREAM_SRV=$!
for _ in $(seq 1 100); do
  curl -fsS "$BASE/api/chat?action=history&after_id=0" >/dev/null 2>&1 && break
  sleep 0.05
done

auth_cookie() { # uid
  ROOT="$ROOT" SECRET="$SECRET" EVENTS="$EVENTS" BASE="$BASE" USER_ID="$1" php -r '
    require getenv("ROOT") . "/includes/chat_token.php";
    $token = chatJwtSign([
      "iss" => getenv("EVENTS"), "aud" => "stream", "sub" => (int) getenv("USER_ID"),
      "realname" => "Pilot", "iat" => time(), "exp" => time() + 300,
    ], getenv("SECRET"));
    $ctx = stream_context_create(["http" => [
      "method" => "POST",
      "header" => "Content-Type: application/json\r\nX-Requested-With: XMLHttpRequest\r\nOrigin: " . getenv("BASE") . "\r\n",
      "content" => json_encode(["token" => $token]),
      "timeout" => 5,
      "ignore_errors" => true,
    ]]);
    $raw = @file_get_contents(getenv("BASE") . "/api/chat?action=auth", false, $ctx);
    $headers = http_get_last_response_headers();
    foreach (is_array($headers) ? $headers : [] as $line) {
      if (preg_match("/^Set-Cookie:\\s*stream_chat=([^;]+)/i", $line, $m)) {
        echo $m[1];
        exit;
      }
    }
  '
}

BASE="$BASE" OP_COOKIE="$(auth_cookie 42)" VIEWER_COOKIE="$(auth_cookie 7)" \
  STREAM_CONFIG="$TMP/config.php" CHAT_DATA_DIR="$TMP/chat" php -r '
    $ctx = stream_context_create(["http" => [
      "method" => "POST",
      "header" => "Content-Type: application/json\r\nX-Requested-With: XMLHttpRequest\r\nOrigin: " . getenv("BASE") . "\r\nCookie: stream_chat=" . getenv("OP_COOKIE") . "\r\n",
      "content" => json_encode(["text" => "delete me"]),
      "timeout" => 5,
      "ignore_errors" => true,
    ]]);
    @file_get_contents(getenv("BASE") . "/api/chat?action=post", false, $ctx);
  '

[ -n "$(auth_cookie 42)" ] || { echo "not ok - operator auth"; exit 1; }
[ -n "$(auth_cookie 7)" ] || { echo "not ok - viewer auth"; exit 1; }

ROOT="$ROOT" CHAT_DATA_DIR="$TMP/chat" php -r '
  require getenv("ROOT") . "/includes/chat_store.php";
  chatStoreAppend(chatStoreDir(), [
    "uid" => 0, "name" => "ZEPPELIN RUN", "text" => "TROPHY TEST", "posted" => time(), "system" => true,
  ], time());
'

chromium \
  --headless=new --no-sandbox --disable-gpu --disable-dev-shm-usage \
  --no-first-run --no-default-browser-check \
  --remote-debugging-port="$CDP_PORT" \
  --user-data-dir="$TMP/profile" --window-size=1280,800 \
  about:blank >"$TMP/chrome.log" 2>&1 &
CHROME=$!
for _ in $(seq 1 100); do
  curl -fsS "http://127.0.0.1:$CDP_PORT/json/version" >/dev/null 2>&1 && break
  sleep 0.05
done

cat >"$TMP/mod_test.mjs" <<'JS'
import { setTimeout as sleep } from 'node:timers/promises';
const CDP_PORT = process.env.CDP_PORT;
const BASE = process.env.BASE;
const OP = process.env.OP_COOKIE;
const VIEWER = process.env.VIEWER_COOKIE;
let failures = 0;
function ok(name, pass, detail = '') {
  if (pass) console.log('ok - ' + name);
  else { console.log('not ok - ' + name + (detail ? ' (' + detail + ')' : '')); failures++; }
}
const targets = await (await fetch(`http://127.0.0.1:${CDP_PORT}/json/list`)).json();
const page = targets.find((target) => target.type === 'page');
const ws = new WebSocket(page.webSocketDebuggerUrl);
await new Promise((r, j) => { ws.onopen = r; ws.onerror = () => j(new Error('ws')); });
let nextId = 1;
const waiting = new Map();
let dialogAccept = true;
ws.onmessage = (event) => {
  const message = JSON.parse(event.data);
  if (message.method === 'Page.javascriptDialogOpening') {
    send('Page.handleJavaScriptDialog', { accept: dialogAccept }).catch(() => {});
    return;
  }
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
async function setCookie(value) {
  await send('Network.deleteCookies', { name: 'stream_chat', domain: '127.0.0.1' });
  await send('Network.setCookie', { name: 'stream_chat', value, domain: '127.0.0.1', path: '/' });
}
async function waitFor(expression, timeout = 5000) {
  const deadline = Date.now() + timeout;
  while (Date.now() < deadline) {
    if (await ev(expression)) {
      return true;
    }
    await sleep(150);
  }
  return false;
}

async function open(cookie) {
  await setCookie(cookie);
  await send('Page.navigate', { url: BASE + '/' });
  await sleep(1200);
}
async function openGuest() {
  await send('Network.deleteCookies', { name: 'stream_chat', domain: '127.0.0.1' });
  await send('Page.navigate', { url: BASE + '/' });
  await sleep(1200);
}
const hasDelete = `(() => { const m = [...document.querySelectorAll('.chat-message')].find((el) => (el.querySelector('.chat-message-body')?.textContent || '') === 'delete me'); return !!(m && m.querySelector('.chat-message-delete')); })()`;
const tombstone = `(() => { const m = [...document.querySelectorAll('.chat-message')].find((el) => el.getAttribute('data-name') === 'Pilot' && el.classList.contains('tombstone')); return m ? m.querySelector('.chat-message-body').textContent : ''; })()`;
const hasPurge = `(() => { const m = [...document.querySelectorAll('.chat-message')].find((el) => el.classList.contains('tombstone')); return !!(m && m.querySelector('.chat-message-purge')); })()`;
const messageGone = `(() => ![...document.querySelectorAll('.chat-message')].some((el) => (el.querySelector('.chat-message-body')?.textContent || '') === 'delete me'))()`;

await send('Page.enable');
await send('Network.enable');

// The viewer has the message but no moderation control.
await open(VIEWER);
ok('a viewer sees the message', await ev(`!![...document.querySelectorAll('.chat-message-body')].find((el) => el.textContent === 'delete me')`));
ok('a viewer has no delete control', !(await ev(hasDelete)));

// The operator may delete and then purge the tombstone.
await open(OP);
ok('an operator gets the delete control', await ev(hasDelete));
await ev(`document.querySelector('.chat-message-delete').click()`);
await sleep(600);
const text = await ev(tombstone);
ok('the tombstone names the operator', /^Message deleted by Pilot$/.test(text), text);
ok('the tombstone offers Remove', await ev(hasPurge));

await ev(`document.querySelector('.chat-message-purge').click()`);
await sleep(900);
ok('Remove drops the message and reloads the feed', await ev(messageGone));

// A service message is removed at once, without a tombstone.
const sysPresent = `(() => [...document.querySelectorAll('.chat-message')].some((el) => (el.querySelector('.chat-message-body')?.textContent || '').includes('TROPHY TEST')))()`;
const sysLive = `(() => { const m = [...document.querySelectorAll('.chat-message')].find((el) => (el.querySelector('.chat-message-body')?.textContent || '').includes('TROPHY TEST')); return !!(m && m.querySelector('.chat-message-delete')); })()`;
const sysGone = `(() => ![...document.querySelectorAll('.chat-message')].some((el) => (el.querySelector('.chat-message-body')?.textContent || '').includes('TROPHY TEST')))()`;
ok('the service message survives the normal purge reload', await waitFor(sysPresent));
ok('a service message has a delete control', await ev(sysLive));
await ev(`(() => { const m = [...document.querySelectorAll('.chat-message')].find((el) => (el.querySelector('.chat-message-body')?.textContent || '').includes('TROPHY TEST')); if (m) m.querySelector('.chat-message-delete').click(); })()`);
ok('a service message disappears without a tombstone', await waitFor(sysGone));

// The offline game card follows the chat login state in the server render.
const signedHtml = await ev(`fetch('/', { credentials: 'same-origin' }).then((r) => r.text())`);
ok('the game card hides the login prompt when signed in', /id="offline-user"[^>]*\shidden/.test(signedHtml));
await openGuest();
const guestHtml = await ev(`fetch('/', { credentials: 'same-origin' }).then((r) => r.text())`);
ok('the game card asks to log in when signed out', /id="offline-user"/.test(guestHtml) && !/id="offline-user"[^>]*\shidden/.test(guestHtml));

ws.close();
process.exit(failures === 0 ? 0 : 1);
JS

CDP_PORT="$CDP_PORT" BASE="$BASE" OP_COOKIE="$(auth_cookie 42)" VIEWER_COOKIE="$(auth_cookie 7)" \
  node "$TMP/mod_test.mjs"
