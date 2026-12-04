# Live Voting Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Show events.retroscene.org live voting on stream.retroscene.org: an authenticated vote popup over the live player, a public offcanvas with every open position (including service announcements), and a stream-side kill switch available to the owner and the operator.

**Architecture:** events keeps owning live-voting state (APCu), works and votes. It gains one server-to-server JSON endpoint authenticated by an HMAC over the raw body using the existing `sso.chat_secret`; the stream server signs `uid` and forwards real client IP/UA. The stream exposes its own `/api/voting`: a 2-second public-state file cache (no per-user votes), a separate `myVotes` call, and same-origin+XHR vote writes. A new `voting.js` renders both the popup and the offcanvas from that one state; `votingEnabled` in `site-config.php` can disable everything.

**Tech Stack:** events: PHP 7.4 + MySQL/NFW, procedural controllers, helper functions, plain-PHP TAP tests. stream: plain PHP 8.5, JSONL/file state above the docroot, committed Bootstrap 5.3.9 + video.js, vanilla JS, plain-PHP and bash tests.

**Spec:** this plan, section “Confirmed spec” below (the grilling decisions are part of the plan because no separate spec doc exists).

## Confirmed spec

- Stream-side voting consumes events live voting; events is the only owner of state and votes. No iframe, no duplication of voting logic.
- events adds `POST /api/stream/live-voting` (server-to-server, no CORS). Body: `{action: "state"|"myVotes"|"vote", alias, ts, uid?, workID?, vote?, client_ip?, user_agent?}`. Header `X-Stream-Signature: hex(HMAC-SHA256(chat_secret, "stream-live-voting\n" + rawBody))`; timestamp ±300 s; `hash_equals`.
- events resolves `alias` to the event, `uid` to the user, and applies the SSO eligibility rules: not guest, not blocked, not group, not `users_group_id_unverified`.
- `state` returns the public part only: `open`, `category`, `coming`, `end`, works `{id,title,author,competitionTitle,position,screenshot,options}`. It never returns `voted`.
- `myVotes` returns `{workID: vote}` for the user. `vote` records an integer value that must be in the event's `voting_options`; `0` removes the vote. Real viewer IP/UA are stored in `votes`.
- The existing events page `/live_voting/<event>` and `/internal_api` keep working unchanged.
- Stream config: `votingEventAlias` (plain text, 1–32 chars, `[a-z0-9_-]`, empty disables; edited in Branding by the owner) and `votingEnabled` (default `true`; toggled in a new Voting admin tab by owner or operator).
- Effective enable = `votingEnabled && votingEventAlias != '' && chatEnabled && chatSsoSecret != ''`. Disabled answers `503`/`enabled:false`, hides all UI and makes no events calls.
- Stream API: `GET /api/voting` (cached public state + `user`), `GET /api/voting?action=mine` (`myVotes`, 401 without cookie), `POST /api/voting?action=vote` (same-origin + `X-Requested-With: XMLHttpRequest`).
- Public state cache: `var/voting/state.json`, TTL 2 s, immutable write via `flock` + `tmp`/`rename`; last good state survives up to 30 s (`stale`), then the UI hides. `voted` is never cached or shared.
- Client polls every 5 s (paused while `document.hidden`), immediately on visibility; votes are disabled during a request; errors restore the previous selection.
- Menu item **Voting** with the `bi-check2-square` icon (mobile icon-only), visible only while live voting is open; available while watching live, a recording or the offline panel.
- Popup only over a live HLS view: not on a recording, not offline, not with the game open, not in native fullscreen, not while any offcanvas is open.
- Popup work card: title, author, scale from `voting_options`, “more” counter/link; no category, position or thumbnail. Clicking the active value removes the vote (`0`). Close hides it until the current work changes.
- Service announcement card: title + description, no buttons; priority over the work card; auto-hides after 5 s, paused while hovered/focused or the tab is hidden; then the work card returns. A new or changed announcement shows again.
- Mobile (`max-width: 575.98px`): a collapsed pill (title ellipsis, current vote, chevron) that expands into a 2×5 button card; after a successful vote it collapses again after ~1 s; it is collapsed when the work changes.
- Guests see the work/announcement information with a “Log in via events to vote” link to `${chatEventsUrl}/sso?return_to=<current URL>` instead of vote buttons. Offcanvas is public and read-only for them.
- Offcanvas: right side, ~440 px desktop / 100% mobile, title **Live voting**, current category, `COMING UP`, works by `position`, `COMPO END`; opening Voting closes Recordings and vice versa.
- Admin Voting tab is available to the owner and the operator: `Live voting enabled` toggle, read-only alias, explanation, no network calls. The operator can change only this key; the alias stays owner-editable in Branding.
- Owner and operator share the same voting toggle; `voting_toggle` is not owner-only. Existing owner-only actions remain forbidden for the operator.
- No restream work in this task. The operator role from `9fa9043` is otherwise unchanged.

## Global Constraints

- events code must stay PHP 7.4-compatible; stream code is PHP 8.5 but keeps the repo's old-style, no-framework style.
- No namespaces, no Composer autoloading for application code, no new PHP extensions, no new frontend dependencies, no nginx changes.
- events deployment branch is `develop`; stream deployment branch is `main`. Commits are English, short, no Conventional Commits.
- The HMAC secret is the existing `sso.chat_secret` / `chatSsoSecret`; it is never printed, copied into `$const`, or exposed in a response.
- The events endpoint must reject browser-style requests: any non-empty `Origin` is `403`. Only `POST` is accepted.
- Untrusted work titles, authors and announcement text are rendered with `textContent`, never `innerHTML`. Screenshot URLs are accepted only as `http(s)://`.
- The shared cache contains only public state. Per-user `voted` values are fetched by `myVotes` and kept client-side.
- Poll interval 5 s; public cache TTL 2 s; stale grace 30 s; service announcement 5 s; HMAC timestamp 300 s.
- Effective voting requires `votingEnabled` + alias + chat enabled + non-empty chat secret.
- `var/voting/` stays above the docroot and is created with `0775` on demand.
- Existing `/live_voting/<event>` and `/internal_api` behavior must not change.
- Plain-PHP tests use the existing TAP `assert_same($name, $expected, $actual)` helper pattern from `tests/chat_token_test.php`; do not add a test framework.

