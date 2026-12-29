#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html/dungeoncrawler
exec /usr/bin/flock -n /run/lock/dungeoncrawler-authored-copy-queue.lock \
  ./vendor/bin/drush --uri=https://dungeoncrawler.forseti.life \
  queue:run dungeoncrawler_content.authored_district_copy \
  --time-limit=50 --lease-time=120
