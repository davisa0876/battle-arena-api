<?php

namespace App\Application\Creatures\Exceptions;

use RuntimeException;

/**
 * Provider data lacks required fields. Treated as permanent: the species is skipped.
 */
class IncompleteCreatureDataException extends RuntimeException
{
}