## Review Focus

- **Forged or replayed events request:** missing/bad signature, stale `ts`, foreign `Origin`, `uid` of a blocked/unverified user must fail closed. Tests: events helper test (E1), endpoint shell test (E4).
- **Cross-user vote leakage through the cache:** the public state must never contain `voted`; two different `stream_chat` cookies must get different `myVotes`. Tests: cache test (S2), API test (S4).
- **Text injection in the popup/offcanvas:** a work title, author or announcement containing `<img onerror=...>` must appear as text and create no element. Test: UI headless test (S7).
- **Vote state after a work disappears or a session expires:** a vote on a stopped work is rejected, a 401 switches the UI to the guest CTA, and no stale active button remains. Tests: API test (S4), UI test (S7).
- **Time edge cases:** cache fresh ≤2 s, stale ≤30 s then hidden; the service announcement disappears after 5 s; `ts` ±300 s. Tests: store test (S2), helper test (E1), UI test (S7). The hover/focus pause and hidden-tab pause are on the manual QA list.

---

## File Structure

### events.retroscene.org

| Path | Responsibility |
|---|---|
| `src/helpers/live_voting_stream.inc.php` (create) | Pure signature, body, vote-value, IP/UA and public-state helpers |
| `src/controlers/api.php` (modify) | Server-to-server `/api/stream/live-voting` dispatch; exclude it from the CORS block |
| `src/modules/live_voting.php` (modify) | Store `author` on start; public state with author fallback |
| `src/modules/vote.php` (modify) | Vote by user id/email, real IP/UA metadata, hardened `doVote()` |
| `tests/live_voting_stream_test.php` (create) | TAP tests for the pure helpers |
| `tests/live_voting_stream_api_test.sh` (create) | Signature/Origin/status smoke against `php -S` when the DB is available |

### stream.retroscene.org

| Path | Responsibility |
|---|---|
| `includes/voting_http.php` (create) | Canonical string, signature, request body, state/votes validation, effective-enable rule |
| `includes/voting_store.php` (create) | Public-state file cache with TTL/grace and atomic writes |
| `includes/pages/voting.php` (create) | `/api/voting` state/mine/vote endpoint |
| `includes/const.php` (modify) | Expose `votingEventAlias`, compute `votingEnabled`; `STREAM_CONFIG` test override |
| `includes/pages/admin.php` (modify) | Voting tab/toggle for owner+operator, alias in Branding |
| `includes/header.php` (modify) | Hidden `Voting` nav item with `bi-check2-square` |
| `includes/pages/live.php` (modify) | Popup and offcanvas markup, `window.streamVoting`, `voting.js` |
| `public_html/index.php` (modify) | `api/voting` route |
| `public_html/assets/js/voting.js` (create) | Poll, popup, pill, offcanvas, votes, myVotes |
| `public_html/assets/js/live.js` (modify) | Dispatch `stream-status` so voting reacts without waiting for the poll |
| `public_html/assets/css/cover.css` (modify) | Popup/pill/panel/scale styles |
| `site-config.example.php` (modify) | New config keys |
| `tests/voting_http_test.php` (create) | TAP tests for signing/validation/config |
| `tests/voting_store_test.php` (create) | TAP tests for TTL/grace/atomic cache |
| `tests/voting_api_test.sh` (create) | API smoke with a stub events server |
| `tests/voting_markup_test.sh` (create) | Markup/config presence and disabled mode |
| `tests/voting_ui_test.sh` (create) | Headless popup/guest/text-safety smoke |
| `tests/admin_role_test.sh` (modify) | Operator gets the Voting tab/toggle; owner-only actions still 403 |

---

## Task E1: events signature and request helpers

**Files:**
- Create: `src/helpers/live_voting_stream.inc.php`
- Test: `tests/live_voting_stream_test.php`

**Interfaces:**
- Produces:
  - `live_voting_stream_canonical(string $body): string`
  - `live_voting_stream_sign(string $body, string $secret): string`
  - `live_voting_stream_verify(string $body, string $signature, string $secret, int $now, int $ttl = 300): bool`
  - `live_voting_stream_body(array $payload): ?string`
  - `live_voting_stream_vote_value($value, array $options): ?int`
  - `live_voting_stream_client_ip($value): string`
  - `live_voting_stream_user_agent($value): string`

- [ ] **Step 1: Write the failing helper test**

```php
<?php
require __DIR__.'/../src/helpers/live_voting_stream.inc.php';

$body = '{"action":"state","alias":"dh2027winter","ts":1760000000}';
assert_same('canonical prefix', "stream-live-voting\n".$body, live_voting_stream_canonical($body));
assert_same('known signature', '9139bf626129d93429777dc23e5353bdb0b77585c71782e3b2d6fb3e8fc47c8f',
    live_voting_stream_sign($body, 'test-secret'));
assert_same('verify ok', true, live_voting_stream_verify($body,
    live_voting_stream_sign($body, 'test-secret'), 'test-secret', 1760000000));
assert_same('verify expired', false, live_voting_stream_verify($body,
    live_voting_stream_sign($body, 'test-secret'), 'test-secret', 1760000301));
assert_same('verify wrong secret', false, live_voting_stream_verify($body,
    live_voting_stream_sign($body, 'other'), 'test-secret', 1760000000));
assert_same('vote in options', 7, live_voting_stream_vote_value('7', [1, 10, '7']));
assert_same('vote clear', 0, live_voting_stream_vote_value('0', [1, 10]));
assert_same('vote outside options', null, live_voting_stream_vote_value('11', [1, 10]));
assert_same('vote non-integer', null, live_voting_stream_vote_value('7.5', [7]));
assert_same('body roundtrip', '{"action":"state","alias":"demo","ts":1}', live_voting_stream_body(['action'=>'state','alias'=>'demo','ts'=>1]));
assert_same('bad body', null, live_voting_stream_body(['bad'=>NAN]));
assert_same('malformed verify', false, live_voting_stream_verify('not-json',
    live_voting_stream_sign('not-json', 'test-secret'), 'test-secret', 1760000000));
assert_same('ip valid', '203.0.113.9', live_voting_stream_client_ip('203.0.113.9'));
assert_same('ip invalid', '', live_voting_stream_client_ip('not-an-ip'));
assert_same('ua truncated', 512, strlen(live_voting_stream_user_agent(str_repeat('a', 600))));
```

