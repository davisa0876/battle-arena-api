# Serverless deployment definition (AWS SAM + Bref v3)

Status: **Realtime stack CREATE_COMPLETE. API production deploy prepared; API stack not yet deployed.**  
Plan: `battle-arena-infra/docs/aws/AWS_DEPLOYMENT_CHECKPOINT.md`. Owner checklist: `battle-arena-infra/docs/aws/OWNER_MANUAL_AWS_CHECKLIST.md`.  
**API deploy runbook (overrides + IAM):** [`API_PRODUCTION_DEPLOY.md`](./API_PRODUCTION_DEPLOY.md).

## Decision D5

**Zip packaging** (not container images): `CodeUri: .aws-build/app` + Bref PHP/GD layers. Measured production `--no-dev` package (2026-12-01): about **105–129 MB** unzipped, **~20 MB** zip — under Lambda’s 250 MB unzipped limit. No ECR.

## Files

| File | Purpose |
|---|---|
| `template.yaml` | HTTP API, three Lambda functions, roles, log groups |
| `samconfig.toml` | region (`us-east-1`); no secrets |
| `scripts/build-lambda.sh` | builds `.aws-build/app` + size budgets; allowlist only |
| `scripts/zip-lambda-artifact.php` | zip helper when `zip` is unavailable |
| `scripts/run-build-lambda-docker.sh` | optional Docker host helper |
| `.github/workflows/ci.yml` | includes `lambda-artifact` job (gates auto-deploy) |
| `.github/workflows/deploy-aws.yml` | auto-deploy after successful CI on `main` + manual `workflow_dispatch` |
| `scripts/post-deploy-smoke.sh` | post-deploy HTTP smoke against `HttpApiUrl` |
| `php/conf.d/battle-arena.ini` | enables `intl` in the Bref runtime |
| `app/Application/Config/ProductionRuntimeGuard.php` | fail-fast production settings check |

## Functions

| Function | Runtime | Timeout | Secrets | AWS permissions |
|---|---|---|---|---|
| `api` | Bref FPM, HTTP API `$default` | 28 s | APP_KEY, app DB URL, Redis URL, Resend | logs, SSM (those four), S3 avatars, invoke realtime |
| `console` | Bref console, manual | 300 s | same four | logs, SSM (those four) |
| `migrate` | Bref console, manual | 300 s | **migrator DB URL only** | logs, SSM (that one) |

- No schedule. PvP and turn timeouts stay `false`. `API_DOCS_ENABLED=true` (Swagger UI + `/api/swagger.json`); `APP_DEBUG` stays `false`.
- OpenAPI is generated at package build (`openapi:sync`); Swagger Try-it-out uses `OPENAPI_SERVER_URL` = HTTP API execute-api origin (not CloudFront).
- Log retention 7 days. API Gateway access logs off.
- Secrets are `bref-ssm:` at cold start only.
- Config is **not** `config:cache`d.

## Parameters (deploy time)

SSM **names**: `AppKeyParameterName`, `DatabaseAppUrlParameterName`, `DatabaseMigratorUrlParameterName`, `RedisApiUrlParameterName`, `ResendApiKeyParameterName`.

Non-secret: `AssetsBucketName`, `RealtimeFunctionName`, `AppUrl`, `FrontendOrigins`, `PublicWebSocketUrl`, `OpenApiServerUrl` (HTTP API `HttpApiUrl` origin), `MailFromAddress`, `SanctumStatefulDomains`, `SessionDomain` (optional).

## Build and validate (no AWS credentials)

```bash
bash scripts/build-lambda.sh          # Linux/CI PHP 8.4 + Composer
# or: bash scripts/run-build-lambda-docker.sh
sam validate --lint
```

Budgets (defaults): unzipped ≤ 200 MB, zip ≤ 60 MB.

## Deploy (CI/CD)

**Automatic:** after the **CI** workflow succeeds on a **push** to `main`, `Deploy API to AWS` runs for that exact commit (`workflow_run.head_sha`). Outdated CI completions are skipped when `main` has moved. Pull requests never deploy. Concurrent deploys are serialized (`deploy-aws-api`). Migrations are **not** run on auto-deploy.

**Manual:** Actions → **Deploy API to AWS** (`workflow_dispatch` on `main`) still works. Optional **run_migrations** checkbox only applies to manual runs.

1. Realtime already deployed (`battle-arena-realtime-realtime` + `wss://3sz6nrg8e9…/prod`).
2. Set `AWS_API_DEPLOY_ROLE_ARN` + `AWS_API_SAM_PARAMETER_OVERRIDES` (see `API_PRODUCTION_DEPLOY.md`).
3. Merge to `main` (CI must be green) **or** dispatch deploy manually.
4. Capabilities: `CAPABILITY_IAM` + `CAPABILITY_AUTO_EXPAND`. Post-deploy smoke hits `{HttpApiUrl}/api/health`, documentation, and swagger.json.

## HTTP / CloudFront (CP-08)

- Same-origin `/api` + `/sanctum` via existing CloudFront (D3).
- Set `SanctumStatefulDomains` to the browser host; `SESSION_SECURE_COOKIE=true`.
- SPA error mapping must not mask API statuses — `battle-arena-web/docs/CLOUDFRONT_API_INTEGRATION.md`.
