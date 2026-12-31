#!/usr/bin/env bash
set -euo pipefail

exec > >(/usr/bin/logger -t dungeoncrawler_district_queue) 2>&1

cd /var/www/html/dungeoncrawler
export HOME="${HOME:-/var/www}"
lock_file=/run/lock/dungeoncrawler-district-queue-once.lock
if [[ ! -e "$lock_file" ]]; then
  if ! (umask 022; set -o noclobber; : > "$lock_file") 2>/dev/null && [[ ! -r "$lock_file" ]]; then
    echo "district_queue_lock_unavailable: $lock_file" >&2
    exit 1
  fi
fi
exec 9<"$lock_file"
/usr/bin/flock -x 9
export DUNGEONCRAWLER_DISTRICT_DRAIN=1
./vendor/bin/drush \
  --root=/var/www/html/dungeoncrawler/web \
  --uri=https://dungeoncrawler.forseti.life \
  php:script /home/ubuntu/forseti.life/dungeoncrawler-content/scripts/drain-district-queue.php
