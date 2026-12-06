# Event-manager operator Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace the shared `operatorPassword` role with "an events user who can manage the configured event", discovered on the public page through the signed chat session and honoured by `/admin`.

**Architecture:** The events site gains a signed server-to-server `POST /api/stream/admin-access` that answers `{operator: bool}` for a `(uid, alias)` pair using `events_managers` plus the global `events/manage` permission. The stream calls it from `POST /api/chat?action=auth` and from the `presence` heartbeat when the operator claim nears expiry, and stores `op`, `op_alias`, `op_exp` in the existing signed `stream_chat` cookie. `history` and `auth` expose `operator`; `/admin` derives the operator role from that cookie, while the owner keeps the password.

**Tech Stack:** PHP 8.5 (no framework), vanilla JS, plain TAP-style PHP tests and bash smoke tests, MySQL-backed events site.

**Spec:** the confirmed model in this conversation, restated under "Confirmed model" below.

## Confirmed model

- events endpoint: `POST /api/stream/admin-access`, HMAC-SHA256 over `"stream-admin-access\n" . <raw body>` with the same `chat_secret`, `ts` within ±300 s; body `{action:"access", alias, uid, ts}`; response `{ok:true, operator:bool}`.
- `operator:true` when the uid passes `chat_sso_user_allowed` and is either in `events_managers` for that event or holds the global `events/manage` permission.
- stream config: `votingEventAlias` is renamed to `eventAlias` (old key still read as fallback); the field moves from Branding to Settings, owner-only. Empty alias = no operators.
- `POST /api/chat?action=auth` checks access (only when chat is enabled and alias is valid) and, on success, adds `op:1`, `op_alias:"<alias>"`, `op_exp: now+300` to `stream_chat`. Check failures never fail chat login and never grant `op`.
- `presence` re-checks when `op_exp - now <= 60` and re-issues the cookie; an unavailable events does not renew. An `op_alias` that differs from the current alias is not active.
- `auth` and `history` return `operator: bool`; the panel carries `data-operator="1"` and `window.streamChat.operator`. No visible UI yet.
- `/admin`: operator = valid `stream_chat` with active `op`; owner = password. Login page keeps the password form and adds "Log in via events" (identity fetch -> `/api/chat?action=auth` -> reload). Settings (owner-only) holds `eventAlias` + `chat_toggle`. Operator may save Branding except `eventAlias`; sees a read-only `Event: <alias>` line; has no Settings tab. `operatorEnabled`/`operatorPassword` are removed from the example, ignored in live configs, and existing operator PHP sessions lose access.
- No local kill switch. Simultaneous deploy, no feature flag; old chat cookies without `op` stay valid for chat only.

## Global Constraints

- No framework, classes, namespaces or `strict_types` outside the accepted typed chat/game/voting modules.
- All events calls are HMAC-signed; the shared secret never leaves `site-config.php` (or the process).
- The events base URL must be trimmed of a trailing slash; the alias must match `^[a-z0-9_-]{1,32}$`.
- `stream_chat` remains HttpOnly, `SameSite=Lax`, `Secure` on HTTPS, TTL 86400.
- Chat text stays untrusted: render with `textContent`; never `innerHTML`.
- Tests: `php tests/<name>.php` TAP output, `bash tests/<name>.sh` smoke tests that boot throwaway `php -S` servers via `STREAM_CONFIG`.

## Review Focus

- A stale `op` after the manager is removed in events: must stop working within `op_exp`, never be renewed on a failed check.
- An alias change while an operator is logged in: `op_alias` mismatch must revoke immediately.
- A tampered or re-signed cookie must never produce operator rights; the HMAC and the `op_exp` check both gate it.
- events returning a malformed or 5xx response: stream must treat it as "no operator", not as an error or a grant.
- The owner password and the operator cookie must not overwrite each other: an owner session stays owner, a cookie never grants Branding-vs-Settings owner actions.

---

### Task 1: events access helper and its unit tests

**Files:**
- Create: `src/helpers/stream_admin_access.inc.php` (events repo)
- Test: `tests/stream_admin_access_test.php` (events repo)

