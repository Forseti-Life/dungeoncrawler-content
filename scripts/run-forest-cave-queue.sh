#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html/dungeoncrawler

readonly CONSUMERS="${DC_DISTRICT_CONSUMERS:-6}"
if ! [[ "$CONSUMERS" =~ ^[1-8]$ ]]; then
  printf 'forest_cave_queue_concurrency_invalid: %s\n' "$CONSUMERS" >&2
  exit 1
fi

exec 9>/run/lock/dungeoncrawler-forest-cave-queue.lock
if ! /usr/bin/flock -n 9; then
  exit 0
fi

declare -a consumers=()
for ((lane = 0; lane < CONSUMERS; lane++)); do
  ./vendor/bin/drush --uri=https://dungeoncrawler.forseti.life \
    queue:run dungeoncrawler_content.forest_cave_district \
    --time-limit=50 --items-limit=1 --lease-time=120 &
  consumers+=("$!")
done

status=0
for consumer in "${consumers[@]}"; do
  if ! wait "$consumer"; then
    status=1
  fi
done
exit "$status"
