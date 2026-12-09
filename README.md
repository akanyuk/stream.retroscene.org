# stream.retroscene.org

Seasonal live-stream portal for retroscene demo parties: a single-page live HLS player with chat, live voting, a recordings offcanvas, viewer counter, and a direct-link admin (`/admin`). The Docker setup also runs a local nginx-rtmp sidecar fed by a looping test publisher, so the live page and the `/admin` Stream tab work locally without production RTMP ingest.

## Stack

- PHP 8.5-FPM
- nginx
- ffmpeg + nginx-rtmp (local test ingest and HLS)
- recorder (hourly fragments; manual cut only from the local host)
- Docker Compose

All frontend dependencies are committed under `public_html/assets/vendor/` (Bootstrap 5.3.9, video.js 8.24.2). The pages make no CDN requests.

## Layout

```text
public_html/                 nginx document root
  index.php                  front controller: route table and plain 404
  assets/                    css, js, vendor assets and game clients
  favicon.ico
includes/                    PHP code above the docroot
  const.php                  branding defaults and HLS URL
  header.php                 shared head, nav, and <main> opening
  pages/live.php             live page: player, chat, voting, recordings offcanvas
  pages/admin.php            admin UI (URL: /admin, no navigation link)
  pages/chat.php             chat JSON API (/api/chat)
  pages/stats.php            viewer counter (/api/stats)
  viewer_count.php           shared viewer-count read for /api/stats and Stream
  pages/game.php             offline ZEPPELIN RUN shell (/game/)
  pages/game_api.php         game leaderboard API (/api/game)
  pages/voting.php           live-voting API (/api/voting)
  pages/recordings.php       301 redirect for old /recordings links
  chat_*.php, game_*.php     token, store and rules modules
  voting_*.php               voting signing, payload checks, state cache
  restream.php               restream settings and state (var/restream/)
  rtmp_stats.php             nginx-rtmp stat fetch/parse for the /admin Stream tab
router.php                   dev router for php -S (outside the docroot)
site-config.php              admin password, event alias + branding overrides (untracked)
site-config.example.php      template for site-config.php
rec/                         recording media above the docroot (served at /rec/)
var/viewers.json             fallback viewer-counter state (gitignored)
var/game/                    game leaderboards, run tokens, audit log (gitignored)
var/voting/                  cached public live-voting state (gitignored)
var/restream/                restream config (0600), state and log (gitignored)
deploy/production/           production units, scripts, hls-view-counter patch
media/mf11.mp4               looping source for the local test stream
docker/php/                  PHP 8.5-FPM image
docker/nginx/                nginx image and config
docker/rtmp/                 local nginx-rtmp ingest + stat sidecar
docker/stream/               ffmpeg publisher for the local RTMP test loop
docker/recorder/             hourly ffmpeg recorder and local-only record-cut script
docker/restream/             optional local restream sidecar image
docker-compose.yml
Makefile
```

## Run

Requirements: Docker with the Compose plugin and `make`.

```bash
cp .env.example .env
make up
```

Open <http://localhost/> after a few seconds; the test stream needs a moment to write its first HLS segments. The live player attempts unmuted autoplay and falls back to muted playback (unmuting on the first click/key) when the browser blocks sound.

```bash
make down   # stop containers
make logs   # follow logs
make sh     # shell in the PHP container
make record-cut  # force-save current fragment (local host only)
make stream-stop   # stop stream/recorder and remove HLS (offline test)
make stream-start  # start stream/recorder again
make admin-init  # create site-config.php and local write access
make help   # list targets
```

## Publishing the stream

Production ingest is RTMP only: `rtmp://stream.retroscene.org/<app>`, stream key `<stream-key>`. nginx-rtmp does not transcode, so publish H.264 + AAC and keep a **1-second keyframe interval**. The server cuts 1-second HLS segments on keyframes, and a 2-second GOP silently doubles the viewer latency.

### OBS Studio

- **Settings → Stream:** Service `Custom`, Server `rtmp://stream.retroscene.org/<app>`, Stream key `<stream-key>`.
- **Settings → Output → Output Mode Advanced → Streaming:** encoder `x264`, Rate Control `CBR`, Bitrate about `6000 Kbps`, Keyframe Interval `1`, CPU Usage Preset `veryfast` (or `faster`), Profile `high`, Tune `zerolatency`, Max B-frames `0`.
- **Settings → Video:** 1920×1080 at 30 or 60 fps.
- **Settings → Advanced:** leave Stream Delay off; it adds latency before the protocol and the server cannot remove it.
- Audio: AAC, 48 kHz, 128–160 Kbps.

