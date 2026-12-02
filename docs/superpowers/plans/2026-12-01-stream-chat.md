# Stream Chat Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add an authenticated chat to the live page of stream.retroscene.org, using events.retroscene.org accounts via a signed SSO exchange, with history stored in a capped JSONL file and moderation in the stream `/admin`.

**Architecture:** events exposes a login page (`/sso`) and a CORS-restricted `GET /api/sso/identity` that returns a short-lived HS256 JWT for the current events user. The stream page exchanges that JWT for its own 24-hour HttpOnly chat cookie and talks only to its own `/chat.php`. Messages live in `var/chat/messages.jsonl` (above the docroot) with lock-protected read-modify-write, 24-hour retention, a 5000-message cap, and a per-user rate limit. The live page polls every 3 seconds and renders an incremental feed; `/admin` gets a chat section to toggle the feature, delete single messages (tombstones) and clear the log.

**Tech Stack:** events: PHP 7.4 + MySQL/NFW, no namespaces, procedural controllers, `.tpl` templates. stream: plain PHP 8.5, no DB, committed Bootstrap 5.3.9 + video.js. Plain-PHP TAP-style tests run with `php tests/<name>_test.php`.

**Spec:** this plan, section “Confirmed spec” below (the grilling decisions are part of the plan because no separate spec doc exists).

## Confirmed spec

- Chat appears only on `/` (live), one global room; `/recordings` has no chat.
- Guests read the same retained history; only users logged in to events can post.
- Layout: at >=992 px the panel sits right of the player, 360 px wide, stretched to the player’s height; below 992 px it sits under the player, 360 px tall. No “logged in as” line.
- Silent SSO: stream JS calls `GET https://events.retroscene.org/api/sso/identity` with credentials; events replies only to allowed origins with an HS256 JWT (claims: `iss`, `aud`, `sub`, `realname`, `iat`, `exp` = +300 s, `jti`). stream verifies it and sets its own 24 h HttpOnly cookie; the check repeats on every page load.
- Allowed identities: not guest, `is_blocked = 0`, `is_group = 0`, `group_id != users_group_id_unverified` (4).
- Fallback “Log in” button: opens `https://events.retroscene.org/sso?return_to=<stream url>`; `/sso` redirects back when already authenticated, otherwise shows a login form; no token or code is passed in the URL.
- Logout exists only on events; the chat has no logout control.
- Storage: `var/chat/messages.jsonl`, one JSON object per line; `var/chat/state.json` holds `next_id` and `epoch`; `var/chat/rate.json` holds recent post timestamps per user id. Mutations use `flock` on `var/chat/chat.lock` and atomic `tmp + rename` writes; readers do not lock.
- Retention: messages older than 86400 s are dropped, then the newest 5000 are kept; cleanup runs on every append and reads also ignore expired records.
- Message: plain UTF-8, 1..1000 characters, newlines allowed, bare `http(s)://` links linkified with `rel="noopener noreferrer"`; Enter sends, Shift+Enter inserts a newline, a Send button also exists.
- Feed: initial load returns the whole retained history; polling every 3 s (10 s while `document.hidden`) sends `after_id` and receives only newer messages, all deleted ids, and an `epoch` used to detect “clear all”. Autoscroll only when already at the bottom; otherwise show a “N new messages” pill.
- Rate limit: 1 message per 2 s and at most 10 per 30 s per user id; excess gets HTTP 429.
- Chat works whether or not the HLS stream is live.
- Moderation in stream `/admin`: enable/disable toggle (persisted in `site-config.php`), list of messages, delete one (tombstone “Message deleted by moderator”), clear all (physical reset). No bans, no slow mode, no author self-delete.
- A disabled chat hides the panel and makes `/chat.php` return 503.
- Local development: events on `localhost:80`, stream on `localhost:8080` through `STREAM_PORT`; both are one site for cookies. Production cookie domains are not changed.

## Global Constraints

- events code must stay PHP 7.4-compatible; stream code is PHP 8.5 but keeps the repo’s old-style, no-framework style.
- No namespaces, no Composer autoloading for application code, no new PHP extensions (mbstring is optional; fall back to `preg_match_all('//u')` when absent).
- Every user-controlled value is escaped on output; chat text is inserted through DOM `textContent`, never `innerHTML`.
- `site-config.php` and `config.local.php` stay untracked; no secrets in tracked files or in `public_html/const.php`.
- `var/chat/` is above the docroot and is never served by nginx.
- Events deployment branch is `develop`; stream deployment branch is `main`.
- Only `POST` may mutate chat state; mutations require `Origin` equal to the current stream origin and `X-Requested-With: XMLHttpRequest`.

## Review Focus

- Concurrent posts, deletes, clears and rate-limit writes must never corrupt or lose accepted messages: exercise two writers on one directory.
- Cross-origin auth: a wrong/missing `Origin`, a non-`exec`-allowed origin, or a `SameSite`/`Secure` mismatch must fail closed and leave the visitor in guest mode, not in a redirect loop.
- XSS via message text or a `realname` containing `<`, `&`, quotes, or a crafted URL.
- Open redirect through `return_to` on `/sso` (foreign host, scheme downgrade, userinfo trick).
- Off-by-one/time behaviour of retention, the 5000 cap, the 2 s/30 s rate window, and the `after_id`/`epoch`/deleted-id protocol.

