# Laravel API production deploy

Status (verify in AWS before trusting any “complete” claim):

| Resource | State |
|---|---|
| Realtime stack `battle-arena-realtime` | **CREATE_COMPLETE** (live WebSocket) |
| API stack `battle-arena-api` | **Deployed enough to run Console/Migrate Lambdas** (catalog init was attempted). Treat full production smoke (CP-08/09) as **not done** until owner confirms |
| Web S3 + CloudFront | **Deployed** (static SPA). `/api*` path routing to API = **owner console work pending** |
| GitHub Actions vars on `battle-arena-api` | Must be present for redeploy/migrate/init; confirm in repo settings |

Realtime is live. This document covers **API** deploy, migrate, and catalog init. Do **not** paste SSM secret **values** here.

## Architecture (current)

| Piece | Production choice |
|---|---|
| API | Laravel on AWS Lambda (Bref v3 zip) + API Gateway **HTTP API** |
| Console / Migrate | Separate Bref **console** Lambdas (300s), manual invoke only |
| Realtime | Node Lambda + API Gateway **WebSocket** (`battle-arena-realtime`) |
| Web | React static on **S3 + CloudFront** |
| DB | **Neon** PostgreSQL 16 — pooled URL for app/console; **direct** URL for migrate only |
| Redis | **Upstash** `rediss://` (TLS), free-tier storage observed at **250 MB** hard quota |
| Mail | **Resend** (SSM SecureString API key) |
| Avatars | Private S3 bucket via Lambda role (`PROFILES_DISK=profiles`) |
| Queues | `QUEUE_CONNECTION=sync` — no SQS in Phase 1–2 |
| PvP | `GAME_FEATURE_PVP=false` — not enabled in production |

Local parity: `battle-arena-infra` Docker Compose (Bref-style API + RustFS + Mailpit). Same Artisan catalog/migrate commands.

## Deployed realtime outputs (fixed)

| Item | Value |
|---|---|
| Region | `us-east-1` |
| `PUBLIC_WS_URL` / `PublicWebSocketUrl` | `wss://3sz6nrg8e9.execute-api.us-east-1.amazonaws.com/prod` |
| `PVP_REALTIME_LAMBDA_FUNCTION` / `RealtimeFunctionName` | `battle-arena-realtime-realtime` |
| Realtime Lambda ARN | `arn:aws:lambda:us-east-1:555703939808:function:battle-arena-realtime-realtime` |

The SAM `ApiRole` grants `lambda:InvokeFunction` on `function:${RealtimeFunctionName}`. Pass the function **name** (not the ARN) as `RealtimeFunctionName`.

**ConsoleFunction** must receive the same `PUBLIC_WS_URL` and `PVP_REALTIME_LAMBDA_FUNCTION` as ApiFunction (`ProductionRuntimeGuard` application checks). MigrateFunction stays `BATTLE_ARENA_RUNTIME=migrate` (DB-only).

## GitHub Actions variables

| Variable | Exact content |
|---|---|
| `AWS_API_DEPLOY_ROLE_ARN` | `arn:aws:iam::555703939808:role/BattleArena-Api-Deploy` |
| `AWS_API_SAM_PARAMETER_OVERRIDES` | Single line of `Key=Value` pairs (**no spaces inside values**). Template: |

```text
AppKeyParameterName=/YOUR/APP_KEY_PARAM DatabaseAppUrlParameterName=/YOUR/APP_DB_PARAM DatabaseMigratorUrlParameterName=/YOUR/MIGRATOR_DB_PARAM RedisApiUrlParameterName=/YOUR/API_REDIS_PARAM ResendApiKeyParameterName=/YOUR/RESEND_PARAM AssetsBucketName=YOUR_PRIVATE_PROFILES_BUCKET RealtimeFunctionName=battle-arena-realtime-realtime AppUrl=https://d1khw7zf8fdoya.cloudfront.net FrontendOrigins=https://d1khw7zf8fdoya.cloudfront.net PublicWebSocketUrl=wss://3sz6nrg8e9.execute-api.us-east-1.amazonaws.com/prod OpenApiServerUrl=https://YOUR_HTTP_API_ID.execute-api.us-east-1.amazonaws.com MailFromAddress=YOUR_VERIFIED_RESEND_FROM SanctumStatefulDomains=d1khw7zf8fdoya.cloudfront.net SessionDomain=
```

