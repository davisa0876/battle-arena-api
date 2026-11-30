# Serverless deployment definition (AWS SAM + Bref v3)

Status: **CP-03 runtime configuration implemented; never deployed.** Plan: `battle-arena-infra/docs/aws/AWS_DEPLOYMENT_CHECKPOINT.md`.

## Files

| File | Purpose |
|---|---|
| `template.yaml` | HTTP API, three Lambda functions, roles, log groups |
| `samconfig.toml` | region (`us-east-1`); no secrets |
| `scripts/build-lambda.sh` | builds `.aws-build/app` from an allowlist (never caches `config.php`) |
| `php/conf.d/battle-arena.ini` | enables `intl` in the Bref runtime |
| `app/Application/Config/ProductionRuntimeGuard.php` | fail-fast production settings check |

## Functions

| Function | Runtime | Timeout | Secrets | AWS permissions |
|---|---|---|---|---|
| `api` | Bref FPM, behind the HTTP API `$default` route | 28 s | APP_KEY, app database URL, Redis URL, Resend API key | own log group, `ssm:GetParameters` on those four, avatar objects under `profiles/*` plus `s3:ListBucket`, invoke the realtime function |
| `console` | Bref console, manual invocation | 300 s | the same four | own log group, `ssm:GetParameters` on those four |
| `migrate` | Bref console, manual invocation | 300 s | **migrator database URL only** | own log group, `ssm:GetParameters` on that one |

- No schedule exists. PvP, turn timeouts and API docs are `false`.
- Log groups keep 7 days. API Gateway access logs are not enabled.
- Secrets are `bref-ssm:` references resolved at cold start by `bref/secrets-loader`. Never use `${ssm:…}` deploy-time substitution (it would store clear text in the function configuration).
- Configuration is **not** baked with `config:cache`. The build refuses `.env*` and `bootstrap/cache/config.php`.
- The deployment identity (CP-07) needs its own policy. Only it should be allowed to invoke `migrate`.

## Production runtime defaults (Globals)

`REDIS_CLIENT=predis`, `REDIS_DB=0`, `REDIS_CACHE_DB=0`, `REDIS_PREFIX=battle-arena:laravel:`, `CACHE_PREFIX=cache:`, `CACHE_STORE=redis`, `SESSION_DRIVER=redis`, `QUEUE_CONNECTION=sync`, `PVP_REALTIME_DRIVER=lambda`, `PROFILES_DISK=profiles`, `MAIL_MAILER=resend`, `DB_SSLMODE=require`. API/console also set `DB_OMIT_SEARCH_PATH=true` (Neon pooler). Migrate sets `BATTLE_ARENA_RUNTIME=migrate`, keeps a direct DB URL, omits Redis/Resend secrets, and forces `CACHE_STORE=array` / `SESSION_DRIVER=array`.

S3 avatars: `AWS_BUCKET` only — no custom endpoint. Disk config omits access keys so the AWS SDK default credential chain uses the Lambda execution role (including temporary `AWS_SESSION_TOKEN`). Local RustFS keeps explicit keys via `AWS_ENDPOINT`.

## Parameters supplied at deploy time

SSM parameter **names** (values created by the owner; never committed): `AppKeyParameterName`, `DatabaseAppUrlParameterName`, `DatabaseMigratorUrlParameterName`, `RedisApiUrlParameterName`, `ResendApiKeyParameterName`.

Non-secret deploy parameters: `AssetsBucketName`, `RealtimeFunctionName`, `AppUrl`, `FrontendOrigins`, `PublicWebSocketUrl`, `MailFromAddress`.

Layer ARNs have defaults. Update `BrefPhpLayerArn` together with `bref/bref`. Check `GdLayerArn` when upgrading.

## Owner: Parameter Store (SecureString) checklist

Create these parameters in `us-east-1` before deploy (CP-07). Pass only the **parameter names** into SAM. Do not put values in git, chat, or this document.

| Purpose | Content (description only) | Consumed by |
|---|---|---|
| Application key | Laravel `APP_KEY` (`base64:…`) | api, console |
| App database URL | Neon **pooled** URL, app role, `sslmode=require` | api, console |
| Migrator database URL | Neon **direct** (non-pooler) URL, migrator role, `sslmode=require` | migrate only |
| API Redis URL | Upstash `rediss://…` URL for the API ACL user | api, console |
| Resend API key | Resend secret for transactional mail | api, console |

## Build and validate (no AWS credentials needed)

```bash
bash scripts/build-lambda.sh          # Linux, PHP 8.4, Composer
sam validate --lint                   # local lint only
```

Deployment (`sam deploy`) waits for checkpoint CP-07.

## HTTP behaviour

- **Client IP:** `UseLambdaSourceIp` takes the address from the API Gateway request context. Behind CloudFront that is the edge address: CP-08.
- **Proxies:** `TRUSTED_PROXIES` defaults to `127.0.0.1`.
- **CORS:** Laravel (`FRONTEND_URL`, `CORS_MAX_AGE`).
- **API docs:** `API_DOCS_ENABLED`; unset means enabled only for `local` and `testing`.
- **Mail:** Resend in production; Mailpit SMTP remains the local Compose default.
- The bridge's `/signed-upload-url` route is disabled (`config/bref.php`).

## Still later

Realtime Lambda packaging (CP-04), Redis ACL application (CP-05), production artifact size CI (CP-06), deploy/CI (CP-07).
