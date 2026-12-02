# Production migrations and catalog initialization

Manual AWS operations only (`workflow_dispatch` on `main`). Auto-deploy never runs these unless you explicitly check migrate on the deploy workflow (prefer the dedicated migrate workflow).

Companion: [`API_PRODUCTION_DEPLOY.md`](./API_PRODUCTION_DEPLOY.md) · [`AWS_SERVERLESS.md`](./AWS_SERVERLESS.md).

## Prerequisites

| Item | Notes |
|---|---|
| Stack | `battle-arena-api` present with Migrate + Console functions |
| GitHub var | `AWS_API_DEPLOY_ROLE_ARN` = deploy OIDC role |
| Neon | Migrator **direct** URL in SSM (`DatabaseMigratorUrlParameterName`); app/console use **pooled** URL |
| Redis | Upstash API ACL in SSM; free-tier storage ~**250 MB** hard quota |
| PokéAPI | Console Lambda needs outbound HTTPS (no VPC) |

## IAM additions for the deploy role

| Action | Resource |
|---|---|
| `lambda:InvokeFunction` | `…:function:battle-arena-api-migrate` |
| `lambda:InvokeFunction` | `…:function:battle-arena-api-console` |
| `cloudformation:DescribeStacks` | stack `battle-arena-api` |

No SQS, EventBridge, or extra paid services for Phase 1–2.

## GitHub repository variables

| Variable | Purpose |
|---|---|
| `AWS_API_DEPLOY_ROLE_ARN` | OIDC role for migrate + init + deploy |
| `AWS_API_SAM_PARAMETER_OVERRIDES` | Deploy only |

## Database roles and connections

| Runtime | Lambda | SSM URL | Notes |
|---|---|---|---|
| Application + console Artisan | `api`, `console` | Neon **pooled** | `DB_OMIT_SEARCH_PATH=true`, `sslmode=require` |
| Migrations only | `migrate` | Neon **direct** | Migrator DB user; `BATTLE_ARENA_RUNTIME=migrate`; never use pooler for DDL |

Dedicated **app** and **migrator** roles: migrator creates schema; ensure app can use migrator-created objects (grants/ownership as configured by owner). Secrets stay in SSM SecureStrings — never document real passwords.

## Phase 1 — Migrations

Actions → **Migrate API database (AWS)** on `main`.

1. Assumes OIDC role.
2. Resolves `MigrateFunctionName` (dedicated Neon migrator credentials only).
3. `migrate:status` via `scripts/run-aws-migrations.sh` — **“Migration table not found” is allowed** on a fresh DB (helpers use `require_once` / plain PHP; no Composer `vendor/` on the runner).
4. `migrate --force --no-interaction` (unless “status only”).
5. `migrate:status` again (must succeed; missing table is **not** allowed after migrate).
6. Fails the job on connection/permission/Lambda/`FunctionError`/non-zero Artisan exit. Expected empty-DB FunctionErrors do not emit `::error::` annotations.

Concurrency group: `migrate-aws-api` (shared with optional post-deploy migrate — no overlapping migrates).

Local Compose:

```bash
docker compose exec api php artisan migrate:status
docker compose exec api php artisan migrate
```

## Phase 2 — Full national catalog init

Actions → **Init production catalog data (AWS)** on `main`.

Uses **console** Lambda (app DB + Redis), **not** the migrator Lambda. Console shares Api `ProductionRuntimeGuard` inputs (`PUBLIC_WS_URL`, `PVP_REALTIME_LAMBDA_FUNCTION`, app secrets) so Artisan can boot in production.

### Workflow behaviour and `BA_STATUS`

Init loops print machine-readable status lines:

| Output | Meaning | Workflow action |
|---|---|---|
| `BA_STATUS=CONTINUE` | More work remains | Loop next batch |
| `BA_STATUS=COMPLETE` | Stage finished | Advance to next stage / finish |
| `BA_STATUS=FAILED` | Batch aborted | Fail the job; fix cause and re-run |

