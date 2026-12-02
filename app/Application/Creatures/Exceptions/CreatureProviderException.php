<?php

namespace App\Application\Creatures\Exceptions;

use RuntimeException;

class CreatureProviderException extends RuntimeException
{
    /**
     * True only when retrying cannot help (the resource does not exist). Timeouts,
     * rate limits (429), server errors and infrastructure failures stay retryable.
     */
    public function isPermanent(): bool
    {
        return str_contains($this->getMessage(), 'HTTP 404')
            || str_contains($this->getMessage(), 'HTTP 410');
    }
}
