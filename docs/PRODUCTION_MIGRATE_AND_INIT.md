# Production migrations and catalog initialization

Manual AWS operations only (`workflow_dispatch` on `main`). Auto-deploy never runs these unless you explicitly check migrate on the deploy workflow (prefer this dedicated migrate workflow).

## Prerequisites

| Item | Notes |
|---|---|
| Stack | `battle-arena-api` CREATE_COMPLETE |
| GitHub var | `AWS_API_DEPLOY_ROLE_ARN` = deploy OIDC role |
| Neon | Migrator **direct** URL in SSM (`DatabaseMigratorUrlParameterName`); app uses pooled URL |
| PokéAPI | Console Lambda needs outbound HTTPS (no VPC required) |

## IAM additions for the deploy role

Keep existing deploy permissions, and ensure:

| Action | Resource |
|---|---|
| `lambda:InvokeFunction` | `arn:aws:lambda:us-east-1:ACCOUNT:function:battle-arena-api-migrate` |
| `lambda:InvokeFunction` | `arn:aws:lambda:us-east-1:ACCOUNT:function:battle-arena-api-console` |
| `cloudformation:DescribeStacks` | stack `battle-arena-api` (already required for deploy) |

No SQS, EventBridge, or extra paid services are required for Phase 1–2.

## GitHub repository variables

| Variable | Purpose |
|---|---|
| `AWS_API_DEPLOY_ROLE_ARN` | OIDC role for migrate + init + deploy workflows |
| `AWS_API_SAM_PARAMETER_OVERRIDES` | Deploy only (unchanged) |

## Phase 1 — Migrations

Actions → **Migrate API database (AWS)** on `main`.

1. Assumes OIDC role.
2. Resolves `MigrateFunctionName` (dedicated Neon migrator credentials only).
3. `migrate:status` via `scripts/run-aws-migrations.sh` — **“Migration table not found” is allowed** on a fresh DB (no Composer `vendor/` on the runner; helpers use `require_once` / plain PHP only).
4. `migrate --force --no-interaction` (unless “status only”).
5. `migrate:status` again (must succeed; missing table is **not** allowed after migrate).
6. Fails the job on connection/permission/Lambda/`FunctionError`/non-zero Artisan exit. Expected empty-DB FunctionErrors do not emit `::error::` annotations.

Concurrency group: `migrate-aws-api` (shared with the optional post-deploy migrate job — no overlapping migrates).

Local Compose equivalent:

```bash
docker compose exec api php artisan migrate:status
docker compose exec api php artisan migrate
```

## Phase 2 — Full national catalog init

Actions → **Init production catalog data (AWS)** on `main`.

Uses **console** Lambda (app DB + Redis), **not** the migrator Lambda. Console shares Api `ProductionRuntimeGuard` inputs (`PUBLIC_WS_URL`, `PVP_REALTIME_LAMBDA_FUNCTION`, app secrets) so Artisan catalog commands can boot in production.

Order:

1. Optional checkpoint reset (`catalog:checkpoint-reset`).
2. Loop `catalog:import-national-batch --batch=15` until `BA_STATUS=COMPLETE` (imports only **missing** national species; resolves evolutions when done).
3. Loop `combat:import-learnsets-batch --batch=10` until complete (type chart fixture + per-creature learnsets; skips permanently failed creatures in checkpoint meta).
4. `catalog:validate-production --require-complete`.
5. HTTP smoke (`/api/health` + creatures list).

Idempotent: re-running skips present species/learnsets and resumes from remaining gaps. Checkpoints live in `catalog_import_checkpoints`.

Defaults stay `QUEUE_CONNECTION=sync` (no SQS). Batches respect the 300s console timeout.

PokéAPI HTTP responses are cached with `POKEAPI_CACHE_STORE=array` (per Lambda/process memory only). They must **not** be written to Upstash Redis. Redis remains for sessions, rate limits, auth tickets, and runtime cache.

### Forbidden in production

- `db:seed` / `DatabaseSeeder` (throws in production)
- `PvpPreviewTrainersSeeder` (local/testing only)
- MVP-only catalog as the final production state (national dex is required)
- `FLUSHDB` / `FLUSHALL` / unrestricted `php artisan cache:clear` against production Redis

### Safe Redis cleanup (legacy `pokeapi:*` keys only)

If Upstash hit the free-tier capacity quota from older imports that cached PokéAPI JSON into Redis:

1. Deploy the build that sets `POKEAPI_CACHE_STORE=array` (default).
2. Dry-run (Console Lambda / local with prod Redis URL — **owner approval required** before any `--execute`):

```bash
php artisan cache:purge-pokeapi
# or via Bref console:
# CLI='cache:purge-pokeapi --no-interaction' bash scripts/invoke-bref-console.sh
```

3. Execute bounded deletes (SCAN + UNLINK/DEL batches; never flush):

```bash
php artisan cache:purge-pokeapi --execute --delete-batch=100 --max-keys=50000
```

4. Re-run **Init production catalog data** — Postgres rows and `catalog_import_checkpoints` are preserved; transient infra failures are **not** permanent skips.

### Redeploy + resume (after merge)

1. Merge the fix to `main` (owner).
2. Owner-approved API `deploy-aws` so Console/Api pick up `POKEAPI_CACHE_STORE=array`.
3. Owner-approved dry-run then `--execute` of `cache:purge-pokeapi` if Redis is still over quota.
4. Re-run `migrate-aws` only if schema pending (not required for this cache fix).
5. Re-run **Init production catalog data** on `main` (resume from checkpoints; do not reset unless intentional).

Local Compose (same commands):

```bash
docker compose exec api php artisan migrate
docker compose exec api php artisan catalog:import-national-batch --batch=15
# repeat until BA_STATUS=COMPLETE
docker compose exec api php artisan combat:import-learnsets-batch --batch=10
# repeat until BA_STATUS=COMPLETE
docker compose exec api php artisan catalog:validate-production --require-complete
```

## PvP / schedule

`GAME_FEATURE_PVP=false` and `PVP_TURN_TIMEOUT_ENABLED=false` remain. EventBridge scheduling stays deferred.
