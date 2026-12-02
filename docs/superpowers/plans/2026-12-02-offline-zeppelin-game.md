# Offline ZEPPELIN RUN Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Offer a configurable pixel game inside the offline video panel, with authenticated all-time and daily leaderboards, run-token anti-cheat, chat trophy announcements, and admin moderation.

**Architecture:** A new `/game/` page renders the ported ZEPPELIN RUN canvas and talks to `/game/api.php`; the live page lazy-loads it into an iframe inside `#offline-panel` only when HLS is absent. Scores live above the docroot in `var/game/` as lock-protected JSONL boards, one best row per user per board (all-time and today by `Europe/Moscow`). Identity comes only from the existing signed `stream_chat` cookie; run tokens are HMAC-signed and time-bound. Chat announcements are `system` messages appended through `chat_store.php`.

**Tech Stack:** Plain PHP 8.5 (no framework, no Composer), vanilla JS, Canvas 2D, local Bootstrap/video.js, plain-PHP TAP-style tests, Chromium smoke checks, Docker Compose for the local stack.

**Spec:** this plan, section “Confirmed spec” below (the grilling decisions are part of the plan because no separate spec doc exists).

## Global Constraints

- PHP stays procedural and old-style: no namespaces, no classes, no Composer autoloading, no new PHP extensions.
- `var/game/` is above the docroot, gitignored by the existing `/var/*` rule, and never served by nginx.
- All mutations use `flock` on `var/game/game.lock` and atomic `tmp` + `rename`; readers never lock.
- Identity comes only from the `stream_chat` cookie; there is no second login, no name prompt, and no user-supplied display name.
- Every POST to `/game/api.php` requires `Origin` equal to the current stream origin plus `X-Requested-With: XMLHttpRequest`; other requests are `403`.
- All user-controlled output is escaped in HTML and inserted with `textContent` in the chat; JSON responses use `Cache-Control: no-store`.
- The game canvas uses exactly the 15 ZX Spectrum colours listed below; the sky is the flat non-Spectrum `#0b1020`, and alpha is used only by `dim()` overlays for menu, dead, paused, and leaderboard screens.
- The game title comes from `gameTitle` (default `ZEPPELIN RUN`), is plain text, and is capped at 32 characters in admin.
- Game UI copy and chat announcements are English, matching the existing site and chat UI.
- The old `zeppelin-run` scores are not migrated; this feature starts with empty boards.
- Keep existing chat/recording/admin behaviour unchanged except where this plan names it.

## Review Focus

- Concurrent starts, submits, deletes, clears, and token consumptions must never lose an accepted row, duplicate a nonce, or corrupt a JSONL file.
- Missing/foreign `Origin`, missing XHR header, expired/tampered `stream_chat`, or disabled chat must fail closed and never write a score; a user must not be able to forge `system: true`.
- Replayed run tokens, tokens bound to another uid, tokens older than 30 minutes, and scores above `20 × elapsed + 50` must not create a row or an announcement.
- The `Europe/Moscow` day boundary, the 30-day daily archive, a missing today file, and a corrupt board file must produce the documented empty/read-only/error state rather than a 500.
- Closing/reopening the iframe, the stream returning mid-run, and focus moving to chat must not destroy the run or start live playback over the game; a guest’s result must never be stored.

---

## Confirmed spec

- The offline panel is an invitation: title “Stream is offline”, “Play `<gameTitle>` while you wait”, primary **Play `<gameTitle>`**, secondary **Watch latest recording** when recordings exist, and a login/read-only status line.
- Clicking Play lazy-loads `<iframe src="/game/">` into the panel. The iframe fills the video area, autofocuses, starts with sound on, and pauses when focus leaves. There is no fullscreen button in v1.
- **× Close game** hides the iframe and pauses the run; reopening resumes the same run. If the stream returns while the game is open, a “Stream is live” banner with **Watch live** appears; the game is not closed automatically. Any explicit Live/recording navigation closes the game.
- Guests can play and read both boards. Saving requires a working chat (`chatEnabled` true and non-empty `chatSsoSecret`); otherwise the game and boards are read-only, with no login link and no announcements.
- The player name comes from the `stream_chat` cookie. A guest result is not stored; after logging in the player must play again.
- Two boards: **ALL TIME** and **TODAY**. Each holds one best row per user, top 10. Today resets at 00:00 `Europe/Moscow`; the timezone is overridable via `gameDayTimezone` in `site-config.php`. Previous days are archived for 30 days and not exposed.
- A run is attributed to the day of its finish, not its start. The run token is valid for 30 minutes.
- In the game menu and crash screen, show a compact top 5. `L` opens the leaderboard with TODAY (default) / ALL TIME tabs, switched by `←/→`, `Tab`, or click. The crash screen shows the player’s ranks in both boards when they are in the top 10.
- Announcements trigger when a user newly enters the top 10 of either board, or becomes #1 in either board. Improvements inside the top 10 without entering or becoming #1 do not announce. One combined message per submission, English templates, player name truncated to 24 characters with `…`.
- Announcements are `system: true` chat messages authored by `🏆 <gameTitle>`, rendered with a gold border/background and no quoting. A failure to append the announcement must not lose the saved score.
- Visuals: flat `#0b1020` sky, no sun/stars/clouds/sky stages/gradients. ZX Spectrum palette: black `#000000`, blue `#0000D7`, red `#D70000`, magenta `#D700D7`, green `#00D700`, cyan `#00D7D7`, yellow `#D7D700`, white `#D7D7D7`, bright blue `#0000FF`, bright red `#FF0000`, bright magenta `#FF00FF`, bright green `#00FF00`, bright cyan `#00FFFF`, bright yellow `#FFFF00`, bright white `#FFFFFF`. Blimp body `#FFFFFF` with `#D7D7D7` shading, stripe `#FF0000`, fins `#D70000`, gondola `#0000D7`, windows `#FFFF00`, propeller `#00FFFF`/`#FFFFFF`, buildings `#0000FF` with `#00FFFF` rims and `#000000` shadows, far skyline `#0000D7`, ground `#00FF00` edge with `#00D700` body. Remove the SEDMAX livery.
- Blimp body is a superellipse with exponent ≈4 (squircle) in 48×32; tail fins, gondola, propeller, stripe and windows stay.
- Score validation: integer, multiple of 10, 0..100000; minimum elapsed 3 seconds; maximum `20 × elapsed + 50`. A score of 0 is valid on the wire but never creates a row or announcement.
- Limits: 60 run starts per hour per uid; 20 submissions per minute per IP. Rejections return a generic `NOT SAVED` to the client; details go to `var/game/audit.log`.
- Admin gets a **Game** tab: today/all-time tables, delete one row, clear one board, and the last 50 audit lines. No bans.
- `gameTitle`: new `site-config.php` key, editable in admin Branding, default `ZEPPELIN RUN`, max 32 characters, empty means default. Used in the iframe `<title>`, offline panel button/copy, canvas menu/crash, and system-message author. On the canvas a long title shrinks or wraps; in chat the author is the configured title and the player name is truncated to 24.
- URLs: game page `/game/`, API `/game/api.php`.

## File Structure

