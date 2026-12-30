#!/usr/bin/env bash
# dev/shop.sh up VERSION | zip FILE | down | bin ARGS...: a Shopware shop on the host network, for dev/e2e.mjs.
#
# `up` installs Shopware, for example 6.7.17.1, in the PHP image of Shopware. `zip` installs the plugin from a release zip.
# The settings are environment variables: SHOP_DIR (work folder), SHOP_PORT (shop, the next port is for MariaDB), and
# TURMITE_URL, TURMITE_API_KEY and TURMITE_IPN_SECRET of a Turmite server in demo mode.
set -euo pipefail

work=${SHOP_DIR:-/tmp/turmite-shopware-shop} port=${SHOP_PORT:-18320} image=${SHOP_IMAGE:-ghcr.io/shopware/docker-dev:php8.3-node22-caddy}
name=turmite-shopware-shop url=http://localhost:$port
cache=${COMPOSER_CACHE:-$HOME/.cache/composer}
options=(--label fleet=1 --network host --user "$(id -u):$(id -g)" -v "$work:$work" -v "$cache:/cache" -e COMPOSER_CACHE_DIR=/cache
  -e COMPOSER_HOME=/tmp/composer -e HOME=/tmp -e PHP_MEMORY_LIMIT=1G -w "$work" --entrypoint "")

run() { docker run --rm "${options[@]}" "$image" "$@"; }
console() { run php bin/console "$@"; }

case ${1:-} in
up)
  version=${2:?Shopware version}
  mkdir -p "$work" "$cache"
  docker rm -fv $name-db $name-web >/dev/null 2>&1 || true
  docker run -d --label fleet=1 --name $name-db --network host -e MARIADB_ROOT_PASSWORD=shop -e MARIADB_DATABASE=shop mariadb:11.4 \
    --port=$((port + 1)) --bind-address=127.0.0.1 --log-bin-trust-function-creators=1 >/dev/null
  if [ ! -f "$work/composer.json" ]; then
    run composer create-project --no-install --no-interaction shopware/production . "$version"
    # An older version needs libraries with known advisories. This shop runs only on this host.
    run composer config audit.block-insecure false
    run composer install --no-interaction --no-progress --no-scripts
  fi
  cat >"$work/.env.local" <<ENV
APP_ENV=prod
APP_URL=$url
APP_SECRET=$(openssl rand -hex 32)
INSTANCE_ID=$(openssl rand -hex 16)
DATABASE_URL=mysql://root:shop@127.0.0.1:$((port + 1))/shop
MAILER_DSN=null://null
LOCK_DSN=flock
COMPOSER_HOME=/tmp/composer
ENV
  for _ in $(seq 60); do docker exec $name-db mariadb -h127.0.0.1 -P$((port + 1)) -uroot -pshop -e 'select 1' >/dev/null 2>&1 && break; sleep 1; done
  console system:install --basic-setup --force --shop-locale=en-GB --shop-currency=EUR
  console assets:install
  console system:config:set core.frw.completedAt 2026-01-01T00:00:00+00:00
  # PHP's web server gives each request to the router, so the router must let it send the static files.
  cat >"$work/router.php" <<'PHP'
<?php
if (is_file(__DIR__ . '/public' . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/public/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
require __DIR__ . '/public/index.php';
PHP
  docker run -d --name $name-web "${options[@]}" -e PHP_CLI_SERVER_WORKERS=12 "$image" php -S "127.0.0.1:$port" -t public router.php >/dev/null
  echo "$url is up"
  ;;
zip)
  rm -rf "$work/custom/plugins/TurmitePayment"
  mkdir -p "$work/custom/plugins"
  unzip -q "${2:?zip file}" -d "$work/custom/plugins"
  console plugin:refresh
  console plugin:install --activate TurmitePayment
  console system:config:set TurmitePayment.config.serverUrl "$TURMITE_URL"
  console system:config:set TurmitePayment.config.apiKey "$TURMITE_API_KEY"
  console system:config:set TurmitePayment.config.ipnSecret "$TURMITE_IPN_SECRET"
  console assets:install
  # The web server has its own cache folder, which cache:clear on the command line does not empty.
  docker stop $name-web >/dev/null
  find "$work/var/cache" -mindepth 1 -delete
  docker start $name-web >/dev/null
  ;;
bin) shift; console "$@" ;;
run) shift; run "$@" ;;
down) docker rm -fv $name-web $name-db >/dev/null 2>&1 || true ;;
*) sed -n '2,6p' "$0"; exit 2 ;;
esac
