<?php

namespace App\Application\GameRules;

use App\Application\GameRules\Exceptions\GameRulesUnavailableException;
use App\Domain\GameRules\Enums\GameRulesSource;
use App\Domain\GameRules\Enums\RulesetScope;
use App\Domain\GameRules\Models\GameRulesetRecord;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes one ruleset authoritative for the current request or command.
 *
 * With the `database` source the active published ruleset is read once (a single joined query),
 * verified, and laid over `game.*` in the config repository, so every consumer of gameplay values
 * sees the same revision with no per-consumer changes. Operational keys are never replaced.
 * With the `config` source nothing happens. The HTTP middleware refreshes once per request; any later
 * call in that request reuses the result.
 */
class GameRulesProvider
{
    private bool $resolved = false;

    private ?ResolvedGameRules $current = null;

    public function __construct(private readonly Config $config) {}

    public function source(): GameRulesSource
    {
        $value = (string) $this->config->get('game_rules.source', GameRulesSource::Config->value);

        return GameRulesSource::tryFrom($value)
            ?? throw new GameRulesUnavailableException("Unknown GAME_RULES_SOURCE \"{$value}\".");
    }

    /**
     * Resolves and applies the ruleset once.
     *
     * @throws GameRulesUnavailableException with the database source and no usable ruleset
     */
    public function apply(): ?ResolvedGameRules
    {
        if ($this->resolved) {
            return $this->current;
        }

        if ($this->source() === GameRulesSource::Config) {
            $this->resolved = true;

            return null;
        }

        try {
            $record = GameRulesetRecord::query()
                ->join('game_ruleset_active as active', 'active.ruleset_id', '=', 'game_rulesets.id')
                ->where('active.scope', RulesetScope::BattleArena->value)
                ->select('game_rulesets.*')
                ->first();
            if ($record === null) {
                throw new GameRulesUnavailableException('No active ruleset.');
            }

            $ruleset = $record->toRuleset();
            if (! hash_equals($record->checksum, $ruleset->checksum())) {
                throw new GameRulesUnavailableException("Ruleset {$record->id}: checksum mismatch.");
            }
            // Progression stays locked to the shipped curve: stored XP and levels must keep their meaning.
            if (($ruleset->payload['progression'] ?? null) != $this->config->get('game.progression')) {
                throw new GameRulesUnavailableException("Ruleset {$record->id}: progression differs from the locked curve.");
            }

            $this->config->set('game', $ruleset->overlayOn((array) $this->config->get('game')));
            $this->config->set('game.pve.rules_version', $ruleset->combatRulesVersion);
            $this->current = new ResolvedGameRules((int) $record->id, (int) $record->revision, $ruleset);
        } catch (GameRulesUnavailableException $e) {
            Log::error('game_rules_unavailable', ['reason' => $e->getMessage()]);

            throw $e;
        } catch (Throwable $e) {
            Log::error('game_rules_unavailable', ['reason' => $e::class]);

            throw new GameRulesUnavailableException('Ruleset could not be loaded.', 0, $e);
        }

        $this->resolved = true;

        return $this->current;
    }

    /**
     * Drops the memoized result and resolves again: one read per request, even in a process that
     * serves several (queue workers, Octane, tests).
     *
     * @throws GameRulesUnavailableException
     */
    public function refresh(): ?ResolvedGameRules
    {
        $this->resolved = false;
        $this->current = null;

        return $this->apply();
    }

    /** The resolved ruleset, or null with the config source; resolves on first use. */
    public function current(): ?ResolvedGameRules
    {
        return $this->apply();
    }
}