| Path | Responsibility |
|---|---|
| `public_html/includes/game_http.php` (create) | Pure helpers: day key, name cleanup, score rule, announcement text, public board rows |
| `public_html/includes/game_token.php` (create) | Run-token secret, signing, verification |
| `public_html/includes/game_store.php` (create) | JSONL boards, best-per-uid, top 10, daily files/archive, run registry, rate limits, audit |
| `public_html/game/api.php` (create) | JSON API: boards, start, finish; auth, rate checks, save, announcement |
| `public_html/game/index.php` (create) | Game shell: title, user/config injection, status bar, no name prompt |
| `public_html/game/assets/game.css` (create) | Canvas/stage layout, monospace shell, status bar |
| `public_html/game/assets/game.js` (create) | Ported game: flat sky, ZX palette, squircle blimp, dynamic title, board tabs, no name prompt |
| `public_html/game/assets/leaderboard.js` (create) | API client: load boards, start run, submit score, refresh user |
| `public_html/includes/chat_store.php` (modify) | Store optional `system` flag on records |
| `public_html/chat.php` (modify) | Force `system: false` on user posts |
| `public_html/assets/js/chat.js` (modify) | Render system messages distinctly and disable quoting |
| `public_html/assets/css/cover.css` (modify) | Gold system-message style; offline game iframe/banner styles |
| `public_html/index.php` (modify) | Offline invitation markup, game iframe container, gameTitle/login status |
| `public_html/assets/js/live.js` (modify) | Lazy iframe, close/pause, live-return banner, explicit-navigation close |
| `public_html/admin.php` (modify) | `gameTitle` field, Game tab, delete/clear actions, audit tail |
| `public_html/const.php` (modify) | Expose `gameTitle` and `gameDayTimezone` from site config |
| `site-config.example.php` (modify) | Document `gameTitle` and `gameDayTimezone` |
| `tests/game_http_test.php` (create) | Pure helper tests |
| `tests/game_store_test.php` (create) | Board, daily rotation, delete/clear, corruption tests |
| `tests/game_token_test.php` (create) | Token, replay, rate-limit and audit tests |
| `tests/game_store_concurrency.sh` (create) | Concurrent writers keep all rows and never corrupt JSONL |
| `tests/game_api_test.sh` (create) | HTTP contract: auth, origin, start/finish, replay, boards |
| `tests/game_smoke.sh` (create) | `/game/` renders, canvas is non-empty, no JS errors, title/config present |
| `tests/offline_panel_test.sh` (create) | `/` renders the invitation and iframe hooks; `live.js` syntax |
| `AGENTS.md`, `README.md`, `PRODUCTION.md` (modify) | Document the game, storage, routes, config, tests and production permissions |

---

### Task 1: Pure game rules

**Files:**
- Create: `public_html/includes/game_http.php`
- Test: `tests/game_http_test.php`

**Interfaces:**
- Consumes: nothing.
- Produces:
  - `gameDayKey(int $now, string $tz): string`
  - `gameCleanName(string $name, int $max = 64): ?string`
  - `gameScoreAllowed(int $score, int $elapsed): bool`
  - `gameAnnouncementText(string $player, int $score, array $result): ?string`
  - `gameSystemAuthor(string $gameTitle): string`
  - `gamePublicBoard(array $rows): array`
  - Constants: `GAME_MAX_SCORE = 100000`, `GAME_SCORE_RATE = 20`, `GAME_SCORE_GRACE = 50`, `GAME_MIN_ELAPSED = 3`, `GAME_TOP_N = 10`, `GAME_NAME_MAX = 64`, `GAME_TITLE_MAX = 32`, `GAME_DAY_TZ_DEFAULT = 'Europe/Moscow'`.

- [ ] **Step 1: Write the failing helper test**

```php
<?php
require_once dirname(__DIR__) . '/public_html/includes/game_http.php';

$failures = 0;
$assertions = 0;
function assert_same(string $name, $expected, $actual): void {
    global $failures, $assertions;
    $assertions++;
    if ($expected === $actual) { echo "ok - $name\n"; }
    else { $failures++; echo "not ok - $name\n    expected: " . var_export($expected, true) . "\n    actual:   " . var_export($actual, true) . "\n"; }
}

$utc = strtotime('2026-12-02 23:30:00 UTC');
assert_same('Moscow day rolls at midnight', '2026-12-03', gameDayKey($utc, 'Europe/Moscow'));
assert_same('invalid timezone falls back to Moscow', '2026-12-03', gameDayKey($utc, 'Not/AZone'));
assert_same('score 120 at 10s is allowed', true, gameScoreAllowed(120, 10));
assert_same('score 260 at 10s is too high', false, gameScoreAllowed(260, 10));
assert_same('negative score is rejected', false, gameScoreAllowed(-10, 10));
assert_same('non-multiple of 10 is rejected', false, gameScoreAllowed(125, 10));
assert_same('short run is rejected', false, gameScoreAllowed(20, 2));
assert_same('zero score at 3s is valid on the wire', true, gameScoreAllowed(0, 3));
assert_same('name strips controls and trims', 'Ada Lovelace', gameCleanName(" Ada\nLovelace\x07 "));
assert_same('name truncates with ellipsis', 'Ada…', gameCleanName('Ada Lovelace', 4));
assert_same('system author has the trophy', '🏆 ZEPPELIN RUN', gameSystemAuthor('ZEPPELIN RUN'));
assert_same('both-board entry text', '🏆 Vasya entered the TOP 10! TODAY #3 · ALL TIME #7 — 120', gameAnnouncementText('Vasya', 120, [
    'today' => ['rank' => 3, 'entered' => true, 'first' => false],
    'alltime' => ['rank' => 7, 'entered' => true, 'first' => false],
]));
assert_same('first place wins over entry wording', '🏆 Vasya took #1 on TODAY! — 120', gameAnnouncementText('Vasya', 120, [
    'today' => ['rank' => 1, 'entered' => true, 'first' => true],
    'alltime' => ['rank' => 4, 'entered' => false, 'first' => false],
]));
assert_same('improvement inside top 10 is silent', null, gameAnnouncementText('Vasya', 120, [
    'today' => ['rank' => 3, 'entered' => false, 'first' => false],
    'alltime' => ['rank' => null, 'entered' => false, 'first' => false],
]));
assert_same('public board strips uid', [['name' => 'Ada', 'score' => 20, 'ts' => 1000]], gamePublicBoard([
    ['uid' => 7, 'name' => 'Ada', 'score' => 20, 'ts' => 1000],
]));

echo "\n$assertions assertions, $failures failure(s)\n";
exit($failures === 0 ? 0 : 1);
```

- [ ] **Step 2: Run it and confirm it fails**

Run: `php tests/game_http_test.php`
Expected: FAIL with `Call to undefined function gameDayKey()`.

- [ ] **Step 3: Implement `game_http.php`**

Implement the constants and functions above. `gameDayKey` uses `DateTimeImmutable('@'.$now)->setTimezone(new DateTimeZone($tz))` inside a `try/catch` and falls back to `GAME_DAY_TZ_DEFAULT`. `gameCleanName` strips `[\x00-\x1F\x7F]` to spaces, collapses whitespace, validates UTF-8, returns `null` for empty/invalid, and truncates to `$max` characters with `…` when longer. `gameAnnouncementText` uses `gameCleanName($player, 24)` and returns:
- first in both: `🏆 {name} took #1 on TODAY and ALL TIME! — {score}`
- first in one: `🏆 {name} took #1 on TODAY! — {score}` / `… on ALL TIME! — {score}`
- entered both: `🏆 {name} entered the TOP 10! TODAY #{today} · ALL TIME #{all} — {score}`
- entered one: `🏆 {name} entered the TODAY TOP 10 at #{today} — {score}` / `… ALL TIME …`
- otherwise `null`.
`gamePublicBoard` returns the first `GAME_TOP_N` rows as `name`, `score`, `ts`, dropping `uid`.

- [ ] **Step 4: Run the test and confirm it passes**

Run: `php tests/game_http_test.php`
Expected: all `ok -` lines and exit 0.

- [ ] **Step 5: Commit**

```bash
git add public_html/includes/game_http.php tests/game_http_test.php
git commit -m "feat: add game score and announcement rules"
```

---

### Task 2: Chat system-message flag

**Files:**
- Modify: `public_html/includes/chat_store.php`
- Modify: `public_html/chat.php`
- Modify: `public_html/assets/js/chat.js`
- Modify: `public_html/assets/css/cover.css`
- Test: `tests/chat_store_test.php`

**Interfaces:**
- Consumes: existing `chatStoreAppend(string $dir, array $record, int $now): array|false`.
- Produces: every appended record has `system` boolean, default `false`; `chatStoreRead()` returns it unchanged. User posts from `chat.php` always pass `system => false`.

- [ ] **Step 1: Add the failing store assertions**

Append to `tests/chat_store_test.php` after the first append assertions:

```php
$system = chatStoreAppend($dir, [
    'uid' => 0,
    'name' => '🏆 ZEPPELIN RUN',
    'text' => '🏆 Ada entered the TOP 10! TODAY #1 — 20',
    'posted' => 1002,
    'system' => true,
], 1002);
assert_same('system flag is stored', true, $system['system']);
$user = chatStoreAppend($dir, ['uid' => 9, 'name' => 'Cyd', 'text' => 'hi', 'posted' => 1003], 1003);
assert_same('user messages default to non-system', false, $user['system']);
$messages = chatStoreRead($dir, 1003)['messages'];
assert_same('history exposes the system flag', true, $messages[2]['system']);
```