### ffmpeg

```bash
ffmpeg -re -i input.mp4 \
  -c:v libx264 -preset veryfast -tune zerolatency \
  -profile:v high -pix_fmt yuv420p \
  -b:v 6M -maxrate 6M -bufsize 6M \
  -g 30 -keyint_min 30 -sc_threshold 0 -bf 0 \
  -c:a aac -b:a 128k -ar 48000 -ac 2 \
  -f flv rtmp://stream.retroscene.org/<app>/<stream-key>
```

`-g` and `-keyint_min` must equal the frame rate (30 for 30 fps, 60 for 60 fps) so every second starts with a keyframe. To loop a clip, add `-stream_loop -1` before `-i`. The Docker stack includes a local nginx-rtmp sidecar (the `rtmp` service, not published to the host); its own test publisher pushes `media/mf11.mp4` into `rtmp://rtmp/live-123/main`.

Verify the produced playlist while publishing:

```bash
curl -s https://stream.retroscene.org/hls/main.m3u8 | head
# #EXT-X-TARGETDURATION:1 and six segments of about 1.000 s
```

## Local test stream

- The `stream` service loops `media/mf11.mp4` (`ffmpeg -stream_loop -1 -re`) and re-encodes it to H.264/AAC.
- It publishes the result to the local `rtmp` sidecar at `rtmp://rtmp/live-123/main`; the entrypoint waits for the sidecar's stat endpoint before starting ffmpeg.
- The `rtmp` sidecar (Alpine `nginx` + `nginx-mod-rtmp`) writes live HLS: 2-second segments, a 6-segment sliding window, to the shared `hls-data` volume.
- The local `recorder` also pulls the RTMP stream (`rtmp://rtmp/live-123/main`), so `/admin` → Stream shows a real `Playing` client while it records; production records HLS instead.
- The main nginx serves the playlist at `/hls/main.m3u8` and segments at `/hls/main-*.ts`.
- The same sidecar serves `rtmp_stat` on its internal `:8099`; the PHP container reads it as `http://rtmp:8099/stat`, so `/admin` → Stream shows the real publisher locally. The port is not published to the host.
- The page reads the live URL from `$const['hlsUrl']` (`/hls/main.m3u8`), so the same relative URL works locally and in production.
- The source is 960×540 and is streamed at native resolution without cropping.
- Inspect the stream:

```bash
docker compose logs -f stream rtmp
ffprobe http://localhost/hls/main.m3u8
curl -I http://localhost/hls/main.m3u8
```

The production HLS/RTMP ingest is still external; these containers are only for local testing.

## Recording control

The `recorder` service continuously records the live stream into a temporary MP4 (the local stand pulls `rtmp://rtmp/live-123/main`; production records HLS). The current fragment is finalized and a new recording starts automatically **every hour** (`RECORD_INTERVAL=3600` seconds in `.env`; override it if needed).

Manual rotation is available only from the local Docker host:

```bash
make record-cut
# rotated: test-2026-11-30-17-41-31.mp4
```

`make record-cut` runs `docker compose exec -T recorder /usr/local/bin/record-cut`. There is **no HTTP endpoint**: nginx returns `404` for `/record/...`. The manual command is not reachable from the web.

- Files are written to `rec/` and appear in the Recordings offcanvas and at `/rec/<file>`; the offcanvas link is the real file URL, while a normal click switches the player. When HLS is absent, the page shows `Stream is offline` and can switch to the latest recording.
- Names use second resolution (`test-YYYY-MM-DD-HH-MM-SS.mp4`) and the host timezone; the archive list also accepts the older minute form.
- Automatic rotation uses `ffmpeg -re -t 3600`; the recorder saves the fragment and immediately starts the next one.
- `RECORD_INTERVAL` is in seconds and defaults to `3600`.

## Offline game

While the stream is down, the page offers the ZEPPELIN RUN arcade game at `/game/`: a lazy iframe with the game and TODAY / ALL TIME leaderboards served by `/api/game`. Scores live in `var/game/` and are saved only for users logged in via events: a guest on a chat-enabled site sees `LOG IN TO SAVE`, while with chat/saving disabled the game shows `SCORES ARE READ-ONLY`. The title is configurable in `/admin` → Branding (`gameTitle`, default `ZEPPELIN RUN`); the daily board resets in the `gameDayTimezone` timezone (default `Europe/Moscow`) and keeps a 30-day archive.

## Live voting

