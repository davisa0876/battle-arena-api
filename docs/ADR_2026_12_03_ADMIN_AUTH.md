# ADR 2026-12-03 — Administrator authentication, MFA and RBAC

**Status:** accepted (checkpoint ADM-02). Spec: `battle-arena-infra/docs/BATTLE_ARENA_ADMIN_AND_DYNAMIC_RULES_SPEC_EN.md` §6–§7.

## Decisions

| Decision | Why |
|---|---|
| Separate `admin_users` table and `admin` session guard | A player identity must never imply administrative access. |
| `/api/admin/*` in its own `admin` middleware group, outside `api` | `statefulApi()` would otherwise start the player session on admin requests. |
| Session config swapped per request (`UseAdminSession`) | Distinct cookie (`ba_admin_session`, path `/api/admin`, HttpOnly, SameSite=Strict) without a second session stack. |
| CSRF token in JSON bodies, sent back as `X-CSRF-TOKEN`; no XSRF cookie; `Sec-Fetch-Site` shortcut disabled | The admin shares an origin with the public portfolio (D-01), so same-origin alone proves nothing. |
| Guard is logged in only after MFA | A pre-MFA session cannot reach any privileged route by construction. |
| TOTP via `pragmarx/google2fa` (D-04); used time step is burned | Maintained implementation; no replay. |
| `session_version` column | Disable, MFA reset and role removal revoke live sessions on any session driver. |
| RBAC in four small tables, seeded by migration from PHP enums | Three roles (D-06); no extra package. |
| `ADMIN_ENABLED=false` by default (404) | A deploy cannot expose the surface before it is verified. |

## HTTP contract

| Route | Body | Success |
|---|---|---|
| `GET /api/admin/csrf-cookie` | — | `data.csrf_token` |
| `POST /api/admin/login` | `email`, `password` | `data.status` = `mfa_required` or `mfa_enrollment_required` (+ `data.enrollment.secret`, `otpauth_uri`), new `data.csrf_token` |
| `POST /api/admin/mfa/verify` | `code` or `recovery_code` | admin resource, `meta.csrf_token`, `meta.recovery_codes` (enrolment only, shown once) |
| `GET /api/admin/me` | — | admin resource with `roles`, `permissions` |
| `POST /api/admin/logout` | — | `message`, new `meta.csrf_token` |

Clients must replace their CSRF token with any newer one received, and fetch a new one after a 401 or 419.
Failures: 401 unauthenticated, 403 missing permission, 419 CSRF, 422 invalid credentials/code, 429 throttled.
These routes are intentionally absent from the public OpenAPI document.

## Operations

```bash
php artisan admin:create <email> --role=super_admin   # prompts for the password (min 14)
php artisan admin:disable <email>                     # refuses the last active super admin
php artisan admin:reset-mfa <email>                   # lost device, after out-of-band identity check
```

The commands need an interactive terminal. The production console is not interactive, so a safe
provisioning path must be designed before release (ADM-07).

## Known limitations

- Whoever holds the password before first enrolment can enrol the authenticator; enrol immediately after creation.
- Step-up re-authentication is not built yet; it is required before publish/rollback (ADM-06).
- No HTTP password recovery; no administrator-management endpoints.
- MFA secrets are encrypted with `APP_KEY`, and recovery codes are keyed with it: rotating the key requires MFA re-enrolment.