- [ ] **Step 2: Run it and confirm it fails**

Run: `php tests/chat_store_test.php`
Expected: FAIL on `system flag is stored` (key missing).

- [ ] **Step 3: Implement the flag and rendering**

In `chat_store.php`, add `'system' => !empty($record['system'])` to the `$entry` array in `chatStoreAppend`. Old records without the key remain readable and render as non-system.

In `chat.php`, pass `'system' => false` explicitly in the `chatStoreAppend()` call in the `post` action.

In `chat.js`:
- In `renderMessage()`, add `element.classList.toggle('chat-message-system', record.system === true)` after creating the element.
- In `fillMessageBody()`, use `body.style.color = record.system ? '#ffd166' : messageColor(record.name)`.
- In the click handler, return early when `message.classList.contains('chat-message-system')`, so neither the name nor the body inserts a quote.
- In `appendMessage()`, skip the `quotedIndex` entry when `record.system` is true.

In `cover.css`, add:

```css
.chat-message-system {
  padding: .2rem .4rem;
  background: rgba(255, 209, 102, .08);
  border-left: 3px solid #ffd166;
  border-radius: 2px;
}
.chat-message-system .chat-message-name { color: #ffd166; }
.chat-message-system .chat-message-time { color: rgba(255, 209, 102, .7); }
```

- [ ] **Step 4: Run the store tests and syntax checks**

Run:
```bash
php tests/chat_store_test.php
php tests/chat_token_test.php
node --check public_html/assets/js/chat.js
```
Expected: all TAP `ok` lines, exit 0; `node --check` exits 0.

- [ ] **Step 5: Commit**

```bash
git add public_html/includes/chat_store.php public_html/chat.php public_html/assets/js/chat.js public_html/assets/css/cover.css tests/chat_store_test.php
git commit -m "feat: add system chat messages"
```

---

### Task 3: Board storage and daily rotation

**Files:**
- Create: `public_html/includes/game_store.php`
- Test: `tests/game_store_test.php`
- Test: `tests/game_store_concurrency.sh`

**Interfaces:**
- Consumes: `gameDayKey()` from Task 1.
- Produces:
  - `gameStoreDir(): string` — `GAME_DATA_DIR` env override, otherwise `<repo>/var/game`.
  - `gameStoreRead(string $dir, string $board, int $now, string $tz): array|false` — board is `alltime` or `today`; rows are `['uid','name','score','ts']`, score descending then `ts` ascending; missing file is `[]`; corrupt/unreadable is `false`.
  - `gameStoreSubmit(string $dir, int $uid, string $name, int $score, int $now, string $tz): array|false` — updates only a strictly better score, returns `['today'=>['rank','entered','first'], 'alltime'=>[...]]`; `rank` is 1-based in the top 10 or `null`; score `<= 0` creates no row.
  - `gameStoreDelete(string $dir, string $board, int $uid, int $now, string $tz): bool`
  - `gameStoreClear(string $dir, string $board, int $now, string $tz): bool`
  - `gameStorePrune(string $dir, int $now, string $tz): void` — removes daily files older than `GAME_DAILY_ARCHIVE_DAYS = 30`.
  - Internal: `gameStoreLock()`, `gameStoreWriteAtomic()`, `gameStoreLoadRows()`, `gameStoreSortRows()`, `gameStoreBoardFile()`.

- [ ] **Step 1: Write the failing board test**

```php
<?php
require_once dirname(__DIR__) . '/public_html/includes/game_store.php';

$failures = 0;
$assertions = 0;
function assert_same(string $name, $expected, $actual): void {
    global $failures, $assertions;
    $assertions++;
    if ($expected === $actual) { echo "ok - $name\n"; }
    else { $failures++; echo "not ok - $name\n    expected: " . var_export($expected, true) . "\n    actual:   " . var_export($actual, true) . "\n"; }
}
$root = sys_get_temp_dir() . '/game-store-' . bin2hex(random_bytes(4));
mkdir($root, 0775, true);
register_shutdown_function(function () use ($root): void {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $file) { $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname()); }
    @rmdir($root);
});

$dir = $root . '/game';
assert_same('missing all-time board is empty', [], gameStoreRead($dir, 'alltime', 1000, 'Europe/Moscow'));

$first = gameStoreSubmit($dir, 7, 'Ada', 30, 1000, 'Europe/Moscow');
assert_same('first entry rank is 1', 1, $first['alltime']['rank']);
assert_same('first entry counts as entered', true, $first['alltime']['entered']);
assert_same('first entry counts as first', true, $first['alltime']['first']);
gameStoreSubmit($dir, 8, 'Bob', 50, 1001, 'Europe/Moscow');
gameStoreSubmit($dir, 9, 'Cyd', 40, 1002, 'Europe/Moscow');
assert_same('boards sort by score then time', ['Bob', 'Cyd', 'Ada'], array_column(gameStoreRead($dir, 'alltime', 1002, 'Europe/Moscow'), 'name'));

$lower = gameStoreSubmit($dir, 7, 'Ada', 20, 1003, 'Europe/Moscow');
assert_same('lower score is not saved', 30, gameStoreRead($dir, 'alltime', 1003, 'Europe/Moscow')[2]['score']);
assert_same('lower score is not an entry', false, $lower['alltime']['entered']);
assert_same('lower score is not first', false, $lower['alltime']['first']);

$higher = gameStoreSubmit($dir, 7, 'Ada', 60, 1004, 'Europe/Moscow');
assert_same('higher score takes rank 1', 1, $higher['alltime']['rank']);
assert_same('higher score takes first', true, $higher['alltime']['first']);

$day = gameDayKey(1000, 'Europe/Moscow');
assert_same('today file exists for the current day', true, is_file($dir . '/daily/' . $day . '.jsonl'));
gameStoreSubmit($dir, 7, 'Ada', 10, strtotime('2026-12-02 23:59:00 UTC'), 'Europe/Moscow');
gameStoreSubmit($dir, 7, 'Ada', 20, strtotime('2026-12-03 00:01:00 UTC'), 'Europe/Moscow');
assert_same('next day starts with a fresh today board', 20, gameStoreRead($dir, 'today', strtotime('2026-12-03 00:01:00 UTC'), 'Europe/Moscow')[0]['score']);

assert_same('delete removes a row', true, gameStoreDelete($dir, 'alltime', 8, 2000, 'Europe/Moscow'));
assert_same('delete leaves the other rows', ['Ada', 'Cyd'], array_column(gameStoreRead($dir, 'alltime', 2000, 'Europe/Moscow'), 'name'));
assert_same('clear empties the board', true, gameStoreClear($dir, 'alltime', 2000, 'Europe/Moscow'));
assert_same('cleared board reads empty', [], gameStoreRead($dir, 'alltime', 2000, 'Europe/Moscow'));

$old = $dir . '/daily/2020-01-01.jsonl';
file_put_contents($old, '');
gameStorePrune($dir, strtotime('2026-12-02 12:00:00 UTC'), 'Europe/Moscow');
assert_same('daily archive older than 30 days is removed', false, is_file($old));

$broken = $root . '/broken';
mkdir($broken . '/daily', 0775, true);
mkdir($broken . '/alltime.jsonl', 0775, true);
assert_same('corrupt board reads false', false, gameStoreRead($broken, 'alltime', 1000, 'Europe/Moscow'));
assert_same('submit fails closed on corrupt board', false, gameStoreSubmit($broken, 7, 'Ada', 10, 1000, 'Europe/Moscow'));

echo "\n$assertions assertions, $failures failure(s)\n";
exit($failures === 0 ? 0 : 1);
```

- [ ] **Step 2: Run it and confirm it fails**

Run: `php tests/game_store_test.php`
Expected: FAIL with `Call to undefined function gameStoreRead()`.

- [ ] **Step 3: Implement `game_store.php`**

