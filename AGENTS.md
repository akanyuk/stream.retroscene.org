# Repository Guidelines

## Project Overview

A small, hand-written PHP site for the retroscene demo-party live stream, now packaged to run in Docker. It serves two public pages from `public_html/`: a live HLS player (`/`) and a recordings archive (`/recordings`). Event branding is configured in `public_html/const.php`.

There is no framework, database, authentication, session state, asset build, or Composer/npm dependency. Docker Compose runs nginx and PHP 8.5-FPM; nginx uses `public_html/` as its document root.

## Architecture & Data Flow

```text
Browser
  └─ nginx :80
       ├─ /, /recordings, /stats.php ──fastcgi──> php:9000 (PHP 8.5-FPM)
       │     ├─ index.php ── include ──> const.php
       │     │    └─ fetch /stats.php every 10 s
       │     └─ recordings/index.php ── scandir ──> public_html/rec/
       ├─ /rec/<file> ── static files from public_html/rec/
       └─ /stat.xsl ── static nginx-rtmp statistics stylesheet

stats.php ── file_get_contents ──> http://127.0.0.1:9966/views (external nginx-rtmp service)
```

- Both container services bind-mount the project root to `/opt/www`; nginx sets `root /opt/www/public_html`.
- `public_html/index.php` renders a video.js player pointed at `https://stream.retroscene.org/hls/main.m3u8`; inline JS polls `/stats.php` and writes `streams.main` into `#num-viewers`.
- `public_html/recordings/index.php` scans `public_html/rec/`, validates `$_GET['file']` with `file_exists`, and renders either “No recordings found” or a player plus a media list. Client-side JS swaps the source and updates the title/history without a reload.
- `public_html/stats.php` is a same-origin JSON proxy to the internal nginx-rtmp endpoint. On failure it returns `{"streams":{"main":0},"error":"..."}` with HTTP 200.
- `public_html/stat.xsl` is the stock nginx-rtmp statistics stylesheet for the production `/stat` page; no PHP file references it.
- Production routing reference: `/home/marinov/ai/nginx.conf`. The Docker config mirrors its web routes (`/rec/`, `/stats.php`, static assets) but does not run RTMP/HLS ingest; those remain outside this repository.
- The nginx config rewrites `/recordings` to `/recordings/index.php`, serves `/rec/` only as static files (`=404` when missing), and sends only existing `*.php` files to PHP-FPM.

## Key Directories

| Path | Purpose |
|---|---|
| `public_html/` | nginx document root; all web-accessible files |
| `public_html/recordings/` | Archive page only (`index.php`); contains no media |
| `public_html/rec/` | Recording media, served at `/rec/`; gitignored except `.gitkeep` |
| `docker/php/` | PHP 8.5-FPM image |
| `docker/nginx/` | nginx image and `config/nginx.conf` |
| `Makefile`, `docker-compose.yml`, `.env.example` | Local Docker workflow |
| `.idea/` | Local IDE configuration, not tracked |

## Development Commands

There is no asset build or dependency installation step. Start the stack:

```bash
cp .env.example .env   # first run only
make up                # docker compose up --build -d
make logs              # follow logs
make sh                # shell in the PHP container
make down              # stop containers
```

Validate compose and PHP syntax:

```bash
docker compose config --quiet
find public_html -name '*.php' -print0 | xargs -0 -n1 php -l
```

The host has PHP 8.5 installed; alternatively lint inside the container:

```bash
docker compose exec php sh -c 'find /opt/www/public_html -name "*.php" -exec php -l {} \;'
```

Run without Docker if needed:

```bash
php -S 127.0.0.1:8080 -t public_html
```

Paths in the PHP pages use `__DIR__`, so the archive page resolves `public_html/rec/` correctly under both the built-in server and PHP-FPM. `public_html/rec/.gitkeep` keeps the empty media directory present.

