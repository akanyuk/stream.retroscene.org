# Repository Guidelines

## Project Overview

A tiny, hand-written PHP site for the retroscene demo-party live stream. It serves two public pages:

- `/` (`index.php`) — live HLS player plus a viewer-count badge.
- `/recordings` (`recordings/index.php`) — archive player and recording list.

There is no framework, database, authentication, session state, build step, or dependency manager. The event branding is changed by editing `const.php` (currently `DiHalt 2025 Winter`). The site is deployed to a domain root and expects a separately managed nginx-rtmp stack to provide HLS, recordings, and viewer statistics.

## Architecture & Data Flow

Plain PHP templates render HTML; JavaScript handles live updates and recording switching.

```text
Browser
  ├─ index.php ── include ──> const.php
  │    └─ fetch /stats.php every 10 s ──> stats.php ── file_get_contents ──> 127.0.0.1:9966/views
  └─ recordings/index.php ── include ../const.php
       ├─ scandir("../rec/")        (recordings live outside the repo)
       ├─ ?file=<name> selection
       └─ JS swaps <source src="/rec/<file>">, update title/history without reload
```

- `index.php` renders a video.js player pointed at `https://stream.retroscene.org/hls/main.m3u8`; inline JS polls `/stats.php` and writes `streams.main` into `#num-viewers`.
- `recordings/index.php` lists `../rec/` via `scandir`/`array_diff`, validates `$_GET['file']` with `file_exists`, and renders either “No recordings found” or a player plus a sidebar. Client-side JS switches recordings via `player.src()`, `load()`, `play()` and `history.pushState`.
- `stats.php` is a same-origin JSON proxy to the internal nginx-rtmp endpoint `http://127.0.0.1:9966/views`. On failure it returns `{"streams":{"main":0},"error":"..."}` with HTTP 200.
- `stat.xsl` is the stock nginx-rtmp statistics stylesheet for the `/stat` page. No PHP file references it; the nginx config (not in this repo) wires it up.
- Production assumptions not represented in code: nginx serves `/hls/`, `/rec/`, and the PHP handler; RTMP ingests and recording file creation happen outside this repository.

## Key Directories

| Path | Purpose |
|---|---|
| `/` (repo root) | Public PHP entry points, config, and static assets |
| `recordings/` | Archive **page only** (`recordings/index.php`); contains no media |
| `../rec/` | Recording media directory, sibling of the served root, outside git (ignored via `rec/*`) |
| `.idea/` | Local IDE configuration, not tracked |
| `.git/` | Single-branch history (`main` → `origin/main`) |

## Development Commands

There is nothing to install or build. Edit PHP/CSS directly and lint PHP syntax:

```bash
# Syntax-check one file
php -l index.php

# Syntax-check every tracked PHP file
for f in $(git ls-files '*.php'); do php -l "$f"; done
```

Run locally with PHP’s built-in server from the repo root:

```bash
php -S 127.0.0.1:8080 -t .
curl -s http://127.0.0.1:8080/            # live page
curl -s http://127.0.0.1:8080/stats.php   # JSON, zero fallback if :9966 is down
```

Caveat: `recordings/index.php` reads `../rec/` relative to the process working directory. For archive-page QA, a sibling `rec/` directory must exist (e.g. create `/path/to/parent/rec/` and add `2025-01-04-15-30.mp4`-style files). Never commit media. Without it, `/recordings` fails on PHP 8 with `TypeError: array_diff(): Argument #1 must be of type array, false given`.

Other repository facts: `README.md` only contains the project title; there is no Composer, npm, Makefile, Docker, or CI configuration. Git remote: `https://github.com/akanyuk/stream.retroscene.org`, branch `main`.

## Code Conventions & Common Patterns