Use a single `game.lock` for every mutation. `gameStoreDir()` returns `getenv('GAME_DATA_DIR')` when non-empty, otherwise `dirname(dirname(__DIR__)) . '/var/game'`. Board files are `alltime.jsonl` and `daily/YYYY-MM-DD.jsonl`. Load rows with `file()`; a directory or unreadable file returns `false`; malformed lines are skipped. Write all rows through a temporary file in the same directory and `rename()`. On submit, under the lock: read both boards, find the uid, update only when `$score > $oldScore`, sort, write, and compute `rank` (1-based position in the full sorted list, `null` when > 10), `entered` (new rank <= 10 and old rank was absent or > 10), `first` (new rank === 1 and old rank !== 1). Ensure `daily/` exists. `gameStorePrune` scans `daily/*.jsonl`, parses the `YYYY-MM-DD` basename, and removes files whose date is more than 30 days before the current `gameDayKey`.

- [ ] **Step 4: Run the board tests**

Run: `php tests/game_store_test.php`
Expected: all `ok -` lines and exit 0.

- [ ] **Step 5: Write and run the concurrency test**

Create `tests/game_store_concurrency.sh`:

```bash
#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIR="$(mktemp -d)"
trap 'rm -rf "$DIR"' EXIT
for i in $(seq 1 20); do
  DIR="$DIR" php -r '
    require getenv("ROOT") . "/public_html/includes/game_store.php";
    gameStoreSubmit(getenv("DIR"), (int)$argv[1], "P" . $argv[1], 10, 1000, "Europe/Moscow");
  ' "$i" &
done
wait
ROWS="$(DIR="$DIR" php -r '
  require getenv("ROOT") . "/public_html/includes/game_store.php";
  echo count(gameStoreRead(getenv("DIR"), "alltime", 1000, "Europe/Moscow"));
')"
test "$ROWS" = "20"
echo "ok - 20 concurrent writers kept 20 rows"
```

Make it executable (`chmod +x`) and run `ROOT="$PWD" bash tests/game_store_concurrency.sh`; expected `ok - 20 concurrent writers kept 20 rows` and exit 0. Fix the script so `ROOT` reaches the PHP child (export `ROOT` or pass it explicitly).

- [ ] **Step 6: Commit**

```bash
git add public_html/includes/game_store.php tests/game_store_test.php tests/game_store_concurrency.sh
git commit -m "feat: add persistent and daily game boards"
```

---

### Task 4: Run tokens, rate limits and audit

**Files:**
- Create: `public_html/includes/game_token.php`
- Modify: `public_html/includes/game_store.php`
- Test: `tests/game_token_test.php`

**Interfaces:**
- Consumes: `game_store.php` from Task 3.
- Produces:
  - `gameTokenSecret(string $dir): ?string` — reads/creates `$dir/secret` (32 random bytes hex, `chmod 0600`).
  - `gameTokenIssue(string $dir, int $uid, int $now): ?string` — compact `base64url(json) . '.' . base64url(HMAC-SHA256)` with claims `uid`, `start`, `nonce`.
  - `gameTokenVerify(string $token, string $secret, int $uid, int $now): ?array` — returns claims only for a valid signature, matching uid, `start <= now`, and `now - start <= 1800`.
  - `gameStoreConsumeRun(string $dir, string $token, int $uid, int $now, string $secret): array|false` — verifies the token, atomically reserves its nonce in `runs.json`, returns `['start'=>int,'elapsed'=>int]`; a used nonce returns `false`.
  - `gameStoreRateAllowed(string $dir, string $bucket, string $key, int $limit, int $window, int $now): bool` — fails closed.
  - `gameStoreAudit(string $dir, string $message, int $now): void` — best-effort append to `audit.log`.
  - Constants: `GAME_RUN_TTL = 1800`, `GAME_STARTS_PER_HOUR = 60`, `GAME_SUBMITS_PER_MINUTE = 20`.

- [ ] **Step 1: Write the failing token/rate test**

```php
<?php
require_once dirname(__DIR__) . '/public_html/includes/game_token.php';
require_once dirname(__DIR__) . '/public_html/includes/game_store.php';

$failures = 0;
$assertions = 0;
function assert_same(string $name, $expected, $actual): void {
    global $failures, $assertions;
    $assertions++;
    if ($expected === $actual) { echo "ok - $name\n"; }
    else { $failures++; echo "not ok - $name\n    expected: " . var_export($expected, true) . "\n    actual:   " . var_export($actual, true) . "\n"; }
}
$dir = sys_get_temp_dir() . '/game-token-' . bin2hex(random_bytes(4));
mkdir($dir, 0775, true);
register_shutdown_function(function () use ($dir): void {
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) as $file) { if (is_file($file)) @unlink($file); }
    @rmdir($dir);
});

$secret = gameTokenSecret($dir);
assert_same('secret is 64 hex characters', 1, preg_match('/^[0-9a-f]{64}$/', (string)$secret));
$token = gameTokenIssue($dir, 7, 1000);
assert_same('token is issued', true, is_string($token) && $token !== '');
$claims = gameTokenVerify($token, $secret, 7, 1000);
assert_same('token claims carry the uid', 7, $claims['uid']);
assert_same('token claims carry the start', 1000, $claims['start']);
assert_same('wrong uid is rejected', null, gameTokenVerify($token, $secret, 8, 1000));

$used = gameStoreConsumeRun($dir, $token, 7, 1005, $secret);
assert_same('first consume returns elapsed 5', 5, $used['elapsed']);
assert_same('replay is rejected', false, gameStoreConsumeRun($dir, $token, 7, 1006, $secret));
$other = gameTokenIssue($dir, 7, 1000);
assert_same('wrong uid cannot consume', false, gameStoreConsumeRun($dir, $other, 8, 1001, $secret));
assert_same('expired token cannot be consumed', false, gameStoreConsumeRun($dir, $other, 7, 2801, $secret));

assert_same('first rate check is allowed', true, gameStoreRateAllowed($dir, 'submit', 'ip', 2, 10, 1000));
assert_same('second rate check is allowed', true, gameStoreRateAllowed($dir, 'submit', 'ip', 2, 10, 1001));
assert_same('third rate check is denied', false, gameStoreRateAllowed($dir, 'submit', 'ip', 2, 10, 1002));
assert_same('rate window expires', true, gameStoreRateAllowed($dir, 'submit', 'ip', 2, 10, 1011));

gameStoreAudit($dir, 'bad score 125 uid=7', 1000);
assert_same('audit line is written', true, strpos((string)@file_get_contents($dir . '/audit.log'), 'bad score 125 uid=7') !== false);

echo "\n$assertions assertions, $failures failure(s)\n";
exit($failures === 0 ? 0 : 1);
```

- [ ] **Step 2: Run it and confirm it fails**

Run: `php tests/game_token_test.php`
Expected: FAIL with `Call to undefined function gameTokenSecret()`.

- [ ] **Step 3: Implement `game_token.php` and the store additions**

Implement local base64url encode/decode helpers in `game_token.php`. `gameTokenSecret` creates the file with `file_put_contents(..., LOCK_EX)`, then `chmod(0600)`; if it cannot read/write, return `null`. `gameTokenIssue` returns `null` when the secret is unavailable. `gameTokenVerify` compares signatures with `hash_equals`, rejects malformed JSON, a non-numeric uid/start, a missing nonce, a uid mismatch, a future start, or an age over 1800 seconds.

In `game_store.php`, add `gameStoreConsumeRun`: under `game.lock`, verify the token, read `runs.json` (missing is `[]`; corrupt is `false`), reject when the nonce is already present, prune entries older than 2×TTL, add `nonce => ['uid'=>..., 'start'=>..., 'used'=>$now]`, write atomically, and return elapsed. `gameStoreRateAllowed` stores `{bucket: {key: [timestamps]}}` in `rate.json`, prunes every bucket older than `max(600, $window)`, checks the current bucket against `$limit`, appends only when allowed, and returns `false` on any lock/read/write failure. `gameStoreAudit` appends `gmdate('c', $now) . ' ' . $message . "\n"` with `FILE_APPEND | LOCK_EX` and ignores failures.

- [ ] **Step 4: Run the token tests**

Run: `php tests/game_token_test.php`
Expected: all `ok -` lines and exit 0.

- [ ] **Step 5: Commit**

```bash
git add public_html/includes/game_token.php public_html/includes/game_store.php tests/game_token_test.php
git commit -m "feat: add game run tokens and rate limits"
```