- [ ] **Step 2: Run the test and verify it fails**

Run: `php tests/live_voting_stream_test.php`
Expected: FAIL because the helper file/functions do not exist.

- [ ] **Step 3: Implement the helpers**

`live_voting_stream_canonical` returns `"stream-live-voting\n".$body`. `live_voting_stream_sign` returns lowercase hex HMAC-SHA256. `verify` rejects a non-lowercase/mismatched signature and `abs($now - $ts) > $ttl`; the timestamp comes from the decoded body, so `verify` also decodes it. `body` uses `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE` and returns `null` on failure. `vote_value` accepts an integer or a canonical integer string, converts with `intval`, and returns it only when it is `0` or present in the int-cast `$options`; floats, arrays and non-numeric strings return `null`. `client_ip` returns `filter_var(..., FILTER_VALIDATE_IP)` or `''`. `user_agent` strips `[\x00-\x1F\x7F]`, trims, and cuts to 512 bytes.

- [ ] **Step 4: Run the test and verify it passes**

Run: `php tests/live_voting_stream_test.php`
Expected: every line `ok - ...`, exit code 0.

- [ ] **Step 5: Commit**

```bash
git add src/helpers/live_voting_stream.inc.php tests/live_voting_stream_test.php
git commit -m "Add signed request helpers for stream live voting"
```

## Task E2: events public state and author

**Files:**
- Modify: `src/helpers/live_voting_stream.inc.php`
- Modify: `src/modules/live_voting.php`
- Test: `tests/live_voting_stream_test.php`

**Interfaces:**
- Produces:
  - `live_voting_stream_public_state(array $state, array $authors = array()): array`
  - `live_voting::PublicState(int $eventID, array $state): array`
- Consumes: `live_voting::GetState()`, `works` table, `events::votingOptions()`.

- [ ] **Step 1: Add failing shaping tests**

```php
$state = [
    'works' => [
        2 => ['id'=>2,'position'=>2,'title'=>'B','competition_title'=>'Demo',
              'competition_id'=>5,'screenshot'=>'https://e/2.png','voting_options'=>[1,10]],
        1 => ['id'=>1,'position'=>1,'title'=>'A','competition_title'=>'Demo',
              'competition_id'=>5,'screenshot'=>'','voting_options'=>[1,10]],
    ],
    'comingAnnounce' => ['title'=>'Coming Up','description'=>'Demo'],
];
$public = live_voting_stream_public_state($state, [2 => 'Author B']);
assert_same('open', true, $public['open']);
assert_same('category', 'Demo', $public['category']);
assert_same('first work id', 1, $public['works'][0]['id']);
assert_same('author fallback', 'Author B', $public['works'][1]['author']);
assert_same('second author empty', '', $public['works'][0]['author']);
assert_same('options', [1, 10], $public['works'][0]['options']);
assert_same('coming', 'Coming Up', $public['coming']['title']);
assert_same('empty state closed', false, live_voting_stream_public_state([])['open']);
```

- [ ] **Step 2: Run the test and verify it fails**

Run: `php tests/live_voting_stream_test.php`
Expected: FAIL with "undefined function live_voting_stream_public_state".

- [ ] **Step 3: Implement shaping and author storage**

`live_voting_stream_public_state` sorts works by numeric `position` (then `id`), maps each to the public keys, defaults `author` to `$authors[$id] ?? ''`, casts ids/position, ensures `options` is a list of scalars, and builds `open = works || coming || end`. `category` is the first work's `competition_title` or `null`.

`live_voting::PublicState($eventID, $state)` loads missing authors in one `SELECT id, author FROM works WHERE id IN (...)` query, then delegates. In `actionAdminUpdateState`, the `start` branch stores `'author' => $CWorks->record['author']`.

- [ ] **Step 4: Run the test and verify it passes**

Run: `php tests/live_voting_stream_test.php`
Expected: PASS, including the new shaping assertions.

- [ ] **Step 5: Commit**

```bash
git add src/helpers/live_voting_stream.inc.php src/modules/live_voting.php tests/live_voting_stream_test.php
git commit -m "Expose public live voting state with authors"
```

## Task E3: events vote by user with real IP/UA

**Files:**
- Modify: `src/modules/vote.php`

**Interfaces:**
- Produces:
  - `vote::addLiveVoteForUser(array $user, int $workID, int $vote, string $clientIp, string $userAgent): bool`
  - `vote::doVote(int $workID, int $eventID, votekey $votekey, int $vote, array $voteVariants, string $username, string $clientIp = '', string $userAgent = ''): bool`
- Consumes: `live_voting::IsAllowed()`, `votekey::findOrCreateVotekey()`, `events::votingOptions()`.

- [ ] **Step 1: Refactor the existing registered-user path**

`addLiveVoteByRegisteredUser` keeps its public behavior but delegates to `addLiveVoteForUser(NFW::i()->user, $workID, $vote, $_SERVER['REMOTE_ADDR'] ?? '', $_SERVER['HTTP_USER_AGENT'] ?? '')`. `addLiveVoteForUser` repeats the existing checks: guest rejection, work/event load, `live_voting::IsAllowed`, `findOrCreateVotekey($eventID, $user['email'])`, then `doVote(..., $user['username'], $clientIp, $userAgent)`.

- [ ] **Step 2: Harden `doVote()` metadata and value**

Use `live_voting_stream_client_ip($clientIp)` (require the helper) and fall back to `logs::get_remote_address()` when it is empty. Use `live_voting_stream_user_agent($userAgent)` and fall back to the request UA when empty. Escape both for SQL. Cast `$vote = intval($vote)` before `in_array` and before the `INSERT`; keep the delete-then-insert behavior.

- [ ] **Step 3: Verify syntax and the pure tests**

Run: `php -l src/modules/vote.php && php tests/live_voting_stream_test.php`
Expected: `No syntax errors detected`; all helper tests pass.

- [ ] **Step 4: Commit**

```bash
git add src/modules/vote.php
git commit -m "Allow live votes for a resolved user with client metadata"
```

## Task E4: events server-to-server endpoint

