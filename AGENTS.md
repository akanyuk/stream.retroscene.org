# Repository Guidelines

## Production

The live server runs natively (no Docker) and is documented in `PRODUCTION.md`.
Read that runbook before changing production; it records the deployed topology,
service units, drift, and verification steps.

## Project Overview

A small, hand-written PHP site for the retroscene demo-party live stream, packaged to run in Docker. It is a single-page player (`/`): a full-width layout with the live HLS player and chat side by side, and a recordings archive in a right offcanvas panel; old `/recordings` links 301-redirect to `/?file=…`. While the stream is down, the offline panel offers the ZEPPELIN RUN game at `/game/` with global TODAY and ALL TIME leaderboards served by `/api/game`; see “Game” below. There is also an admin at `/admin` reachable by its direct link only (no navigation entry): the owner uses the password from `site-config.php`, while an events user who manages the configured `eventAlias` signs in through the chat.  The chat uses events.retroscene.org accounts through a signed SSO handoff; see “Chat” below. Branding defaults and the HLS URL live in `includes/const.php`; the untracked `site-config.php` at the repo root overrides branding and holds the admin password.

There is no framework, database, or asset build. Frontend dependencies (Bootstrap, video.js) are committed locally. Docker Compose runs nginx, PHP 8.5-FPM, an nginx-rtmp sidecar fed by an ffmpeg publisher that loops `media/mf11.mp4`, and a recorder that saves a fragment into `rec/` every hour. Recording media lives in `rec/` above the document root; chat runtime state lives in `var/chat/` and game boards in `var/game/`.

## Architecture & Data Flow

```text
Browser
  └─ nginx :80 (published as ${STREAM_PORT:-80})
       ├─ any dynamic path ──fastcgi──> php:9000 (PHP 8.5-FPM) → public_html/index.php (router)
       │     ├─ / ──> includes/pages/live.php ──> includes/header.php + /assets/js/chat.js + /assets/js/live.js + /assets/js/voting.js
       │     │    ├─ scandir ../rec/ ──> recordings offcanvas
       │     │    ├─ fetch /api/stats every 10 s
       │     │    ├─ chat: fetch /api/chat?action=history every 3 s
       │     │    └─ voting: fetch /api/voting every 5 s (popup, nav, offcanvas)
       │     ├─ /recordings ── 301 ──> / or /?file=<name>
       │     ├─ /admin ──> includes/pages/admin.php ── session auth, site-config.php, delete ../rec/*.mp4, chat, game, voting and restream moderation
       │     ├─ /api/chat ──> includes/pages/chat.php ──> includes/chat_token.php + includes/chat_store.php ──> ../var/chat/
       │     ├─ /api/game ──> includes/pages/game_api.php ──> includes/game_http.php + game_token.php + game_store.php ──> ../var/game/
       │     └─ /api/voting ──> includes/pages/voting.php ──> includes/voting_http.php + voting_store.php ──> ../var/voting/
       │          └─ signed POST /api/stream/live-voting ──> events.retroscene.org
       ├─ /rec/<file> ── static files from rec/ above the docroot
       ├─ /record/* ── 404 (manual rotation is local-only)
       ├─ /hls/main.m3u8, /hls/*.ts ── hls-data volume

events.retroscene.org ── /sso + /api/sso/identity (HS256 JWT) ──> /assets/js/chat.js ──> /api/chat?action=auth
stream (ffmpeg) ── loops media/mf11.mp4 ── RTMP ──> rtmp (nginx-rtmp) ── writes HLS ──> hls-data volume
recorder (ffmpeg) ── pulls RTMP (production: HLS) ── hourly (-t) ──> rec/test-*.mp4
restream (systemd, ffmpeg -c copy) ── rtmp://127.0.0.1/<app>/<stream-key> ──> Twitch/RTMP; config in var/restream/
/api/stats ── 127.0.0.1:9966 (hls-view-counter) ──> live viewer count
             └─ fallback: stream_vsid cookie + var/viewers.json

```

- The nginx and PHP services bind-mount the project root to `/opt/www`; nginx sets `root /opt/www/public_html`.
- There is no separate recordings page. The router maps `/recordings` (and `/recordings/`) to `includes/pages/recordings.php`, which 301-redirects to `/` (or `/?file=<name>`) so old links and bookmarks keep working.
- `rec/` sits at the repository root, one level above `public_html/`. nginx serves it at `/rec/` with a location-level `root /opt/www`; `includes/pages/live.php` scans `dirname(__DIR__, 2).'/rec'`.
- `includes/pages/live.php` is the single page: it scans `rec/`, validates `$_GET['file']` against that list, renders the player (live HLS or `/rec/<file>`), the chat panel, and the recordings offcanvas, then includes the shared header/footer. The nav `Live`/`Recordings` links are client-side: `/assets/js/live.js` swaps the video source, `document.title` and the `?file=` URL without a reload, and opens the offcanvas through Bootstrap.
- `includes/pages/recordings.php` is now only a redirect controller: `/recordings` and `/recordings?file=<name>` become 301 to `/` and `/?file=<name>`.
- `includes/pages/admin.php` is the admin controller behind `/admin` (the router accepts `/admin` and `/admin/`; direct link only, no nav entry). It authenticates with the owner password through the collapsed **Full access** block or with an events manager through the primary **Log in via events** block, keeps a PHP session (`stream_admin_sid`, 1-hour idle timeout), renders its sections (Stream, Restream, Recordings, Voting, Game, Branding; Settings only for the owner) as client-side tabs on one page with no content loading; the Chat tab is gone and chat clear lives in Settings; every change needs POST + a CSRF token, edits branding (`titlePrefix`, `header`, `icon`, `iconLink`), and deletes finalized `rec/*.mp4` files individually or all at once. The operator role is granted only through events: a user who manages `eventAlias` and signs in to the chat gets `op`, `op_alias` and `op_exp` in the signed `stream_chat` cookie, and `/admin` accepts that cookie as an operator (no operator password, no separate session). Operators get Stream, Restream, Recordings, Voting, Game, Chat and editable Branding, and no Settings tab; `chat_toggle` and `save_settings` answer `403`, and `save` never writes the alias. The grant lives 5 minutes and is refreshed near expiry by the chat presence heartbeat; changing the alias or removing the manager in events revokes it. The login screen also offers `Log in via events`, which reuses `/api/chat?action=auth`; the owner keeps the password form and Settings (`eventAlias`, `chat_toggle`). `header` may contain HTML and is rendered raw (admin-controlled, max 1000 characters); `titlePrefix` stays plain text. `icon` is an optional image URL or root-relative path, shown 32 px high and proportional before the header; `iconLink` is its optional http(s) target. When `icon` is empty but `iconLink` is set, the events favicon of that origin is used. The header shows `Logged as administrator` for the owner and `Logged as <events name>` for an operator. Logout ends only the stream admin session: it sets a local `stream_admin_logout` marker that suppresses operator auto-login until the next explicit events/password login, and never calls the events logout. `/admin.php` is also directly reachable; it returns `503` until `site-config.php` exists with a non-empty password.
- The `Stream` tab (owner and operator) reads the nginx-rtmp stat XML from the loopback endpoint `http://127.0.0.1:8099/stat` when the page loads (`includes/rtmp_stats.php`, 0.5 s timeout, no cache, plain-string parsing because no PHP XML extension is deployed; `RTMP_STAT_URL` overrides the endpoint in tests). It shows Live/Offline, publisher uptime, bitrate, bytes and the client table; a client without `<publishing/>` is a subscriber labelled `Restream`, `Recorder` or `Playing` from its `<flashver>` (green badge, no row background). Only `<live>` sections are read. `Refresh` reloads the page; an unreachable endpoint shows `Stats endpoint unavailable` and a non-rtmp_stat body shows `Unexpected stats response`. `RTMP_STAT_URL=off` (also `none`/`disabled`) disables the tab with `Stream statistics are disabled in this environment.`; the local Docker compose points it at the `rtmp` sidecar (`http://rtmp:8099/stat`), while production leaves the variable unset. The tab also shows `HLS viewers` from `includes/viewer_count.php`: the hls-view-counter backend, or the page-ping fallback (60-second window) when it is unavailable.
- `includes/pages/chat.php` is the chat JSON API (`history`, `auth`, `post`), and `public_html/assets/js/chat.js` is the live-page client. Both are described in “Chat” below.
- `includes/chat_token.php` verifies the events JWT and encodes/decodes the signed `stream_chat` cookie; token signing exists only for tests and fixtures. `includes/chat_store.php` owns the JSONL store in `var/chat/`. Neither file is a public endpoint.
- `includes/header.php` outputs the doctype, local CSS/JS, full-width header/nav (including the offcanvas trigger), and opens `<main>`. It requires `$const`, `$pageTitle`, and `$activePage`; `$viewingRecording` marks the Recordings nav item when the page was loaded with `?file=`. On `max-width: 991.98px` the nav collapses to inline-SVG Bootstrap Icons (`bi-broadcast`, `bi-collection-play`) pinned right, `[hls]` is hidden, and `<html class="has-chat">` marks the chat-enabled fixed viewport shell.
- `includes/pages/live.php` also closes `<main>` and the layout, initializes `player`, autoplays a recording (live playback starts after the availability check), runs the viewer-count polling, and loads `/assets/js/live.js`.
- `public_html/assets/js/live.js` owns the single-page switching: recording-link clicks, `Live` clicks, `popstate`, `?file=` deep links, nav active state and titles; it uses the `window.streamLive` config emitted by `includes/pages/live.php`; it also checks `HEAD /hls/main.m3u8` every 5 s, seeks the first live playback to `seekable().end(0)` once per live source load, shows `#offline-panel` while the stream is absent (two stacked cards rendered by `includes/pages/live.php`: stream status with an optional latest-recording link, and the game invitation — an animated-blimp link to `/game/` plus the guest login/read-only status line; a plain activation opens the lazy iframe instead of following the link), and resumes live playback when the playlist appears. The “Stream is live” banner sits at the top-left of the frame and is also shown over a recording when the stream is available. The panel's game iframe is lazy: its `data-src` becomes `src` on the first Play and stays loaded, so closing and reopening keeps the paused run (closing posts `game-pause` into the iframe). Opening the recordings offcanvas does not close the game; choosing a recording or Watch live does. While a game is open the panel stays visible whatever the stream does; when the stream returns, a “Stream is live” banner appears and its Watch live button closes the game and resumes HLS.
- `includes/pages/stats.php` prefers the production `hls-view-counter` backend at `http://127.0.0.1:9966/views` (unique IP + User-Agent pairs from the nginx vhost access log `/data/retroscene/logs/stream-access.log`, patched via `deploy/production/hls-view-counter-ip-ua.patch`). If that backend is unavailable or returns invalid JSON, it falls back to the page-ping counter: `?live=1` sets a `stream_vsid` cookie and records it in `var/viewers.json` for 60 seconds. It returns `{"streams":{"main":N}}` with `Cache-Control: no-store`. The read path is shared with the `/admin` Stream tab through `includes/viewer_count.php` (`VIEWERS_URL`/`VIEWERS_FILE` override the backend URL and state file in tests).
- The `stream` service runs `ffmpeg -re -stream_loop -1` on `media/mf11.mp4`, encodes H.264/AAC at the source resolution, and publishes it to the local `rtmp` sidecar (`rtmp://rtmp/live-123/main`). That nginx-rtmp instance writes 2-second HLS segments (`hls_fragment 2s`, `hls_playlist_length 12s`, `hls_cleanup on`, sequential names) to the `hls-data` volume; the main nginx serves it read-only.
- nginx mounts that volume read-only at `/opt/hls` and serves `/hls/` with HLS MIME types, `Cache-Control: no-cache`, and permissive CORS.
- The local recorder continuously pulls `rtmp://rtmp/live-123/main` into `/tmp/current.mp4` with `-t $RECORD_INTERVAL` (default 3600 seconds), `-c copy`, and `+faststart` (production records `http://nginx/hls/main.m3u8` instead). When ffmpeg stops, the loop finalizes the file into `rec/test-YYYY-MM-DD-HH-MM-SS.mp4` and starts the next recording.
- Manual rotation is local-only: `make record-cut` runs `docker compose exec -T recorder /usr/local/bin/record-cut`, which sends `SIGINT` to the current ffmpeg and waits for the new process. There is no HTTP control endpoint; nginx returns 404 for `/record/*`.
- The recorder writes into the host `rec/` via `${WWW_ROOT}/rec:/rec` and uses the host `/etc/localtime` for filenames.
- The production vhost is documented in `PRODUCTION.md`: one `location = /index.php` FastCGI block plus `location / { try_files $uri /index.php$is_args$args; }`. The Docker config mirrors it and adds local HLS/recording; it does not run RTMP ingest.

