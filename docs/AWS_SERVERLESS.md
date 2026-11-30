# Serverless deployment definition (AWS SAM + Bref v3)

Status: **defined and validated locally; never deployed.** Plan and remaining work: `battle-arena-infra/docs/aws/AWS_DEPLOYMENT_CHECKPOINT.md`.

## Files

| File | Purpose |
|---|---|
| `template.yaml` | HTTP API, three Lambda functions, roles, log groups |
| `samconfig.toml` | region (`us-east-1`); no secrets |
| `scripts/build-lambda.sh` | builds `.aws-build/app` from an allowlist |
| `php/conf.d/battle-arena.ini` | enables `intl` in the Bref runtime |

## Functions

| Function | Runtime | Timeout | Secrets | AWS permissions |
|---|---|---|---|---|
| `api` | Bref FPM, behind the HTTP API `$default` route | 28 s | APP_KEY, app database URL, Redis URL | own log group, `ssm:GetParameters` on those three, avatar objects under `profiles/*` plus `s3:ListBucket`, invoke the realtime function |
| `console` | Bref console, manual invocation | 300 s | the same three | own log group, `ssm:GetParameters` on those three |
| `migrate` | Bref console, manual invocation | 300 s | **migrator database URL only** | own log group, `ssm:GetParameters` on that one |

- No schedule exists. PvP, turn timeouts and API docs are `false`.
- Log groups keep 7 days. API Gateway access logs are not enabled (realtime tickets travel in query strings elsewhere; keep it that way when logging is added).
- Secrets are `bref-ssm:` references resolved at cold start by `bref/secrets-loader`. With a customer-managed KMS key the roles also need `kms:Decrypt` on that key; the AWS-managed key needs no extra statement.
- The deployment identity (CP-07) needs its own policy. Only it should be allowed to invoke `migrate`.

## Parameters supplied at deploy time

`AppKeyParameterName`, `DatabaseAppUrlParameterName`, `DatabaseMigratorUrlParameterName`, `RedisApiUrlParameterName` (SSM parameter **names**, starting with `/`), `AssetsBucketName`, `RealtimeFunctionName`, `AppUrl`, `FrontendOrigins`, `PublicWebSocketUrl`. Do not commit real values.

Layer ARNs have defaults. Update `BrefPhpLayerArn` together with `bref/bref` (a test compares it with `vendor/bref/bref/layers.json`). Check `GdLayerArn` against the [extra extensions list](https://github.com/brefphp/extra-php-extensions) when upgrading.

## Build and validate (no AWS credentials needed)

```bash
bash scripts/build-lambda.sh          # Linux, PHP 8.4, Composer
sam validate --lint                   # local lint only
```

Deployment (`sam deploy`) is intentionally not documented as a runnable step until checkpoint CP-07. Once deployed, commands are sent as a JSON string payload, for example `"migrate --force"` to the migration function.

## HTTP behaviour

- **Client IP:** Bref reports `127.0.0.1`; `UseLambdaSourceIp` takes the address from the API Gateway request context. Behind CloudFront that is the edge address: handle this in CP-08.
- **Proxies:** `TRUSTED_PROXIES` defaults to `127.0.0.1`, which prevents the Bref bridge from trusting every address.
- **CORS:** answered by Laravel (`FRONTEND_URL`, `CORS_MAX_AGE`); not configured on the HTTP API.
- **API docs:** `API_DOCS_ENABLED`; unset means enabled only for `local` and `testing`.
- The bridge's `/signed-upload-url` route is disabled (`config/bref.php`).

## Not ready yet

Redis, cache, session and database settings (CP-03), mail, and production build/size validation in CI (CP-06). Deploying the template as it is would **not** produce a working API.