Mapped from `App\Enums\Catalog\BatchWorkflowStatus` (`continue` / `complete` / `failed`).

Default workflow settings (confirm in Actions UI):

| Stage | Command | Typical batch / attempts |
|---|---|---|
| Optional reset | `catalog:checkpoint-reset` | Only when intentionally wiping checkpoints |
| National creatures | `catalog:import-national-batch --batch=15` | Until `BA_STATUS=COMPLETE` (`max_creature_attempts` default **90**) |
| Combat learnsets | `combat:import-learnsets-batch --batch=5` | Until `BA_STATUS=COMPLETE` (`max_combat_attempts` default **280**) |
| Validate | `catalog:validate-production --require-complete` | Once |
| HTTP smoke | `/api/health` + creatures list | Once |

Combat defaults are sized for the full national dex under the **300s** Console Lambda timeout: batch **5** (not 10) keeps PokéAPI work inside one invocation; **280** attempts cover ~national_count/5 plus transient headroom.

PokéAPI HTTP (Console runtime config):

| Setting | Default | Notes |
|---|---|---|
| `POKEAPI_TIMEOUT_SECONDS` | **15** | Per-request; raised from 8 after production `cURL error 28` on `/move/*` |
| `POKEAPI_RETRY_TIMES` | **3** | Total attempts; retries timeouts, 408/425/429, and 5xx only |
| `POKEAPI_RETRY_SLEEP_MS` / `_MAX_MS` / `_JITTER_MS` | 200 / 2000 / 100 | Exponential backoff + jitter |
| `POKEAPI_REQUEST_DELAY_MS` | 100 | Spacing between distinct requests |
| `POKEAPI_CACHE_STORE` | `array` | Invocation-scoped only — never bulk JSON in Upstash |

Combat learnset import resolves moves in this order: **in-memory cache → existing `moves` rows in PostgreSQL → PokéAPI**. Persisted engine-eligible moves are reused across Lambda invocations so the same `/move/{id}` payload is not re-downloaded every batch. Learnset rows for a creature are written in **one transaction after every move ref resolves**; a mid-import timeout/5xx aborts with **no partial learnset replace**, so the creature stays in the missing set and remains retryable (not permanently skipped).

Checkpoints live in PostgreSQL table `catalog_import_checkpoints` (not Redis). Imports are **idempotent**: missing species/learnsets only; re-runs resume gaps. `QUEUE_CONNECTION=sync` (no SQS).

### Console invoke timeouts (GitHub Actions → Lambda)

`scripts/invoke-bref-console.sh` must out-wait the Console function (CloudWatch showed ~100s successful batches while the CLI default **60s** read timeout aborted first):

| Setting | Value | Why |
|---|---|---|
| Console Lambda timeout / memory | **300s** / **1024 MB** (unchanged) | Hard stop inside AWS |
| `--cli-read-timeout` | **360** | Wait past Lambda timeout; avoid “Read timeout on endpoint URL” |
| `--cli-connect-timeout` | **15** | Fail fast on connect issues |
| `AWS_MAX_ATTEMPTS=1` | scoped to the invoke | No automatic CLI retries that could double-run Artisan after ambiguous transport errors |

Invocation stays **synchronous**. `FunctionError` and Bref Artisan `exitCode` validation are unchanged (`parse-bref-console-payload.php`).

**Deploy note:** workflow/script CLI timeout defaults apply from the Actions checkout (**no Lambda redeploy**). PokéAPI timeout/retry changes and PostgreSQL move reuse live in Console PHP — **API/Console redeploy is required** before production init picks them up.

### Recovery after partial failure

1. Do **not** reset checkpoints unless you intend to re-evaluate from scratch.
2. Fix infra cause (Redis quota, Neon, PokéAPI rate limit, Lambda timeout, CLI read timeout).
3. Re-run **Init production catalog data** (optionally `skip_creatures=true` once creatures are complete) — resumes from DB + checkpoints.
4. Transient infra/provider failures must **not** permanently skip creatures (only true permanent provider failures belong in learnset skip meta).

