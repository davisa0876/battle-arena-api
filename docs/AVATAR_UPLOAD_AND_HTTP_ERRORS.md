# Avatar upload limits and HTTP error handling

## Confirmed production incident (CloudFront WAF)

- Endpoint: `POST /api/me/avatar`
- Rule group: `AWSManagedRulesCommonRuleSet`
- Blocking rule: `SizeRestrictions_BODY` (~8 KB entire request body)
- Uploads of ~1.96 MB and ~130 KB failed at the edge; ~6 KB succeeded
- Auth, CloudFront routing to the API, and S3 avatar storage were healthy
- The web client incorrectly showed “Unable to connect…” because HTML / non-JSON edge responses were classified as network failures

**Owner decision:** keep the existing AWS WAF configuration. Do not disable or raise `SizeRestrictions_BODY`, do not upgrade CloudFront plans, and do not add paid upload infrastructure for this fix.

## Two different limits

| Limit | Meaning | Source |
|---|---|---|
| Product file max (`avatar.max_upload_kb`, default 2048) | Laravel validation of the uploaded file | `config/game.php` / `AVATAR_MAX_UPLOAD_KB` |
| Edge request-body ceiling (`avatar.max_request_body_kb`) | Entire multipart HTTP body at CDN/WAF/gateway | `AVATAR_MAX_REQUEST_BODY_KB` (optional) |

`GET /api/game/rules` publishes both. Clients must compress (and refuse upload) when an edge ceiling is set. Setting `AVATAR_MAX_REQUEST_BODY_KB=8` in production **only advertises** the WAF ceiling; it does not modify WAF.

Local Compose leaves `max_request_body_kb` null (gateway default ~10 MiB).

## Client strategy

1. Centralized HTTP classification: never treat HTTP status bodies, HTML, or JSON parse failures as “offline”.
2. Compress/resize avatars client-side before `POST /api/me/avatar` when an edge ceiling applies (~6 KB payload target for an 8 KB body, after multipart overhead).
3. Show actionable copy for 413 / blocked 403 / compression failure; reserve “Unable to connect” for real transport failures.

## Future alternative (not implemented)

Secure presigned S3 uploads (browser → S3, API only stores metadata) would bypass the WAF body limit for the image bytes. Deferred to avoid new paid infra and auth surface area.
