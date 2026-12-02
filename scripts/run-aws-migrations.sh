#!/usr/bin/env bash
# Run migrate:status → migrate --force → migrate:status against a Bref console Lambda.
#
# A missing migrations table on the *before* status check is treated as an empty
# database and is not a failure. The *after* status check must succeed.
#
# Env:
#   FUNCTION_NAME          — migrate Lambda name (required)
#   SKIP_MIGRATE           — if "true"/"1", only run status (before); still allows missing table
#   INVOKE_BREF_CONSOLE    — optional path to invoke helper (for tests)
set -euo pipefail

FUNCTION_NAME="${FUNCTION_NAME:-}"
SKIP_MIGRATE="${SKIP_MIGRATE:-false}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
INVOKE_BREF_CONSOLE="${INVOKE_BREF_CONSOLE:-$ROOT/scripts/invoke-bref-console.sh}"

if [ -z "$FUNCTION_NAME" ]; then
  echo "FUNCTION_NAME is required." >&2
  exit 1
fi

replay_captured() {
  local out_file="$1"
  local strip_error_annotations="${2:-0}"
  if [ "$strip_error_annotations" = "1" ]; then
    # Expected empty-DB path: never surface ::error:: annotations from the invoke helper.
    sed '/^::error::/d' "${out_file}.stdout"
    sed '/^::error::/d' "${out_file}.stderr" >&2
  else
    cat "${out_file}.stdout"
    cat "${out_file}.stderr" >&2
  fi
}

invoke_status() {
  local phase="$1"
  local allow_missing="$2"
  local out_file rc
  out_file="$(mktemp)"

  set +e
  FUNCTION_NAME="$FUNCTION_NAME" \
    CLI='migrate:status --no-interaction' \
    OUT_FILE="$out_file" \
    bash "$INVOKE_BREF_CONSOLE" >"${out_file}.stdout" 2>"${out_file}.stderr"
  rc=$?
  set -e

  if [ "$rc" -eq 0 ]; then
    replay_captured "$out_file" 0
    rm -f "$out_file" "${out_file}.stdout" "${out_file}.stderr"
    return 0
  fi

  # Combine stdout/stderr/payload for classification (Bref may put Artisan text in errorMessage).
  {
    cat "${out_file}.stdout" 2>/dev/null || true
    cat "${out_file}.stderr" 2>/dev/null || true
    if [ -f "$out_file" ]; then
      php -r '$p=json_decode(@file_get_contents($argv[1]), true); if(is_array($p)){echo ($p["errorMessage"]??"")."\n".($p["output"]??"")."\n";} else {echo @file_get_contents($argv[1]);}' "$out_file" 2>/dev/null || true
    fi
  } >"${out_file}.combined"

  if [ "$allow_missing" = "1" ] && php "$ROOT/scripts/is-missing-migration-table.php" "${out_file}.combined"; then
    replay_captured "$out_file" 1
    echo "NOTE: Migration table not found during ${phase} status — empty database; continuing."
    rm -f "$out_file" "${out_file}.stdout" "${out_file}.stderr" "${out_file}.combined"
    return 0
  fi

  replay_captured "$out_file" 0
  echo "::error::migrate:status failed during ${phase} check." >&2
  rm -f "$out_file" "${out_file}.stdout" "${out_file}.stderr" "${out_file}.combined"
  return "$rc"
}

echo "=== migrate:status (before) ==="
invoke_status before 1

case "${SKIP_MIGRATE}" in
  true|TRUE|1|yes|YES)
    echo "SKIP_MIGRATE set — not running migrate --force."
    exit 0
    ;;
esac

echo "=== migrate --force --no-interaction ==="
FUNCTION_NAME="$FUNCTION_NAME" CLI='migrate --force --no-interaction' bash "$INVOKE_BREF_CONSOLE"

echo "=== migrate:status (after) ==="
# After migrate, the repository table must exist; do not allow "table not found".
invoke_status after 0

echo "AWS migrations completed successfully."
