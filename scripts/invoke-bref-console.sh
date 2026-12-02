#!/usr/bin/env bash
# Invoke a Bref console Lambda and fail the caller on FunctionError / non-zero Artisan exit.
#
# Usage:
#   FUNCTION_NAME=battle-arena-api-migrate CLI='migrate:status' bash scripts/invoke-bref-console.sh
#   FUNCTION_NAME=… CLI='…' OUT_FILE=/tmp/out.json bash scripts/invoke-bref-console.sh
#
# Prints the Artisan output to stdout. Exit codes:
#   0 — Lambda succeeded and Bref reported exitCode 0
#   1 — invocation/transport/FunctionError/non-zero Artisan exit
#
# Console Lambda timeout is 300s. AWS CLI defaults to a 60s read timeout, which
# aborts long catalog/combat batches with "Read timeout on endpoint URL" while
# the Lambda may still be running. Wait longer than the function timeout, and
# disable CLI retries so ambiguous transport failures do not double-execute.
set -euo pipefail

FUNCTION_NAME="${FUNCTION_NAME:-}"
CLI="${CLI:-}"
OUT_FILE="${OUT_FILE:-$(mktemp)}"
REGION="${AWS_REGION:-${AWS_DEFAULT_REGION:-us-east-1}}"

if [ -z "$FUNCTION_NAME" ] || [ -z "$CLI" ]; then
  echo "FUNCTION_NAME and CLI are required." >&2
  exit 1
fi

# JSON-encode the event payload without printing secrets.
PAYLOAD="$(CLI="$CLI" php -r 'echo json_encode(["cli" => getenv("CLI")], JSON_UNESCAPED_SLASHES);')"

set +e
# Synchronous invoke (default). Timeouts/attempts scoped to this call only.
INVOKE_META="$(
  AWS_MAX_ATTEMPTS=1 aws lambda invoke \
    --region "$REGION" \
    --function-name "$FUNCTION_NAME" \
    --cli-binary-format raw-in-base64-out \
    --cli-read-timeout 360 \
    --cli-connect-timeout 15 \
    --payload "$PAYLOAD" \
    "$OUT_FILE" 2>&1
)"
INVOKE_RC=$?
set -e

echo "$INVOKE_META"

if [ "$INVOKE_RC" -ne 0 ]; then
  echo "::error::aws lambda invoke failed (exit $INVOKE_RC)." >&2
  exit 1
fi

if echo "$INVOKE_META" | grep -Eq '"FunctionError"[[:space:]]*:[[:space:]]*"[^"]+"'; then
  # Plain stderr only — callers (e.g. empty-DB migrate:status) may treat some
  # FunctionErrors as expected. They emit ::error:: themselves on real failures.
  echo "Lambda FunctionError set — Artisan command failed." >&2
  if [ -f "$OUT_FILE" ]; then
    php -r '$p=json_decode(file_get_contents($argv[1]), true); echo is_array($p)?($p["errorMessage"]??$p["output"]??json_encode($p)):file_get_contents($argv[1]);' "$OUT_FILE" >&2 || cat "$OUT_FILE" >&2
  fi
  exit 1
fi

php "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/parse-bref-console-payload.php" "$OUT_FILE"
