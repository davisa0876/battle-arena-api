#!/usr/bin/env bash
# Builds the Lambda zip package in .aws-build/app from an allowlist so .env files,
# tests and local data never enter the artifact. Then enforces size budgets.
#
# Run from Linux/WSL/CI with PHP 8.4 and Composer, or via:
#   docker run --rm -v "$PWD":/var/task -w /var/task --entrypoint bash battle-arena-api:lambda-fpm scripts/build-lambda.sh
#
# Usage: bash scripts/build-lambda.sh
# Env:   COMPOSER_BIN (default: composer)
#        LAMBDA_UNZIPPED_MAX_MB (default: 200)  — under Lambda 250 MB unzipped limit
#        LAMBDA_ZIP_MAX_MB (default: 60)        — keep well under S3/direct practical budgets
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="$ROOT/.aws-build/app"
ZIP="$ROOT/.aws-build/api-lambda.zip"
UNZIPPED_MAX_MB="${LAMBDA_UNZIPPED_MAX_MB:-200}"
ZIP_MAX_MB="${LAMBDA_ZIP_MAX_MB:-60}"
read -r -a COMPOSER_CMD <<< "${COMPOSER_BIN:-composer}"

rm -rf "$ROOT/.aws-build"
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
build_env() {
  env APP_ENV=production PRODUCTION_RUNTIME_GUARD=false APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" "$@"
}
build_env php artisan package:discover

# Generate OpenAPI for L5-Swagger UI at build time (no runtime annotation scan / write).
mkdir -p docs storage/api-docs
build_env php artisan openapi:sync
test -f storage/api-docs/api-docs.json
test -f storage/api-docs/api-docs.yaml
test -f vendor/swagger-api/swagger-ui/dist/swagger-ui.css
test -f vendor/swagger-api/swagger-ui/dist/swagger-ui-bundle.js

build_env php artisan route:cache
build_env php artisan event:cache
rm -f bootstrap/cache/config.php

# Pure bash allowlist check (minimal build images may lack `find`).
shopt -s globstar nullglob dotglob
for entry in *; do
  [ "$entry" = vendor ] && continue
  for file in "$entry" "$entry"/**; do
    case "${file##*/}" in
      .env* | *.sqlite | config.php | phpunit.xml | .phpunit.result.cache)
        echo "Refusing to package local environment, database, tests, or cached config: $file" >&2
        exit 1
        ;;
    esac
  done
done
shopt -u globstar nullglob dotglob

# Hard rejects for paths that must never ship.
for forbidden in tests .env .env.example phpunit.xml phpstan.neon phpstan.neon.dist \
  .git .github .cursor node_modules storage/logs storage/framework/cache \
  storage/framework/sessions storage/framework/views bootstrap/cache/config.php; do
  if [ -e "$forbidden" ]; then
    echo "Refusing to package forbidden path: $forbidden" >&2
    exit 1
  fi
done

# Telescope must not boot in production artifacts (disabled via env; also no published assets required).
if [ -d vendor/laravel/telescope ] && grep -R --quiet "TelescopeServiceProvider" bootstrap/cache/packages.php 2>/dev/null; then
  echo "WARNING: laravel/telescope is present in production vendor; TELESCOPE_ENABLED must stay false." >&2
fi

UNZIPPED_MB="$(du -sm . | cut -f1)"
echo "Package ready (unzipped): $OUT (${UNZIPPED_MB} MB)"

if [ "$UNZIPPED_MB" -gt "$UNZIPPED_MAX_MB" ]; then
  echo "Unzipped package ${UNZIPPED_MB} MB exceeds budget ${UNZIPPED_MAX_MB} MB (Lambda limit 250 MB)." >&2
  exit 1
fi

# Zip for SAM/CI size measurement (SAM deploy uploads from CodeUri directory).
rm -f "$ZIP"
if command -v zip >/dev/null 2>&1; then
  zip -qr "$ZIP" .
elif command -v python3 >/dev/null 2>&1; then
  ZIP_OUT="$ZIP" python3 - <<'PY'
import os, zipfile
root = os.getcwd()
out = os.environ["ZIP_OUT"]
with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as zf:
    for dirpath, _, filenames in os.walk(root):
        for name in filenames:
            path = os.path.join(dirpath, name)
            zf.write(path, os.path.relpath(path, root))
print(out)
PY
else
  php "$ROOT/scripts/zip-lambda-artifact.php" "$ZIP"
fi

ZIP_MB="$(du -sm "$ZIP" | cut -f1)"
echo "Package zip: $ZIP (${ZIP_MB} MB)"

if [ "$ZIP_MB" -gt "$ZIP_MAX_MB" ]; then
  echo "Zipped package ${ZIP_MB} MB exceeds budget ${ZIP_MAX_MB} MB." >&2
  exit 1
fi

echo "CP-06 API artifact OK (unzipped=${UNZIPPED_MB}MB zip=${ZIP_MB}MB)"
