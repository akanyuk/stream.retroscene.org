#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
export ROOT
DIR="$(mktemp -d)"
trap 'rm -rf "$DIR"' EXIT
pids=()
for i in $(seq 1 20); do
  DIR="$DIR" php -r '
    require getenv("ROOT") . "/public_html/includes/game_store.php";
    gameStoreSubmit(getenv("DIR"), (int)$argv[1], "P" . $argv[1], 10, 1000, "Europe/Moscow");
  ' "$i" &
  pids+=("$!")
done
for pid in "${pids[@]}"; do
  wait "$pid"
done
ROWS="$(DIR="$DIR" php -r '
  require getenv("ROOT") . "/public_html/includes/game_store.php";
  echo count(gameStoreRead(getenv("DIR"), "alltime", 1000, "Europe/Moscow"));
')"
test "$ROWS" = "20"
echo "ok - 20 concurrent writers kept 20 rows"
