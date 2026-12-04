# ADR 2026-12-03 — Versioned gameplay ruleset storage

**Status:** accepted (checkpoint ADM-03, 2026-12-03).
Spec: `battle-arena-infra/docs/BATTLE_ARENA_ADMIN_AND_DYNAMIC_RULES_SPEC_EN.md` §8–§9.

**Gameplay still reads `config/game.php`.** The provider cutover and match pinning are ADM-04.

## Baseline (decision D-05)

The baseline is the effective configuration of `main` after the XP curve change (`rules_version`
4.2.0, combat `pve-0.2`, XP increment 50). No balance value, player XP, level or battle snapshot
is changed.

## Payload mapping

Payload keys are the `config/game.php` keys, unchanged.

| Config | Stored as |
|---|---|
| `progression`, `selection`, `battle`, `starters` | `payload.*`, whole |
| `pve.*` except those below | `payload.pve.*` |
| `rules_version` | column `public_rules_version` |
| `pve.rules_version` | column `combat_rules_version` (also the type-chart key) |
| `pve.version_group`, `pve.learn_methods`, `pve.mvp_move_slugs` | not stored: catalog import controls |
| `features`, `avatar`, `frontend`, `rate_limits` | not stored: operational |

`schema_version` (payload shape) and `revision` (storage history) are separate columns. An
unclassified new config key makes capture fail.

## Decisions

| Decision | Why |
|---|---|
| `game_rulesets` + one `game_ruleset_active` row per scope | One pointer, switched atomically; `lock_version` is reserved for publication. |
| Published rows immutable in the model **and** by database triggers | Query-builder or manual writes must not rewrite history. |
| Schema keeps a canonical key order | JSONB reorders object keys; the public rules response must not change. |
| Payload encoded with preserved zero fractions | `1.0` must not come back as the integer `1`. |
| Checksum over values and versions | A record that no longer matches is refused; no fallback to config. |
| Seeding is an explicit command, not part of `migrate` | Deploys never create or move the active pointer. |

## Operations

```bash
php artisan migrate
php artisan game-rules:seed-baseline           # idempotent; never replaces an active ruleset
php artisan game-rules:seed-baseline --check   # read-only; non-zero exit if absent or different
```

PostgreSQL tests (disposable database, name ending in `_test`):

```bash
RULESET_PG_TEST_DATABASE=<name>_test vendor/bin/phpunit tests/Postgres
```

They are not in the default suite; CI runs them in the `postgres-rulesets` job.

## Left for later checkpoints

- ADM-04: until cutover, a config change does not update the stored baseline; run `--check` before
  switching. The type chart (`type_effectiveness`) is not yet immutable, and capture does not
  verify that the chart or referenced creatures exist.
- ADM-06: publication, draft concurrency, rollback.