While the stream is live, `/` mirrors the open voting of the events site. The `Voting` nav item opens a right offcanvas with every open position (service categories included), and a popup over the top-centre of the video offers the latest started work with its vote scale. Guests see `Log in via events` and no vote buttons; a signed-in events user votes through the existing `stream_chat` cookie, and clicking the same value again clears that vote. The popup hides while either offcanvas is open, while a recording plays or the stream is offline, and in fullscreen; on a phone the card starts as a compact pill; after a successful vote the popup closes immediately.

- Config in `site-config.php`: `eventAlias` (the events event alias; empty keeps voting and operator access off), `votingEnabled` (stream-side kill switch, default `true`), and the already required `chatSsoSecret` / `chatEnabled`. Voting and operator access are effective only with an alias, an enabled chat and a non-empty secret. Users who manage the alias in events become operators of the stream; there is no operator password.
- `GET /api/voting` returns the cached public state with a 2-second TTL and a 30-second stale grace; `GET /api/voting?action=mine` returns the viewer's votes; `POST /api/voting?action=vote` sets or clears one vote and requires the same-origin `Origin` plus `X-Requested-With: XMLHttpRequest`.
- The cache is per alias in `var/voting/state.json`; it stores only public fields, never per-user votes. Requests to events are signed with HMAC-SHA256 over `"stream-live-voting\n" . <raw body>` using `chatSsoSecret`, so the stream clock must stay within ±300 seconds of the events clock.
- `/admin` → Voting is available to the owner and the operator. It toggles voting and shows the alias read-only; the owner edits the alias in Settings.

## Restream

The live feed can be restreamed to Twitch (or any RTMP target) without transcoding. A systemd-supervised shell loop (`deploy/production/stream-restream.sh`) pulls the local `rtmp://127.0.0.1/<app>/<stream-key>` feed and pushes it with `-c copy`; nginx-rtmp allows that local playback with `allow play 127.0.0.1;` while keeping `deny play all;` for everyone else. The real source URL is set in `/etc/default/stream-restream` (root, 0600) and is not stored in the repository.

- Config and state live in `var/restream/` above the docroot: `config` holds the toggle, the RTMP URL and the stream key (written by `/admin`, mode 0600), `state` is read by `/admin`, and `restream.log` is capped at 1 MB by the supervisor. ffmpeg stderr is buffered in a 0600 file and written to the log/state only after the stream key is replaced with `REDACTED`.
- `/admin` → Restream: toggle, URL (default `rtmp://live.twitch.tv/app`), a read-only masked key (`live_…a1b2`), a separate replace-only key field (blank keeps the saved key), status, uptime, last error, a log tail and a Refresh button that reloads the page. Both the owner and the operator may use it. The full key is never rendered; **Clear key & disable restream** clears it and turns restream off while keeping the URL. Saving restarts a running push; enabling without any saved key is refused.
- The push exists only while the stream is live: it waits for the publisher, reconnects with a 2→30 s backoff, and stops when the stream ends. There is no public UI.
- Local: `make restream-up` starts the optional compose profile, which runs the same script against `http://nginx/hls/main.m3u8` (the local nginx has no RTMP module).

See `PRODUCTION.md` → 17 for the one-time root install and verification.

## Stream statistics

Production nginx exposes the nginx-rtmp stat XML on a loopback-only server (`127.0.0.1:8099/stat`, `rtmp_stat all;`). `/admin` → Stream reads it when the page loads (`includes/rtmp_stats.php`, 0.5 s timeout, no cache, no PHP XML extension required) and shows Live/Offline, publisher uptime, in/out bitrate and bytes, and the client table; a client without `<publishing/>` is a subscriber labelled `Restream`, `Recorder` or `Playing` from its flashver (green badge, no row background). Only `<live>` sections are read, so VOD playback streams are ignored. `Refresh` reloads the page. An unreachable endpoint renders `Stats endpoint unavailable` and a non-rtmp_stat body renders `Unexpected stats response`. Both the owner and the operator can see the tab; nothing is written. `Playing` rows are RTMP subscribers (the restream or the local recorder), not HLS viewers; the audience count is shown separately as `HLS viewers`, read through `includes/viewer_count.php` from hls-view-counter or the page-ping fallback (the same value as `Live (N)`). The local Docker stand points `RTMP_STAT_URL` at its `rtmp` sidecar (`http://rtmp:8099/stat`), so the tab shows the real test publisher and the recording subscriber; `off`, `none` or `disabled` disables the RTMP part with `Stream statistics are disabled in this environment.`