---

## File Structure

### events.retroscene.org

| Path | Responsibility |
|---|---|
| `src/helpers/chat_sso.inc.php` (create) | Pure JWT/allowlist/identity helpers and return URL validation |
| `src/controlers/api.php` (modify) | CORS gate + `/api/sso/identity` handling |
| `src/controlers/sso.php` (create) | `/sso` page: redirect or login form |
| `src/templates/sso_page.tpl` (create) | Login form markup for `/sso` |
| `src/controlers/sceneid.php` (modify) | Honour `return_to` stashed by `/sso` for SceneID logins |
| `src/configs/config.php` (modify) | `sso` defaults (`chat_secret`, `chat_origins`, `jwt_ttl`) |
| `config.local.php.example` (modify) | Document local `sso` override |
| `tests/chat_sso_test.php` (create) | TAP-style unit tests for the helper |

### stream.retroscene.org

| Path | Responsibility |
|---|---|
| `public_html/includes/chat_token.php` (create) | Chat-cookie encode/decode and JWT verification |
| `public_html/includes/chat_store.php` (create) | JSONL store, retention/cap, tombstones, clear, rate limit |
| `public_html/chat.php` (create) | JSON API: `history`, `auth`, `post` |
| `public_html/const.php` (modify) | Expose `chatEnabled`, `chatEventsUrl` |
| `public_html/index.php` (modify) | Live page row with player + chat panel |
| `public_html/includes/header.php` (modify) | Body class `page-<activePage>` |
| `public_html/cover.css` (modify) | Live layout and chat panel styles |
| `public_html/chat.js` (create) | Silent SSO, history/polling, rendering, composer |
| `public_html/admin.php` (modify) | Chat toggle, message list, delete, clear |
| `site-config.example.php` (modify) | `chatEnabled`, `chatSsoSecret` placeholders |
| `tests/chat_token_test.php` (create) | TAP-style unit tests for token helpers |
| `tests/chat_store_test.php` (create) | TAP-style unit tests for the store |
| `docker-compose.yml` (modify) | `${STREAM_PORT:-80}:80` |
| `AGENTS.md`, `PRODUCTION.md` (modify) | Local port, config keys, deployment/verification steps |

---

## Task 1: events — SSO helper and unit tests

**Files:**
- Create: `/home/marinov/web/events.retroscene.org/src/helpers/chat_sso.inc.php`
- Create: `/home/marinov/web/events.retroscene.org/tests/chat_sso_test.php`

**Interfaces:**
- Produces:
  - `chat_sso_base64url(string $data): string`
  - `chat_sso_sign(array $claims, string $secret): string`
  - `chat_sso_verify(string $token, string $secret, int $now): ?array` — null when malformed, signed with another secret, or `exp <= $now`
  - `chat_sso_origin_allowed(string $origin, array $allowedOrigins): bool` — exact string match after `rtrim($origin, '/')`
  - `chat_sso_user_allowed(array $user, int $unverifiedGroupId): bool`
  - `chat_sso_return_url(string $candidate, array $allowedOrigins): string` — returns `rtrim($origin, '/').'/'` for an allowed candidate, otherwise the first allowed origin with `/`

- [ ] **Step 1: Write the failing test**

`tests/chat_sso_test.php`, same harness as `tests/subdomain_alias_test.php` (`assert_same`, counters, `exit($failures ? 1 : 0)`):

```php
require_once dirname(__DIR__) . '/src/helpers/chat_sso.inc.php';

$secret = '0123456789abcdef0123456789abcdef';
$claims = [
    'iss' => 'https://events.retroscene.org',
    'aud' => 'stream',
    'sub' => 42,
    'realname' => 'Test User',
    'iat' => 1000,
    'exp' => 1300,
    'jti' => 'abc',
];

$token = chat_sso_sign($claims, $secret);
assert_same('verify returns claims', $claims, chat_sso_verify($token, $secret, 1001));
assert_same('verify rejects expired token', null, chat_sso_verify($token, $secret, 1300));
assert_same('verify rejects wrong secret', null, chat_sso_verify($token, 'x' . $secret, 1001));
[$h, $p, $s] = explode('.', $token);
assert_same('verify rejects tampered payload', null, chat_sso_verify($h . '.' . chat_sso_base64url('{"sub":43}') . '.' . $s, $secret, 1001));
assert_same('verify rejects two-part token', null, chat_sso_verify($h . '.' . $p, $secret, 1001));

assert_same('allowed origin matches', true, chat_sso_origin_allowed('https://stream.retroscene.org', ['https://stream.retroscene.org']));
assert_same('allowed origin ignores trailing slash', true, chat_sso_origin_allowed('https://stream.retroscene.org/', ['https://stream.retroscene.org']));
assert_same('foreign origin rejected', false, chat_sso_origin_allowed('https://evil.example', ['https://stream.retroscene.org']));
assert_same('prefix origin rejected', false, chat_sso_origin_allowed('https://stream.retroscene.org.evil.example', ['https://stream.retroscene.org']));

$ok = ['is_guest' => 0, 'is_blocked' => 0, 'is_group' => 0, 'group_id' => 3];
assert_same('regular user allowed', true, chat_sso_user_allowed($ok, 4));
assert_same('guest rejected', false, chat_sso_user_allowed(['is_guest' => 1] + $ok, 4));
assert_same('blocked rejected', false, chat_sso_user_allowed(['is_blocked' => 1] + $ok, 4));
assert_same('group account rejected', false, chat_sso_user_allowed(['is_group' => 1] + $ok, 4));
assert_same('unverified group rejected', false, chat_sso_user_allowed(['group_id' => 4] + $ok, 4));

$origins = ['https://stream.retroscene.org'];
assert_same('return url accepts allowed origin', 'https://stream.retroscene.org/', chat_sso_return_url('https://stream.retroscene.org/', $origins));
assert_same('return url keeps port from allowlist', 'http://localhost:8080/', chat_sso_return_url('http://localhost:8080/', ['http://localhost:8080']));
assert_same('return url rejects foreign host', 'https://stream.retroscene.org/', chat_sso_return_url('https://evil.example/phish', $origins));
assert_same('return url rejects userinfo trick', 'https://stream.retroscene.org/', chat_sso_return_url('https://stream.retroscene.org@evil.example/', $origins));
assert_same('return url rejects garbage', 'https://stream.retroscene.org/', chat_sso_return_url('not a url', $origins));
assert_same('return url rejects missing value', 'https://stream.retroscene.org/', chat_sso_return_url('', $origins));
```

