# Twitch Restream Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Restream the live RTMP feed to Twitch (or any RTMP target) with an admin toggle and status, at passthrough cost.

**Architecture:** A systemd-supervised shell loop (`stream-restream.sh`) runs as `www-data`, reads `var/restream/config`, pulls the local `rtmp://127.0.0.1/<app>/<stream-key>` feed (configured in `/etc/default/stream-restream`, not in the repository), pushes `-c copy -f flv` to the configured RTMP URL, and writes `var/restream/state` for `/admin`. nginx-rtmp allows playback from loopback only.

**Tech Stack:** PHP 8.5, bash, ffmpeg 7.1, nginx-rtmp, systemd.

**Spec:** the agreed design in this session (no separate spec file).

## Global Constraints

- No transcoding: `-c copy` only.
- No Twitch API, no public UI badge.
- `var/restream/` above the docroot; config file mode 0600.
- Admin actions are POST + CSRF; both owner and operator may use Restream.
- No polling: status is read on page load.
- Project style: old-style PHP arrays/functions, 4/8-space indentation, no BOM.

## Review Focus

- `var/restream` unreadable/unwritable (missing dir, wrong owner): admin must render defaults/status instead of a 500.
- Config file with empty or truncated lines: defaults must apply, never a PHP warning.
- Stream key containing spaces/control characters: must be rejected, not written.
- ffmpeg missing or RTMP target unreachable: supervisor must keep looping and report `error`, never exit.
- Disable while ffmpeg is connected: process must stop within seconds and state must become `off`.

---

### Task 1: Restream settings/state module

**Files:**
- Create: `includes/restream.php`
- Test: `tests/restream_config_test.php`

**Interfaces:**
- Produces: `restreamDir(): string`, `restreamDefaults(): array` (`enabled`,`url`,`key`), `restreamLoad(): array`, `restreamValidate(array): array` (error strings), `restreamSave(array): bool`, `restreamStatus(): array` (`state`,`pid`,`since`,`last_error_at`,`last_error`,`updated_at`).
- Consumes: `RESTREAM_DIR` env override (tests/local Docker).

**Steps:** write the failing TAP test (defaults, validation, 0600 write, state parsing, stale state), run it (undefined functions), implement the module, run again, then commit.

### Task 2: Admin Restream tab

**Files:**
- Modify: `includes/pages/admin.php`
- Test: `tests/admin_role_test.sh`

**Interfaces:**
- Consumes Task 1 functions.
- Produces: POST action `restream_save` (fields `restreamEnabled`, `restreamUrl`, `restreamKey`); tab/panel `data-admin-tab="restream"`.

**Steps:** extend the role test with `RESTREAM_DIR` and assertions (both roles see the tab, operator may save, enabling without a key is refused and leaves the file disabled), run it (fails), add the require/handler/panel with masked key and Show/Copy, run it, commit.

### Task 3: Supervisor script and its test

**Files:**
- Create: `deploy/production/stream-restream.sh`
- Create: `deploy/production/stream-restream.service`
- Test: `tests/restream_supervisor_test.sh`

**Interfaces:**
- Consumes: `var/restream/config` (line 1 enabled, 2 url, 3 key), env `RESTREAM_DIR`, `RESTREAM_SOURCE`, `RESTREAM_LOG_MAX`, `RESTREAM_BACKOFF_MAX`.
- Produces: `var/restream/state` (state, pid, since, last_error_at, last_error), `var/restream/restream.log`.

**Steps:** write the shell test (HLS fixture + `ffmpeg -listen 1` sink: disabled → no push; enabled → bytes arrive; disabled → state `off` and child gone; key absent from log/state), run it (missing script), implement the loop with backoff and heartbeats, run it, commit.

### Task 4: Local Docker parity

**Files:**
- Create: `docker/restream/Dockerfile`
- Modify: `docker-compose.yml`, `Makefile`

**Steps:** add a `restream` service under profile `restream` (source `http://nginx/hls/main.m3u8`, `RESTREAM_DIR=/opt/www/var/restream`), `make restream-up`/`restream-down`, extend `admin-init`; verify with `docker compose config --quiet` and `bash -n`.

### Task 5: Documentation and production rollout

**Files:**
- Modify: `PRODUCTION.md`, `AGENTS.md`, `README.md`

**Steps:** document the unit, script SHA, nginx `allow play 127.0.0.1`, install/verify commands, file layout, admin tab and tests; confirm section numbering and links.
