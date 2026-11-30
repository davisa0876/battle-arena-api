<?php

declare(strict_types=1);

namespace App\Application\Pvp;

use App\Application\Pvp\Exceptions\PvpLobbyException;

/**
 * Master server-side switch for PvP: `game.features.pvp` (env GAME_FEATURE_PVP, off by default).
 *
 * `pvp.public_enabled` and `pvp.preview_enabled` are release markers only. Neither can open
 * PvP while the master switch is off.
 */
final class PvpFeatureGate
{
    public static function enabled(): bool
    {
        return config('game.features.pvp') === true;
    }

    /**
     * @throws PvpLobbyException
     */
    public static function ensureEnabled(): void
    {
        if (! self::enabled()) {
            throw PvpLobbyException::disabled();
        }
    }
}
