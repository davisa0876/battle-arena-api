<?php

namespace App\Domain\Battle;

/**
 * Trainer XP of matches that were started before rewards were pinned to them. These are the values
 * those matches have always paid; they never follow a later ruleset.
 */
final class LegacyBattleRewards
{
    public const PVE = ['win' => 10, 'loss' => 5];

    public const PVP = ['win' => 20, 'loss' => 10];

    /**
     * @param  array<array-key, mixed>|null  $snapshot  a stored `reward_snapshot`
     * @param  array{win: int, loss: int}  $fallback
     * @return array{win: int, loss: int}
     */
    public static function resolve(?array $snapshot, array $fallback): array
    {
        $win = $snapshot['win'] ?? null;
        $loss = $snapshot['loss'] ?? null;

        return is_int($win) && is_int($loss) && $win >= 1 && $loss >= 1 ? ['win' => $win, 'loss' => $loss] : $fallback;
    }
}
