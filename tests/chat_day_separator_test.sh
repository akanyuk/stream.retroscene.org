#!/usr/bin/env bash
# Day separators in the live chat: one static separator before the first
# message of each local calendar day, with an absolute label; no duplicate when
# a same-day message arrives, a rebuild after an epoch reset, and no separator
# in the online list. Drives headless Chromium over CDP against a seeded store.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STREAM_PORT="${CHAT_DAY_STREAM_PORT:-8180}"
EVENTS_PORT="${CHAT_DAY_EVENTS_PORT:-8181}"
CDP_PORT="${CHAT_DAY_CDP_PORT:-9371}"
BASE="http://127.0.0.1:$STREAM_PORT"
EVENTS="http://127.0.0.1:$EVENTS_PORT"
SECRET="chat-day-separator-secret-0123456789"
TMP="$(mktemp -d)"
STREAM_SRV=""
EVENTS_SRV=""
CHROME=""
kill_ports() {
  fuser -k "${STREAM_PORT}/tcp" "${EVENTS_PORT}/tcp" "${CDP_PORT}/tcp" >/dev/null 2>&1 || true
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

if ! command -v chromium >/dev/null 2>&1; then
  echo "skip - chromium is not installed"
  exit 0
fi

cat >"$TMP/events.php" <<'PHP'
<?php
http_response_code(401);
header('Content-Type: application/json');
echo '{"ok":false}';
PHP

cat >"$TMP/config.php" <<PHP
<?php
return array(
    'password' => 'owner-secret',
    'chatEnabled' => true,
    'chatSsoSecret' => '$SECRET',
    'chatEventsUrl' => '$EVENTS',
);
PHP

cat >"$TMP/seed.php" <<'PHP'
<?php
$dir = getenv('CHAT_DATA_DIR');
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}
$today = strtotime('today 00:00');
$yesterday = strtotime('yesterday 00:00');
$before = strtotime('-2 days 00:00');
$now = time();
$rows = array(
    array(1, $before + 12 * 3600, 'DAY BEFORE YESTERDAY'),
    array(2, $yesterday + 9 * 3600, 'YESTERDAY MORNING'),
    array(3, $yesterday + 20 * 3600, 'YESTERDAY EVENING'),
    array(4, max($today, $now - 60), 'TODAY MESSAGE'),
);
$lines = array();
foreach ($rows as $row) {
    $lines[] = json_encode(array(
        'id' => $row[0],
        'uid' => 7,
        'name' => 'Pilot',
        'text' => $row[2],
        'posted' => $row[1],
        'deleted' => false,
        'system' => false,
        'accent' => '',
    ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
file_put_contents($dir . '/messages.jsonl', implode("\n", $lines) . "\n");
file_put_contents($dir . '/state.json', json_encode(array('next_id' => 5, 'epoch' => 'sep-epoch-1')));
PHP

CHAT_DATA_DIR="$TMP/chat" php "$TMP/seed.php"

php -S 127.0.0.1:"$EVENTS_PORT" "$TMP/events.php" >"$TMP/events.log" 2>&1 &
EVENTS_SRV=$!
STREAM_CONFIG="$TMP/config.php" CHAT_DATA_DIR="$TMP/chat" php -S 127.0.0.1:"$STREAM_PORT" -t "$ROOT/public_html" "$ROOT/router.php" >"$TMP/stream.log" 2>&1 &
STREAM_SRV=$!
for _ in $(seq 1 100); do
  curl -fsS "$BASE/api/chat?action=history&after_id=0" >/dev/null 2>&1 && break
  sleep 0.05
done

HISTORY="$(curl -fsS "$BASE/api/chat?action=history&after_id=0")"
printf '%s' "$HISTORY" | php -r '
  $d = json_decode(stream_get_contents(STDIN), true);
  $messages = is_array($d) ? ($d["messages"] ?? array()) : array();
  exit(count($messages) === 4 ? 0 : 1);
'
echo "ok - the seeded history keeps four messages inside the retention window"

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

cat >"$TMP/day_test.mjs" <<'JS'
import { setTimeout as sleep } from 'node:timers/promises';
import { appendFileSync, writeFileSync } from 'node:fs';

const CDP_PORT = process.env.CDP_PORT;
const BASE = process.env.BASE;
const CHAT_DATA = process.env.CHAT_DATA;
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
async function waitFor(expression, timeout = 8000) {
  const deadline = Date.now() + timeout;
  while (Date.now() < deadline) {
    if (await ev(expression)) {
      return true;
    }
    await sleep(150);
  }
  return false;
}

const snapshot = `(() => {
  const feed = document.querySelector('#chat-messages');
  const separators = [...feed.querySelectorAll('.chat-day-separator')];
  return {
    messages: feed.querySelectorAll('.chat-message').length,
    count: separators.length,
    days: separators.map((el) => el.getAttribute('data-day') || ''),
    labels: separators.map((el) => el.textContent.trim()),
    sameDayAfter: separators.every((el) => {
      const next = el.nextElementSibling;
      return !!next && next.classList.contains('chat-message')
        && next.getAttribute('data-day') === el.getAttribute('data-day');
    }),
    startedBySeparator: !!feed.firstElementChild && feed.firstElementChild.classList.contains('chat-day-separator'),
    timeText: [...feed.querySelectorAll('.chat-message-time')].map((el) => el.textContent.trim()),
    timeTitles: [...feed.querySelectorAll('.chat-message-time')].map((el) => el.getAttribute('title') || ''),
  };
})()`;

await send('Page.enable');
await send('Network.enable');
await send('Page.navigate', { url: BASE + '/' });
ok('the feed renders the seeded history', await waitFor(`document.querySelectorAll('#chat-messages .chat-message').length === 4`));

const first = await ev(snapshot);
const days = first.days.filter((day) => day !== '');
ok('one separator per calendar day', first.count === 3 && new Set(first.days).size === 3, JSON.stringify(first.days));
ok('separators are ordered by day', days.join(',') === [...days].sort().join(','), days.join(','));
ok('every separator starts its own day', first.sameDayAfter);
ok('the feed starts with a separator', first.startedBySeparator);
ok('every separator has a label', first.labels.every((label) => label !== ''), JSON.stringify(first.labels));
ok('each label names its day number', first.labels.every((label, index) => {
  const day = first.days[index] || '';
  const number = Number(day.split('-')[2]);
  return Number.isFinite(number) && label.includes(String(number));
}), JSON.stringify(first.labels));
ok('same-year labels carry no year', await ev(`(() => {
  const year = String(new Date().getFullYear());
  return [...document.querySelectorAll('#chat-messages .chat-day-separator')]
    .every((el) => !el.textContent.includes(year));
})()`));
ok('messages keep their time and tooltip', first.timeText.every((text) => text !== '')
  && first.timeTitles.every((title) => title !== ''));

// A same-day message inserted by the poll must not open a second separator.
const now = Math.floor(Date.now() / 1000);
appendFileSync(`${CHAT_DATA}/messages.jsonl`, JSON.stringify({
  id: 5, uid: 7, name: 'Pilot', text: 'SAME DAY MESSAGE', posted: now,
  deleted: false, system: false, accent: '',
}) + '\n');
ok('the same-day message arrives', await waitFor(`document.querySelectorAll('#chat-messages .chat-message').length === 5`));
const afterAppend = await ev(snapshot);
ok('a same-day message adds no separator', afterAppend.count === 3, String(afterAppend.count));
ok('the same-day message sits under the last separator',
  afterAppend.days[afterAppend.days.length - 1] === (await ev(`document.querySelector('#chat-messages .chat-message:last-child').getAttribute('data-day')`)));

// A new epoch rebuilds the feed; separators must come back exactly once.
writeFileSync(`${CHAT_DATA}/state.json`, JSON.stringify({ next_id: 6, epoch: 'sep-epoch-2' }));
ok('the new epoch rebuilds the feed',
  await waitFor(`document.querySelectorAll('#chat-messages .chat-message').length === 5
    && document.querySelectorAll('#chat-messages .chat-day-separator').length === 3`));
const afterEpoch = await ev(snapshot);
ok('the rebuild keeps one separator per day', afterEpoch.count === 3
  && new Set(afterEpoch.days).size === 3 && afterEpoch.sameDayAfter, JSON.stringify(afterEpoch.days));

// Clicking a separator must not quote or insert text.
await ev(`document.querySelector('#chat-messages .chat-day-separator').click()`);
ok('clicking a separator does not quote',
  (await ev(`document.getElementById('chat-text').value`)) === ''
  && (await ev(`document.querySelectorAll('#chat-messages .chat-day-separator').length`)) === 3);

// The online list has no day separators and hides the feed.
await ev(`document.getElementById('chat-online-toggle').click()`);
await sleep(300);
ok('the online list has no separators',
  (await ev(`document.querySelectorAll('#chat-online-list .chat-day-separator').length`)) === 0
  && (await ev(`document.getElementById('chat-messages').hidden`)) === true);
await ev(`document.getElementById('chat-online-toggle').click()`);
await sleep(300);
ok('closing the online list shows the feed again',
  (await ev(`document.getElementById('chat-messages').hidden`)) === false
  && (await ev(`document.querySelectorAll('#chat-messages .chat-day-separator').length`)) === 3);

// A message of the next local day (the midnight crossing) opens a new boundary.
const tomorrow = now + 86400;
const tomorrowKey = (() => {
  const date = new Date(tomorrow * 1000);
  const pad = (value) => (value < 10 ? '0' + value : String(value));
  return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
})();
appendFileSync(`${CHAT_DATA}/messages.jsonl`, JSON.stringify({
  id: 6, uid: 7, name: 'Pilot', text: 'NEXT DAY MESSAGE', posted: tomorrow,
  deleted: false, system: false, accent: '',
}) + '\n');
ok('a message of the next day arrives',
  await waitFor(`document.querySelectorAll('#chat-messages .chat-message').length === 6`));
ok('the next day opens a fourth separator', await ev(`(() => {
  const separators = [...document.querySelectorAll('#chat-messages .chat-day-separator')];
  const last = separators[separators.length - 1];
  return separators.length === 4 && !!last && last.getAttribute('data-day') === ${JSON.stringify(tomorrowKey)}
    && last.nextElementSibling && last.nextElementSibling.classList.contains('chat-message');
})()`));

// A feed that begins with today's messages carries no date label at all.
const todayStart = (() => {
  const date = new Date();
  return Math.floor(new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime() / 1000);
})();
const seedToday = (epoch, nextId) => {
  const lines = [
    { id: nextId - 2, uid: 7, name: 'Pilot', text: 'TODAY FIRST', posted: todayStart, deleted: false, system: false, accent: '' },
    { id: nextId - 1, uid: 7, name: 'Pilot', text: 'TODAY SECOND', posted: Math.max(todayStart, now - 10), deleted: false, system: false, accent: '' },
  ];
  writeFileSync(`${CHAT_DATA}/messages.jsonl`, lines.map((line) => JSON.stringify(line)).join('\n') + '\n');
  writeFileSync(`${CHAT_DATA}/state.json`, JSON.stringify({ next_id: nextId, epoch }));
};
seedToday('sep-epoch-3', 12);
ok('a today-only feed renders without labels',
  await waitFor(`document.querySelectorAll('#chat-messages .chat-message').length === 2`)
  && (await ev(`document.querySelectorAll('#chat-messages .chat-day-separator').length`)) === 0);

appendFileSync(`${CHAT_DATA}/messages.jsonl`, JSON.stringify({
  id: 12, uid: 7, name: 'Pilot', text: 'ANOTHER TODAY MESSAGE', posted: Math.max(todayStart, now - 5),
  deleted: false, system: false, accent: '',
}) + '\n');
ok('another today message adds no label',
  await waitFor(`document.querySelectorAll('#chat-messages .chat-message').length === 3`)
  && (await ev(`document.querySelectorAll('#chat-messages .chat-day-separator').length`)) === 0);

appendFileSync(`${CHAT_DATA}/messages.jsonl`, JSON.stringify({
  id: 13, uid: 7, name: 'Pilot', text: 'TOMORROW MESSAGE', posted: now + 86400,
  deleted: false, system: false, accent: '',
}) + '\n');
ok('the first other day under an unlabeled today start still gets its label', await waitFor(`(() => {
  const separators = [...document.querySelectorAll('#chat-messages .chat-day-separator')];
  return separators.length === 1 && separators[0].getAttribute('data-day') === ${JSON.stringify(tomorrowKey)}
    && separators[0].nextElementSibling && separators[0].nextElementSibling.classList.contains('chat-message');
})()`));

ws.close();
process.exit(failures === 0 ? 0 : 1);
JS

CDP_PORT="$CDP_PORT" BASE="$BASE" CHAT_DATA="$TMP/chat" \
  node "$TMP/day_test.mjs"
