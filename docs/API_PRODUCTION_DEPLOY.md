# Laravel API production deploy (after realtime CREATE_COMPLETE)

Realtime is live. This document prepares the **API** stack only. Do not paste SSM secret **values** here.

## Deployed realtime outputs (fixed)

| Item | Value |
|---|---|
| Region | `us-east-1` |
| `PUBLIC_WS_URL` / `PublicWebSocketUrl` | `wss://3sz6nrg8e9.execute-api.us-east-1.amazonaws.com/prod` |
| `PVP_REALTIME_LAMBDA_FUNCTION` / `RealtimeFunctionName` | `battle-arena-realtime-realtime` |
| Realtime Lambda ARN | `arn:aws:lambda:us-east-1:555703939808:function:battle-arena-realtime-realtime` |

The SAM `ApiRole` already grants `lambda:InvokeFunction` on `function:${RealtimeFunctionName}`. Pass the function **name** above (not the ARN) as `RealtimeFunctionName`.

## GitHub Actions variables (currently must be set — repo has **0** variables)

| Variable | Exact content |
|---|---|
| `AWS_API_DEPLOY_ROLE_ARN` | `arn:aws:iam::555703939808:role/BattleArena-Api-Deploy` |
| `AWS_API_SAM_PARAMETER_OVERRIDES` | Single line of `Key=Value` pairs (**no spaces inside values**). Template: |

```text
AppKeyParameterName=/YOUR/APP_KEY_PARAM DatabaseAppUrlParameterName=/YOUR/APP_DB_PARAM DatabaseMigratorUrlParameterName=/YOUR/MIGRATOR_DB_PARAM RedisApiUrlParameterName=/YOUR/API_REDIS_PARAM ResendApiKeyParameterName=/YOUR/RESEND_PARAM AssetsBucketName=YOUR_PRIVATE_PROFILES_BUCKET RealtimeFunctionName=battle-arena-realtime-realtime AppUrl=https://d1khw7zf8fdoya.cloudfront.net FrontendOrigins=https://d1khw7zf8fdoya.cloudfront.net PublicWebSocketUrl=wss://3sz6nrg8e9.execute-api.us-east-1.amazonaws.com/prod OpenApiServerUrl=https://YOUR_HTTP_API_ID.execute-api.us-east-1.amazonaws.com MailFromAddress=YOUR_VERIFIED_RESEND_FROM SanctumStatefulDomains=d1khw7zf8fdoya.cloudfront.net SessionDomain=
```

Replace only the `YOUR_*` placeholders and confirm SSM **names** in Parameter Store. Keep CloudFront host and realtime URL/function as above for same-origin cookie auth (CP-08 path routing). `OpenApiServerUrl` must be the stack **`HttpApiUrl` origin** (execute-api, no path) — not CloudFront — so Swagger Try-it-out hits the API Gateway URL.

Validate locally (values not printed by the script beyond pass/fail):

```bash
SAM_PARAMS='…paste overrides…' bash scripts/validate-sam-parameter-overrides.sh
```

## Prerequisites before workflow_dispatch

1. PR #6 merged to `main` (**done**: `58ac484`).
2. SSM SecureStrings exist for APP_KEY + Resend (plus existing Neon/Redis params).
3. Private S3 **profiles** bucket exists (not the public web hosting bucket) and is writable by the future API role for `profiles/*`.
4. `BattleArena-Api-Deploy` trust `sub` = `repo:davisa0876@136485069/battle-arena-api@1469337017:ref:refs/heads/main`.
5. Deploy role can: CloudFormation on `battle-arena-api`, SAM artifact S3, IAM create/pass stack roles, Lambda + HTTP API + log groups, optional `lambda:InvokeFunction` on `battle-arena-api-migrate`.
6. After variables are set, a green **CI** run on a **push** to `main` auto-deploys that commit. Pull requests never deploy. Manual **Actions → Deploy API to AWS** remains available; **run_migrations** is manual-only.

## IAM notes (avoid first-deploy failures)

**Execution role (`ApiRole` in template):** logs on its log group; `ssm:GetParameters` on the four app secrets; S3 `profiles/*` + `ListBucket`; `lambda:InvokeFunction` on `battle-arena-realtime-realtime`.

**Deploy role:** needs `CAPABILITY_IAM` + **`CAPABILITY_AUTO_EXPAND`** (Serverless transform). Ensure permission to create log groups `/aws/lambda/battle-arena-api-*` and HTTP API resources. If the account enforces mandatory tags via SCP, tag the stack at deploy time (`sam deploy --tags Key=Value`) — the template does not invent paid tagging services.

**SSM SecureString:** with the AWS-managed key, `ssm:GetParameters` is usually enough; customer-managed KMS keys also need `kms:Decrypt` on the deploy/execution paths.

## Neon / Redis / S3 / CloudFront

| Integration | Requirement |
|---|---|
| Neon | Pooled URL → app/console; direct URL → migrate only; `DB_OMIT_SEARCH_PATH=true` on app; `sslmode=require` |
| Upstash | API ACL user `rediss://` in SSM; prefixes already in template Globals |
| S3 | Private profiles bucket name in `AssetsBucketName`; no access keys in env |
| CloudFront | Prefer `AppUrl`/`FrontendOrigins`/`SanctumStatefulDomains` = `d1khw7zf8fdoya.cloudfront.net` after `/api*` behaviours exist; until then API is reachable at stack `HttpApiUrl` output |

## CI/CD behaviour

| Trigger | Deploys? | Migrations |
|---|---|---|
| Push to `main` + CI success | Yes (exact CI SHA; skips if `main` moved) | No |
| Pull request CI | No | No |
| Feature branch | No | No |
| `workflow_dispatch` on `main` | Yes | Only if **run_migrations** checked |

Post-deploy: `scripts/post-deploy-smoke.sh` against stack `HttpApiUrl` (`/api/health`, `/api/documentation`, `/api/swagger.json`, JSON 404 envelope).

## Deploy checklist

1. Set the two GitHub variables above (include `OpenApiServerUrl`).
2. Confirm APP_KEY + Resend parameters exist.
3. Merge to `main` with green CI **or** Actions → **Deploy API to AWS** (optional **run_migrations** once on manual runs).
4. Confirm workflow smoke passed; note `HttpApiUrl`.
5. Wire CloudFront `/api*` + `/sanctum*` to that origin (CP-08); re-check cookie login.