Replace only the `YOUR_*` placeholders and confirm SSM **names** in Parameter Store. Keep CloudFront host and realtime URL/function as above for same-origin cookie auth (CP-08 path routing).

`OpenApiServerUrl` must be the stack **`HttpApiUrl` origin** (execute-api, **https**, no path, no trailing slash) — **not** CloudFront — so Swagger Try-it-out hits API Gateway.

Validate locally (script prints pass/fail only):

```bash
SAM_PARAMS='…paste overrides…' bash scripts/validate-sam-parameter-overrides.sh
```

### OIDC trust (deploy role)

Trust `sub` for `BattleArena-Api-Deploy` must equal the immutable GitHub OIDC subject for `main`:

```text
repo:davisa0876@136485069/battle-arena-api@1469337017:ref:refs/heads/main
```

Audience: `sts.amazonaws.com`. Do **not** attach a GitHub Actions `environment:` to deploy jobs without updating that `sub`.

After variables are set, a green **CI** run on a **push** to `main` auto-deploys that commit (see `.cursor/rules/90-aws-cicd.mdc`). Pull requests never deploy. Manual **Actions → Deploy API to AWS** remains available; **run_migrations** is manual-only (prefer dedicated **Migrate API database**).

## Exact order of operations

1. Realtime stack live (done).
2. Confirm GitHub variables + SSM SecureString **names** (APP_KEY, app DB, migrator DB, Redis API, Resend).
3. Deploy API on `main` via green CI auto-deploy **or** Actions → **Deploy API to AWS** (`CAPABILITY_IAM` + `CAPABILITY_AUTO_EXPAND`). Prefer **not** checking migrate on deploy.
4. Actions → **Migrate API database (AWS)** (`migrate-aws.yml`). Shared concurrency `migrate-aws-api`.
5. If Redis was polluted by legacy `pokeapi:*` keys: owner-approved `cache:purge-pokeapi` dry-run then `--execute` (see [`PRODUCTION_MIGRATE_AND_INIT.md`](./PRODUCTION_MIGRATE_AND_INIT.md)).
6. Actions → **Init production catalog data (AWS)** until `BA_STATUS=COMPLETE` for creatures + learnsets + validate.
7. Note `HttpApiUrl`; smoke `/api/health` and catalog list on execute-api.
8. Owner wires CloudFront `/api*` + `/sanctum*` (CP-08); re-check cookie login and Swagger only if docs stay enabled.

## IAM notes

**Execution roles (template):**

| Role | SSM | Other |
|---|---|---|
| ApiRole | APP_KEY, app DB, Redis, Resend | logs; S3 `profiles/*` + ListBucket; `lambda:InvokeFunction` realtime |
| ConsoleRole | same four | logs only (catalog init does not need S3/realtime invoke) |
| MigrateRole | migrator DB URL **only** | logs only |

**Deploy role:** CloudFormation on `battle-arena-api`; SAM artifact S3; IAM create/pass stack roles; Lambda + HTTP API + log groups; `lambda:InvokeFunction` on `battle-arena-api-migrate` and `battle-arena-api-console` for migrate/init workflows.

### API Gateway TagResource AccessDenied workaround

Some accounts deny `apigateway:TagResource` via SCP. If deploy fails on tagging:

- Prefer deploying without requiring extra tags, or
- Pass allowed tags via `sam deploy --tags Key=Value` when the account policy allows those keys,
- Do **not** invent a paid tagging product or widen IAM to `*` on unrelated resources.

## Neon / Redis / S3 / CloudFront

| Integration | Requirement |
|---|---|
| Neon app/console | **Pooled** URL in SSM; `DB_OMIT_SEARCH_PATH=true`; `sslmode=require` |
| Neon migrate | **Direct** URL in SSM (migrator user); `BATTLE_ARENA_RUNTIME=migrate`; `DB_OMIT_SEARCH_PATH=false` |
| Roles | Dedicated app vs migrator DB users; migrator must own/grant objects the app needs |
| Upstash | API ACL user `rediss://` in SSM; prefixes `REDIS_PREFIX=battle-arena:laravel:` + `CACHE_PREFIX=cache:`; **250 MB** free-tier storage quota observed in production |
| S3 | Private profiles bucket in `AssetsBucketName`; no access keys in env |
| CloudFront | Prefer `AppUrl` / `FrontendOrigins` / `SanctumStatefulDomains` = SPA host after `/api*` behaviours exist |

