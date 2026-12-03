<?php

namespace App\Application\Battles;

use App\Application\Pvp\PvpFeatureGate;
use App\Domain\Battle\BattleEligibilityPolicy;
use App\Domain\Battle\BattleRewardPolicy;
use App\Domain\Progression\TrainerProgressionService;
use App\Domain\Progression\XpAwardResult;
use App\Models\User;
use InvalidArgumentException;

/**
 * Awards trainer XP from a verified completed match result.
 * Clients must never supply the XP amount — only mode + outcome + match id.
 *
 * Shared by PvE completion and PvP combat endings. PvP forfeits and timeouts bypass it.
 */
class BattleRewardService
{
    public function __construct(
        private readonly BattleRewardPolicy $rewards,
        private readonly BattleEligibilityPolicy $eligibility,
        private readonly TrainerProgressionService $progression,
    ) {}

    /**
     * Idempotent per (mode, match, user): a repeated call returns the original XP event.
     *
     * `verified` is a server-side assertion and must never be copied from request input.
     *
     * A `reward_snapshot` ({win, loss}) is the amount pinned when the match started. With it the
     * settlement pays that amount and does not re-check eligibility against today's rules, so a
     * publication during a match can neither change its reward nor strand it unfinishable.
     *
     * @param  array{match_id: string, mode: string, outcome: string, verified?: bool, reward_snapshot?: array{win: int, loss: int}}  $result
     *
     * @throws InvalidArgumentException for an unverified, malformed or ineligible result
     */
    public function awardForCompletedMatch(User $user, array $result): XpAwardResult
    {
        $matchId = trim((string) ($result['match_id'] ?? ''));
        $mode = mb_strtolower(trim((string) ($result['mode'] ?? '')));
        $outcome = mb_strtolower(trim((string) ($result['outcome'] ?? '')));
        $verified = (bool) ($result['verified'] ?? false);
        $pinned = $result['reward_snapshot'] ?? null;

        if ($matchId === '') {
            throw new InvalidArgumentException('A match id is required.');
        }

        if (! $verified) {
            throw new InvalidArgumentException('Only verified completed matches may award XP.');
        }

        if ($mode === BattleRewardPolicy::MODE_PVP) {
            PvpFeatureGate::ensureEnabled();
        }

        if ($pinned === null && $mode === BattleRewardPolicy::MODE_PVP && ! $this->eligibility->canEnterPvpForUser($user)) {
            throw new InvalidArgumentException('Trainer is not eligible for PvP rewards.');
        }

        if ($pinned === null && $mode === BattleRewardPolicy::MODE_PVE && ! $this->eligibility->canEnterPve((int) ($user->progress?->level ?? 1))) {
            throw new InvalidArgumentException('Trainer is not eligible for PvE rewards.');
        }

        $amount = $pinned === null ? $this->rewards->xpFor($mode, $outcome) : $this->pinnedXp($pinned, $outcome);
        $idempotencyKey = sprintf('battle:%s:%s:%d', $mode, $matchId, $user->id);

        return $this->progression->awardXp(
            $user,
            $amount,
            'battle_'.$mode,
            $matchId,
            $idempotencyKey,
        );
    }

    /**
     * @param  array{win: int, loss: int}  $pinned
     */
    private function pinnedXp(array $pinned, string $outcome): int
    {
        if (! in_array($outcome, [BattleRewardPolicy::OUTCOME_WIN, BattleRewardPolicy::OUTCOME_LOSS], true)) {
            throw new InvalidArgumentException('Unsupported battle outcome.');
        }

        return (int) $pinned[$outcome];
    }
}