Smoke-test routes after changes:

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/recordings
curl -s http://127.0.0.1/stats.php
```

## Code Conventions & Common Patterns

- **One-file PHP templates:** bootstrap logic at the top, then HTML, then an inline `<script>` block. Closing `?>` is omitted at end of file.
- **Config is a returned array:** `const.php` does `return array(...)`; pages load it with `$const = include(__DIR__.'/const.php');` (or `__DIR__.'/../const.php'`).
- **Deterministic filesystem paths:** use `__DIR__` for includes and media paths. Do not reintroduce CWD-relative paths such as `../rec/`.
- **Naming:** camelCase PHP/JS functions and config keys (`formatName`, `formatTitle`, `titlePrefix`, `updateNumViewers`); short PHP variables (`$const`, `$files`, `$file`, `$f`, `$recDir`). No namespaces, classes, types, or `strict_types`.
- **Template syntax:** `recordings/index.php` uses alternative control syntax (`if (...): ... else: ... endif;`, `foreach (...): ... endforeach;`).
- **Recording listing:** `array_filter` excludes dotfiles and directories, then `array_values` reindexes. Keep this behavior when touching the scan logic.
- **Raw output:** values are echoed without `htmlspecialchars`/`urlencode`. Keep edits minimal, but do not introduce new unescaped request or filename data.
- **No error-handling framework:** `stats.php` uses `ob_start()` / `ob_get_clean()` to capture warnings and returns a JSON fallback instead of propagating errors.
- **Paths and routing:** page URLs and assets are root-absolute (`/cover.css`, `/rec/<file>`, `/recordings`), so nginx must serve `public_html/` at the domain root. `/rec/` is intentionally excluded from the PHP fallback.
- **Dependencies are CDN-only:** jQuery 3.5.1 slim and Bootstrap 4.5.3 are pinned with SRI; video.js is loaded unpinned from `unpkg.com`. `cover.css` is the local Bootstrap “Cover” customization.
- **Duplication:** `<head>` includes, header/nav, footer, and the viewer-polling script are copied between `public_html/index.php` and `public_html/recordings/index.php`. Apply shared changes to both.
- **Formatting:** indentation is mixed (spaces in `index.php`, tabs/spaces in `recordings/index.php`); tracked files are executable (`100755`). Match surrounding style and keep diffs small.
- **BOM pitfall:** `public_html/recordings/index.php` begins with a UTF-8 BOM before `<?php`. It already emits bytes before PHP output; adding `header()`/`setcookie()` there will break headers.

## Important Files

| File | Role |
|---|---|
| `public_html/index.php` | Live-stream page and viewer-count polling |
| `public_html/recordings/index.php` | Recording listing/player; `?file=` selection and swap logic |
| `public_html/stats.php` | JSON proxy to nginx-rtmp stats at `127.0.0.1:9966/views` |
| `public_html/const.php` | Per-event title/header configuration |
| `public_html/cover.css` | Site styling (Bootstrap Cover plus custom classes) |
| `public_html/stat.xsl` | nginx-rtmp stats stylesheet (deployment artifact, not app UI) |
| `public_html/favicon.ico` | Site icon |
| `docker/nginx/config/nginx.conf` | Web routes, docroot, PHP-FPM upstream, static media |
| `docker/php/Dockerfile` | PHP 8.5-FPM image and `allow_url_fopen` setting |
| `docker-compose.yml` | nginx + PHP services and bind mount |
| `Makefile` | `up`, `down`, `logs`, `sh`, `help` targets |
| `.env.example` | `COMPOSE_PROJECT_NAME`, `WWW_ROOT` for Compose |
| `.gitignore` | Ignores `.env`, `.vscode`, and recording media except `.gitkeep` |

## Runtime/Tooling Preferences

- **Docker:** required local runtime; Compose file uses `nginx:alpine` and `php:8.5-fpm`. Both mount `${WWW_ROOT}` (default `.`) at `/opt/www`.
- **PHP:** 8.5 locally and in the container. No declared version constraint in code; syntax remains old-style (`array()`, `list()`, `include`) and compatible with ancient PHP, but PHP 8 behavior is what is exercised.
- **PHP settings:** `allow_url_fopen=On` is set in the image for `stats.php`. No database, session, mbstring, or `xsl` extension is needed.
- **Ports:** nginx publishes port 80. The stats backend on `9966` is not part of Compose, so the badge stays empty locally.
- **Front-end runtime:** CDNs and the external HLS URL need network access for full visual/video QA; the HTML renders without them, but the player will not.
- **Package manager:** none. Do not assume `composer install` or `npm install` applies; adding tooling is a new project decision.
- **Compose env:** `.env` is ignored; copy it from `.env.example`. `WWW_ROOT` controls the bind-mount source.

## Testing & QA

- **No automated tests, linters, or CI exist.** There is no PHPUnit/Pest/Codeception, no test directory, and no coverage configuration. The only automated checks are `php -l` and route smoke tests.
- **Syntax check after edits:**
  ```bash
  find public_html -name '*.php' -print0 | xargs -0 -n1 php -l
  ```
- **Docker smoke test after edits:**
  ```bash
  make up
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/            # 200
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/recordings  # 200
  curl -s http://127.0.0.1/stats.php                                    # JSON fallback with streams.main = 0
  curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1/rec/missing.mp4  # 404
  ```
- **Manual QA checklist:**
  1. `/` returns 200; title/header come from `const.php`; player points at `/hls/main.m3u8`; viewer badge is blank when stats return `0`.
  2. `/recordings` returns 200 directly (nginx rewrite, no redirect) and lists files from `public_html/rec/`; `?file=<name>` selects the file; clicking a recording swaps the source and updates `document.title`/URL without reload; an empty directory shows “No recordings found”.
  3. To test listing/media locally, place a sample file such as `public_html/rec/2025-01-04-15-30.mp4` and remove it afterward; media is not committed.
  4. Deleting `public_html/rec/` is a known failure on PHP 8 (`HTTP 500`, `array_diff()` TypeError), not a valid empty state.
- **Record-name assumption:** `formatName()` expects `<prefix>-YYYY-MM-DD-HH-MM.<ext>`; other names trigger warnings/errors. Coverage expectations are currently none.