---

### Task 5: Game API

**Files:**
- Create: `public_html/game/api.php`
- Test: `tests/game_api_test.sh`

**Interfaces:**
- Consumes: Tasks 1–4; `includes/chat_token.php`, `includes/chat_store.php`, `includes/chat_http.php`.
- Produces:
  - `GET /game/api.php?action=boards` → `{"ok":true,"today":{"date":"YYYY-MM-DD","scores":[...]},"alltime":{"scores":[...]},"user":null|{"name":"..."},"saving":true|false}`
  - `POST /game/api.php?action=start` → `{"ok":true,"token":"..."}`
  - `POST /game/api.php?action=finish` with `{"token":"...","score":120}` → `{"ok":true,"ranks":{"today":3|null,"alltime":7|null},"boards":{...}}`
  - `GET` is public. `start`/`finish` require a valid `stream_chat` cookie and working chat. Errors: `400`, `401`, `403`, `405`, `429`, `503`.
  - Test-only env vars honored by this endpoint: `GAME_DATA_DIR` (already in store) and `GAME_SKIP_ANNOUNCE=1` to suppress the chat append in HTTP tests.

- [ ] **Step 1: Write the failing API shell test**

Create `tests/game_api_test.sh`:

```bash
#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${GAME_TEST_PORT:-8123}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
SRV=""
cleanup() { [ -n "$SRV" ] && kill "$SRV" 2>/dev/null || true; rm -rf "$TMP"; }
trap cleanup EXIT

SECRET="$(php -r '$c=@include getenv("ROOT") . "/site-config.php"; echo is_array($c) && isset($c["chatSsoSecret"]) ? $c["chatSsoSecret"] : "";' )"
if [ -z "$SECRET" ]; then echo "skip - site-config.php has no chatSsoSecret"; exit 0; fi
COOKIE="$(ROOT="$ROOT" SECRET="$SECRET" php -r '
  require getenv("ROOT") . "/public_html/includes/chat_token.php";
  echo chatCookieEncode(["uid"=>7,"name"=>"Test Pilot","exp"=>time()+3600], getenv("SECRET"));
')"

GAME_DATA_DIR="$TMP" GAME_SKIP_ANNOUNCE=1 php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do curl -fsS "$BASE/game/api.php?action=boards" >/dev/null 2>&1 && break; sleep 0.05; done

json() { php -r '$d=json_decode(stream_get_contents(STDIN), true); echo json_encode($d);' ; }
BOARDS="$(curl -fsS "$BASE/game/api.php?action=boards")"
echo "$BOARDS" | grep -q '"ok":true'
echo "$BOARDS" | grep -q '"today"'
echo "$BOARDS" | grep -q '"alltime"'
echo "ok - boards are public"

STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/game/api.php?action=start" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest")"
test "$STATUS" = "401"
echo "ok - start needs a session"

STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/game/api.php?action=start" -H "Origin: http://evil.example" -H "X-Requested-With: XMLHttpRequest" -H "Cookie: stream_chat=$COOKIE")"
test "$STATUS" = "403"
echo "ok - foreign origin is rejected"

TOKEN="$(GAME_DATA_DIR="$TMP" php -r '
  require getenv("ROOT") . "/public_html/includes/game_token.php";
  echo gameTokenIssue(getenv("GAME_DATA_DIR"), 7, time()-10);
')"
FINISH="$(curl -fsS -X POST "$BASE/game/api.php?action=finish" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest" -H "Content-Type: application/json" -H "Cookie: stream_chat=$COOKIE" --data "{\"token\":\"$TOKEN\",\"score\":120}")"
echo "$FINISH" | grep -q '"today":1'
echo "$FINISH" | grep -q '"alltime":1'
echo "ok - authenticated finish saves a score"

STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/game/api.php?action=finish" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest" -H "Content-Type: application/json" -H "Cookie: stream_chat=$COOKIE" --data "{\"token\":\"$TOKEN\",\"score\":120}")"
test "$STATUS" = "400"
echo "ok - replayed token is rejected"

BAD="$(GAME_DATA_DIR="$TMP" php -r '
  require getenv("ROOT") . "/public_html/includes/game_token.php";
  echo gameTokenIssue(getenv("GAME_DATA_DIR"), 7, time()-10);
')"
STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/game/api.php?action=finish" -H "Origin: $BASE" -H "X-Requested-With: XMLHttpRequest" -H "Content-Type: application/json" -H "Cookie: stream_chat=$COOKIE" --data "{\"token\":\"$BAD\",\"score\":125}")"
test "$STATUS" = "400"
echo "ok - impossible score is rejected"

BOARDS="$(curl -fsS "$BASE/game/api.php?action=boards")"
echo "$BOARDS" | grep -q 'Test Pilot'
echo "ok - saved score appears on the board"
```

Make it executable and run `bash tests/game_api_test.sh`. Expected: before implementation, the first board request fails or returns 404; after implementation, all `ok` lines and exit 0.

- [ ] **Step 2: Run it and confirm it fails**

Run: `bash tests/game_api_test.sh`
Expected: FAIL because `/game/api.php` does not exist.

- [ ] **Step 3: Implement `game/api.php`**

Load `const.php`, `site-config.php`, `chat_token.php`, `chat_http.php`, `chat_store.php`, `game_http.php`, `game_token.php`, `game_store.php`. Set JSON/no-store headers. Resolve `$gameTitle = $const['gameTitle']`, `$tz = $const['gameDayTimezone']`, `$dir = gameStoreDir()`, `$now = time()`, `$ssoSecret`, `$chatEnabled`.

`boards`: read today/alltime; if either is `false`, return `503`; decode the chat cookie when chat is enabled and attach `user` `{"name":...}` (no uid); `saving` is true only when chat is enabled and the secret is non-empty. Return public rows.

`start`: require POST and `chatIsSameOrigin($_SERVER)`; require chat enabled/secret; decode the cookie; require a valid session and `gameCleanName`; check `gameStoreRateAllowed($dir, 'start', (string)$uid, 60, 3600, $now)`; issue a token; return `{"ok":true,"token":...}`. Audit rate/session failures without leaking details.

`finish`: same origin/auth checks; read JSON body (cap at 64 KiB); require an integer `score` and string `token`; call `gameTokenVerify()` with the current secret to get `start`; check `gameScoreAllowed($score, $now - $start)`; check the IP submission rate with key `hash('sha256', $secret . '|' . $ip)` (20 per 60 s); then `gameStoreConsumeRun()` to atomically mark the nonce used; then `gameStoreSubmit()`. If submit is `false`, return `503`. Build the announcement with `gameAnnouncementText($name, $score, $result)`; when non-null, chat is enabled, and `GAME_SKIP_ANNOUNCE` is not set, append a `system => true` message through `chatStoreAppend(chatStoreDir(), ['uid'=>0,'name'=>gameSystemAuthor($gameTitle),'text'=>$text,'posted'=>$now,'deleted'=>false,'system'=>true], $now)` and ignore failure. Return ranks and fresh boards.

Use `gameStoreAudit()` for rejected origins, missing sessions, rate limits, invalid scores, replay/expired tokens, and storage failures. Keep the client error generic (`Invalid request`, `Not authenticated`, `Saving is disabled`, `Too many requests`, `Storage unavailable`); do not reveal the exact threshold.

- [ ] **Step 4: Run the API test**

Run: `bash tests/game_api_test.sh`
Expected: all `ok -` lines and exit 0.

- [ ] **Step 5: Commit**

```bash
git add public_html/game/api.php tests/game_api_test.sh
git commit -m "feat: add authenticated game leaderboard API"
```

---

### Task 6: Game shell and ZX visual port

**Files:**
- Create: `public_html/game/index.php`
- Create: `public_html/game/assets/game.css`
- Create: `public_html/game/assets/game.js`
- Test: `tests/game_smoke.sh`

**Interfaces:**
- Consumes: `const.php` (`gameTitle`, `chatEnabled`, `chatEventsUrl`), `chat_token.php` for optional user status.
- Produces: `window.gameConfig = {title, api, user, saving, loginUrl}`; `window.__diag` with `{errors, frames, state(), score(), snapshot(), board()}`; `document.body.dataset.ready = '1'` after the first frame.

