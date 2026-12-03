<?php

namespace App\Application\GameRules\Exceptions;

use RuntimeException;

/** The ruleset or draft changed under the caller; the HTTP layer answers 409. */
final class RulesetConflictException extends RuntimeException {}
