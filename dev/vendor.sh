#!/usr/bin/env bash
# dev/vendor.sh: puts the libraries of the plugin into vendor/ in the current folder, without the packages of Shopware.
# The packaging of shopware-cli runs it in its temporary copy, so a zip installation needs no network.
set -euo pipefail
cp composer.json composer.json.full
php -r '$c = json_decode(file_get_contents("composer.json"), true);
  $c["require"] = array_filter($c["require"], fn ($name) => !str_starts_with($name, "shopware/"), ARRAY_FILTER_USE_KEY);
  unset($c["require-dev"], $c["autoload"], $c["autoload-dev"]);
  file_put_contents("composer.json", json_encode($c));'
composer install --no-dev --no-interaction --no-progress --optimize-autoloader
mv composer.json.full composer.json
rm -f composer.lock
