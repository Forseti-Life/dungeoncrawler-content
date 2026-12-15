#!/usr/bin/env bash
set -euo pipefail

readonly VAULT_FILE=/root/.config/forseti/secrets/deepseek.token.gpg
if [[ ! -f "$VAULT_FILE" ]]; then
  printf 'forest_cave_provider_vault_missing: %s\n' "$VAULT_FILE" >&2
  exit 1
fi
DEEPSEEK_API_KEY="$(gpg --quiet --batch --decrypt "$VAULT_FILE")"
if [[ -z "$DEEPSEEK_API_KEY" ]]; then
  printf 'forest_cave_provider_credential_empty\n' >&2
  exit 1
fi
export DEEPSEEK_API_KEY

cd /var/www/html/dungeoncrawler
exec /usr/bin/flock -n /run/lock/dungeoncrawler-forest-cave-queue.lock \
  ./vendor/bin/drush --uri=https://dungeoncrawler.forseti.life \
  queue:run dungeoncrawler_content.forest_cave_district \
  --time-limit=50 --lease-time=120
