# Combat learnsets: level-up only

## Problem

Live PokéAPI imports for Scarlet/Violet previously kept **every** learn method (`level-up`, `machine`, egg, tutor, …). Species like Charmander therefore showed TM moves such as Thunder Punch (electric) and Metal Claw (steel). That looked like “every creature has every power,” even though each row was still keyed by `creature_id`.

## Fix

- `game.pve.learn_methods` defaults to `['level-up']` (`PVE_LEARN_METHODS`).
- `PokeApiCombatMapper` drops other methods at import time.
- `CombatantFactory` also filters by those methods at read time (so existing wide learnsets stop appearing immediately after deploy).
- `GET /api/game/rules` → `data.pve.learn_methods` / `pve.rules_version` (`pve-0.2`).

## Production repair

After deploying the API:

1. Confirm `GET /api/game/rules` shows `"learn_methods": ["level-up"]`.
2. Re-import learnsets so TM/egg pivot rows are deleted (read-time filter alone leaves stale rows):

```bash
# Reset checkpoint then re-run batches until BA_STATUS=done
php artisan catalog:reset-import-checkpoint combat.learnsets
# then the usual combat:import-learnsets-batch loop / GitHub Actions init workflow
```

Or per species while testing:

```bash
php artisan combat:import-moves --slug=charmander
```

Do **not** run `combat:seed-mvp` / `--fixture` over production learnsets.