## Routes

| URL | Served by |
|---|---|
| `/` | `includes/pages/live.php` (through the `public_html/index.php` router) |
| `/recordings` | `includes/pages/recordings.php`: 301 to `/` (or `/?file=<name>`); the archive is the offcanvas on `/` |
| `/api/chat` | `includes/pages/chat.php`: chat history, SSO exchange, online presence, posting |
| `/admin` | `includes/pages/admin.php`; login and client-side tabs Stream / Restream / Recordings / Voting / Game / Branding (+ owner-only Settings); operators sign in through events, edit Branding and have no Settings (direct link only) |
| `/api/stats` | `includes/pages/stats.php`; prefers `hls-view-counter` at `127.0.0.1:9966`, falls back to page-ping via `stream_vsid` |
| `/game/` | `includes/pages/game.php`: offline ZEPPELIN RUN game shell (offered by the offline panel) |
| `/api/game` | `includes/pages/game_api.php`: leaderboard JSON API (`boards`, `start`, `finish`) |
| `/api/voting` | `includes/pages/voting.php`: cached live-voting state, own votes, vote forwarding (`state`, `mine`, `vote`) |
| `/rec/<file>` | static recording media from `rec/` above the docroot |
| `/hls/main.m3u8`, `/hls/main-*.ts` | generated test stream from the `rtmp` sidecar |

## Tests

Plain PHP and shell tests live in `tests/`. Run the TAP files with `php tests/<name>.php` (four chat, three game, two voting, one restream, one rtmp stats, one viewers, e.g. `php tests/viewer_count_test.php`) and the shell suites directly: `ROOT="$PWD" bash tests/game_store_concurrency.sh`, `bash tests/game_api_test.sh`, `bash tests/chat_api_test.sh`, `bash tests/game_smoke.sh`, `bash tests/game_input_test.sh`, `bash tests/offline_panel_test.sh`, `bash tests/router_test.sh`, `bash tests/admin_role_test.sh`, `bash tests/restream_supervisor_test.sh`, `bash tests/voting_markup_test.sh`, `bash tests/voting_ui_test.sh`, `bash tests/voting_api_test.sh`. `game_smoke.sh`, `game_input_test.sh` and `offline_panel_test.sh` drive headless Chromium; `game_smoke.sh` additionally needs Python Pillow (`from PIL import Image`) for its screenshot check; `restream_supervisor_test.sh` needs `ffmpeg`. Shell suites boot `php -S 127.0.0.1:<port> -t public_html router.php`, so the dev router mirrors nginx. Also lint after edits: `find includes public_html -name '*.php' -print0 | xargs -0 -n1 php -l && php -l router.php` and `node --check` on `public_html/assets/js/chat.js`, `public_html/assets/js/live.js`, `public_html/assets/game/game.js`, `public_html/assets/game/leaderboard.js`.

## Notes

- Production uses `hls-view-counter` (Go, `deploy/production/hls-view-counter.service`) on `127.0.0.1:9966`; with `deploy/production/hls-view-counter-ip-ua.patch` it counts unique IP + User-Agent pairs from HLS segment requests in the nginx vhost access log `/data/retroscene/logs/stream-access.log`. If it is not running, `includes/pages/stats.php` falls back to live-page polls with a `stream_vsid` cookie in `var/viewers.json` (60-second window).
- The in-progress recording is hidden from the list until it is finalized and has not been modified for 5 seconds.
- Recordings may be named `<prefix>-YYYY-MM-DD-HH-MM.<ext>` or `<prefix>-YYYY-MM-DD-HH-MM-SS.<ext>` to render correctly.
- The Twitch restream is a separate systemd unit `stream-restream`; it stays off until enabled in `/admin` → Restream. It pulls the local RTMP feed, so nginx-rtmp must keep `allow play 127.0.0.1;`.
- Change event branding on `/admin` (stored in `site-config.php`); defaults live in `includes/const.php`. The `header` value may contain HTML (up to 1000 characters) and is rendered as-is; `titlePrefix` stays plain text. The optional `icon` (image URL or root-relative path, 32 px high, proportional) and `iconLink` (http(s) target) render a small linked icon before the header; without `icon`, the events favicon is used. Set the admin password in `site-config.php` (copy it from `site-config.example.php`). The Settings tab also holds the chat toggle, Clear chat and the event alias: an operator is an events user who manages that alias, signs in through events without a password, gets Stream, Restream, Recordings, Voting and Game moderation, editable Branding, and no Settings.
