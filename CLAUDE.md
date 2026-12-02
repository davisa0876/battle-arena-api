# Claude / agent notes — Battle Arena API

## Non-negotiables

- Follow `.cursor/rules/` (especially `00-project-standards`, `10-backend-architecture`, `15-php-enums`, `16-external-api-cache`, `50-game-balancing`, `60-api-error-envelope`, `91-aws-migrate-init`).
- Thin controllers; Form Requests + Application services; no secrets in git.
- Do not run destructive DB/volume commands or production cleanup/deploy without explicit owner approval.
- Do not claim tests passed without running them.

## PHP enums

Prefer **backed string enums** for closed vocabularies instead of new model `public const` string bags:

| Concern | Enum |
|---|---|
| Catalog checkpoint keys | `App\Domain\Catalog\Enums\CatalogImportCheckpointKey` |
| Catalog checkpoint status | `App\Domain\Catalog\Enums\CatalogImportStatus` |
| Batch loop `BA_STATUS` | `App\Application\Catalog\Enums\BatchWorkflowStatus` |
| PokéAPI HTTP cache store | `App\Infrastructure\External\PokeApi\Enums\PokeApiCacheStore` |

Rules of thumb:

- Domain/Application/Infrastructure each own their enums under `…/Enums/`.
- Cast persisted columns with Eloquent enum casts.
- Emit `BA_STATUS=…` via `BatchWorkflowStatus::toBaStatusLine()`.
- Default PokéAPI response cache to `PokeApiCacheStore::Array` (never fill Upstash with bulk PokéAPI JSON).

## Catalog / Redis

- Production national + learnset imports are resumable via `catalog_import_checkpoints`.
- Purge legacy Redis keys only with `cache:purge-pokeapi` (SCAN + bounded delete). Never `FLUSHDB` / `FLUSHALL` / blanket `cache:clear` in production.
- See `docs/PRODUCTION_MIGRATE_AND_INIT.md`.