**Interfaces:**
- `stream_admin_access_canonical(string $body): string`
- `stream_admin_access_sign(string $body, string $secret): string`
- `stream_admin_access_verify(string $body, string $signature, string $secret, int $now, int $ttl = 300): bool`
- `stream_admin_access_allows(array $permissions, array $managedEventIDs, int $eventID): bool`

- [ ] Step 1: failing test — canonical prefix `"stream-admin-access\n"`, a pinned signature, verify ok/expired/wrong secret/uppercase/empty, and `allows` by managed id, by `events/manage`, denial for another module/action, denial when absent.
- [ ] Step 2: run `php tests/stream_admin_access_test.php`; expect "not ok" for the missing helper.
- [ ] Step 3: implement the helper, mirroring `live_voting_stream.inc.php` (integer `ts`, lowercase signature, `hash_equals`).
- [ ] Step 4: rerun; expect all `ok`, exit 0.
- [ ] Step 5: commit.

### Task 2: events endpoint

**Files:**
- Modify: `src/controlers/api.php`
- Test: `tests/stream_admin_access_api_test.sh` (events repo)

**Interfaces:** consumes Task 1; produces `POST /api/stream/admin-access`.

- [ ] Step 1: write the smoke test (skips without a usable local app): `GET` -> 405, no signature -> 403, bad signature -> 403, invalid alias -> 400, unknown alias -> 404, `uid:0` -> 401.
- [ ] Step 2: run it; expect the first request to 404 until the case exists.
- [ ] Step 3: add the case next to `/api/stream/live-voting`: reject any Origin, read the secret defensively, verify the body, validate `action`/alias, load the event by alias, load `users($uid)` and require `chat_sso_user_allowed`, then `operator = stream_admin_access_allows((new permissions())->getPermissions($userRecord), events::getManagers($eventID), $eventID)`; answer `{ok:true, operator:bool}`.
- [ ] Step 4: run the smoke test; expect all `ok` or `skip`.
- [ ] Step 5: commit.

### Task 3: stream config `eventAlias`

**Files:**
- Modify: `includes/const.php`, `includes/voting_http.php`, `includes/pages/voting.php`
- Test: `tests/voting_http_test.php`

- [ ] Step 1: update the failing assertions first: const exposes `eventAlias`; a config with only `votingEventAlias` still works; voting is effective only with a valid `eventAlias`; empty disables.
- [ ] Step 2: run `php tests/voting_http_test.php`; expect failure.
- [ ] Step 3: implement: read `eventAlias`, falling back to `votingEventAlias`; trim to 32; expose `$const['eventAlias']`; make `votingEffectiveEnabled()` accept either key; update `voting.php`.
- [ ] Step 4: rerun; green.
- [ ] Step 5: commit.

### Task 4: stream events client `includes/operator_http.php`

**Files:**
- Create: `includes/operator_http.php`
- Test: `tests/operator_http_test.php`

**Interfaces:**
- `operatorCanonical(string $body): string`
- `operatorSign(string $body, string $secret): string`
- `operatorAccessBody(string $alias, int $uid, int $now): ?string`
- `operatorAccessUrl(string $base): string`
- `operatorAccessPayload($payload): ?bool`
- `operatorCheckAccess(string $base, string $secret, string $alias, int $uid, int $now): ?bool` (null = unavailable)

- [ ] Step 1: failing tests for the canonical prefix, a pinned signature, exact body, URL, payload true/false/malformed, and null for a non-200 response (stub HTTP via `file_get_contents` is covered in Task 6; pure parts here).
- [ ] Step 2: run; expect missing-function failures.
- [ ] Step 3: implement with `file_get_contents` + stream context (3 s timeout, `ignore_errors`), matching `votingPostEvents`; fail closed to null.
- [ ] Step 4: rerun; green.
- [ ] Step 5: commit.

### Task 5: operator claims in the chat session

**Files:**
- Modify: `includes/chat_token.php`, `includes/pages/chat.php`
- Test: `tests/chat_token_test.php`

**Interfaces:**
- `chatOperatorActive(array $session, string $alias, int $now): bool`
- `chatSessionFromCookie()` returns `uid`, `name`, plus `op`/`op_alias`/`op_exp` when present.