## Swagger / OpenAPI (production)

| Item | Current template behaviour |
|---|---|
| `API_DOCS_ENABLED` | `true` in SAM Globals (UI + `/api/swagger.json` publicly reachable when enabled) |
| Spec build | `openapi:sync` during `scripts/build-lambda.sh` (`L5_SWAGGER_GENERATE_ALWAYS=false` at runtime) |
| Try-it-out server | `OPENAPI_SERVER_URL` / `L5_SWAGGER_CONST_HOST` = **HttpApi execute-api origin** |
| Auth | Protected operations keep Sanctum; public docs do not bypass route auth |

**Do not change production docs exposure** (enable/disable) without owner approval. If docs must be closed later, set `API_DOCS_ENABLED=false` via an approved template/parameter change and redeploy.

After deploy, verify:

1. `GET {HttpApiUrl}/api/swagger.json` returns OpenAPI 3 JSON.
2. Try-it-out host is execute-api (not CloudFront) until CP-08 is verified.
3. Documented paths match Laravel routes (regenerate via `openapi:sync` when contracts change).
4. CORS / cookies: browser Try-it-out against execute-api may differ from CloudFront same-origin; prefer bearer tests for execute-api.

## Common deployment errors

| Symptom | Likely cause | Fix |
|---|---|---|
| CloudFormation `ROLLBACK_COMPLETE` | Previous failed create left a dead stack | Delete the failed stack (owner), fix template/IAM/params, redeploy |
| `apigateway:TagResource` AccessDenied | SCP / missing tag permission | See TagResource workaround above |
| `AssumeRoleWithWebIdentity` fails | Wrong OIDC `sub`, audience, or role ARN variable | Align trust `sub` with immutable GitHub OIDC customization; set `AWS_API_DEPLOY_ROLE_ARN` |
| Empty/missing GitHub Actions variables | Repo vars never set | Set `AWS_API_DEPLOY_ROLE_ARN` + `AWS_API_SAM_PARAMETER_OVERRIDES` |
| `PUBLIC_WS_URL must be a wss:// URL` | Console/Api missing `PublicWebSocketUrl` | Pass `PublicWebSocketUrl=wss://…`; ConsoleFunction must mirror Api env |
| Neon auth / placeholder credentials | SSM URL still a stub or wrong role | Put real pooled/direct URLs in SSM SecureStrings; never commit values |
| `ERR DB capacity quota exceeded` (Upstash ~250 MB) | Legacy `pokeapi:*` JSON in Redis | Deploy array-store PokéAPI cache; `cache:purge-pokeapi`; resume init — see migrate/init doc |
| `Migration table not found` on first migrate | Empty DB | Expected; `run-aws-migrations.sh` continues then re-checks status |
| Catalog `BA_STATUS=FAILED` mid-batch | Infra/provider error | Checkpoints preserved; fix cause; re-run init (idempotent). Transient failures must not permanently skip creatures |

## CI/CD behaviour

| Trigger | Deploys? | Migrations |
|---|---|---|
| Push to `main` + CI success | Yes (exact CI SHA; skips if `main` moved) | No |
| Pull request CI | No | No |
| Feature branch | No | No |
| `workflow_dispatch` on `main` | Yes | Only if **run_migrations** checked |

Post-deploy: `scripts/post-deploy-smoke.sh` against stack `HttpApiUrl` (`/api/health`, `/api/documentation`, `/api/swagger.json`, JSON 404 envelope).

## Deploy checklist

1. Set the two GitHub variables (include `OpenApiServerUrl`).
2. Confirm APP_KEY + Resend (+ Neon/Redis) parameters exist as SecureStrings.
3. Merge to `main` with green CI (auto-deploy) **or** Actions → **Deploy API to AWS** manually.
4. Confirm post-deploy smoke passed; note `HttpApiUrl`.
5. Actions → **Migrate API database (AWS)** then Redis purge if needed then **Init production catalog data (AWS)** — [`PRODUCTION_MIGRATE_AND_INIT.md`](./PRODUCTION_MIGRATE_AND_INIT.md). Prefer dedicated migrate over the deploy checkbox.
6. Smoke execute-api health + catalog; only then CP-08 CloudFront.