**Files:**
- Modify: `src/controlers/api.php` (top CORS condition and switch)
- Test: `tests/live_voting_stream_api_test.sh`

**Interfaces:**
- Consumes: `live_voting_stream_*`, `live_voting::PublicState`, `users`, `chat_sso_user_allowed`, `votekey`, `vote::addLiveVoteForUser`.
- Produces: `POST /api/stream/live-voting` with the response shapes in “Confirmed spec”.

- [ ] **Step 1: Write the failing smoke test**

The test starts `php -S` in the events repo only when `curl -fsS "$BASE/"` succeeds and `config.local.php` exists (otherwise prints `skip`). It reads the real `sso.chat_secret` with `php -r '$c=include "config.local.php"; echo $c["sso"]["chat_secret"] ?? "";'` and uses the `empty.sql` demo alias `the_event`:

```bash
BODY='{"action":"state","alias":"the_event","ts":'"$(date +%s)"'}'
SIG="$(SECRET="$SECRET" BODY="$BODY" php -r 'echo hash_hmac("sha256", "stream-live-voting\n".getenv("BODY"), getenv("SECRET"));')"
STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/api/stream/live-voting" -H 'Content-Type: application/json' --data "$BODY")"
test "$STATUS" = "403"; echo "ok - unsigned request is rejected"
STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/api/stream/live-voting" -H 'Origin: https://evil.example' -H "X-Stream-Signature: $SIG" --data "$BODY")"
test "$STATUS" = "403"; echo "ok - browser Origin is rejected"
STATUS="$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BASE/api/stream/live-voting" -H "X-Stream-Signature: $SIG" --data "$BODY")"
test "$STATUS" = "200"; echo "ok - signed state request is accepted"
```

- [ ] **Step 2: Run it and verify it fails**

Run: `bash tests/live_voting_stream_api_test.sh`
Expected: FAIL (route returns 404 or unsigned returns 200/400) or `skip` when the DB is unavailable.

- [ ] **Step 3: Implement the endpoint**

Exclude `/api/stream/live-voting` from the global Origin echo. Read at most 8192 bytes of `php://input`; require `POST`, no `Origin`, a non-empty `X-Stream-Signature`, a JSON object, a valid `ts` (±300 s), `action` in `state|myVotes|vote`, and `alias` matching `/^[a-z0-9_-]{1,32}$/`. Load `events` by alias (404 on miss).

For `state`, return `live_voting::PublicState($eventID, live_voting::GetState($eventID))`. For `myVotes` and `vote`, require `uid > 0`, load `users`, reject with 401 unless `chat_sso_user_allowed($user->record, (int) NFW::i()->cfg['users_group_id_unverified'])`. For `myVotes`, return the `getWorksVotes()` map for the currently active work ids; when there are no active works, return an empty `voted` map without running `IN ()`. For `vote`, validate `workID > 0` and use `live_voting_stream_vote_value($payload['vote'], $CEvents->votingOptions())`; reject `null` with 400; call `addLiveVoteForUser()` with sanitized `client_ip`/`user_agent`; return `{ok:true,voted:{<workID>:<vote>}}`.

Use `NFWX::i()->jsonSuccess()`/`jsonError()` with `Cache-Control: no-store`. Never echo the secret or the raw body.

- [ ] **Step 4: Run the smoke test and syntax checks**

Run: `php -l src/controlers/api.php && bash tests/live_voting_stream_api_test.sh`
Expected: `No syntax errors detected`; smoke assertions pass (or skip without a DB).

- [ ] **Step 5: Commit**

```bash
git add src/controlers/api.php src/helpers/live_voting_stream.inc.php tests/live_voting_stream_api_test.sh
git commit -m "Add server-to-server live voting API"
```

## Task S1: stream signing, body and validation helpers

**Files:**
- Create: `includes/voting_http.php`
- Test: `tests/voting_http_test.php`

**Interfaces:**
- Produces:
  - `votingCanonical(string $body): string`
  - `votingSign(string $body, string $secret): string`
  - `votingRequestBody(string $action, string $alias, int $uid, int $now, array $extra = array()): ?string`
  - `votingEventsUrl(string $base): string`
  - `votingStatePayload($payload): ?array`
  - `votingVotesPayload($payload): ?array`
  - `votingEffectiveEnabled(array $siteConfig, array $const): bool`

- [ ] **Step 1: Write the failing test**

```php
<?php
require __DIR__.'/../includes/voting_http.php';
$body = '{"action":"state","alias":"dh2027winter","ts":1760000000}';
assert_same('canonical', "stream-live-voting\n".$body, votingCanonical($body));
assert_same('signature', '9139bf626129d93429777dc23e5353bdb0b77585c71782e3b2d6fb3e8fc47c8f',
    votingSign($body, 'test-secret'));
assert_same('events url', 'https://e.example/api/stream/live-voting',
    votingEventsUrl('https://e.example/'));
assert_same('request body', '{"action":"state","alias":"demo","ts":1}',
    votingRequestBody('state', 'demo', 0, 1));
assert_same('request body with extras', '{"action":"vote","alias":"demo","ts":1,"workID":9,"vote":7}',
    votingRequestBody('vote', 'demo', 0, 1, ['workID'=>9,'vote'=>7]));
$normalized = votingStatePayload(['open'=>true,'category'=>'Demo','coming'=>null,'end'=>null,
    'works'=>[['id'=>1,'title'=>'A','author'=>'B','competitionTitle'=>'Demo','position'=>1,
    'screenshot'=>'https://e/1.png','options'=>[1,10]]]]);
assert_same('state work title', 'A', $normalized['works'][0]['title']);
assert_same('bad state', null, votingStatePayload(['open'=>true,'works'=>'no']));
assert_same('votes', [1 => 7], votingVotesPayload(['voted'=>['1'=>7]]));
$const = ['chatEnabled'=>true];
assert_same('enabled', true, votingEffectiveEnabled(
    ['votingEnabled'=>true,'votingEventAlias'=>'dh2027winter'], $const));
assert_same('disabled by toggle', false, votingEffectiveEnabled(
    ['votingEnabled'=>false,'votingEventAlias'=>'dh2027winter'], $const));
assert_same('disabled by alias', false, votingEffectiveEnabled(
    ['votingEnabled'=>true,'votingEventAlias'=>''], $const));
assert_same('enabled by default', true, votingEffectiveEnabled(
    ['votingEventAlias'=>'demo'], $const));
assert_same('bad alias', false, votingEffectiveEnabled(
    ['votingEventAlias'=>'Demo!'], $const));
```