- [ ] **Step 2: Run test to verify it fails**

Run: `cd /home/marinov/web/events.retroscene.org && php tests/chat_sso_test.php`
Expected: fatal error / undefined function `chat_sso_sign` (non-zero exit).

- [ ] **Step 3: Implement the helper**

Create `src/helpers/chat_sso.inc.php` with the six functions. Signing: JSON-encode header `{"alg":"HS256","typ":"JWT"}` and claims with `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE`, base64url (strip `=`), sign `hash_hmac('sha256', "$h.$p", $secret, true)`. Verify splits into exactly three parts, recomputes with `hash_equals`, decodes the payload, and returns null unless the payload is an array with numeric `exp > $now`. `chat_sso_user_allowed` casts to `!empty()` for the three flags and `(int) $user['group_id'] !== $unverifiedGroupId`. `chat_sso_return_url` uses `parse_url`, requires non-empty `scheme` and `host`, rebuilds `scheme://host[:port]`, and returns the default on any mismatch.

- [ ] **Step 4: Run tests**

Run: `cd /home/marinov/web/events.retroscene.org && php tests/chat_sso_test.php`
Expected: every line `ok - ...`, exit code 0.

- [ ] **Step 5: Commit (events repo)**

Message: `Add SSO chat helper`

---

## Task 2: events — identity endpoint with CORS allowlist

**Files:**
- Modify: `/home/marinov/web/events.retroscene.org/src/controlers/api.php` (top CORS block and the switch)
- Modify: `/home/marinov/web/events.retroscene.org/src/configs/config.php`
- Modify: `/home/marinov/web/events.retroscene.org/config.local.php.example`
- Modify (untracked, not committed): `/home/marinov/web/events.retroscene.org/config.local.php`

**Interfaces:**
- Consumes: `chat_sso_*` from Task 1.
- Produces: `GET /api/sso/identity` →
  - 200 `{"token":"<jwt>","expires":300,"user":{"id":42,"realname":"Test User"}}`
  - 401 `{"errors":{"general":"Not logged in"}}` for guests or disallowed accounts
  - 403 without CORS headers when `Origin` is absent or not allowlisted
  - 204 for `OPTIONS` when allowed

- [ ] **Step 1: Add configuration**

In `src/configs/config.php` add:

```php
'sso' => array(
    'chat_secret' => '',
    'chat_origins' => array('https://stream.retroscene.org'),
    'jwt_ttl' => 300,
),
```

In `config.local.php.example` document the local override (the merge is shallow, so repeat every `sso` key):

```php
'sso' => array(
    'chat_secret' => 'dev-secret-change-me',
    'chat_origins' => array('https://stream.retroscene.org', 'http://localhost:8080'),
    'jwt_ttl' => 300,
),
```

Add the same `sso` block with a random 32-byte hex `chat_secret` to the untracked `config.local.php`; do not commit it.

- [ ] **Step 2: Write the endpoint**