### Chat

The chat is one global room on `/`; it stays visible while a recording plays. Guests read the
retained history; only users logged in to events.retroscene.org can post.
The panel is rendered by `includes/pages/live.php` only when `$const['chatEnabled']` is true.

| Method / URL | Purpose |
|---|---|
| `GET /` | live page; renders `#chat-panel` when chat is enabled |
| `GET /api/chat?action=history&after_id=N` | public feed: `enabled`, `epoch`, `messages`, `deleted`, `online` |
| `POST /api/chat?action=auth` | verify the events JWT and set the `stream_chat` cookie |
| `POST /api/chat?action=presence` | refresh the signed-in user’s online presence (`204`) |
| `POST /api/chat?action=post` | append one message (requires the chat cookie) |
| `POST /api/chat?action=delete` | soft-delete one message (operator `op` only) |
| `POST /api/chat?action=purge` | permanently remove an already deleted message (operator `op` only; new epoch) |
| `GET <chatEventsUrl>/api/sso/identity` | events side: CORS-restricted JWT for the current events user |
| `GET <chatEventsUrl>/sso?return_to=<stream>` | events side: login page, or redirect back when already logged in |

Config keys:

| Key | File | Purpose |
|---|---|---|
| `chatEnabled` | `site-config.php` | admin toggle; the chat is effective only when this is true **and** `chatSsoSecret` is non-empty (`const.php` computes `$const['chatEnabled']`) |
| `chatSsoSecret` | `site-config.php` | shared HMAC secret; must equal events `sso.chat_secret`; never printed or copied into `$const` |
| `chatEventsUrl` | `const.php` (default `https://events.retroscene.org`), overridable in `site-config.php` | base URL of the events site for SSO in the browser; server-to-server calls use `OPERATOR_EVENTS_URL` when the PHP side needs another host (local Docker) |