- [ ] **Step 2: Run it and verify it fails**

Run: `php tests/voting_http_test.php`
Expected: FAIL because the helpers are undefined.

- [ ] **Step 3: Implement the helpers**

`votingCanonical` prefixes `"stream-live-voting\n"`. `votingSign` returns lowercase hex HMAC. `votingRequestBody` merges `action`, `alias`, `ts`, `uid` (only when `$uid > 0`), and `extra`, encodes with `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`, and returns `null` on failure. `votingEventsUrl` trims a trailing slash and appends `/api/stream/live-voting`. `votingStatePayload` accepts only an array with a boolean `open`, optional string `category`, optional `coming`/`end` `{title,description}` arrays, and a list of works with `id > 0`, string `title`, string `author` (default `''`), string `competitionTitle`, int `position`, string `screenshot` accepted only when empty or `http(s)://`, and a list `options` of integers/strings; malformed payloads return `null`. `votingVotesPayload` maps numeric keys to int values and returns `null` on non-array input. `votingEffectiveEnabled` returns true only when the raw toggle is not false, the alias matches `/^[a-z0-9_-]{1,32}$/`, and `$const['chatEnabled']` is true.

- [ ] **Step 4: Run it and verify it passes**

Run: `php tests/voting_http_test.php`
Expected: all `ok - ...`.

- [ ] **Step 5: Commit**

```bash
git add includes/voting_http.php tests/voting_http_test.php
git commit -m "Add live voting request and payload helpers"
```

## Task S2: stream public-state cache

**Files:**
- Create: `includes/voting_store.php`
- Test: `tests/voting_store_test.php`

**Interfaces:**
- Produces:
  - `votingStateDir(): string` — `VOTING_DATA_DIR` or `dirname(__DIR__).'/var/voting'`
  - `votingStateRead(string $dir): ?array` — `{alias, fetched_at, state}` or `null`
  - `votingStateWrite(string $dir, string $alias, array $state, int $now): bool`
  - `votingStateCached(string $dir, string $alias, int $ttl, int $grace, int $now, callable $fetch): ?array` — `{state, stale}` or `null`

- [ ] **Step 1: Write the failing test**

```php
<?php
require __DIR__.'/../includes/voting_store.php';
$dir = sys_get_temp_dir().'/voting-store-'.getmypid();
@mkdir($dir, 0775, true);
$calls = 0;
$fetch = function () use (&$calls) { $calls++; return ['open'=>true,'works'=>[]]; };

$first = votingStateCached($dir, 'demo', 2, 30, 1000, $fetch);
assert_same('fresh fetch calls', 1, $calls);
assert_same('fresh state', true, $first['state']['open']);
$second = votingStateCached($dir, 'demo', 2, 30, 1001, $fetch);
assert_same('cache hit calls', 1, $calls);
assert_same('cache hit stale', false, $second['stale']);

$failed = votingStateCached($dir, 'demo', 2, 30, 1005, function () { return null; });
assert_same('stale state kept', true, $failed['stale']);
assert_same('stale state open', true, $failed['state']['open']);
$gone = votingStateCached($dir, 'demo', 2, 30, 1031, function () { return null; });
assert_same('grace expired', null, $gone);
$other = votingStateCached($dir, 'other', 2, 30, 1005, function () { return ['open'=>false]; });
assert_same('alias mismatch refetches', false, $other['state']['open']);
// Remove $dir recursively in the test's cleanup step.
```

- [ ] **Step 2: Run it and verify it fails**

Run: `php tests/voting_store_test.php`
Expected: FAIL because the functions are undefined.

- [ ] **Step 3: Implement the store**