In `src/controlers/api.php`:
1. Compute `$path` before the existing permissive CORS block.
2. Emit the existing `Access-Control-Allow-Origin: <HTTP_ORIGIN>` / `Allow-Credentials` only when `$path !== '/api/sso/identity'`.
3. Add `require_once SRC_ROOT.'/helpers/chat_sso.inc.php';`.
4. Add a `case '/api/sso/identity':` branch before the existing cases:
   - `$origin = $_SERVER['HTTP_ORIGIN'] ?? ''; $allowed = NFW::i()->cfg['sso']['chat_origins']; $secret = NFW::i()->cfg['sso']['chat_secret']; $ttl = (int) NFW::i()->cfg['sso']['jwt_ttl'];`
   - If `$secret === ''` → `NFWX::i()->jsonError(503, 'SSO is not configured');`
   - If `!chat_sso_origin_allowed($origin, $allowed)` → `NFWX::i()->jsonError(403, 'Origin not allowed');` (no CORS headers are emitted for this path).
   - Emit `Access-Control-Allow-Origin: $origin`, `Access-Control-Allow-Credentials: true`, `Access-Control-Allow-Methods: GET, OPTIONS`, `Access-Control-Allow-Headers: Accept, Content-Type`, `Vary: Origin`, `Cache-Control: no-store`.
   - `OPTIONS` → `http_response_code(204); exit;`
   - Only `GET`; otherwise `NFWX::i()->jsonError(405, 'Method not allowed');`
   - `$user = NFW::i()->user;` If `!chat_sso_user_allowed($user, (int) NFW::i()->cfg['users_group_id_unverified'])` → 401 via `NFWX::i()->jsonError(401, 'Not logged in')`.
   - Build claims: `iss` = `rtrim(NFW::i()->absolute_path, '/')`, `aud` = `'stream'`, `sub` = `(int) $user['id']`, `realname` = `$user['realname'] !== '' ? $user['realname'] : $user['username']`, `iat` = `time()`, `exp` = `time() + $ttl`, `jti` = `bin2hex(random_bytes(8))`.
   - Reply `NFWX::i()->jsonSuccess(['token' => chat_sso_sign($claims, $secret), 'expires' => $ttl, 'user' => ['id' => $claims['sub'], 'realname' => $claims['realname']]])`.

- [ ] **Step 3: Verify syntax and helper tests**

Run: `cd /home/marinov/web/events.retroscene.org && php -l src/controlers/api.php && php tests/chat_sso_test.php`
Expected: `No syntax errors detected` and all `ok - ...`.

- [ ] **Step 4: Manual endpoint check (Docker stack up, logged in as admin/admin)**

```bash
curl -s -i -H 'Origin: https://stream.retroscene.org' \
  -b '<cookie jar from login>' http://localhost/api/sso/identity
curl -s -i -H 'Origin: https://evil.example' http://localhost/api/sso/identity
```
Expected: first returns 200 with a `token`, `Access-Control-Allow-Origin: https://stream.retroscene.org`, `Access-Control-Allow-Credentials: true`; second returns 403 with no `Access-Control-Allow-Origin`. A guest cookie returns 401.

- [ ] **Step 5: Commit (events repo)**

Message: `Expose SSO identity API for stream chat`

---

## Task 3: events — `/sso` login page

**Files:**
- Create: `/home/marinov/web/events.retroscene.org/src/controlers/sso.php`
- Create: `/home/marinov/web/events.retroscene.org/src/templates/sso_page.tpl`
- Modify: `/home/marinov/web/events.retroscene.org/src/controlers/sceneid.php`

**Interfaces:**
- Consumes: `chat_sso_return_url()` and `sso.chat_origins`.
- Produces: `GET /sso?return_to=<url>`:
  - authenticated user → `302 Location: <validated origin>/`
  - guest → HTTP 200 page with username/password form and SceneID link

- [ ] **Step 1: Implement the controller**

`src/controlers/sso.php`:

```php
require_once SRC_ROOT . '/helpers/chat_sso.inc.php';

$returnUrl = chat_sso_return_url($_GET['return_to'] ?? '', NFW::i()->cfg['sso']['chat_origins']);

if (!NFW::i()->user['is_guest'] && chat_sso_user_allowed(NFW::i()->user, (int) NFW::i()->cfg['users_group_id_unverified'])) {
    header('Location: ' . $returnUrl, true, 302);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'sceneid') {
    @session_start();
    $_SESSION['sso_return_url'] = $returnUrl;
    header('Location: ' . NFW::i()->base_path . 'sceneid?action=performAuth', true, 302);
    exit;
}

$content = NFW::i()->fetch(SRC_ROOT . '/templates/sso_page.tpl', [
    'returnUrl' => $returnUrl,
    'isBlocked' => !NFW::i()->user['is_guest'],
]);
NFW::i()->assign('page', ['path' => 'sso', 'title' => 'Log in to chat', 'content' => $content]);
NFW::i()->display('main.tpl');
```

- [ ] **Step 2: Implement the template**

`src/templates/sso_page.tpl`: a short paragraph “Log in to join the stream chat”, a username/password form with its own ids, an inline `<script>` that POSTs JSON to the current URL with `?action=login` (same body/headers as `loginFormSubmit` in `_main_bottom_script.tpl`), shows errors in a feedback div, and on success sets `window.location = <?php echo json_encode($returnUrl); ?>`. Add a SceneID link to `/sso?action=sceneid`, encoded with `htmlspecialchars`. If `$isBlocked` is true (logged in but not allowed), show “This account cannot use chat” instead of the form.

- [ ] **Step 3: Return to the chat after SceneID login**

In `src/controlers/sceneid.php`, after the successful existing-user login block (before `header("Location: /")`), read `$_SESSION['sso_return_url']`, clear it, and use it instead of `/`; validate it again with `chat_sso_return_url()` and the configured origins. Also apply this to the new-user registration success redirect further down.

- [ ] **Step 4: Verify**

```bash
cd /home/marinov/web/events.retroscene.org && php -l src/controlers/sso.php && php -l src/controlers/sceneid.php
curl -s -o /dev/null -w '%{http_code}\n' 'http://localhost/sso?return_to=https://stream.retroscene.org/'
curl -s -o /dev/null -w '%{redirect_url}\n' 'http://localhost/sso?return_to=https://evil.example/'
```
Expected: 200 for the first; the second must not redirect to `evil.example`. Logged-in browser request returns a 302 to `https://stream.retroscene.org/`.