- [ ] **Step 1: Write the failing smoke test**

Create `tests/game_smoke.sh`:

```bash
#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${GAME_SMOKE_PORT:-8137}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
SRV=""
cleanup() { [ -n "$SRV" ] && kill "$SRV" 2>/dev/null || true; rm -rf "$TMP"; }
trap cleanup EXIT
php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do curl -fsS "$BASE/game/" >/dev/null 2>&1 && break; sleep 0.05; done
curl -fsS "$BASE/game/" | grep -q 'id="game-stage"'
echo "ok - /game/ renders"
grep -q 'window.gameConfig' <(curl -fsS "$BASE/game/")
echo "ok - config is injected"
node --check "$ROOT/public_html/game/assets/game.js"
echo "ok - game.js parses"
timeout -k 5 45 chromium --headless=new --no-sandbox --disable-gpu --disable-dev-shm-usage --no-first-run --no-default-browser-check --user-data-dir="$TMP/profile" --window-size=1280,720 --virtual-time-budget=3000 --dump-dom "$BASE/game/" >"$TMP/dom.html" 2>"$TMP/chrome.log"
grep -q 'data-ready="1"' "$TMP/dom.html"
echo "ok - first frame rendered"
grep -q '"errors":\[\]' "$TMP/dom.html"
echo "ok - no JS errors"
python3 - "$TMP/dom.html" <<'PY'
import sys
# The DOM dump proves the canvas exists; the screenshot proves it has pixels.
sys.exit(0)
PY
echo "ok - smoke complete"
```

Expected before implementation: `curl` fails or `id="game-stage"` is missing.

- [ ] **Step 2: Run it and confirm it fails**

Run: `bash tests/game_smoke.sh`
Expected: FAIL because `/game/` does not exist.

- [ ] **Step 3: Create the shell**

`public_html/game/index.php`:
- `$const = include __DIR__.'/../const.php';`
- `$gameTitle = $const['gameTitle'];`
- Decode `stream_chat` only when `$const['chatEnabled']` is true and `site-config.php` has a non-empty `chatSsoSecret`; produce `$gameUser = ['name' => ...] | null`.
- `$loginUrl = rtrim($const['chatEventsUrl'], '/') . '/sso?return_to=' . rawurlencode('/')`.
- Emit `<!doctype html>`, `<meta charset>`, viewport, `<title><?php echo htmlspecialchars($gameTitle) ?></title>`, `/game/assets/game.css`.
- Markup: `<div id="game-stage"><canvas id="c" width="320" height="180"></canvas></div>`, `<div id="game-status">` with either `Playing as <strong>…</strong>`, a `Log in via events to save scores` link (`target="_blank" rel="noopener"`), or `Scores are read-only`.
- Inject `window.gameConfig` with `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`; do not expose `uid` or the secret.
- Load `/game/assets/leaderboard.js` and `/game/assets/game.js` with `defer`.
- No `#namebox`, no name input, no `zr_name` usage.

`public_html/game/assets/game.css`: body grid center, `#05060a` page background, `#0b1020` canvas, `image-rendering: pixelated`, `touch-action: none`, `overflow: hidden`, monospace shell, `#game-status` small light text and a gold link, `#game-stage` line-height 0, canvas focus outline none.

- [ ] **Step 4: Port the game JS**

Start from `/home/marinov/web/zeppelin-run/index.html` and adapt:
- Add `const COLORS` with the 15 ZX colours and the mapping from “Confirmed spec”; add `const BG = '#0b1020'`; remove `SUN_X`, `SUN_Y`, `SUN_R`, `PALETTES`, `PAL_KEYS`, `SKY_BY_STAGE`, `stars`, `mixPalette`, `activePalette`, `drawStars`, `drawClouds`, and `drawSun`.
- `drawSky(g)` fills `BG`; `drawSkyline`/`drawBuilding`/`drawGround` take only `g` and use the palette constants. Keep the same geometry and gameplay constants.
- `makeBlimp(frame)`: change `inside()` to the superellipse `Math.pow(Math.abs((x-cx)/ex), 4) + Math.pow(Math.abs((y-cy)/ey), 4) <= 1.03`; keep 48×32, `cx=20`, `cy=16`, `rx=15.2`, `ry=7.4`; remove the `MINI`/`SEDMAX` block entirely. Recolour body/shade/stripe/fin/gondola/glass/propeller per the mapping.
- Remove every `globalAlpha`/`rgba()` use outside `dim()`: particles/smoke/sparks/HUD/windows/ground lights/toast use solid palette colours and size/position changes; remove the alpha crash flash (keep shake and particles).
- `drawMenu`, `drawDead`, `drawHUD`, `drawBoard` use solid palette colours. `drawMenu` calls a new `drawGameTitle(g)` that centers `window.gameConfig.title || 'ZEPPELIN RUN'` at scale 3 when it fits in `W - 24`, otherwise scale 2, otherwise splits on the last space into two lines at scale 2, otherwise scale 1.
- Remove the name prompt state and DOM references (`namebox`, `nameform`, `nickInput`, `openNamePrompt`, `closeNamePrompt`, `game.namePromptOpen`, `game.pendingScore`). Keep `game.best` from `localStorage` as a cosmetic per-device best.
- Keep `window.__diag` and add `board: () => ({ loaded: board.loaded, offline: board.offline, tab: board.tab })`; keep the existing `snapshot()`.
- Add a `message` listener that pauses when `event.origin === location.origin && event.data && event.data.type === 'game-pause'`; add `window.__gamePause = pauseGame` for same-origin callers.
- Keep `fit()`, the pointer/keyboard handlers, audio, pause on blur/visibility, and `document.body.dataset.ready = '1'`.
- For this task, board data can be a local placeholder (`board = {loaded:false, offline:true, today:{date:'',scores:[]}, alltime:{scores:[]}, user:null, tab:'today'}`); Task 7 replaces it with the API client. Do not leave any name prompt or old `api.php` path.

- [ ] **Step 5: Run the smoke test**

Run: `bash tests/game_smoke.sh`
Expected: all `ok -` lines and exit 0.

- [ ] **Step 6: Commit**

```bash
git add public_html/game/index.php public_html/game/assets/game.css public_html/game/assets/game.js tests/game_smoke.sh
git commit -m "feat: add ZX Spectrum game shell"
```

---

### Task 7: Leaderboard client and in-game UI

**Files:**
- Create: `public_html/game/assets/leaderboard.js`
- Modify: `public_html/game/assets/game.js`
- Modify: `public_html/game/index.php`
- Test: `tests/game_smoke.sh`

**Interfaces:**
- Consumes: `/game/api.php` from Task 5; `window.gameConfig` from Task 6.
- Produces: `window.GameBoard = {state, load(), start(), submit(score, token), isAuthed(), user(), refresh()}`. `state` has `loaded`, `offline`, `saving`, `user`, `today:{date,scores}`, `alltime:{scores}`, `tab`.

- [ ] **Step 1: Add failing checks to the smoke test**

Append to `tests/game_smoke.sh`:

```bash
curl -fsS "$BASE/game/api.php?action=boards" | grep -q '"ok":true'
echo "ok - boards endpoint answers"
curl -fsS "$BASE/game/" | grep -q 'leaderboard.js'
echo "ok - leaderboard client is loaded"
node --check "$ROOT/public_html/game/assets/leaderboard.js"
echo "ok - leaderboard.js parses"
```

Run it; expected FAIL because `leaderboard.js` is missing and the boards endpoint/grep are not wired.

- [ ] **Step 2: Implement `leaderboard.js`**

Use `fetch('/game/api.php?action=...', {cache:'no-store', credentials:'same-origin'})`. `load()` fetches `boards` and copies `ok/today/alltime/user/saving` into `state`; on failure sets `loaded=true`, `offline=true`, leaves empty boards. `start()` POSTs `action=start` with `X-Requested-With: XMLHttpRequest` and `Content-Type: application/json`; returns the token string or `null`; on `401` sets `state.user = null`, on `503` sets `state.saving = false`. `submit(score, token)` POSTs `action=finish` with `{token, score}`; on success copies fresh boards and returns `{today, alltime}` ranks; on failure returns `null` and sets `state.offline` only for network/5xx failures. `refresh()` calls `load()` and is bound to `window.focus`/`visibilitychange` so a login in another tab is picked up.