- `includes/pages/chat.php` answers JSON with `Cache-Control: no-store`. `history` is a public GET. `auth`, `presence`, `post`, `delete` and `purge` are POST-only and must carry an `Origin` equal to the current stream origin plus `X-Requested-With: XMLHttpRequest`; anything else is `403`. Other statuses: `400` invalid payload/token/message state, `401` not authenticated, `403` not an operator, `404` message not found, `405` wrong method, `429` rate limit, `503` chat disabled or storage unavailable.
- `auth` verifies the events token (`iss` = events base URL, `aud` = `stream`, unexpired `exp`) with `chatSsoSecret`, requires a numeric `sub` and a string `realname`, then sets the HttpOnly `stream_chat` cookie (24 h, `SameSite=Lax`, `Secure` on HTTPS) signed with the same secret. When chat is enabled and `eventAlias` is valid, `auth` also asks events `POST /api/stream/admin-access` (signed as `"stream-admin-access\n" . <body>`) whether the uid manages that event; on `operator:true` the cookie gains `op:1`, `op_alias:<alias>` and `op_exp:now+300`, and the response carries `operator`. A failed check never fails the login and never grants the flag; `history` returns the effective `operator` flag, and `presence` re-checks and re-issues the cookie when `op_exp` is within 60 s, dropping the grant when events says no. `/admin` reuses the same cookie (`chatOperatorActive()`) instead of the removed operator password. `post` accepts 1–256 UTF-8 characters, strips control characters, collapses runs of blank lines to one, and appends `uid`, `name`, `text`, `posted`, `deleted` (game announcements additionally carry `system: true` and a validated `accent` of `gold` or `silver`).
- Operators with a live `op` grant get a small `×` on every message and `Remove` on a tombstone. `delete` replaces the text with `Message deleted by <name>` (owner deletions from `/admin` use `administrator`; legacy records without the field show `Message deleted`) and stores only `deleted_by`; `purge` is allowed only on an already deleted message, removes it and issues a new `epoch`, so every client resets its feed. Both actions require a valid chat cookie and an active `op`; a viewer gets `403`. The history `deleted` list is `{id, by}` objects.
- `/assets/js/chat.js` loads the history, polls every 3 s (10 s while the tab is hidden) with `after_id`, deduplicates by id, applies tombstones and `epoch` resets, autoscrolls only when already at the bottom, and renders text via `textContent`. It also sends a silent `presence` heartbeat immediately, then every 15 s (visible) or 30 s (hidden); one 401 triggers a silent re-authentication, after which a failed heartbeat stops until the next page load. The `Online (N)` header switches the panel to the online list (`← Chat` / `Esc` returns) and a name click inserts `Name, ` like the message-name click. System messages (game trophy announcements) get the `chat-message-system` class and a `chat-message-system-gold` or `chat-message-system-silver` class: gold `#ffd166` for a first place (new or updated), silver `#d7d9e0` for other places, and the silver variant filters the trophy to grey; they are not quotable. On load it silently calls `${chatEventsUrl}/api/sso/identity` with credentials; failures fall back to the “Log in via events” link (`/sso?return_to=`). There is no logout in the chat.
- The store is `var/chat/` (above the docroot): `messages.jsonl`, `state.json` (`next_id`, `epoch`), `rate.json`, `presence.json`, `chat.lock`, `presence.lock`. A tombstone keeps the record, clears the text and stores `deleted_by` (the moderator's display name). Writers take an exclusive `flock` and replace files through `tmp` + `rename`; readers do not lock. Retention is 72 h, the history is capped at 5000 messages, and posting is limited to 1 message per 2 s and 10 per 30 s per user id. Presence lives 45 s after the last heartbeat, is capped at 500 users, and a broken `presence.json` is treated as an empty online list; a successful `post` also refreshes the author’s presence.
- Chat is no longer a tab in `/admin`: the enable/disable toggle, SSO warning and **Clear chat** live in Settings (owner-only; `chat_clear` answers `403` to an operator; a clear issues a new `epoch` and ids keep counting). Individual message moderation is in the live chat: operators get Delete (tombstone `Message deleted by <name>`; owner deletions use `administrator`) and Remove on tombstones. Deleting a service (`system:true`) message, such as a 🏆 announcement, removes it immediately without a tombstone and issues a new `epoch`.

### Game

The offline panel on `/` offers the ZEPPELIN RUN arcade game while the stream is down. The invitation is the second of the panel's two stacked cards: a real `<a href="/game/">` link with an animated inline-SVG blimp. A plain click opens the lazy iframe in place; Ctrl/Cmd/Shift-clicks follow the link in a new tab. The game is a lazy iframe at `/game/` (the canvas shell) that talks to the JSON API `/api/game`; state lives in `var/game/` above the docroot. Identity comes only from the signed `stream_chat` cookie — there is no second login, no name prompt, and no user-supplied display name. Guests can play, but their results show `LOG IN TO SAVE` on the crash screen and are not stored; with chat disabled the boards are read-only. The game page has no bottom status bar; the offline panel carries the login prompt.

| Method / URL | Purpose |
|---|---|
| `GET /game/` | game shell: canvas, TODAY/ALL TIME tabs, `window.gameConfig` |
| `GET /api/game?action=boards` | public today/all-time boards (top 10 rows: `name`, `score`, `ts`) plus `user` (the signed-in name or null), `me` (own score/rank per board, or null) and `saving` |
| `POST /api/game?action=start` | issue a signed run token for the chat session |
| `POST /api/game?action=finish` | validate and record a finished run; announce it in chat |

Config keys (from `site-config.php` through `const.php`):

| Key | Default | Purpose |
|---|---|---|
| `gameTitle` | `ZEPPELIN RUN` | plain-text title (max 32 characters, empty falls back to the default) shown in the offline panel, game menu, iframe `<title>`, and as the chat announcement author |
| `gameDayTimezone` | `Europe/Moscow` | PHP timezone identifier for the daily board reset (`gameDayKey()` falls back to the default zone when it is invalid) |

- `includes/pages/game_api.php` answers JSON with `Cache-Control: no-store` and fails closed: `503` storage unavailable or saving disabled (chat off or no secret), `401` missing/tampered session, `403` foreign origin on writes, `400` invalid payload/token/score or replayed token, `405` wrong method, `429` rate limit. Writes require the same `Origin` plus `X-Requested-With: XMLHttpRequest` as chat posts.
- Run tokens are compact `base64url(json).base64url(HMAC-SHA256)` strings (claims `uid`, `start`, `nonce`) signed with `var/game/secret` — 32 random bytes as 64 hex characters, published atomically (`tmp` + `link`, 0600) on first use. A token is valid for 30 minutes (`GAME_RUN_TTL`), and its nonce is consumed once (`runs.json`), so replayed submissions are rejected.
- Anti-cheat (`gameScoreAllowed()` in `includes/game_http.php`) is deliberately loose: scores must be multiples of 10 in `[0, 100000]`, the run must last at least 3 seconds, and the score may not exceed `20 × elapsed + 50`. Rate limits: 60 starts per hour per user id and 20 submissions per minute per hashed IP (`rate.json`).
- Boards keep one row per uid — only a strictly better score replaces the existing row. Rows are `{uid, name, score, ts}` with the display name capped at 32 characters, sorted by score descending, then earliest timestamp; public JSON strips `uid` and keeps the top 10 (`GAME_TOP_N`). `alltime.jsonl` never resets; `daily/YYYY-MM-DD.jsonl` resets every calendar day in `gameDayTimezone`, and `gameStorePrune()` archives daily boards for 30 days (`GAME_DAILY_ARCHIVE_DAYS`).
- Any submission that improves TODAY or ALL TIME appends one chat message with `system: true`, author `<gameTitle>`, and a `🏆 …` trophy text (`gameAnnouncementText()`; the player name is cut to 24 characters). The announcement accent is `gold` when an improved board is #1 and `silver` otherwise (`gameAnnouncementTone()`). A lost announcement never loses the saved score; tests set `GAME_SKIP_ANNOUNCE=1`.
- Rejected submissions are appended to `var/game/audit.log` (reason, IP, uid — never secrets or user text). Admin moderation is the Game tab of `/admin`: it lists both boards, deletes one row per uid (Today for owner and operator, All time only for the owner; an operator POST for All time answers `403`), has no Clear buttons, and shows the latest 50 audit lines. `gameTitle` is edited in the Branding tab.

### Voting

Live voting on `/` mirrors the open voting of the events site: the nav `Voting` item opens a right offcanvas listing every open position (service categories included), while a popup over the video shows the single work the events admin marked as current, with its vote buttons. The events site owns events, works, the current work and votes; the stream caches only the public state and forwards signed viewer actions. The whole feature is off unless `chatEnabled` is true and a valid `eventAlias` (legacy `votingEventAlias`) is configured.

| Method / URL | Purpose |
|---|---|
| `GET /api/voting` | public cached state: `enabled`, `open`, `stale`, `user` (name or null) and `state` (`open`, `current`, `category`, `coming`, `end`, `works`) |
| `GET /api/voting?action=mine` | the signed-in viewer’s votes as `{ok: true, voted: {workID: value}}`; `401` for a guest |
| `POST /api/voting?action=vote` | set or clear one vote `{workID, vote}`; `vote: 0` clears the same-value vote |
| `POST <chatEventsUrl>/api/stream/live-voting` | events side (server-to-server): signed `state`, `myVotes` and `vote` calls |

Config keys (from `site-config.php` through `const.php`):

| Key | Default | Purpose |
|---|---|---|
| `eventAlias` | `''` | events event alias (`votingEventAlias` is read as fallback); must match `^[a-z0-9_-]{1,32}$`; empty disables voting and operator access |
| `votingEnabled` | `true` | stream-side kill switch; only an explicit `false` disables voting in `/admin` |
| `chatSsoSecret` | `''` | shared HMAC secret, also used to sign every live-voting request; it must equal events `sso.chat_secret` |
| `chatEventsUrl` | `https://events.retroscene.org` | events base URL; `const.php` copies it unchanged, while `votingEventsUrl()` (in `voting_http.php`) and `includes/pages/live.php` trim a trailing slash for API calls |

`$const['votingEnabled']` is the effective flag: `votingEffectiveEnabled()` requires a valid alias, an enabled chat (`$const['chatEnabled']`) and a switch that is not explicitly `false`. `includes/pages/live.php` emits the popup, the offcanvas, the nav item and `window.streamVoting` only when it is true; `includes/pages/voting.php` answers `503 {"enabled":false}` otherwise (and when `chatSsoSecret` is empty). An already open page treats that 503 as the kill switch: `voting.js` clears the popup, the nav item, the viewer’s votes and any open Voting panel without a reload; other 503 bodies stay transient errors. Viewer identity comes only from the signed `stream_chat` cookie — there is no second login.

- The public state is cached per alias in `var/voting/state.json` (`{alias, fetched_at, state}`) with a 2-second TTL and a 30-second stale grace when events is unreachable. A cached entry is served only to the alias that wrote it; a stale entry from another event is never used. Readers do not lock, writers replace through `tmp` + `rename`, and an exclusive `voting.lock` coalesces a burst into one upstream fetch; a failed fetch writes `attempt.json` (`{alias, attempted_at}`) so a repeat failure within 2 s is served from the cache without another upstream call. The cache holds only the validated public fields (`votingStatePayload()`), never `voted`, so the shared file cannot leak per-user votes.
- Requests to events are signed with HMAC-SHA256 over `"stream-live-voting\n" . <raw JSON body>` and sent as `X-Stream-Signature`; the body carries `action`, `alias`, `ts` and `uid` (for `myVotes`/`vote`), plus `workID`, `vote`, `client_ip` and `user_agent` for a vote. Events accepts `ts` within ±300 s, so the stream clock must be sane.
- `POST /api/voting?action=vote` requires the same-origin `Origin` plus `X-Requested-With: XMLHttpRequest` as chat posts. Statuses: `400` invalid payload or a vote rejected by events, `401` not authenticated, `403` foreign origin, `405` wrong method, `503` voting disabled, no secret, or an unusable events response. `mine` is GET-only and never cached.
- `public_html/assets/js/voting.js` polls `/api/voting` every 5 s (paused while the tab is hidden). It renders every string from events with `textContent` and accepts a screenshot only as an absolute `http(s)` URL. The popup is shown only in live mode while the stream is online, with no offcanvas open, no fullscreen element and no offline panel; it stays hidden while the Recording offcanvas or the Voting offcanvas is open or switching. The nav item is hidden until the state reports `open`; the offcanvas lists all open works with the category, screenshots, a vote scale for a signed-in user and the guest `Log in via events` call to action.
- `state.current` is the explicit current work id (`int|null`). The client never derives it from `startedAt` or list order, and an absent or unknown id is `null`, so an older events response simply shows no card. `state.category` is always filled when a competition is known, including `COMING UP`/`COMPO END` with an empty `works`, where events falls back to the active announcement description. `state.works[]` is unchanged and still contains the current work.
- Popup lifecycle: the popup renders only `current`. On the first state and on F5 it shows the current work immediately, and an active plaque also shows immediately — no state change is needed first. The close button and a vote in the popup hide it until `current` changes; `A -> null -> A` and `A -> B -> A` both reopen it, and a new current while it is open updates the card in place. With `current: null`, works present and no plaque, the popup stays hidden and the works remain only in the offcanvas. Plaques are alternatives to a current work: 5-second auto-hide, paused on hover/focus and while the tab is hidden, and a plaque that leaves the state and comes back shows again with the same text; a malformed state carrying both resolves in favour of the current work.
- `mine` refresh triggers: the signed-in user changes, the first state, a current change, window `focus`, `visibilitychange` to visible, opening the Voting offcanvas, and at most every 15 s while the tab is visible and a viewer is authenticated (each 5 s state poll asks for it under that throttle). `mine` is never part of the shared cache.
- Votes: a vote in the popup closes it optimistically on click; a successful vote in the offcanvas dismisses the card only when it is for the current work, and votes for other works do not; any current change resets that dismissal. A failed vote leaves the card closed instead of reopening it and shows a toast — `Please log in to vote.` for `401`, otherwise `Vote failed. Try again.` — fixed bottom centre for 4 s, one at a time, `role="status"`, `aria-live="polite"`; offcanvas failures use the same toast. An external vote on events does not close the popup and only refreshes the selected scale value.
- Placement and look: on desktop the popup is `position: fixed`, horizontally centered over the `.live-video` column, 8 px from the top over the masthead (up to 440 px wide, above the header, and the wrapper ignores pointer events outside the card); on `max-width: 991.98px` it is absolute at `top: 8px` of the chat column with side margins, over `.chat-head`, in portrait and landscape. The mobile card is full when `.chat-panel` is at least 360 px wide and a compact pill below that (`ResizeObserver`; tap/Enter expands it, and a manual expansion lasts until the next current change). Pointerdown/click inside the popup stop before page-level gesture handlers, so expanding the pill cannot resume or unmute the video. The `+N more works` link sits inline at the end of the work title. The desktop scale is one flex row with shared button widths and horizontal scroll on overflow; the offcanvas and mobile scale keep the 5-column grid. The card is opaque `#141414` with a 1 px gold border and a deep shadow, no `backdrop-filter`; the current work gets a thin gold left stripe.
- Offcanvas: the first small line is always `state.category`; works follow in `position` order with screenshots and a fixed `CURRENT` badge on the current work. `COMING UP` adds one fixed label and no `title`/`description`; `COMPO END` shows the works and then a fixed bottom label, also without `title`/`description`.
- Admin is the Voting tab of `/admin`, available to the owner and the operator: `voting_toggle` writes `votingEnabled`, and the alias is shown read-only (the owner edits it in Settings). The tab warns when chat SSO is not configured. The toggle is intentionally not an owner-only action, so the operator can stop voting without getting Branding or Settings access.
- Tests are `tests/voting_http_test.php`, `tests/voting_store_test.php`, `tests/voting_markup_test.sh`, `tests/voting_ui_test.sh` and `tests/voting_api_test.sh`; the UI suite needs `chromium`. `voting_http_test.php` covers the `current` validation (accepted, missing, malformed, outside `works`), `voting_markup_test.sh` the popup/offcanvas/toast markup, `voting_ui_test.sh` the current-only popup, initial load, dismissal and reopen, optimistic vote failure, placement and the 360 px breakpoint, and `voting_api_test.sh` the cached `state.current` and vote forwarding. All boot throwaway `php -S` servers with `STREAM_CONFIG` pointing at a temporary config, so no local stand or database is needed.

### Restream

The live feed can be restreamed to Twitch or any RTMP target with no transcoding. A systemd unit (`stream-restream`, source `deploy/production/stream-restream.sh`) runs as `www-data`, pulls the local `rtmp://127.0.0.1/<app>/<stream-key>` feed (the real values come from `/etc/default/stream-restream`; nginx-rtmp allows only that loopback playback) and pushes `-c copy -f flv` to the configured URL. It is independent of PHP-FPM and Docker.

- `var/restream/config` is the fixed-line config written only by `/admin` (atomic, 0600): enabled, RTMP URL (default `rtmp://live.twitch.tv/app`), stream key. The supervisor reads it, appends the key to the URL and redacts it from ffmpeg stderr before anything reaches the log or state (the ffmpeg command line is still visible in `ps`). `var/restream/state` (state, pid, since, last_error_at, last_error), `restream.log` (capped at 1 MB) and the temporary `ffmpeg.err` (0600) are written by the supervisor; `/admin` reads state and log on page load (no polling).
- `RESTREAM_SOURCE` is not stored in the repository: the production unit reads the optional `/etc/default/stream-restream` (root, 0600), and the script refuses to start without it. The Docker profile and the tests set the source explicitly.
- The push exists only while the stream is live: the loop waits for the publisher, reports a normal source end as `waiting`, reconnects on failure with a 2→5→10→30 s backoff and never auto-disables. Changing the URL/key restarts a running push. A blank key field keeps the saved key; enabling without any saved key is refused. Every write needs the admin session and CSRF.
- `includes/restream.php` owns defaults, validation, atomic save and state parsing (missing or unreadable files fall back to defaults; state older than 15 s is shown as stale/not running).
- `/admin` → Restream is available to the owner and the operator: toggle, URL, a read-only masked key (`live_…a1b2`), a separate replace-only key field (blank keeps the saved key), status, uptime, last error, log tail and a Refresh button that reloads the page. The full key is never rendered; a Danger action clears the key and disables restream while keeping the URL. Nothing is shown on the public page.
- Local parity: `make restream-up` runs the same script in the optional compose profile with source `rtmp://rtmp/live-123/main`; the local recorder also pulls RTMP, so `/admin` → Stream shows Playing clients on the stand.
- Tests: `tests/restream_config_test.php` (mask, validation, atomic 0600 write, state parsing) and `tests/restream_supervisor_test.sh` (HLS fixture → local `ffmpeg -listen 1` RTMP sink; disabled stays idle, enabled pushes, disabling stops, a normal source end is `waiting`, the key is redacted from errors, an unreachable target keeps retrying); `tests/admin_role_test.sh` covers the tab, permissions, masked key, replace/reset semantics and the Refresh markup.

## Key Directories

| Path | Purpose |
|---|---|
| `public_html/` | nginx document root; only `index.php` and static assets |
| `public_html/index.php` | Front controller: normalizes the path, applies the route table, returns 404 |
| `includes/` | PHP modules (`header.php`, chat/game token, store and rules) and page controllers in `includes/pages/`; all above the docroot |
| `public_html/assets/vendor/` | Committed Bootstrap and video.js CSS/JS |
| `public_html/assets/css/`, `public_html/assets/js/` | Site CSS (`cover.css`) and JS (`chat.js`, `live.js`) |
| `includes/pages/recordings.php` | 301 redirect for old `/recordings?file=` links; the archive is the offcanvas panel on `/` |
| `includes/pages/admin.php` | Admin UI (owner password or an events-manager operator cookie); `/admin` is a router route, no nav entry |
| `includes/pages/chat.php` | Chat JSON API (`history`, `auth`, `presence`, `post`) |
| `public_html/assets/js/chat.js` | Live-page chat client: history polling, silent SSO, composer, operator delete/purge |
| `public_html/assets/js/live.js` | Single-page player switching: live HLS vs recording, offcanvas, `?file=`, nav/title state |
| `includes/chat_token.php` | JWT verification, `stream_chat` cookie encode/decode and `chatOperatorActive()` |
| `includes/operator_http.php` | Signed events admin-access client (request body, signature, response validation) |
| `includes/chat_store.php` | JSONL chat store: retention, cap, tombstones, clear, rate limit, presence |
| `includes/pages/game.php` | Offline game shell (`/game/`) |
| `public_html/assets/game/` | Game styles and clients (`game.css`, `game.js`, `leaderboard.js`) |
| `includes/pages/game_api.php` | Game JSON API: public boards, run tokens, score submission, chat announcements |
| `includes/game_http.php` | Pure game rules: score check, day key, announcement text, public board rows |
| `includes/game_token.php` | Signed run tokens and atomic `secret` key publishing |
| `includes/game_store.php` | JSONL game store: today/alltime boards, run nonces, rate limits, audit log |
| `includes/pages/voting.php` | Live-voting JSON API: cached public state, the viewer’s votes, vote forwarding |
| `includes/voting_http.php` | Request signing, events payload validation, effective enable flag |
| `includes/voting_store.php` | Per-alias public state cache: TTL, stale grace, `voting.lock` |
| `public_html/assets/js/voting.js` | Voting client: popup, nav item, offcanvas list, polling, votes |
| `includes/restream.php` | Restream settings (`var/restream/config`), validation and state parsing |
| `includes/rtmp_stats.php` | nginx-rtmp stat fetch and parse for the `/admin` Stream tab (`127.0.0.1:8099/stat`) |
| `includes/viewer_count.php` | Shared HLS viewer-count read (hls-view-counter or page-ping) for `/api/stats` and Stream |
| `rec/` | Recording media above the docroot, served at `/rec/`; gitignored except `.gitkeep` |
| `var/` | Fallback viewer-counter state (`viewers.json`), chat state (`var/chat/`), game boards (`var/game/`), the voting cache (`var/voting/`) and restream config/state (`var/restream/`) above the docroot; gitignored |
| `site-config.php` | Untracked admin password, event alias and branding overrides (copy of `site-config.example.php`) |
| `deploy/production/` | Production systemd units (`stream-recorder`, `stream-restream`, `hls-view-counter`), their scripts and the `hls-view-counter` IP+UA patch |
| `media/` | Committed source media; `mf11.mp4` feeds the local test stream |
| `docker/php/` | PHP 8.5-FPM image |
| `docker/nginx/` | nginx image and `config/nginx.conf` |
| `docker/rtmp/` | Local nginx-rtmp ingest and stat sidecar (Alpine nginx + nginx-mod-rtmp) |
| `docker/stream/` | Alpine + ffmpeg publisher; waits for the RTMP sidecar, then pushes the test loop |
| `docker/recorder/` | Hourly ffmpeg recorder and local-only `record-cut` script |
| `docker/restream/` | Alpine + ffmpeg/bash image for the optional local restream profile |
| `Makefile`, `docker-compose.yml`, `.env.example` | Local Docker workflow |
| `.idea/` | Local IDE configuration, not tracked |

## Development Commands

There is no asset build or dependency installation step. Start the stack:

```bash
cp .env.example .env   # first run only
make up                # docker compose up --build -d
make logs              # follow all logs
make sh                # shell in the PHP container
make down              # stop containers
make record-cut        # finalize current fragment (local host only)
make stream-stop       # stop stream+recorder and remove HLS (offline test)
make stream-start      # start stream+recorder again
make admin-init        # create site-config.php + local write permissions
make restream-up       # start the optional local restream sidecar
make restream-down     # stop the local restream sidecar
```

The nginx container publishes `${STREAM_PORT:-80}:80`. `.env.example` sets
`STREAM_PORT=80`; an inline variable overrides it. When the events site already
occupies host port 80, start the stream stack on 8080:

```bash
STREAM_PORT=8080 docker compose up -d
```

Local chat testing needs both sites. Run the events repo on its usual
`http://localhost/` (port 80) and stream on `http://localhost:8080/`, then in
`site-config.php` set `chatEnabled` to `true`, `chatSsoSecret` to exactly the
same value as events `sso.chat_secret`, and `chatEventsUrl` to
`http://localhost` (no port). The URL must match the events issuer: events
signs `iss` with its `absolute_path`, which is `http://localhost` locally, and
`includes/pages/chat.php` compares it with `rtrim(chatEventsUrl, '/')`. Without the override
`const.php` keeps the default `https://events.retroscene.org`, so the token
issuer never matches and the production `/sso` rejects the
`http://localhost:8080` return URL. In the events `config.local.php`, the
`'sso'` block also needs `chat_origins` to contain `http://localhost:8080` and a
non-empty `chat_secret`; the tracked `config.local.php.example` already shows
the local shape (the merge is shallow, so repeat all `sso` keys).
Server-side operator checks run inside PHP-FPM, where `http://localhost` is the
PHP container itself; start the local stream with `OPERATOR_EVENTS_URL` set to
an events host reachable from that container (for a host `php -S` stand the
default `http://localhost` already works). Verify the
guest feed without logging in:

```bash
curl -s 'http://localhost:8080/api/chat?action=history&after_id=0'
# {"enabled":true,"epoch":"...","messages":[],"deleted":[]}
```

Then open the live page, use “Log in via events”, and post a message. Failure
semantics: an empty events `sso.chat_secret` makes `/api/sso/identity` return
`503 SSO is not configured`; a mismatched secret still returns `200` there,
but stream `/api/chat?action=auth` rejects the JWT with `400`, and the panel
stays visible because `chatEnabled` only requires a non-empty stream secret.
`401` from the identity API means the events user is not logged in or the account may not use chat (blocked, group, or unverified accounts get the same answer).
Without a non-empty stream `chatSsoSecret` the panel is hidden and `/api/chat`
returns `503`.

Inspect the test stream:

```bash
docker compose logs -f stream
curl -s http://127.0.0.1/hls/main.m3u8
ffprobe http://127.0.0.1/hls/main.m3u8
```

Force a recording rotation and inspect the result:

```bash
make record-cut
docker compose logs -f recorder
ls -lh rec/
ffprobe rec/<saved-file>.mp4
```

Validate compose, nginx, and PHP syntax:

```bash
docker compose config --quiet
docker compose exec -T nginx nginx -t
find includes public_html -name '*.php' -print0 | xargs -0 -n1 php -l && php -l router.php
```

The host has PHP 8.5 installed; alternatively lint inside the container:

```bash
docker compose exec php sh -c 'find /opt/www/includes /opt/www/public_html -name "*.php" -exec php -l {} \; && php -l /opt/www/router.php'
```

Run without Docker if needed:

```bash
php -S 127.0.0.1:8080 -t public_html router.php
```

`router.php` serves existing files directly and sends everything else to `public_html/index.php`, matching the nginx config. The `/rec/` alias and `/hls/` volume are nginx-only; everything else (pages, admin, API) works through the router.

Smoke-test routes after changes:

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/recordings  # 301 -> /
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/recordings/ # 301 -> /
curl -s http://127.0.0.1/api/stats
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/admin          # 200 login form (after make admin-init)
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/admin/         # 200
curl -s http://127.0.0.1/hls/main.m3u8
```

## Code Conventions & Common Patterns

- **Front controller:** every dynamic request is dispatched by `public_html/index.php`; the route table maps normalized paths to `includes/pages/*.php`. A new route is a PHP-only change: do not add nginx rewrites or location blocks for it.
- **Include contract:** set `$const`, `$pageTitle`, and `$activePage` (`live`) before including `includes/header.php`. Footer inclusion expects `$activePage`; it closes `<main>`, the container, `<body>`, and `<html>`. Put page-specific JS before the footer include.
- **Direct-access guards:** all PHP lives above `public_html/`, so nginx cannot serve it. Page controllers additionally start with `if (!defined('STREAM_ROUTER')) { http_response_code(404); exit; }`, so a direct include cannot run.
- **Shared code belongs in includes:** head assets, nav, active-link state, footer, player initialization, autoplay, and viewer polling are shared. Avoid reintroducing copies in the page files.
- **Config is a returned array:** `includes/const.php` does `return array(...)`; pages load it with `$const = include(__DIR__.'/../const.php');`. `header` is admin-controlled HTML and is echoed raw in `includes/header.php`; `titlePrefix` remains plain text and is escaped. Shared settings such as `hlsUrl` belong there. Branding overrides, the admin password, `chatEnabled`, `chatSsoSecret` and `eventAlias` come from the untracked `site-config.php` at the repo root; `includes/const.php` exposes only `titlePrefix`, `header`, `icon`, `iconLink`, `chatEventsUrl`, `eventAlias`, and the computed booleans `chatEnabled` and `votingEnabled` from it (`votingEnabled` is only the effective flag — the raw kill switch stays in `site-config.php`). `icon`/`iconLink` render the 32 px icon before the header; when only `iconLink` is set, the icon comes from that origin's `/assets/main/favicon/favicon-32x32.png`. The old `eventsUrl` key is still read as a fallback for `iconLink`. The secret itself must never reach `$const` or any response.
- **Deterministic filesystem paths:** use `__DIR__` for includes and media paths. Do not introduce CWD-relative paths.
- **Recordings routing:** the archive is the offcanvas on `/`; the router maps `/recordings[?file=]` to `includes/pages/recordings.php`, which 301-redirects to `/` or `/?file=<file>`. Do not recreate a `recordings/` directory. Route mapping lives only in `public_html/index.php`.
- **Media location:** `rec/` belongs above `public_html`. nginx maps `/rec/` with `root /opt/www`; `includes/pages/live.php` uses `dirname(__DIR__, 2).'/rec'`. Do not serve it by placing media back under the docroot.
- **Admin:** `includes/pages/admin.php` is standalone (own head, no shared nav/footer) and must stay out of navigation. It uses a PHP session for the owner, a CSRF token on every POST, `hash_equals()` for the owner password, and `htmlspecialchars()` on output. The owner role comes from the session; an operator is re-derived on every request from the signed `stream_chat` cookie (`adminOperatorFromCookie()`), and owner-only POST actions answer `403` for an operator. Mutations are POST/redirect/GET; recording deletion validates the name and `realpath()` inside `rec/` and only touches `*.mp4`. The Stream tab is read-only: it fetches `rtmp_stat` on page load and every value from the XML is untrusted and escaped with `adminEsc`.
- **Recording rotation:** the recorder loops ffmpeg with `-re -t $RECORD_INTERVAL` (default 3600 seconds), so automatic fragments follow wall time; keep `-re`, otherwise ffmpeg drains the HLS buffer and rotates too quickly. Manual `make record-cut` runs the script inside the recorder container via `docker compose exec`. There is no web control endpoint; nginx returns 404 for `/record/*`.
- **Recording names:** saved files are `test-YYYY-MM-DD-HH-MM-SS.mp4` in the host timezone. `formatName()` accepts an optional prefix and optional seconds, so keep both minute and second forms working.
- **Local vendor assets:** all page CSS/JS comes from `public_html/assets/vendor/`. No CDN links or SRI attributes remain. When upgrading, download the full distribution, commit it under `assets/vendor/`, and update the paths in `includes/header.php`.
- **CSS/JS cache busting:** app asset URLs carry `?v=filemtime` (`cover.css`, `chat.js`, `live.js`, game assets, admin CSS), and nginx serves `.css`/`.js` with `Cache-Control: no-cache`. A normal reload picks up edits; Ctrl+F5 is never required.
- **Autoplay:** the live `<video-js>` has `autoplay muted playsinline`; the footer tries `player.muted(false)` then `player.play()` in `player.ready()`, and falls back to muted playback plus unmute on the first pointer/key if the browser blocks unmuted autoplay. video.js's own `.vjs-error-display` modal is hidden; the offline panel is the single error state.
- **Offline invitation:** `includes/pages/live.php` renders `#offline-panel` as two stacked cards: `Stream is offline` with the optional `Watch latest recording` link, and a game card whose whole body is `<a id="offline-play" href="/game/">` (inline SVG blimp with a bobbing hull and a spinning four-blade propeller; both animations stop under `prefers-reduced-motion: reduce`) plus the `#offline-user` login/read-only line (hidden when the chat cookie is valid; `chat.js` re-syncs it on `showLogin`/`showComposer`, so it follows the chat state after logout and login). `/assets/js/live.js` intercepts only a plain activation (button 0, no Ctrl/Cmd/Shift/Alt) to open the lazy iframe; modified clicks follow the real href, and the card is the focus target restored by `closeGame()`. Compact rules at `max-width: 575.98px` shrink the cards so both fit the 16:9 frame at 320 px wide.
- **Chat colours:** the message body colour is a stable FNV-1a hash of the author name into 8 bright palette colours (`/assets/js/chat.js`); keep it deterministic across visits, and keep links inside a message at `color: inherit`. Tombstones ignore the colour and use the muted smaller style.
- **Chat day separators:** `chat.js` inserts one static `.chat-day-separator` before the first message of each local calendar day (browser timezone, the same zone as the visible `HH:MM`). The label is an absolute `Intl.DateTimeFormat(undefined, {day:'numeric', month:'long'})` date plus the year only when it differs from the current one, with a `pad()` numeric fallback; "today/yesterday" wording is never used. Per-message `HH:MM` and the full-date `title` stay unchanged. Separators live only in `#chat-messages` (never in the online list), are not clickable or quotable, and are reconciled locally by `syncDayBoundaries()` after each ordered insert, so a poll never rebuilds the feed; an epoch reset removes them together with the feed. A message arriving on a new day while the page is open opens a new separator. A feed that begins with today's messages shows no date at all; `syncFeedStart()` adds the label when an older message lands on top or the page is still open after midnight.
- **Viewer count and recording label:** the nav Live link shows `Live (N)` when the stream is available with a positive count, and plain `Live` when the count is zero or the stream is offline; `includes/pages/live.php` updates it from `/api/stats?live=1` only in live mode and refuses the fetch when `live.js` reports the stream absent. The `/admin` Stream tab reads the same value through `includes/viewer_count.php` (`hls-view-counter`, or the page-ping fallback). The number lives in `#nav-live-count` next to the label; CSS adds the parentheses on desktop, while on mobile it renders as a small number after the icon. While a recording plays, `/assets/js/live.js` leaves the link as plain `Live` and shows `Playing: <date>` on a green plate in the video's top-right corner. There is no separate status badge or `#stream-status` element.
- **Mobile layout (≤991.98px):** the header becomes one compact row (`padding: .5rem`, brand `1.25rem`, ellipsis via `.masthead-title`) with icon-only Live/Recordings (plus Voting when enabled) on the right and a 2px active bar; `[hls]` is hidden. With chat enabled (`html.has-chat`) the page is locked to the viewport (`overflow: hidden`, `.cover-container` at `100dvh`), the video keeps 16:9, and the chat fills the remaining height (absolute `.chat-panel`, no outer border, zero gap, full bleed); only `.chat-messages` scrolls and the composer stays at the bottom. A chat-less page keeps normal document flow. In landscape (width > height) the video and chat sit side by side again, with the chat at 38% / max 360px.
- **Chat quoting:** clicking a message name inserts `Name, ` into the composer; clicking a non-tombstone body inserts leading `> ` quote lines. Quotes render as a grey block with the matched author and scroll/highlight the source message on click; deleted messages are not quotable.
- **Chat security:** message text is untrusted. Render it with `textContent`/`adminEsc`, never `innerHTML`. Only `POST` may mutate chat state, and every POST requires a same-origin `Origin` plus `X-Requested-With: XMLHttpRequest`. The HMAC secret comes only from `site-config.php`; the events token is verified with `hash_equals`, and tampered or expired tokens are rejected.
- **Chat storage:** all mutations go through `includes/chat_store.php` (exclusive `flock`, `tmp` + `rename`); do not append or truncate `var/chat/` files directly. Readers never lock. `var/chat/` stays above the docroot.
- **Game storage:** all board mutations go through `includes/game_store.php` (exclusive `flock` on `game.lock`, `tmp` + `rename`); readers never lock and missing boards are empty. Run tokens come from `includes/game_token.php` (HMAC-SHA256, atomic `secret` publish); verify scores only through `gameScoreAllowed()`. `var/game/` stays above the docroot.
- **Voting storage:** the public state cache lives in `var/voting/state.json` and is owned by `includes/voting_store.php` (exclusive `flock` on `voting.lock`, `tmp` + `rename`); a failed upstream fetch also writes `var/voting/attempt.json` for the 2-second failure throttle. Never write these directly. The cache stores only the alias, timestamp and the validated public state — never `voted` or any user data. `var/voting/` stays above the docroot.
- **Restream storage:** `var/restream/config` is a three-line file (enabled, RTMP URL, key) written only by `/admin` through `restreamSave()` (atomic `tmp` + `rename`, 0600) and read by `deploy/production/stream-restream.sh`; never write it by hand. The supervisor writes `state` and `restream.log`; `/admin` only reads them. The full stream key must not appear in logs, `state`, HTML/JSON or the admin page; only the server-side mask is rendered. `var/restream/` stays above the docroot.
- **Voting security:** events text is untrusted; render it with `textContent`, and accept a screenshot URL only when it matches `^https?://`. Every events call carries a fresh `ts` and an HMAC-SHA256 signature (`votingSign()`); the shared secret stays in `site-config.php`. A vote POST requires the same-origin `Origin` plus `X-Requested-With: XMLHttpRequest`, and identity comes only from the `stream_chat` cookie.
- **Game visuals:** the canvas has a black sky; the distant skyline uses the old `#0b1020` silhouette, obstacle buildings keep the bright Spectrum blue, the ground is grey paving tiles with random missing stones, and the 15 ZX Spectrum colours remain for the blimp body, windows, HUD and accents (the propeller disc is the only dark-grey element). All canvas text uses the authentic ZX Spectrum 48K ROM 8×8 character set (8 px cell advance), which is ASCII-only. The blimp propeller is a side-view spinning disc: a 7 px-wide dark grey (`#4a4a4a`) ellipse (11 px tall) with four white blades at 90° that step 30° per sprite frame at `PROP_FPS` 28 (840°/s, the same angular speed as the earlier two-blade 60°/14 fps setup; 60° steps alias into a backwards wobble with four blades). The blades reach 1 px past the rim; the block sits 2 px left of the nose and carries a 2 px black outline so the blades never merge with the white hull. It winds down for 0.6 s after a crash and freezes on pause. The menu has no subtitle: `PRESS SPACE TO FLY` blinks midway between the title and the TODAY panel (`MENU_BOARD_TOP` 98), and the bobbing blimp is vertically centred on that text, 20 px to its left. The leaderboard panels have a dark-grey border; the active TODAY/ALL TIME tab is black on bright yellow, the signed-in player's top-10 row is yellow, and the TODAY date uses ZX magenta `#D700D7`. Board rows show up to 24 transliterated name characters; the compact menu/crash top-5 uses 12–14. Alpha is used only in `dim()` overlays for menu, paused, dead, and leaderboard screens; no gradients or background decoration. The logical canvas stays 320×180 with integer upscaling.
- **Game controls:** `L` and `M` are matched by `e.code` (`KeyL`/`KeyM`), so they work in both Russian and English keyboard layouts. A `pointerdown` on the canvas calls `window.focus()` after `preventDefault()`, so a click on the game takes keyboard focus back from the parent page (the chat composer otherwise keeps it, and `L`/`M`/`Esc` stay dead until the game is reopened). After `CRASHED`, `Space`/click are ignored for 2 s (`RESTART_DELAY`) and the `SPACE / CLICK - AGAIN` prompt appears only when the pause ends; `L`/`M`/`Esc` stay active. Canvas names and `gameTitle` are transliterated to Latin because the ZX Spectrum 8×8 font is ASCII-only; HTML, admin and chat keep the original Cyrillic. The menu footer reads `M SOUND ON`/`M SOUND OFF` with `ON`/`OFF` in bright yellow; pressing `M` toggles sound without a toast. The gameplay hints say `SPACE / CLICK TO FLAP` and `SPACE / CLICK - AGAIN`.
- **No name prompt:** the game never asks for or stores a user-supplied name. Identity is the `stream_chat` cookie only; the display name comes from the chat session and the title from `gameTitle` (plain text, max 32 characters).
- **Naming:** camelCase PHP/JS functions and config keys (`formatName`, `titlePrefix`, `hlsUrl`, `updateNumViewers`); short PHP variables (`$const`, `$files`, `$file`, `$f`, `$recDir`, `$activePage`). No namespaces, classes, types, or `strict_types`, except the typed parameter and return signatures in the chat, game and voting modules (`includes/chat_token.php`, `includes/chat_store.php`, `includes/chat_http.php`, `includes/pages/chat.php`, `includes/game_http.php`, `includes/game_token.php`, `includes/game_store.php`, `includes/pages/game_api.php`, `includes/voting_http.php`, `includes/voting_store.php`, `includes/pages/voting.php`, `includes/rtmp_stats.php`, `includes/viewer_count.php`), which are an accepted exception.
- **Recordings list:** `includes/pages/live.php` scans `rec/`, sorts newest first, filters files newer than 5 seconds (in-progress recording), and renders them into the offcanvas; `/assets/js/live.js` reuses `data-file`/`data-title` to swap the player source and URL; each list item's `href` is the real `/rec/<file>` URL (with `download`), so it can be copied or opened in a new tab while a normal click still switches the player.
- **Recording listing:** `array_filter` excludes dotfiles, directories, and files modified in the last 5 seconds (the in-progress recording), then `array_values` reindexes. Keep this behavior when touching the scan logic.
- **Raw output:** values are echoed without `htmlspecialchars`/`urlencode`. Keep edits minimal, but do not introduce new unescaped request or filename data.
- **No error-handling framework:** `includes/pages/stats.php` falls back to the page-ping counter when the `hls-view-counter` backend fails, and returns a zero count if its fallback state file cannot be opened; it does not propagate warnings.
- **Paths and routing:** public URLs are root-absolute (`/assets/css/cover.css`, `/assets/js/chat.js`, `/assets/js/live.js`, `/rec/<file>`, `/hls/main.m3u8`), so nginx must serve `public_html/` at the domain root. The only dynamic nginx rules are `location = /index.php`, `location / { try_files $uri /index.php$is_args$args; }` and a `location ~ \.php$ { return 404; }` guard that prevents serving PHP source if a stray file lands in the docroot; `/rec/` and `/hls/` are separate static locations. New routes never require an nginx change.
- **No BOM:** pages and includes are UTF-8 without a BOM; do not reintroduce one before `<?php`.
- **Formatting:** indentation is mixed; tracked files are executable (`100755`). Match surrounding style and keep diffs small.

## Important Files

| File | Role |
|---|---|
| `public_html/index.php` | Front controller: route table, trailing-slash normalization, plain-text 404 |
| `includes/pages/live.php` | Live page: player, chat panel, voting popup and offcanvas, recordings offcanvas, offline game invitation, `?file=` validation |
| `includes/pages/recordings.php` | 301 redirect from old `/recordings[?file=]` links to `/` |
| `includes/header.php` | Shared head, local asset links, nav, `<main>` opening |
| `includes/pages/stats.php` | Live viewer counter (hls-view-counter primary, page-ping fallback) |
| `includes/viewer_count.php` | Shared viewer-count read used by `/api/stats` and the Stream tab |
| `includes/pages/chat.php` | Chat JSON API: public history, SSO token exchange, posting |
| `public_html/assets/js/chat.js` | Live-page chat client: silent SSO, incremental feed, composer |
| `includes/chat_token.php` | JWT verification and signed `stream_chat` cookie helpers, including the operator grant |
| `includes/operator_http.php` | Events admin-access client: canonical body, HMAC, fail-closed response parsing |
| `includes/chat_store.php` | JSONL store, retention, cap, tombstones, clear, rate limit |
| `includes/pages/game.php` | Game shell: canvas, config injection, guest/signed-in status line |
| `includes/pages/game_api.php` | Game JSON API: boards, run start, score submission, announcements |
| `public_html/assets/game/game.js` | ZEPPELIN RUN game: ZX palette rendering, gameplay, leaderboard tabs |
| `public_html/assets/game/leaderboard.js` | Leaderboard client: boards polling, TODAY/ALL TIME tabs, result toast |
| `includes/game_http.php` | Pure rules: score check, day key, announcement text, public rows |
| `includes/game_token.php` | Signed run tokens and atomic `secret` key publishing |
| `includes/game_store.php` | JSONL boards, run nonces, rate limits, 30-day prune, audit log |
| `includes/pages/voting.php` | Voting JSON API: public state, own votes, vote forwarding |
| `includes/voting_http.php` | Voting request signing, events payload validation, enable flag |
| `includes/voting_store.php` | Per-alias public state cache, stale grace, fetch lock |
| `public_html/assets/js/voting.js` | Voting client: popup, nav item, offcanvas, polling, votes |
| `includes/restream.php` | Restream defaults, validation, atomic config save and state parsing |
| `includes/rtmp_stats.php` | nginx-rtmp stat fetch (`127.0.0.1:8099/stat`), plain-string XML parsing, load status |
| `deploy/production/stream-restream.sh` | Restream supervisor: waits for the live RTMP, pushes `-c copy` with backoff, writes state/log |
| `deploy/production/stream-restream.service` | Production systemd unit for the restream |
| `tests/chat_token_test.php` | TAP-style tests for token and cookie helpers |
| `tests/chat_store_test.php` | TAP-style tests for the JSONL store and rate limit |
| `tests/chat_presence_test.php` | TAP-style tests for presence TTL, cap, coalescing and repair |
| `tests/operator_http_test.php` | TAP-style tests for the admin-access client and its signature |
| `tests/operator_api_test.sh` | Operator grant and chat delete/purge through auth/history/presence with a stub events endpoint |
| `tests/chat_moderation_test.sh` | Headless CDP: a viewer has no controls; an operator deletes, names the tombstone and purges |
| `tests/game_http_test.php` | TAP-style tests for the score rule and announcement wording |
| `tests/game_store_test.php` | TAP-style tests for the board store and prune |
| `tests/game_token_test.php` | TAP-style tests for run tokens and nonce consumption |
| `tests/voting_http_test.php` | TAP-style tests for signing, payload validation and the enable flag |
| `tests/voting_store_test.php` | TAP-style tests for the state cache: TTL, stale grace, alias isolation |
| `tests/chat_api_test.sh` | Chat API smoke: heartbeat, `online`, `me`, posting updates `last_post` |
| `tests/chat_day_separator_test.sh` | Headless feed day separators: one per local day, labels, today-start suppression, same-day dedupe, epoch rebuild, online list |
| `tests/router_test.sh` | Route table: 200/301/404, old URLs gone, static assets bypass the router |
| `tests/admin_role_test.sh` | Admin roles, tab order, Stream tab rendering, Chat removal, Settings Clear chat, Game alltime restrictions, login/logout |
| `tests/voting_markup_test.sh` | Voting markup and config on enabled/disabled pages |
| `tests/voting_ui_test.sh` | Headless popup, pill/card, offcanvas suspension and announcement priority |
| `tests/voting_api_test.sh` | `/api/voting` cache, origin, auth, vote forwarding and disabled mode |
| `tests/restream_config_test.php` | TAP-style tests for restream validation, atomic 0600 save and state parsing |
| `tests/rtmp_stats_test.php` | TAP-style tests for rtmp_stat parsing, units and load/disabled states |
| `tests/viewer_count_test.php` | TAP-style tests for backend/page-ping counts, the 60 s window and fallback |
| `tests/restream_supervisor_test.sh` | Supervisor smoke: HLS fixture → local RTMP sink, disable, retry and key secrecy |
| `deploy/production/hls-view-counter.service` | Production systemd unit for the HLS view counter |
| `deploy/production/hls-view-counter-ip-ua.patch` | Patch switching the counter key from IP to IP + User-Agent |
| `includes/const.php` | Branding defaults, `hlsUrl`, `chatEventsUrl`, `gameTitle`, `gameDayTimezone`, `eventAlias`; merges overrides and computes `chatEnabled` and the effective `votingEnabled` from `site-config.php` |
| `includes/pages/admin.php` | Admin UI: owner login or events-operator cookie, branding, recording deletion, chat, game, voting and restream management, owner-only Settings (event alias and chat toggle) |
| `includes/format.php` | Shared `formatName()` recording-name formatter |
| `site-config.example.php` | Template for the untracked root config (password, branding, `icon`/`iconLink`, game title/timezone, event alias and voting kill switch, chat toggle and secret) |
| `public_html/assets/vendor/` | Bootstrap 5.3.9, video.js 8.24.2 |
| `public_html/assets/css/cover.css` | Site styling (Bootstrap Cover plus custom classes) |
| `public_html/favicon.ico` | Site icon |
| `rec/` | Recording media above the docroot; `.gitkeep` keeps the directory |
| `media/mf11.mp4` | Looping source for the local test stream (960×540, H.264/AAC) |
| `docker/stream/Dockerfile` | Alpine image with ffmpeg and the RTMP wait/publish entrypoint |
| `docker/stream/entrypoint.sh` | Waits for `http://rtmp:8099/stat`, then `exec ffmpeg` |
| `docker/rtmp/Dockerfile` | Alpine nginx + `nginx-mod-rtmp` image for the local RTMP ingest |
| `docker/rtmp/nginx.conf` | Local `rtmp {}` app `live-123`, HLS to `/hls`, stat on `:8099` |
| `docker/recorder/Dockerfile` | Alpine image with ffmpeg and the local cut script |
| `docker/recorder/entrypoint.sh` | Hourly recording loop; local source is RTMP |
| `docker/recorder/record-cut.sh` | Local-only CLI used by `make record-cut` |
| `docker/restream/Dockerfile` | Alpine image for the optional local restream sidecar (script bind-mounted) |
| `docker/nginx/config/nginx.conf` | Docroot, front-controller fallback, `/rec/`, `/hls/` |
| `docker/php/Dockerfile` | PHP 8.5-FPM image and `allow_url_fopen` setting |
| `docker-compose.yml` | nginx (`${STREAM_PORT:-80}:80`), PHP, `rtmp`, stream, and recorder services; bind mounts; `hls-data` volume |
| `Makefile` | `up`, `down`, `logs`, `sh`, `record-cut`, `stream-stop`, `stream-start`, `admin-init`, `help` targets |
| `.gitignore` | Ignores `.env`, `.idea`, `.vscode`, and `rec/*` except `.gitkeep` |

## Runtime/Tooling Preferences

- **Docker:** required local runtime; Compose uses `nginx:alpine`, `php:8.5-fpm`, a locally built `alpine:3.22` + ffmpeg publisher, and a locally built `alpine:3.22` + nginx + `nginx-mod-rtmp` sidecar. The project root mounts at `/opt/www`; `hls-data` mounts at `/hls` (rtmp) and `/opt/hls` (nginx).
- **PHP:** 8.5 locally and in the container. No declared version constraint in code; syntax remains old-style and compatible with ancient PHP, but PHP 8 behavior is what is exercised.
- **PHP settings:** `allow_url_fopen=On` is set in the image; `includes/pages/stats.php` uses it to fetch `http://127.0.0.1:9966/views`. No database, mbstring, or `xsl` extension is needed: chat length checks use `mb_strlen` when present and fall back to `preg_match_all('//u')`; the admin page uses core PHP sessions (default save path, `/tmp` in the Docker image).
- **Frontend:** fully local assets; no CDN. Page scripts are vanilla JS (no jQuery). Bootstrap 5.3.9 CSS is loaded on every page, along with its bundle JS (no page currently uses a JS component). video.js is pinned to 8.24.2 because it ships the classic UMD `dist/video.min.js` build the pages use.
- **Autoplay policy:** the player attempts unmuted autoplay first; if the browser blocks it, it falls back to muted playback and unmutes on the first pointer/key gesture.
- **Streaming:** the local `stream` container publishes continuously to `rtmp://rtmp/live-123/main`; the `rtmp` sidecar writes HLS at 960×540, ~29.97 fps, 2-second segments, 6-segment window, and serves `rtmp_stat` on the internal `:8099`.
- **Recorder:** Alpine ffmpeg; the local recorder pulls the RTMP sidecar (production pulls HLS) with `-t $RECORD_INTERVAL` (default 3600), `-c copy`, and `+faststart`. It mounts `${WWW_ROOT}/rec` at `/rec`, uses the host `/etc/localtime`, and depends on `rtmp` locally. It exposes no network port.
- **Manual rotation:** local-only via `docker compose exec -T recorder /usr/local/bin/record-cut` (wrapped by `make record-cut`). Live/offline testing is local-only via `make stream-stop` (stops stream+recorder and removes HLS) and `make stream-start`. nginx explicitly returns 404 for `/record/*`; there is no HTTP control endpoint.
- **Automatic rotation:** `ffmpeg -t` stops the current recording after `RECORD_INTERVAL` seconds, the loop saves it, and a new recording starts immediately.
- **Ports:** nginx publishes `${STREAM_PORT:-80}:80` (default 80, `STREAM_PORT=8080` when events runs on host port 80). Production runs `hls-view-counter` on `127.0.0.1:9966`; Docker local has no such backend and uses the page-ping fallback (`var/viewers.json`).
- **Package manager:** none for the app. Do not assume `composer install` or `npm install` applies; vendored frontend files are committed directly.
- **Compose env:** `.env` is ignored; copy it from `.env.example`. `STREAM_PORT` is the host port for nginx (default 80), `WWW_ROOT` controls the bind-mount source and media path, and `RECORD_INTERVAL` is the automatic rotation interval in seconds (default 3600).

## Testing & QA

- **No CI or test framework.** There is no PHPUnit/Pest/Codeception and no coverage configuration. Twelve plain-PHP TAP-style test files live in `tests/` (four chat, three game, two voting, one restream, one rtmp stats, one viewers); run them with `php tests/<name>.php`. Shell tests cover the game store concurrency, the game and chat APIs, chat moderation and day separators, routing, role checks, a headless-Chromium game smoke, the offline panel, the voting markup/UI/API suites, and the restream supervisor. Other checks are `php -l`, `node --check`, route checks, and stream probes.
- **Syntax check after edits:**
  ```bash
  find includes public_html -name '*.php' -print0 | xargs -0 -n1 php -l && php -l router.php
  ```
- **Chat tests:**
  ```bash
  php tests/chat_token_test.php
  php tests/chat_store_test.php
  php tests/chat_http_test.php
  php tests/chat_presence_test.php
  php tests/operator_http_test.php
  ```
  All four print TAP `ok` lines and exit non-zero on failure. `bash tests/chat_api_test.sh` checks the heartbeat and `online` payload through `php -S`; it skips without `chatEnabled` and `chatSsoSecret`. `bash tests/chat_day_separator_test.sh` seeds a temporary `CHAT_DATA_DIR` and drives headless Chromium over the day separators (one per local day, label format, same-day dedupe, epoch rebuild, the online list); it skips without `chromium`.
- **Game tests:**
  ```bash
  php tests/game_http_test.php            # score rule and announcement wording
  php tests/game_store_test.php           # boards, best-per-uid, prune, fail-closed
  php tests/game_token_test.php           # run tokens, secret, nonce consumption
  ROOT="$PWD" bash tests/game_store_concurrency.sh   # 20 parallel writers keep 20 rows
  bash tests/game_api_test.sh             # API smoke via php -S; skips without chatSsoSecret
  bash tests/game_smoke.sh                # /game/ render + headless Chromium canvas/screenshot
  bash tests/game_input_test.sh           # canvas focus restore + 2 s crash pause
  bash tests/offline_panel_test.sh        # two-card panel, lazy iframe hooks and nav icons
  bash tests/router_test.sh               # route table, redirects, 404, static passthrough
  bash tests/admin_role_test.sh           # owner/operator roles via STREAM_ADMIN_CONFIG
  bash tests/operator_api_test.sh         # operator grant, revocation and unreachable events
  ```
  `game_smoke.sh`, `game_input_test.sh` and `offline_panel_test.sh` need `chromium` (and `game_smoke.sh` also PIL for the screenshot check). The score rule is deliberately loose: `gameScoreAllowed()` accepts multiples of 10 for runs of at least 3 seconds up to `20 × elapsed + 50`; the API allows 60 starts per hour per user id and 20 submissions per minute per IP.
- **Voting tests:**
  ```bash
  php tests/voting_http_test.php          # signing, payload validation, enable flag
  php tests/voting_store_test.php         # cache TTL, stale grace, alias isolation
  bash tests/voting_markup_test.sh        # nav/popup/offcanvas markup and client config
  bash tests/voting_ui_test.sh            # headless popup: card, pill, suspension, announcement
  bash tests/voting_api_test.sh           # /api/voting cache, origin, auth, vote forwarding, disabled
  ```
  The three shell suites boot throwaway `php -S` servers with a temporary `STREAM_CONFIG` and need no local stand or database. `voting_api_test.sh` uses a stub events server that verifies the HMAC; `voting_ui_test.sh` uses a scenario stub without signature verification; `voting_markup_test.sh` has no events stub. `voting_ui_test.sh` uses `chromium` (`CHROMIUM=/path/to/chromium` overrides the binary).
- **Restream tests:**
  ```bash
  php tests/restream_config_test.php      # validation, atomic 0600 save, state parsing
  bash tests/restream_supervisor_test.sh  # HLS -> local RTMP sink, disable, retry, key secrecy
  ```
  The shell suite needs `ffmpeg` (it skips without it) and boots a throwaway `php -S` HLS origin plus `ffmpeg -listen 1` as the RTMP sink; no nginx or Twitch access is required. `bash tests/admin_role_test.sh` also covers the tab order, the Stream tab, Chat removal, Settings Clear chat, Game alltime restrictions, the login layout and the logout marker.
- **RTMP stats test:**
  ```bash
  php tests/rtmp_stats_test.php           # stat XML parse, ms→s, bitrate units, load/disabled states
  ```
  `bash tests/admin_role_test.sh` also checks the `Stream` tab position, owner/operator visibility, the rendered publisher and playing rows, and the unavailable/invalid endpoint messages through `RTMP_STAT_URL=file://…`.
- **Viewer count test:**
  ```bash
  php tests/viewer_count_test.php         # backend/page-ping parsing, 60 s window, fallback
  ```
  `bash tests/admin_role_test.sh` also renders a fresh `VIEWERS_FILE` entry and asserts `HLS viewers: 1` and the fallback source label.
- **JavaScript syntax:**
  ```bash
  node --check public_html/assets/js/chat.js
  node --check public_html/assets/js/live.js
  node --check public_html/assets/js/voting.js
  node --check public_html/assets/game/game.js
  node --check public_html/assets/game/leaderboard.js
  ```
- **Docker smoke test after edits:**
  ```bash
  make up
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/            # 200
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/recordings  # 301
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/recordings/ # 301
  curl -s http://127.0.0.1/api/stats                                    # {"streams":{"main":N}}
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/admin          # 200 login form (after make admin-init)
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/admin/         # 200
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/rec/missing.mp4  # 404
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/includes/header.php  # 404 (PHP lives above the docroot)
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/game/             # 200
  curl -s http://127.0.0.1/api/game?action=boards                       # {"ok":true,...}
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/api/game     # 400 JSON, not 404
  curl -s http://127.0.0.1/api/voting                                   # enabled JSON, or 503 when voting is off
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/api/voting?action=mine  # 401 as a guest
  curl -s http://127.0.0.1/hls/main.m3u8                                # #EXTM3U playlist
  curl -s 'http://127.0.0.1/api/chat?action=history&after_id=0'         # enabled JSON, or 503 when chat is off
  curl -s -o /dev/null -w '%{http_code}\n' -X POST http://127.0.0.1/api/chat?action=post  # 403 without Origin/XHR while chat is enabled; 503 first when disabled
  ```
- **Local assets:**
  ```bash
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/assets/vendor/videojs/video-8.24.2.min.js
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/assets/vendor/bootstrap/bootstrap-5.3.9.min.css
  ```
- **Autoplay check:** in a browser, the live page should attempt unmuted playback and fall back to muted if the browser blocks it; either way `video.paused === false` and `currentTime` advances. A headless Chromium check usually reports `video.muted === true` because headless autoplay policies block sound; `player.readyState` reaches 4.
- **Recording rotation check (manual, local only):**
  ```bash
  make record-cut
  # rotated: test-YYYY-MM-DD-HH-MM-SS.mp4
  ls -lh rec/*.mp4
  ffprobe rec/<saved-file>.mp4
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/rec/<saved-file>.mp4  # 200
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/record/rotate       # 404
  ```
  A rotated file must be non-empty, decode without errors, and be listed in the Recordings offcanvas on `/`. The recorder starts the next fragment after finalizing the current one.
- **Automatic rotation check:** temporarily override the interval and restart only the recorder; expect a new file roughly every interval, then restore the hourly default:
  ```bash
  RECORD_INTERVAL=5 docker compose up -d --no-deps recorder
  sleep 20
  ls -lt rec/*.mp4
  docker compose up -d --no-deps recorder   # back to RECORD_INTERVAL=3600 from .env
  rm -f rec/*.mp4
  ```
  With `-re` in place, files appear roughly every 5 seconds; without it they appear too fast because ffmpeg consumes buffered HLS.
- **Manual QA checklist:**
  1. `/` returns 200; title/header come from `const.php`; player and HLS nav link use `/hls/main.m3u8`; the player attempts unmuted autoplay and falls back to muted if blocked; the nav reads `Live (N)` with a positive live viewer count and plain `Live` at zero or while the stream is offline. There is no separate status badge. With `/hls/main.m3u8` returning 404 the player pauses, the two-card offline panel appears (`Stream is offline` with `Watch latest recording`, and the `Play <gameTitle>` blimp link), `Watch latest recording` switches to the newest rec file, and clicking the game card animates the blimp and opens the game; when the playlist returns the overlay disappears and live playback resumes.
  2. The live player continues past the 141-second source duration, proving the ffmpeg loop.
  3. `/` is the only navigation page (`/game/` is the iframe shell, `/admin` the direct admin); the header nav switches between Live and Recordings, the Recordings link opens the right offcanvas listing files from `rec/` (newest first), clicking a recording swaps the source and updates `document.title`/URL (`/?file=…`) without reload, and Live returns to HLS at `/`. `/recordings` and `/recordings?file=…` return 301 to `/?file=…`; an empty `rec/` shows “No recordings found” in the offcanvas.
  4. For listing/media QA, use prefixed samples such as `rec/test-2025-01-04-15-30.mp4` or `rec/test-2025-01-04-15-30-45.mp4` and remove them afterward. `formatName()` accepts an optional prefix and optional seconds; names without a prefix still parse when they contain the full date/time.
  5. Deleting `rec/` is a known failure on PHP 8 (`HTTP 500`, `array_diff()` TypeError), not a valid empty state.
  6. With `make admin-init`, `/admin` returns 200 with a login form; a wrong password is rejected with ~1 s delay; the right one shows Stream, Restream, Recordings, Voting, Game, Branding and Settings in that order, with no Chat tab; saving changes `/` (`titlePrefix` escaped, `header` accepts HTML up to 1000 characters, `icon` accepts an http(s) URL or root-relative path, `iconLink` must be http(s) or empty; the icon is rendered before the header); deleting a recording removes it from `rec/` and the offcanvas; `Delete all` leaves only `.gitkeep`; a POST without a valid CSRF token returns 403. A user who manages the configured `eventAlias` in events and logs in to the chat becomes an operator: `/admin` opens on the signed chat cookie without a password, with Stream + Restream + Recordings + Voting + Game, editable Branding and no Settings; ``chat_toggle`, `save_settings` and `chat_clear` return 403, `save` cannot change the alias, and `game_delete` for All time returns 403. The login screen puts the events block first and a collapsed Full access block second; the header shows `Logged as administrator` or the events name. Logout keeps the events session, sets the local logout marker and requires a fresh stream login. The owner sets `eventAlias` and toggles the chat in Settings.
  7. Chat with a matching secret: the panel appears on `/`; a guest sees history and the “Log in via events” link; after logging in on events the composer appears without a manual reload; a posted message shows for other browsers within ~3 s; Enter sends and Shift+Enter inserts a newline; a second message within 2 s is rejected; an operator deletes it in the live chat and the feed shows `Message deleted by <name>`; a service message disappears immediately; “Clear chat” in Settings empties every client after the next poll; with chat disabled the panel disappears and `/api/chat` returns 503; the composer stops at 256 characters; the nav shows plain `Live` and `Playing: <date>` appears on a green plate over the video while a recording plays; returning to Live restores `Live (N)`, and recording viewers are not counted as live viewers.
  8. With the stream stopped, `/` shows two stacked cards: `Stream is offline` with the latest-recording link, and the `Play <gameTitle>` blimp link with the guest login/read-only line; a plain click or Enter loads the game iframe (autofocused, sound on, `M` toggles it, `Esc`/`P` pause, `L` opens the leaderboard tabs, `Tab`/arrows switch TODAY/ALL TIME), while Ctrl/Cmd-click on the card opens `/game/` in a new tab. A guest result shows `LOG IN TO SAVE` and stores nothing; after an events login a saved run appears on both boards, the crash screen shows its ranks, and any improved run posts one `🏆` system chat message — gold for #1, silver for other places. Closing and reopening keeps the paused run; when the stream returns the “Stream is live” banner appears at the top-left of the frame (also over a recording) and Watch live closes the game and plays HLS. In `/admin` the Game tab deletes a row, clears a board, and lists audit lines, and the Branding `gameTitle` changes the panel, game menu and announcement author.
  9. Voting QA needs `chatEnabled`, `chatSsoSecret` and a valid `eventAlias` pointing at an event with open works. With the stream live, the `Voting` nav item appears once the state reports open; the popup shows the work marked as current in events (or the `COMING UP`/`COMPO END` plaque while no work is current), and a guest sees its card with `Log in via events` and no vote buttons. After an events login, clicking a scale value sends `POST /api/voting?action=vote`, the current work's scale marks the chosen value, and clicking the same value again clears the vote; the offcanvas lists every open position with a `CURRENT` badge, including service categories. The close button or a vote hides the card until the current work changes, and a new current reopens it. The popup must hide while the Recordings or Voting offcanvas is open, while a recording plays, while the stream is offline and in fullscreen; on a phone the card is full when the chat column is at least 360 px wide and a compact pill below that, tapping it expands the card. `Disable voting` in `/admin` → Voting makes the nav, popup and `/api/voting` disappear (`503`).
- **Coverage expectations:** no coverage measurement. The files under `tests/` are the only automated tests.
- **Manual restream check:** with the stream live and a saved key, enabling `/admin` → Restream changes the status to `Restreaming` and the target receives the feed; disabling stops ffmpeg within seconds (`Disabled`); a blank key field keeps the saved key, while enabling without any saved key is refused with `Set a stream key first.`; **Clear key & disable restream** clears the key, disables the restream and keeps the URL; a wrong key produces `Error` with the ffmpeg line and the loop keeps retrying; the full key never appears in the admin HTML, `var/restream/state` or the log.