- [ ] **Step 5: Commit (events repo)**

Message: `Add SSO login page for stream chat`

---

## Task 4: stream — config, chat cookie and JWT verification

**Files:**
- Create: `/home/marinov/web/stream.retroscene.org/public_html/includes/chat_token.php`
- Create: `/home/marinov/web/stream.retroscene.org/tests/chat_token_test.php`
- Modify: `/home/marinov/web/stream.retroscene.org/public_html/const.php`
- Modify: `/home/marinov/web/stream.retroscene.org/site-config.example.php`

**Interfaces:**
- Produces:
  - `chatJwtBase64Url(string $data): string`
  - `chatJwtSign(array $claims, string $secret): string` (tests/curl fixtures)
  - `chatJwtVerify(string $token, string $secret, string $issuer, string $audience, int $now): ?array`
  - `chatCookieEncode(array $claims, string $secret): string`
  - `chatCookieDecode(string $value, string $secret, int $now): ?array`
  - `$const['chatEnabled']` (bool) and `$const['chatEventsUrl']` (string); the SSO secret is read from `site-config.php` only by `/chat.php` and is never part of `$const`

- [ ] **Step 1: Write the failing token tests**

`tests/chat_token_test.php`: same TAP harness. Cover: JWT round-trip accepted; wrong issuer, wrong audience, wrong secret, expired token and tampered payload each return `null`; cookie round-trip `['uid' => 7, 'name' => 'Test User', 'exp' => 2000]` at now 1000 returns the same array; expired cookie returns null; wrong-secret cookie returns null; malformed cookie (no dot, bad base64) returns null.

- [ ] **Step 2: Run to confirm failure**

Run: `cd /home/marinov/web/stream.retroscene.org && php tests/chat_token_test.php`
Expected: undefined function.

- [ ] **Step 3: Implement token helpers**

`public_html/includes/chat_token.php` with the functions above. JWT verify checks signature with `hash_equals`, requires `iss === $issuer`, `aud === $audience`, and numeric `exp > $now`; returns the claims array. Cookie value is `base64url(json) . '.' . base64url(hmac)`, HMAC over the first part with the same secret; decode enforces `exp > $now`, numeric `uid`, string `name`.

- [ ] **Step 4: Wire configuration**

- `public_html/const.php`: inside the existing `$siteConfig` loop also copy `chatEventsUrl` (string) and `chatEnabled` (bool), then set `$const['chatEnabled'] = !empty($const['chatEnabled']) && !empty($siteConfig['chatSsoSecret']);`. Defaults: `'chatEventsUrl' => 'https://events.retroscene.org'`, `'chatEnabled' => false`. Do not copy the secret into `$const`.
- `site-config.example.php`: add `'chatEnabled' => false,` and `'chatSsoSecret' => '',`.

- [ ] **Step 5: Run tests and lint**

Run: `php tests/chat_token_test.php && php -l public_html/const.php && php -l public_html/includes/chat_token.php`
Expected: all `ok`, no syntax errors.

- [ ] **Step 6: Commit (stream repo)**

Message: `Add chat token helpers and config`

---

## Task 5: stream — JSONL store with retention, tombstones and rate limit

**Files:**
- Create: `/home/marinov/web/stream.retroscene.org/public_html/includes/chat_store.php`
- Create: `/home/marinov/web/stream.retroscene.org/tests/chat_store_test.php`

**Interfaces:**
- Produces:
  - Constants `CHAT_RETENTION_SECONDS = 86400`, `CHAT_MAX_MESSAGES = 5000`, `CHAT_MAX_LENGTH = 1000`, `CHAT_RATE_INTERVAL = 2`, `CHAT_RATE_WINDOW = 30`, `CHAT_RATE_MAX = 10`
  - `chatStoreDir(): string` → `dirname(dirname(__DIR__)).'/var/chat'` (the helper file lives in `public_html/includes`, so this is `<repo>/var/chat`)
  - `chatStoreRead(string $dir, int $now): array` → `['epoch' => string, 'messages' => [...]]`, records `['id'=>int,'uid'=>int,'name'=>string,'text'=>string,'posted'=>int,'deleted'=>bool]`, filtered by retention, ordered by id
  - `chatStoreAppend(string $dir, array $record, int $now): array` → assigned record with `id`
  - `chatStoreDelete(string $dir, int $id): bool`
  - `chatStoreClear(string $dir): bool`
  - `chatStoreRateAllowed(string $dir, int $uid, int $now): bool` (records the accepted attempt)

- [ ] **Step 1: Write the failing store tests**

`tests/chat_store_test.php` with a temp dir per run (`sys_get_temp_dir().'/chat-store-'.bin2hex(random_bytes(4))`), cleaned at the end. Cover:
- append two messages at now 1000 → ids 1 and 2; read returns both in order.
- append at now 1000 a message with `posted = 1000 - 86401`, then append a fresh one → old one is absent from the file (retention).
- append 5002 messages with a small helper loop → read returns the last 5000.
- delete id 1 → read returns it with `deleted === true` and `text === ''`.
- clear → read returns `messages === []` and a different `epoch` than before.
- rate: at now 1000 first call true, second call at 1001 false, at 1002 true, then 9 more at 1002..1010 true and the next at 1010 false; at 1100 (outside the 30 s window) true again.
- two sequential writers (append, append) never lose a record.
- malformed trailing line in `messages.jsonl` is ignored rather than fatal.