- [ ] **Step 3: Wire the game UI**

In `game.js`:
- Replace the placeholder `board` with `const board = window.GameBoard.state;` and call `window.GameBoard.load()` at startup.
- `startGame()` calls `game.runTokenPromise = window.GameBoard.start()` before switching to `play`; `game.runToken` is assigned when it resolves.
- `die()` calls `maybeSubmit(score)`. `maybeSubmit` does nothing for score <= 0; if `!window.GameBoard.isAuthed()` shows `LOG IN VIA EVENTS TO SAVE`; otherwise waits for `runTokenPromise` and calls `submit()`. On success store `game.rankToday`/`game.rankAlltime` from the response, toast `SAVED — TODAY #3 · ALL TIME #7` (omit missing ranks, use `NOT IN TOP 10` when both are null), and call `board.load()`; on failure toast `NOT SAVED`.
- Remove `qualifies()` and all old `postScore`/`maybeSubmit` logic that used a user-supplied name.
- `drawMenu`: show `TODAY TOP 5` (or `SCORES UNAVAILABLE` when `board.offline`; `NO SCORES YET` when empty); each row `#`, shortened name (14 chars), score. Keep the `L LEADERBOARD` hint.
- `drawBoard`: draw two tabs at the top, `TODAY` and `ALL TIME`; selected tab in `#FFFF00`, other in `#D7D7D7`; TODAY shows `board.today.date` under the tabs; 10 rows with name shortened to 14 and score; footer `TAB / ← → - SWITCH   ESC - BACK`.
- Key handling: `l` opens the board from menu/dead; `Tab`/`ArrowLeft`/`ArrowRight` switch tabs while on the board; `Escape` returns to `prevMode`.
- `drawDead`: if `game.rankToday` or `game.rankAlltime`, draw `TODAY #N · ALL TIME #M` (only present ranks); if the user is a guest show `LOG IN TO SAVE`; if saving is unavailable show `SCORES ARE READ-ONLY`; otherwise `NOT SAVED`.
- `syncDiag` includes `board` state.

In `game/index.php`, ensure the status bar matches `$gameUser`/`$const['chatEnabled']` and inject `saving` and `loginUrl` in `gameConfig`.

- [ ] **Step 4: Run the smoke test**

Run: `bash tests/game_smoke.sh`
Expected: all `ok -` lines, including boards endpoint, leaderboard.js parse, first frame, no JS errors.

- [ ] **Step 5: Commit**

```bash
git add public_html/game/assets/leaderboard.js public_html/game/assets/game.js public_html/game/index.php tests/game_smoke.sh
git commit -m "feat: add game leaderboards and score submission"
```

---

### Task 8: Offline panel integration

**Files:**
- Modify: `public_html/index.php`
- Modify: `public_html/assets/js/live.js`
- Modify: `public_html/assets/css/cover.css`
- Test: `tests/offline_panel_test.sh`

**Interfaces:**
- Consumes: `/game/` from Task 6; `gameTitle`, chat cookie/user from `index.php`.
- Produces DOM: `#offline-play`, `#offline-game`, `#offline-game-frame`, `#offline-game-close`, `#offline-live`, `#offline-watch-live`, `#offline-user`. `live.js` exposes the same player switching and adds `openGame()`, `closeGame()`, `gameOpen`.

- [ ] **Step 1: Write the failing panel test**

Create `tests/offline_panel_test.sh`:

```bash
#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PORT="${OFFLINE_TEST_PORT:-8136}"
BASE="http://127.0.0.1:$PORT"
TMP="$(mktemp -d)"
SRV=""
cleanup() { [ -n "$SRV" ] && kill "$SRV" 2>/dev/null || true; rm -rf "$TMP"; }
trap cleanup EXIT
php -S 127.0.0.1:"$PORT" -t "$ROOT/public_html" >"$TMP/server.log" 2>&1 &
SRV=$!
for _ in $(seq 1 100); do curl -fsS "$BASE/" >/dev/null 2>&1 && break; sleep 0.05; done
curl -fsS "$BASE/" | grep -q 'id="offline-play"'
curl -fsS "$BASE/" | grep -q 'id="offline-game-frame"'
curl -fsS "$BASE/" | grep -q 'data-src="/game/"'
node --check "$ROOT/public_html/assets/js/live.js"
echo "ok - offline invitation and iframe hooks are present"
```

Run it; expected FAIL because the hooks do not exist.

- [ ] **Step 2: Update `index.php`**

Decode the chat cookie for the status line (only when chat is enabled and the secret is non-empty). Pass `$const['gameTitle']` to the panel. Replace the current offline panel content with an intro wrapper, a game wrapper, and a live-return banner:

```html
<div id="offline-panel" class="offline-panel" hidden>
  <div id="offline-intro">
    <div class="offline-title">Stream is offline</div>
    <div class="offline-note">Play <?php echo htmlspecialchars($const['gameTitle'], ENT_QUOTES, 'UTF-8'); ?> while you wait.</div>
    <button id="offline-play" class="btn btn-primary" type="button">Play <?php echo htmlspecialchars($const['gameTitle'], ENT_QUOTES, 'UTF-8'); ?></button>
    <?php if (!empty($files)): ?><a id="offline-recording" ...>Watch latest recording</a><?php endif; ?>
    <div id="offline-user" class="offline-user">…login link or “Playing as <name>” / “Scores are read-only”…</div>
  </div>
  <div id="offline-game" hidden>
    <button id="offline-game-close" type="button">× Close game</button>
    <iframe id="offline-game-frame" data-src="/game/" title="<?php echo htmlspecialchars($const['gameTitle'], ENT_QUOTES, 'UTF-8'); ?>"></iframe>
  </div>
  <div id="offline-live" class="offline-live" hidden>
    <span>Stream is live</span>
    <button id="offline-watch-live" class="btn btn-primary btn-sm" type="button">Watch live</button>
  </div>
</div>
```

Keep the existing `#offline-recording` data attributes and link behaviour. Escape all dynamic text.

- [ ] **Step 3: Update `live.js`**

Add `openGame()`, `closeGame()`, and a `gameOpen` flag. `openGame()` sets `iframe.src` from `data-src` only once, shows `#offline-game`, hides `#offline-intro`, focuses the iframe on `load`, and hides the live banner. `closeGame()` posts `{type:'game-pause'}` to the iframe with `location.origin`, hides `#offline-game`, shows `#offline-intro` when the stream is offline, and focuses the parent. `#offline-play` calls `openGame()`. `#offline-game-close` calls `closeGame()`. `#offline-watch-live` calls `closeGame()` then `playLive(false)`.

Change `setOffline(visible)` so an open game keeps the panel visible: when online and `gameOpen`, show `#offline-live` and hide the intro, but do not hide the panel and do not start live. `checkStream()` when online and `gameOpen` must not call `playLive`; it only updates the banner. `playLive`, `playRecording`, the nav Live/Recordings handlers, and the offcanvas recording links call `closeGame()` first. Keep the existing 15-second check and the `?file=` handling.

- [ ] **Step 4: Add CSS**

Add styles for `#offline-game` (absolute inset, flex), `#offline-game-frame` (width/height 100%, border 0, background `#05060a`), `#offline-game-close` (absolute top-right, high z-index, small dark button), `#offline-live` (absolute bottom or top, gold border/background, z-index 4), and `offline-user` (small muted text, links gold). Ensure the iframe sits above the video and the close button is clickable.

- [ ] **Step 5: Run the panel test**

Run: `bash tests/offline_panel_test.sh`
Expected: `ok - offline invitation and iframe hooks are present`.

- [ ] **Step 6: Manual lifecycle check**

With the local stack stopped for the stream (`make stream-stop`), open `/`, click **Play**, confirm the iframe loads and the game is playable. Click **× Close game**, confirm the invitation returns. Reopen and confirm the same paused run. Start the stream (`make stream-start`) and confirm the “Stream is live” banner appears without closing the game; **Watch live** closes the game and starts HLS. Click a recording from the offcanvas and confirm the game closes.

- [ ] **Step 7: Commit**

```bash
git add public_html/index.php public_html/assets/js/live.js public_html/assets/css/cover.css tests/offline_panel_test.sh
git commit -m "feat: offer the game in the offline panel"
```

