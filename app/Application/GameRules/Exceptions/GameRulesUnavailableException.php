<?php

namespace App\Application\GameRules\Exceptions;

use RuntimeException;

/** The database source has no usable ruleset; the cause is logged, never returned to clients. */
final class GameRulesUnavailableException extends RuntimeException {}