- [ ] **Step 2: Run to confirm failure**

Run: `php tests/chat_store_test.php`
Expected: undefined function / missing file.

- [ ] **Step 3: Implement the store**

Rules: create the directory with `mkdir($dir, 0775, true)`; open `$dir.'/chat.lock'` with `fopen('c')` and `flock(LOCK_EX)` around every mutation; `messages.jsonl` is read whole, invalid lines skipped, filtered by `posted >= $now - CHAT_RETENTION_SECONDS`, then sliced to the last `CHAT_MAX_MESSAGES`; writes go to `tempnam($dir, 'tmp')`, `file_put_contents`, `rename` to the final name. `state.json` holds `{"next_id":N,"epoch":"<32 hex>"}` (create with `next_id = 1` and a random epoch); append increments `next_id` before writing messages. Clear writes an empty `messages.jsonl`, keeps `next_id`, and generates a new epoch. Rate state is `rate.json`, a map `uid => [timestamps]`, pruned to the last `CHAT_RATE_WINDOW` seconds; allow when no timestamp is newer than `now - CHAT_RATE_INTERVAL` and fewer than `CHAT_RATE_MAX` timestamps remain in the window; on allow, append `now`.

- [ ] **Step 4: Run tests and lint**

Run: `php tests/chat_store_test.php && php -l public_html/includes/chat_store.php`
Expected: all `ok`, exit 0.

- [ ] **Step 5: Commit (stream repo)**

Message: `Add JSONL chat store`

---

## Task 6: stream — `/chat.php` API

**Files:**
- Create: `/home/marinov/web/stream.retroscene.org/public_html/chat.php`

**Interfaces:**
- Consumes: `chatToken*`, `chatStore*`, `$const`.
- Produces (all JSON, `Cache-Control: no-store`):
  - `GET /chat.php?action=history&after_id=N` → `{"enabled":true,"epoch":"...","messages":[...],"deleted":[ids]}`; `messages` only with `id > after_id`; deleted tombstones are also present in `messages`.
  - `POST /chat.php?action=auth` body `{"token":"..."}` → sets cookie `stream_chat` (24 h, HttpOnly, SameSite=Lax, Secure on HTTPS) and returns `{"user":{"id":N,"name":"..."}}`
  - `POST /chat.php?action=post` body `{"text":"..."}` → `{"message":{...}}`; 401 without a valid cookie, 400 on validation error, 429 on rate limit, 403 on bad origin/header
  - 503 for every action when the chat is disabled or the secret is empty

- [ ] **Step 1: Implement the endpoint**

`public_html/chat.php`:
1. `$const = include __DIR__.'/const.php';` require the two includes; load `$siteConfig = @include __DIR__.'/../site-config.php';` and read `$ssoSecret = is_array($siteConfig) && isset($siteConfig['chatSsoSecret']) ? (string) $siteConfig['chatSsoSecret'] : '';`.
2. Send `Content-Type: application/json; charset=utf-8` and `Cache-Control: no-store`; on disabled (`!$const['chatEnabled']` or `$ssoSecret === ''`) respond 503 `{"error":"Chat is disabled"}` and exit.
3. Helper `chatRespond(int $status, array $payload)` and `chatRequireSameOrigin()` (compares `HTTP_ORIGIN` with the current scheme+host, requires the `X-Requested-With` header).
4. `history`: `$afterId = max(0, (int)($_GET['after_id'] ?? 0)); $now = time(); $data = chatStoreRead(chatStoreDir(), $now);` filter `id > $afterId`; collect `deleted` ids from all tombstoned records; return payload.
5. `auth`: POST + same-origin; decode JSON; `chatJwtVerify($token, $const['chatSsoSecret'], rtrim($const['chatEventsUrl'], '/'), 'stream', time())`; 400 on failure; set cookie with `chatCookieEncode(['uid'=>(int)$claims['sub'],'name'=>(string)$claims['realname'],'exp'=>time()+86400], $const['chatSsoSecret'])`; return user.
6. `post`: POST + same-origin; decode cookie with `chatCookieDecode($_COOKIE['stream_chat'] ?? '', ...)`; 401 when null; trim text, strip `\x00-\x08\x0B\x0C\x0E-\x1F\x7F` (keep `\n` and `\t`? keep `\n`, drop `\t` by replacing with a space); validate length 1..1000 using `mb_strlen` when available, otherwise `preg_match_all('//u')`; check `chatStoreRateAllowed`; append record `['uid'=>..., 'name'=>..., 'text'=>..., 'posted'=>time(), 'deleted'=>false]`; return it.
7. Unknown action → 400.

- [ ] **Step 2: Lint and run store/token tests**

Run: `php -l public_html/chat.php && php tests/chat_token_test.php && php tests/chat_store_test.php`
Expected: no syntax errors, all tests pass.

- [ ] **Step 3: Manual API checks in Docker**

