<?php

namespace App\Domain\GameRules\Exceptions;

use RuntimeException;

/** A payload that does not satisfy its schema. Callers must fail closed, never fall back to config. */
final class InvalidGameRulesetException extends RuntimeException
{
    /**
     * @param  list<string>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Invalid game ruleset: '.implode('; ', $errors));
    }
}
