#!/usr/bin/env bash
# Lightweight post-deploy HTTP smoke against the API Gateway HttpApiUrl.
# Usage: API_BASE=https://xxxx.execute-api.us-east-1.amazonaws.com bash scripts/post-deploy-smoke.sh
#
# No AWS credentials required. Does not run migrations or touch Redis/DB credentials.
set -euo pipefail

API_BASE="${API_BASE:-}"
if [ -z "$API_BASE" ]; then
  echo "API_BASE is required (HTTP API origin, no trailing slash)." >&2
  exit 1
fi

API_BASE="${API_BASE%/}"
failed=0

check() {
  local name="$1"
  shift
  echo -n "  CHECK  ${name} ... "
  if "$@"; then
    echo "PASS"
  else
    echo "FAIL"
    failed=1
  fi
}

health_ok() {
  local body
  body="$(curl -fsS -H 'Accept: application/json' "${API_BASE}/api/health")"
  printf '%s' "$body" | grep -Eq '"status"[[:space:]]*:[[:space:]]*"ok"'
  printf '%s' "$body" | grep -Eq '"service"[[:space:]]*:[[:space:]]*"battle-arena-api"'
}

docs_ui_ok() {
  local status
  status="$(curl -fsS -o /dev/null -w '%{http_code}' -H 'Accept: text/html' "${API_BASE}/api/documentation")"
  [ "$status" = "200" ]
}

swagger_json_ok() {
  local body
  body="$(curl -fsS -H 'Accept: application/json' "${API_BASE}/api/swagger.json")"
  printf '%s' "$body" | grep -Eq '"openapi"[[:space:]]*:[[:space:]]*"3\.'
  printf '%s' "$body" | grep -Eq '"/api/login"'
  # Protected ops must still declare Sanctum in the packaged contract.
  printf '%s' "$body" | grep -Eq '"sanctum"'
}

json_404_envelope_ok() {
  local status body
  status="$(curl -sS -o /tmp/ba-smoke-404.json -w '%{http_code}' -H 'Accept: application/json' "${API_BASE}/api/__post_deploy_missing__")"
  body="$(cat /tmp/ba-smoke-404.json)"
  [ "$status" = "404" ] || return 1
  printf '%s' "$body" | grep -Eq '"message"'
  ! printf '%s' "$body" | grep -Eq '<!DOCTYPE html>'
}

echo "Battle Arena post-deploy smoke — api=${API_BASE}"
check "GET /api/health" health_ok
check "GET /api/documentation" docs_ui_ok
check "GET /api/swagger.json" swagger_json_ok
check "unknown /api route keeps JSON envelope" json_404_envelope_ok

if [ "$failed" -ne 0 ]; then
  echo "Post-deploy smoke FAILED." >&2
  exit 1
fi

echo "Post-deploy smoke OK."
