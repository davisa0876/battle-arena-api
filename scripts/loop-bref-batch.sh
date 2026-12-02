#!/usr/bin/env bash
# Repeatedly invoke a Bref console batch command until BA_STATUS=COMPLETE or attempts exhausted.
#
# Env:
#   FUNCTION_NAME  — console Lambda name
#   CLI_TEMPLATE   — Artisan argv with {BATCH} placeholder, e.g. 'catalog:import-national-batch --batch={BATCH}'
#   BATCH_SIZE     — integer
#   MAX_ATTEMPTS   — safety cap
set -euo pipefail

FUNCTION_NAME="${FUNCTION_NAME:-}"
CLI_TEMPLATE="${CLI_TEMPLATE:-}"
BATCH_SIZE="${BATCH_SIZE:-15}"
MAX_ATTEMPTS="${MAX_ATTEMPTS:-80}"

if [ -z "$FUNCTION_NAME" ] || [ -z "$CLI_TEMPLATE" ]; then
  echo "FUNCTION_NAME and CLI_TEMPLATE are required." >&2
  exit 1
fi

attempt=0
while [ "$attempt" -lt "$MAX_ATTEMPTS" ]; do
  attempt=$((attempt + 1))
  CLI="${CLI_TEMPLATE//\{BATCH\}/$BATCH_SIZE}"
  echo "=== Batch attempt ${attempt}/${MAX_ATTEMPTS}: ${CLI} ==="
  OUT="$(mktemp)"
  FUNCTION_NAME="$FUNCTION_NAME" CLI="$CLI" OUT_FILE="$OUT" bash scripts/invoke-bref-console.sh | tee /tmp/ba-batch-out.txt
  if grep -q 'BA_STATUS=COMPLETE' /tmp/ba-batch-out.txt; then
    echo "Batch loop complete after ${attempt} attempt(s)."
    exit 0
  fi
  if grep -q 'BA_STATUS=FAILED' /tmp/ba-batch-out.txt; then
    echo "::error::Batch command reported BA_STATUS=FAILED." >&2
    exit 1
  fi
  if ! grep -q 'BA_STATUS=CONTINUE' /tmp/ba-batch-out.txt; then
    echo "::error::Batch output missing BA_STATUS=CONTINUE|COMPLETE." >&2
    exit 1
  fi
done

echo "::error::Reached MAX_ATTEMPTS=${MAX_ATTEMPTS} without COMPLETE." >&2
exit 1
