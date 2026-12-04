<?php

namespace App\Application\GameRules\Exceptions;

use RuntimeException;

/** The request breaks a rule (locked field, wrong state, bad target); the HTTP layer answers 422. */
final class RulesetRuleViolationException extends RuntimeException
{
    /** @param  array<string, list<string>>  $errors  field => messages */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Ruleset operation refused.');
    }
}
