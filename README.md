# stream.retroscene.org

Seasonal live-stream portal for retroscene demo parties: live HLS player, recordings archive, and viewer counter.

## Stack

- PHP 8.5-FPM
- nginx
- Docker Compose

## Layout

```text
public_html/            nginx document root
  index.php             live-stream page
  recordings/index.php  recordings archive page
  rec/                  recording media (gitignored; only .gitkeep is tracked)
  const.php             per-event branding
  stats.php             viewer-count JSON proxy
  cover.css             site styles
  favicon.ico
  stat.xsl              nginx-rtmp statistics stylesheet
docker/php/             PHP 8.5-FPM image
docker/nginx/           nginx image and config
docker-compose.yml
Makefile
```

## Run

Requirements: Docker with the Compose plugin and `make`.

```bash
cp .env.example .env
make up
```

Open <http://localhost/>.

```bash
make down   # stop containers
make logs   # follow logs
make sh     # shell in the PHP container
make help   # list targets
```

## Routes

| URL | Served by |
|---|---|
| `/` | `public_html/index.php` |
| `/recordings` | `public_html/recordings/index.php` (`?file=<name>` selects a recording) |
| `/stats.php` | JSON proxy to `http://127.0.0.1:9966/views`; returns a zero fallback when the backend is down |
| `/rec/<file>` | static recording media from `public_html/rec/` |
| `/stat.xsl` | nginx-rtmp statistics stylesheet |

## Notes

- Live playback points to the external `https://stream.retroscene.org/hls/main.m3u8`; HLS ingest is not part of this compose stack.
- The viewer-stats backend on port `9966` is not included, so the badge stays empty locally.
- Recordings must be named `<prefix>-YYYY-MM-DD-HH-MM.<ext>` to render correctly.
- Change the event branding in `public_html/const.php`.