### Species that can never be imported

A species whose PokéAPI resource returns HTTP 404/410, has no default variety, or has incomplete data is recorded in the `creatures.national` checkpoint (`meta.skipped_species_ids`) and no longer re-selected, so it cannot stall the batch loop. Timeouts, 429, server and infrastructure errors stay retryable. The batch table and `catalog:validate` metrics show the count. To retry skipped species, run `catalog:import-national-batch --reset-checkpoint` (existing creature rows are kept).

## Redis architecture and cost management

### Capacity

Upstash free tier in this project has been observed as a hard **~250 MB** storage quota (`ERR DB capacity quota exceeded`). Exceeding it blocks **all** Redis-dependent boots (sessions, cache, tickets, Console Artisan).

### Ownership and prefixes

| Concern | Owner | Store / keys | TTL |
|---|---|---|---|
| Sessions, rate limits, Sanctum/tickets, runtime cache | Laravel app | Upstash Redis (`CACHE_STORE=redis`, `SESSION_DRIVER=redis`) with `REDIS_PREFIX` / `CACHE_PREFIX` | Framework / feature TTLs |
| PokéAPI HTTP response bodies during import | **Console process only** | `POKEAPI_CACHE_STORE=array` (default) — **per Lambda invocation memory** | Process lifetime; never Upstash |
| Catalog progress | PostgreSQL | `catalog_import_checkpoints` | Durable |

Do **not** cache unbounded external API payloads into shared Redis. Explicit TTLs and store ownership are mandatory for any new cache write.

### Forbidden in production

- `FLUSHDB` / `FLUSHALL`
- Unrestricted `php artisan cache:clear` against production Redis
- `db:seed` / `DatabaseSeeder` / `PvpPreviewTrainersSeeder`
- Leaving MVP-only catalog as the final production state (national dex required)
- Permanent “skip this creature forever” on transient Redis/Neon errors

### Safe Redis cleanup (legacy `pokeapi:*` only)

If older imports wrote PokéAPI JSON into Redis:

1. Deploy the build with `POKEAPI_CACHE_STORE=array` (default).
2. Dry-run (**owner approval** before `--execute`):

```bash
php artisan cache:purge-pokeapi
# Console Lambda:
# CLI='cache:purge-pokeapi --no-interaction' bash scripts/invoke-bref-console.sh
```

3. Bounded deletes (SCAN + UNLINK/DEL; never flush):

```bash
php artisan cache:purge-pokeapi --execute --delete-batch=100 --max-keys=50000
```

4. Re-run init — Postgres and checkpoints stay; resume gaps.

### Redeploy + resume (after Redis/cache fix merge)

1. Merge fix to `main` (owner).
2. Owner-approved `deploy-aws` so Console/Api pick up array PokéAPI store.
3. Owner-approved purge dry-run then `--execute` if still over quota.
4. Re-run `migrate-aws` only if schema pending.
5. Re-run **Init production catalog data** (no checkpoint reset unless intentional).

Local Compose:

```bash
docker compose exec api php artisan migrate
docker compose exec api php artisan catalog:import-national-batch --batch=15
# repeat until BA_STATUS=COMPLETE
docker compose exec api php artisan combat:import-learnsets-batch --batch=5
# repeat until BA_STATUS=COMPLETE
docker compose exec api php artisan catalog:validate-production --require-complete
```

## Validation expectations

`catalog:validate-production --require-complete` must confirm national-scale creature coverage and combat learnset completeness per project rules. HTTP smoke after validate: `/api/health` and a creatures list page.

## PvP / schedule

`GAME_FEATURE_PVP=false` and `PVP_TURN_TIMEOUT_ENABLED=false`. EventBridge scheduling stays deferred until owner approval.