```bash
curl -s 'http://localhost:8080/chat.php?action=history&after_id=0'
curl -s -o /dev/null -w '%{http_code}\n' -X POST -H 'Origin: https://evil.example' 'http://localhost:8080/chat.php?action=post'
```
Expected: history `{"enabled":true,...}`; the foreign-origin POST is 403. Generate a test JWT with `php -r 'require "public_html/includes/chat_token.php"; echo chatJwtSign([...], "<secret>");'`, exchange it with `action=auth` and a cookie jar, then post with `-H 'Origin: http://localhost:8080' -H 'X-Requested-With: XMLHttpRequest' -H 'Content-Type: application/json'`; expect 200, and an 11th rapid post 429.

- [ ] **Step 4: Commit (stream repo)**

Message: `Add chat API endpoint`

---

## Task 7: stream — live page chat UI

**Files:**
- Modify: `/home/marinov/web/stream.retroscene.org/public_html/index.php`
- Modify: `/home/marinov/web/stream.retroscene.org/public_html/includes/header.php`
- Modify: `/home/marinov/web/stream.retroscene.org/public_html/cover.css`
- Create: `/home/marinov/web/stream.retroscene.org/public_html/chat.js`

**Interfaces:**
- Consumes: `/chat.php`, `$const['chatEnabled']`, `$const['chatEventsUrl']`.
- Produces: DOM ids `chat-panel`, `chat-messages`, `chat-new`, `chat-status`, `chat-form`, `chat-text`, `chat-login`, `chat-login-link`; globals `chatEventsUrl`, `chatEventsBase`.

- [ ] **Step 1: Markup and layout**

- `header.php`: `<body class="text-center page-<?php echo htmlspecialchars($activePage, ENT_QUOTES, 'UTF-8'); ?>">`.
- `index.php`: wrap the player and panel in `<div class="row g-3 live-layout">`; player column `col-lg-8 col-12`, panel column `col-lg-4 col-12`; render the panel only when `$const['chatEnabled']`. Panel: header “Chat”, `<div id="chat-messages" class="chat-messages" aria-live="polite">`, hidden `<button id="chat-new">`, `<div id="chat-status">`, form with `<textarea id="chat-text" maxlength="1000" rows="1" placeholder="Message…">` + Send button, and a hidden login block with `<a id="chat-login-link">Log in via events</a> to chat. Include `<script src="/chat.js"></script>` before the footer include.
- `cover.css`: `.page-live .cover-container { max-width: 72em; }`; `.live-layout { align-items: stretch; }`; `.chat-panel { display:flex; flex-direction:column; height:100%; min-height:420px; border:1px solid rgba(255,255,255,.15); border-radius:.5rem; overflow:hidden; }`; `.chat-messages { flex:1; overflow-y:auto; text-align:left; padding:.75rem; }`; message/tombstone/new-pill/composer styles; media query below 992 px sets `.chat-panel { height:360px; min-height:0; }`.

- [ ] **Step 2: Implement `chat.js`**

`public_html/chat.js` as an IIFE:
- `chatEventsUrl` from `window.chatEventsUrl` set inline by `index.php` (`json_encode($const['chatEventsUrl'])`) next to the script include.
- `chatDom()` collects elements; `parseLinks(text)` builds a `DocumentFragment` splitting on `/(https?:\/\/[^\s]+)/i`, appending text nodes for the rest and `<a target="_blank" rel="noopener noreferrer">` for matches.
- `renderMessage(record)` creates `.chat-message` with name, `HH:MM` time from `posted * 1000` in the browser locale, and a text body; tombstones render “Message deleted by moderator” with a muted class.
- `applyHistory(payload)`: if `payload.epoch !== state.epoch` and state.epoch is not null → clear list, reset `afterId`, refetch with `after_id=0`; otherwise append only messages with new ids, mark ids in `payload.deleted` as tombstones, update `afterId` to the max id.
- Smart autoscroll: remember `nearBottom` before applying; scroll to bottom only if near it; otherwise show `#chat-new` with “N new messages ↓” and scroll on click.
- `silentAuth()`: `fetch(chatEventsUrl + '/api/sso/identity', {credentials:'include', headers:{Accept:'application/json'}})`; on 200 POST the token to `/chat.php?action=auth` with `credentials:'same-origin'`, then reveal the composer; on 401/network failure reveal the login block and set its href to `${chatEventsUrl}/sso?return_to=${encodeURIComponent(location.href)}`.
- `loadHistory()`, `poll()` with `setInterval` 3000 (10000 when `document.hidden`), and `submit()`: prevent default, trim, POST JSON with `Origin` implicitly, `X-Requested-With: XMLHttpRequest`, handle 401 (re-run silent auth once), 429 (“Slow down”), 503 (“Chat is unavailable”); clear textarea and reset height on success.
- Character counter updates `n/1000`; textarea autosizes up to 4 rows; Enter sends, Shift+Enter newlines.

- [ ] **Step 3: Verify manually**

Start both stacks (`events` on :80, `stream` with `STREAM_PORT=8080 docker compose up -d`). In a browser:
1. Guest at `http://localhost:8080/`: panel is right of the player on desktop, under it below 992 px; history renders; input shows the login CTA.
2. Click “Log in via events”, log in on `/sso`, return: composer appears; post a message; second tab sees it within 3 s.
3. Scroll up, post from the other tab: pill appears and does not steal the scroll; click the pill scrolls down.
4. Message with `<b>x</b>` and a URL renders literally and the URL is a safe link.
5. Enter sends, Shift+Enter adds a line.