- **One-file PHP templates:** PHP bootstrap logic at the top, then HTML, then an inline `<script>` block. Closing `?>` is omitted at end of file.
- **Config is a returned array:** `const.php` does `return array(...)`; pages load it with `$const = include('const.php');` (or `include('../const.php')`). Add new shared settings as keys there.
- **Naming:** camelCase PHP/JS functions and config keys (`formatName`, `formatTitle`, `titlePrefix`, `updateNumViewers`); short PHP variables (`$const`, `$files`, `$file`, `$f`). No namespaces, classes, types, or `strict_types`.
- **Template syntax:** `recordings/index.php` uses alternative control syntax (`if (...): ... else: ... endif;`, `foreach (...): ... endforeach;`).
- **Raw output:** values are echoed without `htmlspecialchars`/`urlencode`. Keep edits minimal, but do not introduce new unescaped request or filename data.
- **No error-handling framework:** `stats.php` uses `ob_start()` / `ob_get_clean()` to capture warnings and returns a JSON fallback instead of propagating errors.
- **Paths:** page URLs and assets are root-absolute (`/cover.css`, `/rec/<file>`, `/recordings`), so the site must be served at a domain root. Filesystem paths are relative to the process/script and assume `../rec/` sits beside the served root.
- **Dependencies are CDN-only:** jQuery 3.5.1 slim and Bootstrap 4.5.3 are pinned with SRI from jsDelivr/code.jquery.com; video.js is loaded unpinned from `unpkg.com`. `cover.css` is the local Bootstrap “Cover” customization.
- **Duplication:** `<head>` includes, header/nav, footer, and the viewer-polling script are copied between `index.php` and `recordings/index.php`. Apply shared changes to both (footer years already differ: 2025 vs 2024).
- **Formatting:** indentation is mixed (spaces in `index.php`, tabs/spaces in `recordings/index.php`); tracked files are executable (`100755`). Match surrounding style and keep diffs small.
- **BOM pitfall:** `recordings/index.php` begins with a UTF-8 BOM before `<?php`. It already emits bytes before PHP output; adding `header()`/`setcookie()` there will break headers.

## Important Files

| File | Role |
|---|---|
| `index.php` | Live-stream page and viewer-count polling |
| `recordings/index.php` | Recording listing/player; `?file=` selection and swap logic |
| `stats.php` | JSON proxy to nginx-rtmp stats at `127.0.0.1:9966/views` |
| `const.php` | Per-event title/header configuration |
| `cover.css` | Site styling (Bootstrap Cover plus custom classes) |
| `stat.xsl` | nginx-rtmp stats stylesheet (deployment artifact, not app UI) |
| `favicon.ico` | Site icon |
| `.gitignore` | Ignores `rec/*` (media) and `.vscode` |
| `README.md` | Title-only placeholder |

## Runtime/Tooling Preferences

- **PHP:** No declared version constraint. Syntax is old-style (`array()`, `list()`, `include`) and compatible with PHP ≥ 5.4; the local runtime is PHP **8.5.13** (CLI). No Composer/autoloading.
- **Required PHP behavior:** `allow_url_fopen` must be enabled for `stats.php`. No database, session, mbstring, or `xsl` extension is needed by the code.
- **Serving:** Any PHP handler can serve the pages. Full functionality assumes nginx + nginx-rtmp on the same host, HLS at `/hls/main.m3u8`, media at `/rec/`, and the stats service at `127.0.0.1:9966`. The nginx/PHP-FPM config and recording pipeline are not in the repo.
- **Front-end runtime:** Browser needs network access to CDNs and the external HLS URL for full visual/video QA; the HTML renders without them, but the player will not.
- **Package manager:** None. Do not assume `composer install` or `npm install` applies; adding tooling is a new project decision.

## Testing & QA

- **No automated tests, linters, or CI exist.** There is no PHPUnit/Pest/Codeception, no `composer.json`, no test directory, and no coverage configuration. Do not claim automated tests passed; the only automated check available is `php -l`.
- **Syntax check after edits:**
  ```bash
  for f in $(git ls-files '*.php'); do php -l "$f"; done
  ```
- **Manual QA checklist:**
  1. `GET /` → 200; title/header come from `const.php`; player points at `/hls/main.m3u8`; viewer badge is blank when stats return `0`.
  2. `GET /stats.php` → `application/json`; with no backend it returns `{"streams":{"main":0},"error":""}`.
  3. `GET /recordings` → lists files from sibling `../rec/`; `?file=<name>` selects the file; clicking a recording swaps the source and updates `document.title`/URL without reload; empty directory shows “No recordings found”.
  4. Missing `../rec/` is a known failure on PHP 8 (`HTTP 500`), not a valid empty state.
- **Record-name assumption:** `formatName()` expects `<prefix>-YYYY-MM-DD-HH-MM.<ext>`; other names trigger warnings/errors. Coverage expectations are currently none.
