# Serverless deployment definition (AWS SAM + Bref v3)

**Verify live AWS/CloudFormation before treating any stack as complete.** Engineering and runbooks:

| Doc | Purpose |
|---|---|
| [`API_PRODUCTION_DEPLOY.md`](./API_PRODUCTION_DEPLOY.md) | Overrides, IAM, OIDC, Swagger, deploy errors |
| [`PRODUCTION_MIGRATE_AND_INIT.md`](./PRODUCTION_MIGRATE_AND_INIT.md) | Migrate, national catalog, Redis purge, `BA_STATUS` |
| Infra checkpoint | `battle-arena-infra/docs/aws/AWS_DEPLOYMENT_CHECKPOINT.md` |
| Owner checklist | `battle-arena-infra/docs/aws/OWNER_MANUAL_AWS_CHECKLIST.md` |

## Production topology (current)

| Layer | Implementation |
|---|---|
| HTTP API | Laravel **Bref FPM** Lambda + API Gateway HTTP API |
| Artisan (catalog) | Bref **console** Lambda, 300s, manual |
| Migrations | Dedicated Bref console Lambda + Neon **direct** URL only |
| Realtime | Separate repo/stack: Node Lambda + API Gateway WebSocket |
| Frontend | S3 + CloudFront (SPA); same-origin `/api` after CP-08 |
| Data | Neon PostgreSQL, Upstash Redis (~250 MB free storage observed), Resend mail |
| Local | `battle-arena-infra` Compose — same Artisan commands; RustFS/Mailpit stand-ins |

Distinguish **deployed resources** from **integrations that have not passed production smoke** (CloudFront API behaviours, cookie E2E, Upstash post-purge health). Do not mark CP-08/09 complete without verified smoke.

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
| `scripts/run-aws-migrations.sh` / `invoke-bref-console.sh` | Fail CI on `FunctionError` / Artisan exit; invoke uses `--cli-read-timeout 360`, `--cli-connect-timeout 15`, `AWS_MAX_ATTEMPTS=1` |
| `scripts/validate-sam-parameter-overrides.sh` | Deploy override sanity |
| `scripts/post-deploy-smoke.sh` | post-deploy HTTP smoke against `HttpApiUrl` |
| `.github/workflows/ci.yml` | includes `lambda-artifact` job (gates auto-deploy) |
| `.github/workflows/deploy-aws.yml` | auto-deploy after successful CI on `main` + manual `workflow_dispatch` |
| `.github/workflows/migrate-aws.yml` | manual migrate Lambda |
| `.github/workflows/init-production-data.yml` | manual national catalog + learnsets |
| `php/conf.d/battle-arena.ini` | enables `intl` in the Bref runtime |
| `app/Application/Config/ProductionRuntimeGuard.php` | fail-fast production settings |

## Functions

| Function | Runtime | Timeout | Secrets | AWS permissions |
|---|---|---|---|---|
| `api` | Bref FPM, HTTP API `$default` | 28 s | APP_KEY, app DB URL, Redis URL, Resend | logs, SSM (those four), S3 avatars, invoke realtime |
| `console` | Bref console, manual | 300 s | same four + same `PUBLIC_WS_URL` / realtime name as api | logs, SSM (those four) |
| `migrate` | Bref console, manual | 300 s | **migrator DB URL only** | logs, SSM (that one) |

- No EventBridge schedule. PvP and turn timeouts stay `false`.
- `API_DOCS_ENABLED=true` in the template today (Swagger UI + `/api/swagger.json`). Changing that requires owner approval.
- OpenAPI generated at package build (`openapi:sync`); Try-it-out uses `OPENAPI_SERVER_URL` = HTTP API execute-api origin (not CloudFront).
- Log retention **7 days**. API Gateway access logs off.
- Secrets are `bref-ssm:` at cold start only.
- Config is **not** `config:cache`d.
- PokéAPI bulk HTTP cache: `POKEAPI_CACHE_STORE=array` — must not fill Upstash.
- PokéAPI HTTP defaults: 15s timeout, 3 attempts with exponential backoff + jitter; combat imports reuse persisted `moves` rows across invocations.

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

**Manual:** Actions → **Deploy API to AWS** (`workflow_dispatch` on `main`) still works. Optional **run_migrations** checkbox only applies to manual runs (prefer dedicated `migrate-aws.yml`).

1. Realtime already deployed (`battle-arena-realtime-realtime` + `wss://3sz6nrg8e9…/prod`).
2. Set `AWS_API_DEPLOY_ROLE_ARN` + `AWS_API_SAM_PARAMETER_OVERRIDES` (see `API_PRODUCTION_DEPLOY.md`).
3. Merge to `main` (CI must be green) **or** dispatch deploy manually.
4. Capabilities: `CAPABILITY_IAM` + `CAPABILITY_AUTO_EXPAND`. Post-deploy smoke hits `{HttpApiUrl}/api/health`, documentation, and swagger.json.
5. Migrate → (optional Redis purge) → catalog init → execute-api smoke → CloudFront CP-08.

## HTTP / CloudFront (CP-08)

- Same-origin `/api` + `/sanctum` via existing CloudFront (D3).
- Set `SanctumStatefulDomains` to the browser host; `SESSION_SECURE_COOKIE=true`.
- SPA error mapping must not mask API statuses — `battle-arena-web/docs/CLOUDFRONT_API_INTEGRATION.md`.

## Cost safeguards

- No extra paid infra for Phase 1–2 (no SQS, no second CloudFront, no ECR).
- Upstash storage quota (~250 MB): keep PokéAPI payloads out of Redis; targeted `cache:purge-pokeapi` only.
- Never `FLUSHDB` / `FLUSHALL` / unrestricted `cache:clear` in production.
