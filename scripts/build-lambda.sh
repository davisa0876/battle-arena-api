#!/usr/bin/env bash
# Builds the Lambda package in .aws-build/app from an allowlist, so .env files, tests and
# local data can never end up in the artifact. Run from Linux with PHP 8.4 and Composer.
# Usage: bash scripts/build-lambda.sh      (COMPOSER_BIN overrides the composer command)
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="$ROOT/.aws-build/app"
read -r -a COMPOSER_CMD <<< "${COMPOSER_BIN:-composer}"

rm -rf "$OUT"
mkdir -p "$OUT/bootstrap/cache" "$OUT/database" "$OUT/storage"

cd "$ROOT"
cp -r app config lang public resources routes php "$OUT/"
cp bootstrap/app.php bootstrap/providers.php "$OUT/bootstrap/"
cp -r database/migrations database/seeders database/factories database/data "$OUT/database/"
cp -r storage/api-docs "$OUT/storage/"
cp artisan composer.json composer.lock "$OUT/"

cd "$OUT"
"${COMPOSER_CMD[@]}" install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts \
  --optimize-autoloader --classmap-authoritative

# Package discovery and the route/event caches are baked in: the package is read-only on Lambda.
# Configuration is NEVER cached: secrets are bref-ssm references resolved only at cold start.
# A cached config.php would freeze unresolved placeholders or bake secret values into the zip.
build_env() {
  env APP_ENV=production PRODUCTION_RUNTIME_GUARD=false APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" "$@"
}
build_env php artisan package:discover
build_env php artisan route:cache
build_env php artisan event:cache
rm -f bootstrap/cache/config.php

# Pure bash (minimal build images have no `find`): fail if a forbidden file slipped in.
# vendor/ is skipped: it comes from Composer, and walking it is very slow.
shopt -s globstar nullglob dotglob
for entry in *; do
  [ "$entry" = vendor ] && continue
  for file in "$entry" "$entry"/**; do
    case "${file##*/}" in
      .env* | *.sqlite | config.php)
        echo "Refusing to package local environment, database, or cached config files: $file" >&2
        exit 1
        ;;
    esac
  done
done
shopt -u globstar nullglob dotglob

echo "Package ready: $OUT ($(du -sm . | cut -f1) MB unzipped)"