- [ ] **Step 4: Commit (stream repo)**

Message: `Add chat panel to live page`

---

## Task 8: stream — admin moderation

**Files:**
- Modify: `/home/marinov/web/stream.retroscene.org/public_html/admin.php`

**Interfaces:**
- Consumes: `chatStore*`, `$config['chatEnabled']`, `$config['chatSsoSecret']`.
- Produces: POST actions `chat_toggle`, `chat_delete` (`id`), `chat_clear`; chat section in `/admin`.

- [ ] **Step 1: Add POST handlers**

After `adminLoadConfig()` and the existing handlers, add a `require __DIR__.'/includes/chat_store.php';` and:
- `chat_toggle`: `$updated = $config; $updated['chatEnabled'] = empty($config['chatEnabled']);` save, flash “Chat enabled/disabled”.
- `chat_delete`: `intval($_POST['id'])`, `chatStoreDelete(chatStoreDir(), $id)`, flash result.
- `chat_clear`: `chatStoreClear(chatStoreDir())`, flash.
All three require the existing auth + CSRF checks (they already run before `$action` dispatch).

- [ ] **Step 2: Render the section**

Below Recordings, add a `Chat` section: a toggle form (`chat_toggle`) showing the current state; a warning when `empty($config['chatSsoSecret'])` (“Set chatSsoSecret in site-config.php”); a table of the last 200 messages (`chatStoreRead`) with time, author, text (escaped, tombstones marked), and a delete button per row; a “Clear chat” form with `onsubmit="return confirm('Delete all chat messages?')"`.

- [ ] **Step 3: Verify manually**

With an authenticated admin session at `http://localhost:8080/admin`: toggle chat off → live page has no panel, `/chat.php?action=history` returns 503; toggle on; delete a message → live clients show the tombstone on the next poll; clear → clients reset the feed via epoch and show an empty list.

- [ ] **Step 4: Commit (stream repo)**

Message: `Add chat moderation to admin`

---

## Task 9: stream — local port, docs and deployment notes

**Files:**
- Modify: `/home/marinov/web/stream.retroscene.org/docker-compose.yml`
- Modify: `/home/marinov/web/stream.retroscene.org/AGENTS.md`
- Modify: `/home/marinov/web/stream.retroscene.org/PRODUCTION.md`
- Modify: `/home/marinov/web/events.retroscene.org/AGENTS.md` (SSO section + endpoint and secret config)

**Interfaces:**
- Produces: documented local workflow and production rollout steps; `${STREAM_PORT:-80}:80` mapping.

- [ ] **Step 1: Make the stream port configurable**

In `docker-compose.yml` change the nginx mapping to `'${STREAM_PORT:-80}:80'`. Add `STREAM_PORT=80` to the tracked `.env.example` and document that local chat testing uses `STREAM_PORT=8080`.

- [ ] **Step 2: Update documentation**

- stream `AGENTS.md`: chat architecture (SSO, JSONL store, `/chat.php`, admin controls), local commands `STREAM_PORT=8080 docker compose up -d` with events on :80, config keys `chatEnabled`/`chatSsoSecret`/`chatEventsUrl`, and the route list.
- stream `PRODUCTION.md`: no nginx changes needed; set `chatSsoSecret` in `site-config.php`, toggle chat in `/admin`, restart `php8.5-fpm`, verify with `curl -i -H 'Origin: https://stream.retroscene.org' https://events.retroscene.org/api/sso/identity` while logged in and with the browser flow.
- events `AGENTS.md`: `/sso` route, `/api/sso/identity` contract, `sso.chat_secret`/`sso.chat_origins` in `config.local.php`, and that `chat_secret` must match stream’s `chatSsoSecret`.

- [ ] **Step 3: Final verification sweep**

```bash
cd /home/marinov/web/events.retroscene.org
php -l src/helpers/chat_sso.inc.php && php -l src/controlers/api.php && php -l src/controlers/sso.php && php -l src/controlers/sceneid.php
php tests/chat_sso_test.php

cd /home/marinov/web/stream.retroscene.org
find public_html -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/chat_token_test.php && php tests/chat_store_test.php
docker compose config --quiet
curl -s -o /dev/null -w '%{http_code}\n' http://localhost:8080/
curl -s -o /dev/null -w '%{http_code}\n' http://localhost:8080/recordings
curl -s 'http://localhost:8080/chat.php?action=history&after_id=0'
```
Expected: no syntax errors, tests pass, compose validates, pages 200, history JSON with `enabled`.

- [ ] **Step 4: Commit (stream repo + events repo)**

Messages: `Document stream chat` (stream, includes the compose port) and `Document stream chat SSO` (events).

---

## Self-review notes

- Every confirmed decision maps to a task: SSO (1–3), config/token (4), storage (5), API (6), UI (7), moderation (8), dev/deploy docs (9).
- Deletion propagation, clear-all reset (`epoch`), and incremental polling are covered by the store/API/JS interfaces above.
- `realname` is snapshotted into each message because stream has no DB access.
- The only places a secret appears are the untracked `site-config.php` and `config.local.php`; pages never print it.
