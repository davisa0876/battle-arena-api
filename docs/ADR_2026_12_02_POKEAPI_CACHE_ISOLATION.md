# ADR — Isolate PokéAPI HTTP cache from Upstash Redis

**Date:** 2026-12-02  
**Status:** Accepted (engineering); production redeploy/purge pending owner approval  
**Context:** Production national catalog init stalled with Upstash `ERR DB capacity quota exceeded` (~250 MB free-tier storage). Root cause: `PokeApiClient` persisted full PokéAPI JSON under `pokeapi:*` in shared Redis.

## Decision

1. Default `POKEAPI_CACHE_STORE=array` so import-time HTTP responses stay in Lambda/process memory only.
2. Keep PostgreSQL `catalog_import_checkpoints` as the durable resume mechanism (not Redis).
3. Provide `cache:purge-pokeapi` for **targeted** SCAN + bounded delete of legacy `pokeapi:*` keys only.
4. Forbid `FLUSHDB` / `FLUSHALL` / unrestricted `cache:clear` in production.
5. Do not permanently skip creatures for transient Redis capacity errors.

## Consequences

- Catalog import no longer competes with sessions/tickets for Upstash storage.
- Operators must redeploy Console/Api before purge/resume; see `PRODUCTION_MIGRATE_AND_INIT.md`.
- Local Compose remains compatible (same Artisan commands; array store default).

## Related

- Cursor rules: `16-external-api-cache.mdc`, `91-aws-migrate-init.mdc`
- Historical ADRs for PvP policy remain unchanged.
