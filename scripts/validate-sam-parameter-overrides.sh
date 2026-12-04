#!/usr/bin/env bash
# Validates AWS_API_SAM_PARAMETER_OVERRIDES shape without printing secret-bearing values.
# Usage: SAM_PARAMS='Key=Value …' bash scripts/validate-sam-parameter-overrides.sh
set -euo pipefail

PARAMS="${SAM_PARAMS:-}"
if [ -z "$PARAMS" ]; then
  echo "SAM_PARAMS / AWS_API_SAM_PARAMETER_OVERRIDES is empty." >&2
  exit 1
fi

required=(
  AppKeyParameterName
  DatabaseAppUrlParameterName
  DatabaseMigratorUrlParameterName
  RedisApiUrlParameterName
  ResendApiKeyParameterName
  AssetsBucketName
  RealtimeFunctionName
  AppUrl
  FrontendOrigins
  PublicWebSocketUrl
  OpenApiServerUrl
  MailFromAddress
  SanctumStatefulDomains
)

# Optional: SessionDomain may be omitted or empty.
# Optional administration switches: AdminEnabled=true requires AdminOriginSecretParameterName.
declare -A seen=()
admin_enabled=false
admin_secret_name=

for token in $PARAMS; do
  case "$token" in
    *=*)
      key="${token%%=*}"
      value="${token#*=}"
      seen["$key"]=1
      case "$key" in
        AppKeyParameterName|DatabaseAppUrlParameterName|DatabaseMigratorUrlParameterName|RedisApiUrlParameterName|ResendApiKeyParameterName)
          if [[ ! "$value" =~ ^/[A-Za-z0-9_./-]+$ ]]; then
            echo "Invalid SSM parameter name shape for $key (must start with /)." >&2
            exit 1
          fi
          ;;
        RealtimeFunctionName)
          if [ "$value" != "battle-arena-realtime-realtime" ]; then
            echo "RealtimeFunctionName must be battle-arena-realtime-realtime (deployed production function)." >&2
            exit 1
          fi
          ;;
        PublicWebSocketUrl)
          if [[ ! "$value" =~ ^wss:// ]]; then
            echo "PublicWebSocketUrl must be a wss:// URL." >&2
            exit 1
          fi
          if [ "$value" != "wss://3sz6nrg8e9.execute-api.us-east-1.amazonaws.com/prod" ]; then
            echo "PublicWebSocketUrl does not match the CREATE_COMPLETE realtime stack output." >&2
            exit 1
          fi
          ;;
        AppUrl|FrontendOrigins)
          if [[ ! "$value" =~ ^https:// ]]; then
            echo "$key must be an https:// URL (or comma-separated https origins)." >&2
            exit 1
          fi
          ;;
        OpenApiServerUrl)
          if [[ ! "$value" =~ ^https://[a-z0-9.-]+\.execute-api\.[a-z0-9-]+\.amazonaws\.com$ ]]; then
            echo "OpenApiServerUrl must be an https://…execute-api…amazonaws.com origin (no path)." >&2
            exit 1
          fi
          ;;
        MailFromAddress)
          if [[ ! "$value" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]]; then
            echo "MailFromAddress shape looks invalid." >&2
            exit 1
          fi
          ;;
        SanctumStatefulDomains)
          if [ -z "$value" ]; then
            echo "SanctumStatefulDomains must not be empty." >&2
            exit 1
          fi
          if [[ "$value" =~ ^https?:// ]]; then
            echo "SanctumStatefulDomains must be host(s) only (no scheme)." >&2
            exit 1
          fi
          ;;
        AssetsBucketName)
          if [ -z "$value" ]; then
            echo "AssetsBucketName must not be empty." >&2
            exit 1
          fi
          ;;
        SessionDomain) ;;
        AdminEnabled)
          if [[ ! "$value" =~ ^(true|false)$ ]]; then
            echo "AdminEnabled must be true or false." >&2
            exit 1
          fi
          admin_enabled="$value"
          ;;
        AdminOriginSecretParameterName)
          if [[ ! "$value" =~ ^/[A-Za-z0-9_./-]+$ ]]; then
            echo "Invalid SSM parameter name shape for $key (must start with /)." >&2
            exit 1
          fi
          admin_secret_name="$value"
          ;;
        BrefPhpLayerArn|GdLayerArn) ;;
        *)
          echo "Unknown SAM parameter key: $key" >&2
          exit 1
          ;;
      esac
      ;;
    *)
      echo "Malformed override token (expected Key=Value)." >&2
      exit 1
      ;;
  esac
done

missing=0
for key in "${required[@]}"; do
  if [ -z "${seen[$key]+x}" ]; then
    echo "Missing required parameter: $key" >&2
    missing=1
  fi
done
if [ "$missing" -ne 0 ]; then
  exit 1
fi

if [ "$admin_enabled" = true ] && [ -z "$admin_secret_name" ]; then
  echo "AdminEnabled=true requires AdminOriginSecretParameterName." >&2
  exit 1
fi

echo "SAM parameter overrides OK (${#required[@]} required keys present; values not printed)."