- [ ] Step 1: failing tests: active when `op` set, alias matches and `op_exp > now`; false for a wrong alias, expired `op_exp`, missing `op`, non-string alias.
- [ ] Step 2: run; expect failures.
- [ ] Step 3: implement `chatOperatorActive`; extend `chatSessionFromCookie` to accept optional claims only when well formed.
- [ ] Step 4: rerun; green.
- [ ] Step 5: commit.

### Task 6: chat API operator status

**Files:**
- Modify: `includes/pages/chat.php`, `includes/chat_http.php`
- Test: `tests/chat_http_test.php`, new `tests/operator_api_test.sh`

- [ ] Step 1: failing tests: `chatHistoryPayload(..., operator:true)` returns `operator`; the shell test (temp `STREAM_CONFIG`, stub events verifying HMAC) expects guest `operator:false`, operator `auth` -> `operator:true` and a cookie carrying `op`, `history` -> true, a near-expiry `presence` -> re-issued cookie, a revoked check -> false, events unreachable -> auth still 200 with `operator:false`.
- [ ] Step 2: run; expect failures.
- [ ] Step 3: implement: read `STREAM_CONFIG` in `chat.php`; on `auth` call `operatorCheckAccess` when enabled; set/omit claims; return `operator`; on `presence` re-check and re-issue; `history` computes `chatOperatorActive`; `chatHistoryPayload` gains an `operator` argument (default false).
- [ ] Step 4: rerun both; green.
- [ ] Step 5: commit.

### Task 7: main-page flag

**Files:**
- Modify: `public_html/assets/js/chat.js`
- Test: covered by `tests/operator_api_test.sh` assertions on the payload; add a static check that the client reads `operator`.

- [ ] Step 1: add a failing static assertion (`grep` for `data-operator` and `operator`) to the shell test.
- [ ] Step 2: run; expect failure.
- [ ] Step 3: implement: `state.operator`, apply from each history/auth response, set `document.documentElement.dataset.operator` (`'1'`/removed) and `window.streamChat = { operator: bool }`.
- [ ] Step 4: rerun + `node --check`; green.
- [ ] Step 5: commit.

### Task 8: `/admin` roles and Settings

**Files:**
- Modify: `includes/pages/admin.php`
- Test: `tests/admin_role_test.sh`

- [ ] Step 1: rewrite the failing test: owner password dashboard; operator via a crafted cookie (stub events or pre-built claims) with Branding **save enabled**, no Settings, no `chat_toggle`, no `operator_*`; owner Settings edits `eventAlias`; logout expires `stream_chat`; a wrong/expired `op` cookie shows the login form.
- [ ] Step 2: run; expect failures.
- [ ] Step 3: implement: `adminAuthed` returns `owner` from the session, else derives `operator` from the cookie; remove the operator password branch and keys; `ownerActions = ['chat_toggle','save_settings']`; `save` allowed for both but never writes `eventAlias`; move the chat toggle and alias into Settings; add the "Log in via events" button; operator sees the read-only event line and the editable Branding form.
- [ ] Step 4: rerun; green.
- [ ] Step 5: commit.

### Task 9: docs and config example

**Files:** `site-config.example.php`, `AGENTS.md`, `README.md`, `PRODUCTION.md`

- [ ] Step 1: update all references from `votingEventAlias` to `eventAlias` with the fallback note; document the operator flow, TTL, failure semantics, removed keys and simultaneous deploy; add `stream_admin_access` to the events docs if present.
- [ ] Step 2: `rg votingEventAlias` only in historical plans/fallback paragraphs.
- [ ] Step 3: commit.

### Task 10: full verification

- [ ] `php -l` every changed PHP file in both repos; `node --check` every changed JS.
- [ ] `php tests/chat_token_test.php`, `chat_http_test.php`, `chat_store_test.php`, `chat_presence_test.php`, `voting_http_test.php`, `voting_store_test.php`, `game_*` and `restream_config_test.php` in stream.
- [ ] `bash tests/operator_api_test.sh`, `admin_role_test.sh`, `voting_markup_test.sh`, `voting_api_test.sh`, `router_test.sh` in stream; `php tests/stream_admin_access_test.php` and `bash tests/stream_admin_access_api_test.sh` in events.
- [ ] Commit any fix and report the exact commands and results.