Create `$dir` with `@mkdir($dir, 0775, true)`. Read `$dir.'/state.json'`, decode, require string `alias`, int `fetched_at`, array `state`. Write to a temporary file in `$dir`, `fflush`, `rename` over `state.json`; use an exclusive `flock` on `$dir.'/voting.lock'` around the fetch-and-write path and re-read after acquiring the lock. Fresh when `alias` matches and `now - fetched_at <= $ttl`; otherwise fetch. A successful fetch writes and returns `stale=false`; a failed fetch returns the previous state with `stale=true` while the alias still matches and `now - fetched_at <= $grace`, else `null` (never serve another event's cached state).

- [ ] **Step 4: Run it and verify it passes**

Run: `php tests/voting_store_test.php`
Expected: all assertions pass.

- [ ] **Step 5: Commit**

```bash
git add includes/voting_store.php tests/voting_store_test.php
git commit -m "Cache public live voting state with a stale grace"
```

## Task S3: stream config and effective enable

**Files:**
- Modify: `includes/const.php`
- Modify: `site-config.example.php`

**Interfaces:**
- Consumes: `votingEffectiveEnabled()` from Task S1.
- Produces: `$const['votingEventAlias']`, `$const['votingEnabled']`.

- [ ] **Step 1: Add the config keys**

In `site-config.example.php`, add after `gameDayTimezone`:

```php
// events live voting: event alias and a stream-side kill switch.
'votingEventAlias' => '',
'votingEnabled' => true,
```

In `includes/const.php`, require `__DIR__.'/voting_http.php'`, add `votingEventAlias` to the copied string keys (trim, max 32), and read a raw `votingEnabled` boolean (default true). After the existing `chatEnabled` computation, set:

```php
$const['votingEnabled'] = votingEffectiveEnabled($siteConfig, $const);
```

Honor a `STREAM_CONFIG` environment override for the config file path (same pattern as `STREAM_ADMIN_CONFIG`), defaulting to the repo-root `site-config.php`; this is the test hook used by S4/S6/S7.

- [ ] **Step 2: Verify the computed values**

Run:

```bash
STREAM_CONFIG=/tmp/nonexistent php -r '$c=include "includes/const.php"; var_export([$c["votingEventAlias"], $c["votingEnabled"]]);'
```

Expected: both empty/false without a config.

Run with a temporary config containing `votingEventAlias => "demo"`, `chatEnabled => true`, `chatSsoSecret => "x"`, `votingEnabled => true`; expected `["demo", true]`.

- [ ] **Step 3: Commit**

```bash
git add includes/const.php site-config.example.php
git commit -m "Add live voting config and effective enable flag"
```

## Task S4: stream `/api/voting`

**Files:**
- Create: `includes/pages/voting.php`
- Modify: `public_html/index.php` (add `'api/voting' => 'voting'`)
- Modify: `tests/router_test.sh` (assert `/api/voting` is not 404)
- Test: `tests/voting_api_test.sh`

**Interfaces:**
- Consumes: `voting_http.php`, `voting_store.php`, `chat_token.php`, `chat_http.php`, `$const`.
- Produces: the three API shapes in “Confirmed spec”.

- [ ] **Step 1: Write the failing API test**

The test creates a temporary stream config (`STREAM_CONFIG`) with alias `demo`, `chatEnabled`, a test secret, `votingEnabled=true`, starts a stub events server on a second port (`VOTING_EVENTS_URL`), and starts stream with `VOTING_DATA_DIR` pointing into the temp dir. The stub verifies the HMAC over its raw body, records each request in a counter file, and returns a fixed state or vote map.

Assertions:

```bash
curl -fsS "$BASE/api/voting" | grep -q '"enabled":true'
curl -fsS "$BASE/api/voting" | grep -q '"open":true'
test "$(cat "$TMP/stub-count")" = "1"; echo "ok - state is cached"
test "$(status "$BASE/api/voting?action=mine")" = "401"; echo "ok - mine needs a session"
test "$(status -X POST "$BASE/api/voting?action=vote" -H 'Content-Type: application/json' --data '{"workID":1,"vote":7}')" = "403"
test "$(status -X POST "$BASE/api/voting?action=vote" -H "Origin: $BASE" -H 'X-Requested-With: XMLHttpRequest' -H "Cookie: stream_chat=$COOKIE" -H 'Content-Type: application/json' --data '{"workID":1,"vote":7}')" = "200"
```

A valid `stream_chat` cookie is built with `chatCookieEncode()`; `mine` must return a `voted` map; the vote body seen by the stub must include the real `client_ip` and `user_agent`; a vote for a work not in the state returns 400. Also assert `PUT /api/voting` is `405`, an unauthenticated vote is `401`, and a second server with `votingEnabled=false` answers `503` with `"enabled":false`.

- [ ] **Step 2: Run it and verify it fails**

Run: `bash tests/voting_api_test.sh`
Expected: FAIL (404 or 503) before the route/endpoint exists.

- [ ] **Step 3: Implement the endpoint**

`$const = include __DIR__.'/../const.php';` Load the secret from the same config path as `const.php` (`getenv('STREAM_CONFIG')` or the repo-root `site-config.php`) so the test override works. If `!$const['votingEnabled']`, return `503 {enabled:false}` with `Cache-Control: no-store`. Decode the `stream_chat` cookie with `chatCookieDecode()` and set `user = ['name'=>...]` or `null`.

For the default `GET`, call `votingStateCached(votingStateDir(), $const['votingEventAlias'], 2, 30, time(), $fetch)`, where `$fetch` builds a canonical `{action:'state',alias,ts}`, signs it, POSTs to `votingEventsUrl($eventsBase)` with `file_get_contents` (3 s timeout, `ignore_errors`), and returns `votingStatePayload(json_decode(..., true))`. Respond `{enabled:true, open, stale, user, state}` (or `open:false,state:null` when `null`).

`GET ?action=mine`: require `user` (401), build `{action:'myVotes',alias,uid,ts}` with the cookie uid, POST, and return `{ok:true,voted}`. `POST ?action=vote`: require `chatIsSameOrigin($_SERVER)` (403), `user` (401), a JSON body ≤8192, `workID>0`, integer `vote>=0`; build `{action:'vote',alias,uid,workID,vote,client_ip,user_agent,ts}`, POST, map a non-200 remote to 400 (`Vote rejected`) or 503 (`Voting unavailable`), and return `{ok:true,voted:{<workID>:<vote>}}`. Any other method is `405`; an unknown action is `400`. Use `Vary: Cookie` and `Cache-Control: no-store`. Set `$eventsBase = getenv('VOTING_EVENTS_URL') ?: $const['chatEventsUrl']`.

- [ ] **Step 4: Run the API test and syntax check**

Run: `php -l includes/pages/voting.php && bash tests/voting_api_test.sh`
Expected: `No syntax errors detected`; all `ok - ...` lines.

- [ ] **Step 5: Commit**

```bash
git add includes/pages/voting.php public_html/index.php tests/voting_api_test.sh
git commit -m "Serve cached live voting state and votes"
```

## Task S5: admin Voting tab and toggle

**Files:**
- Modify: `includes/pages/admin.php`
- Modify: `tests/admin_role_test.sh`

**Interfaces:**
- Consumes: `$config['votingEnabled']`, `$config['votingEventAlias']`.
- Produces: POST action `voting_toggle` allowed for owner and operator; alias save through the existing `save` action.

- [ ] **Step 1: Extend the admin role test**

Add assertions:

```bash
expect_contains "$OWNER_BODY" 'data-admin-tab="voting"' 'owner sees the Voting tab'
expect_contains "$OWNER_BODY" 'value="voting_toggle"' 'owner gets the voting toggle'
expect_contains "$OPERATOR_BODY" 'data-admin-tab="voting"' 'operator sees the Voting tab'
expect_contains "$OPERATOR_BODY" 'value="voting_toggle"' 'operator gets the voting toggle'
STATUS="$(post "$OPERATOR" voting_toggle)"
expect_status "$STATUS" 303 'operator may toggle live voting'
STATUS="$(post "$OPERATOR" save --data-urlencode 'titlePrefix=x' --data-urlencode 'header=x' --data-urlencode 'gameTitle=x')"
expect_status "$STATUS" 403 'operator still cannot save branding'
```

Keep the existing `for ACTION in save chat_toggle operator_toggle operator_password` loop without `voting_toggle`.

- [ ] **Step 2: Run it and verify it fails**

Run: `bash tests/admin_role_test.sh`
Expected: FAIL on the missing Voting tab/toggle.

- [ ] **Step 3: Implement the tab and action**

Add a `Voting` tab button and panel for both roles. The panel shows: the current `votingEnabled` state (default true), a POST form with `action=voting_toggle` and CSRF, the read-only alias (or “set it in Branding”), and whether chat/SSO is missing. The handler flips the current boolean (`array_key_exists` → `(bool)`, else `true`) and writes `site-config.php`; add a flash. Do **not** add `voting_toggle` to `$ownerActions`.

In the `save` action, read `votingEventAlias` with `adminCleanText(..., 32)`, reject non-empty values not matching `/^[a-z0-9_-]+$/`, store the trimmed value, and add a Branding input for the owner plus a read-only input for the operator.

- [ ] **Step 4: Run the role test and syntax check**

Run: `php -l includes/pages/admin.php && bash tests/admin_role_test.sh`
Expected: all assertions pass.

- [ ] **Step 5: Commit**

```bash
git add includes/pages/admin.php tests/admin_role_test.sh
git commit -m "Add a live voting switch for the owner and operator"
```

## Task S6: nav item, popup/offcanvas markup and JS config

**Files:**
- Modify: `includes/header.php`
- Modify: `includes/pages/live.php`
- Modify: `public_html/assets/css/cover.css` (placeholder hooks only)
- Modify: `public_html/assets/js/live.js` (dispatch `stream-status`)
- Test: `tests/voting_markup_test.sh`

**Interfaces:**
- Produces DOM: `#nav-voting` (hidden), `#votingPanel`, `#voting-panel-list`, `#voting-panel-note`, `#voting-popup`, `#voting-popup-card`, `#voting-popup-pill`, `#voting-popup-title`, `#voting-popup-author`, `#voting-popup-scale`, `#voting-popup-more`, `#voting-popup-status`, `#voting-popup-guest`.
- Produces JS config: `window.streamVoting = {enabled, stateUrl, ssoUrl, pollMs}` and `window.streamEventsBase`.

- [ ] **Step 1: Write the failing markup test**

Start `php -S` with a temporary `STREAM_CONFIG` (alias `demo`, chat enabled, secret, voting enabled). Assert:

```bash
curl -fsS "$BASE/" | grep -q 'id="nav-voting"'
curl -fsS "$BASE/" | grep -q 'id="voting-popup"'
curl -fsS "$BASE/" | grep -q 'id="votingPanel"'
curl -fsS "$BASE/" | grep -q 'window.streamVoting'
curl -fsS "$BASE/" | grep -q 'assets/js/voting.js'
NAV="$(curl -fsS "$BASE/" | grep 'id="nav-voting"')"
printf '%s' "$NAV" | grep -q 'hidden'
```

Then start a second server with `votingEnabled=false` and assert `id="nav-voting"`, `id="voting-popup"` and `voting.js` are absent. Also assert the enabled page renders `id="voting-popup" hidden` before JS runs.

- [ ] **Step 2: Run it and verify it fails**

Run: `bash tests/voting_markup_test.sh`
Expected: FAIL on the missing nav/popup.

- [ ] **Step 3: Implement the markup**

In `header.php`, after Recordings and only when `$const['votingEnabled']`, add a `nav-link` with `id="nav-voting"`, `href="#votingPanel"`, `data-bs-toggle="offcanvas"`, `data-bs-target="#votingPanel"`, `aria-controls="votingPanel"`, `aria-label="Voting"`, `title="Voting"`, the inline `bi-check2-square` SVG with `class="nav-icon bi bi-check2-square"`, `<span class="nav-label">Voting</span>`, and the `hidden` attribute.

In `live.php`, only when `$const['votingEnabled']`, render inside `.video-frame` after the player and before the offline panel the hidden popup skeleton; after the recordings offcanvas, render `#votingPanel` with `offcanvas offcanvas-end voting-panel`, header **Live voting**, `#voting-panel-note`, `#voting-panel-list`, and a hidden guest CTA. Emit `window.streamVoting` with `enabled: true`, `stateUrl: '/api/voting'`, `ssoUrl: <events>/sso?return_to=<current encoded URL>`, `pollMs: 5000`, `window.streamEventsBase`, and load `voting.js?v=filemtime` in the same branch.

In `live.js`, dispatch `window.dispatchEvent(new CustomEvent('stream-status', {detail:{online: online}}))` in both the success and catch branches of `checkStream()`; also set `window.streamIsOnline` there (already done).

- [ ] **Step 4: Run the markup test and syntax checks**

Run: `bash tests/voting_markup_test.sh && node --check public_html/assets/js/live.js`
Expected: all assertions pass; `live.js` parses.

- [ ] **Step 5: Commit**

```bash
git add includes/header.php includes/pages/live.php public_html/assets/js/live.js public_html/assets/css/cover.css tests/voting_markup_test.sh
git commit -m "Add live voting navigation and panel markup"
```

## Task S7: voting client and styles

**Files:**
- Create: `public_html/assets/js/voting.js`
- Modify: `public_html/assets/css/cover.css`
- Test: `tests/voting_ui_test.sh`

**Interfaces:**
- Consumes: `window.streamVoting`, `window.streamIsOnline`, `document.body.dataset.viewing`, `#offline-panel`, `#votingPanel`, popup ids from Task S6.
- Produces: no global API; all behavior is DOM-driven.

- [ ] **Step 1: Write the failing UI test**

The test starts a stub events server and stream with `STREAM_CONFIG` (alias `demo`, chat enabled, secret, voting enabled) and `VOTING_EVENTS_URL`; it creates a temporary `public_html/hls/main.m3u8` (removed by the trap) so `live.js` reports online.

Scenario 1 — work only: the stub returns one work titled `<b>Pilot</b> &amp; <img src=x onerror=alert(1)>`, author `A & B`, and no announcement. Run Chromium headless with `--virtual-time-budget=2500 --dump-dom` and assert:

```bash
grep -q 'id="voting-popup"' "$TMP/dom.html"
if grep -Eq 'id="voting-popup"[^>]*[[:space:]]hidden' "$TMP/dom.html"; then echo "not ok - popup stayed hidden"; exit 1; fi
grep -q 'Pilot' "$TMP/dom.html"
if grep -q '<img src=x' "$TMP/dom.html"; then echo "not ok - title was injected as HTML"; exit 1; fi
grep -q 'voting-popup-guest' "$TMP/dom.html"
grep -q 'Log in via events' "$TMP/dom.html"
```

Scenario 2 — announcement + work: the stub returns a `COMING UP` announcement and one work. Extract the text of `#voting-popup-title` (the offcanvas also contains the work title, so a bare grep is not enough): with `--virtual-time-budget=2500` assert it is the announcement title; with `--virtual-time-budget=7000` assert it is the work title. This covers the 5-second auto-hide without hover (the pause-on-hover path stays in the manual QA list because dump-dom cannot hover).

Mobile/desktop: run the work-only scenario at 375×667 and assert the pill class is present; at 1280×720 assert the full card is present. Finally, start stream with `votingEnabled=false` and assert no popup appears after 2.5 s.

The authenticated scale rendering is covered by the API test (`myVotes` and a successful vote) and by the final manual QA; setting an HttpOnly `stream_chat` cookie in headless Chromium is not part of this test.

- [ ] **Step 2: Run it and verify it fails**

Run: `bash tests/voting_ui_test.sh`
Expected: FAIL because `voting.js` does not render anything.

- [ ] **Step 3: Implement the client**

Poll `stateUrl` every 5 s (immediate first call; pause while `document.hidden`; immediate on `visibilitychange`). On response: set `user`, `state`, `stale`; show/hide `#nav-voting` based on `open` and hide/close the offcanvas when `open` becomes false; render the offcanvas list; if `user` appears or changes, fetch `?action=mine`; render the popup.

Popup visibility requires `state.open`, `window.streamIsOnline === true`, `document.body.dataset.viewing !== 'recording'`, `#offline-panel.hidden`, no `.offcanvas.show`, and not `document.fullscreenElement`. The work is `state.works[0]`; the announcement is `state.coming || state.end`. Render title/author/scale with `textContent`; accept screenshot URLs only when `http(s)://`. Work close sets `dismissedWork = work.id`; the card returns when the id changes. Announcement: key = type + title + description; show for 5 s, pause on `mouseenter`/`focusin`, resume on `mouseleave`/`focusout`, pause while hidden; after showing once, mark the key seen. When an announcement is active it takes priority; after it hides, the work card appears. If any offcanvas is open, hide the popup and do not start the announcement timer.

Vote buttons: active from `myVotes[work.id]`; click sends the same value to clear (`0`) or the clicked value; disable the group during the request; on success set `myVotes[work.id]` to the returned value or delete the key when it is `0`, then re-render; on 401 clear `user` and show the CTA; on other errors show `#voting-popup-status` and restore. On mobile, after a successful vote collapse the card after 1000 ms. Toggle mutual exclusion for the two offcanvases on `show.bs.offcanvas`.

Styles: absolute top-center card inside `.video-frame` (z-index above the video, below the offline panel), narrow pill on ≤575.98 px, 2×5 scale grid, dark translucent background, clear focus styles; panel width ~440 px desktop and 100% mobile.

- [ ] **Step 4: Run the UI test and syntax checks**

Run: `node --check public_html/assets/js/voting.js && bash tests/voting_ui_test.sh`
Expected: `voting.js` parses; all UI assertions pass.

- [ ] **Step 5: Commit**

```bash
git add public_html/assets/js/voting.js public_html/assets/css/cover.css tests/voting_ui_test.sh
git commit -m "Render and vote from the live voting popup and panel"
```

## Task S8: documentation, full verification and handoff

**Files:**
- Modify: `AGENTS.md` (stream), `AGENTS.md` (events), `PRODUCTION.md` (stream), `README.md` (stream), `TODO.md` (remove the completed items)
- Test: the whole suite below.

- [ ] **Step 1: Update documentation**

Stream `AGENTS.md`: add the voting flow, config keys, API actions, cache file, admin Voting tab/toggle, operator permission, popup/offcanvas behavior, tests. Events `AGENTS.md`: add `/api/stream/live-voting`, signature, `state`/`myVotes`/`vote`, IP/UA, eligibility. `PRODUCTION.md`: add `var/voting/` permissions, deploy order (events then stream), no nginx change, and the `STREAM_CONFIG` test hook. `README.md`: mention live voting. Remove the finished live-voting and operator bullets from `TODO.md` (leave restream or mark it explicitly out of scope).

- [ ] **Step 2: Run all checks**

```bash
# stream
find includes public_html -name '*.php' -print0 | xargs -0 -n1 php -l && php -l router.php
node --check public_html/assets/js/chat.js
node --check public_html/assets/js/live.js
node --check public_html/assets/game/game.js
node --check public_html/assets/game/leaderboard.js
node --check public_html/assets/js/voting.js
php tests/chat_token_test.php
php tests/chat_store_test.php
php tests/chat_http_test.php
php tests/chat_presence_test.php
php tests/game_http_test.php
php tests/game_store_test.php
php tests/game_token_test.php
php tests/voting_http_test.php
php tests/voting_store_test.php
bash tests/router_test.sh
bash tests/admin_role_test.sh
bash tests/voting_markup_test.sh
bash tests/voting_ui_test.sh
bash tests/voting_api_test.sh

# events
find src -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/live_voting_stream_test.php
bash tests/live_voting_stream_api_test.sh
```

Expected: every command exits 0 (API tests may print `skip` without a DB).

- [ ] **Step 3: Commit**

```bash
git add AGENTS.md PRODUCTION.md README.md TODO.md
git commit -m "Document live voting"
```

## Self-Review Notes

- Every confirmed requirement has an owning task: events API E1–E4; stream config S3; cache S2; API S4; admin and operator S5; markup S6; UI S7; docs S8.
- `voted` appears only in `myVotes`/`vote` responses and client state; `votingStatePayload` copies only the known public fields, so the cache cannot carry it.
- Later tasks use the exact names introduced earlier: `votingStatePayload`, `votingVotesPayload`, `votingStateCached`, `votingEffectiveEnabled`, `live_voting_stream_vote_value`.
- The UI task tests text safety, guest CTA, mobile pill, desktop card, and disabled mode; the API task tests cache hit, mine, origin rejection and a successful vote; the events task tests signature/expiry/Origin.
