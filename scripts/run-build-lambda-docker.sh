#!/usr/bin/env bash
# Host helper: build the API Lambda artifact with a writable mount of this repo.
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
IMAGE="${API_LAMBDA_IMAGE:-battle-arena-api:lambda-fpm}"

docker run --rm \
  -v "$ROOT:/var/task" \
  -w /var/task \
  --entrypoint bash \
  "$IMAGE" \
  -lc 'curl -sS https://getcomposer.org/installer | php -- --install-dir=/tmp --filename=composer && COMPOSER_BIN="php /tmp/composer" bash scripts/build-lambda.sh'
