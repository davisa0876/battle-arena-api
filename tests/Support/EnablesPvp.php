<?php

namespace Tests\Support;

/**
 * PvP is off by default (as in production). Tests that exercise PvP behaviour use this trait,
 * which Laravel boots automatically through the setUp{TraitName} convention.
 */
trait EnablesPvp
{
    protected function setUpEnablesPvp(): void
    {
        config(['game.features.pvp' => true]);
    }
}