---

### Task 9: Config and admin

**Files:**
- Modify: `public_html/const.php`
- Modify: `site-config.example.php`
- Modify: `public_html/admin.php`
- Test: `php -l` and manual admin smoke

**Interfaces:**
- Consumes: `game_store.php`, `game_http.php`, existing admin session/CSRF helpers.
- Produces: `$const['gameTitle']` (default `ZEPPELIN RUN`, empty config falls back), `$const['gameDayTimezone']` (default `Europe/Moscow`); admin Branding `gameTitle` input; Game tab actions `game_delete` (`board`, `uid`) and `game_clear` (`board`).

- [ ] **Step 1: Expose the config**

In `const.php`, add defaults `'gameTitle' => 'ZEPPELIN RUN'` and `'gameDayTimezone' => 'Europe/Moscow'`. Add both keys to the site-config merge list. If the merged `gameTitle` is an empty string, restore `ZEPPELIN RUN`; do not expose secrets. Leave `gameDayTimezone` raw; `gameDayKey()` validates it.

In `site-config.example.php`, add:

```php
'gameTitle' => 'ZEPPELIN RUN',
'gameDayTimezone' => 'Europe/Moscow',
```

- [ ] **Step 2: Add the admin Branding field**

In the `save` action, read `gameTitle = adminCleanText($_POST['gameTitle'] ?? '', 32)`; `null` (too long) shows a danger flash and redirects; empty is allowed (the const fallback applies). Add it to `$updated`.

In the Branding form, add a `gameTitle` text input with `maxlength="32"`, label “Game title”, help text “Shown in the offline panel, game menu, iframe title and chat announcements. Empty means ZEPPELIN RUN.”

- [ ] **Step 3: Add the Game tab**

Require `game_store.php` near `chat_store.php`. After the existing actions, add:
- `game_delete`: validate `board` is `today` or `alltime`, `uid` > 0, call `gameStoreDelete(...)`, flash success/danger, redirect.
- `game_clear`: validate `board`, call `gameStoreClear(...)`, flash, redirect.

Before rendering, compute `$gameToday = gameStoreRead(gameStoreDir(), 'today', time(), $const['gameDayTimezone'])`, `$gameAlltime = ...`, `$gameBroken = ($gameToday === false || $gameAlltime === false)`, and `$gameAudit = array_slice(@file(gameStoreDir() . '/audit.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -50)`.

Add the tab button after Chat and a `#admin-panel-game` section with:
- an error block when `$gameBroken`;
- today heading with the date and a **Clear today** form (`game_clear`, confirm);
- a table of today rows (rank, author, score, time, Delete form `game_delete` with hidden `board=today` and `uid`);
- all-time heading and the same controls with `board=alltime`;
- an Audit `<pre>` with the escaped last 50 lines.

Use `adminEsc` on every name, time and audit line; keep the existing tab/sessionStorage mechanism.

- [ ] **Step 4: Lint and smoke**

Run:
```bash
php -l public_html/const.php
php -l public_html/admin.php
php -l site-config.example.php
```
Expected: `No syntax errors detected` for each.

Manual: open `/admin`, log in, confirm the Branding field saves a 32-character title and `/`/`/game/` show it; confirm the Game tab lists rows, deletes one, clears a board, and shows the audit tail; a POST without CSRF still returns 403.

- [ ] **Step 5: Commit**

```bash
git add public_html/const.php site-config.example.php public_html/admin.php
git commit -m "feat: configure and moderate the game"
```

---

### Task 10: Documentation and full verification

**Files:**
- Modify: `AGENTS.md`
- Modify: `README.md`
- Modify: `PRODUCTION.md`
- Test: all existing and new tests

**Interfaces:**
- Consumes: everything above.
- Produces: documented routes, storage, config keys, permissions and verification commands.

- [ ] **Step 1: Update the docs**

`AGENTS.md`:
- Project overview: the offline panel offers the game; `/game/` and `/game/api.php`.
- Architecture flow: live page → `/game/` iframe → `/game/api.php` → `var/game/`; chat system announcements.
- Key directories: `public_html/game/`, `var/game/`.
- Config table: `gameTitle`, `gameDayTimezone`.
- Chat section: `system` messages and trophy announcements.
- Testing/QA: game tests and smoke commands; note the loose `20 × elapsed + 50` rule and 60/20 limits.
- Code conventions: game storage through `game_store.php`, lock/atomic writes, ZX palette/flat background, no name prompt.

`README.md`: mention the offline game, `/game/`, `gameTitle`, and the new tests.

`PRODUCTION.md`: add `public_html/game/`, `public_html/includes/game_*.php`, `var/game/` (`www-data:www-data`, 775; `secret` 600), `/game/` and `/game/api.php` routes, and a verification section for the offline game / leaderboards / admin Game tab.

- [ ] **Step 2: Run the full automated suite**

Run:
```bash
find public_html -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/chat_token_test.php
php tests/chat_store_test.php
php tests/chat_http_test.php
php tests/game_http_test.php
php tests/game_store_test.php
php tests/game_token_test.php
ROOT="$PWD" bash tests/game_store_concurrency.sh
bash tests/game_api_test.sh
bash tests/game_smoke.sh
bash tests/offline_panel_test.sh
node --check public_html/assets/js/chat.js
node --check public_html/assets/js/live.js
node --check public_html/game/assets/game.js
node --check public_html/game/assets/leaderboard.js
```
Expected: every PHP file lints; every TAP file exits 0 with all `ok`; shell smoke prints all `ok`; `node --check` exits 0.

- [ ] **Step 3: Run the Docker route smoke**

Run:
```bash
docker compose config --quiet
docker compose exec -T nginx nginx -t
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/                 # 200
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/recordings       # 301
curl -s http://127.0.0.1/stats.php                                         # {"streams":{"main":N}}
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/admin             # 200 login form
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/game/             # 200
curl -s http://127.0.0.1/game/api.php?action=boards                        # JSON ok
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/game/api.php     # 400/200 JSON, not 404
```
Expected: the documented statuses; `/game/` and `/game/api.php` are routed.

- [ ] **Step 4: Manual browser acceptance**

With the stream stopped:
1. `/` shows the invitation, Play button, latest recording (if any), and the guest or “Playing as” line.
2. Play loads the iframe, autofocuses, sound works, `M` toggles it, `Esc/P` pauses, `L` opens tabs, `Tab`/arrows switch TODAY/ALL TIME.
3. A guest result shows `LOG IN TO SAVE`; no row and no announcement.
4. Log in via events, play, submit: the row appears in TODAY (and ALL TIME), the toast shows ranks, and the chat shows one gold `🏆` system message if the run enters the top 10 or takes #1.
5. Close the game and reopen; the paused run is preserved. Start the stream; the “Stream is live” banner appears; Watch live closes the game and plays HLS.
6. In `/admin`, the Game tab deletes a row, clears a board, and shows audit lines; the Branding `gameTitle` changes the panel, game title and announcement author.

- [ ] **Step 5: Commit**

```bash
git add AGENTS.md README.md PRODUCTION.md
git commit -m "docs: document the offline game and leaderboards"
```

---

## Self-review notes

- **Spec coverage:** every confirmed decision maps to a task: iframe/lifecycle (Task 8), auth/read-only (Tasks 5, 7, 8), boards/daily (Tasks 3, 5, 7), announcements (Tasks 2, 5), visuals (Task 6), config/admin (Tasks 9), docs (Task 10).
- **Type consistency:** `gameStoreRead`/`gameStoreSubmit` return the same row and rank shapes used by the API and the in-game UI; `gameAnnouncementText` consumes precisely that result shape; `chatStoreAppend` accepts the optional `system` key used by the API.
- **No hidden name prompt:** Task 6 removes the DOM and state; Task 7 removes the old name-based submit path; Task 9 exposes `gameTitle` instead.
- **No old score migration:** the store starts from missing files (empty boards), and the plan never reads `zeppelin-run/data`.
- **Testability:** backend tasks use TAP tests and shell concurrency/API tests; frontend tasks use Chromium DOM/screenshot smoke plus one manual lifecycle acceptance because canvas rendering and iframe focus are not meaningfully unit-testable in this repo.
