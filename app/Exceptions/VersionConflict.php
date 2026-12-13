<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Someone else saved the same unit first. Callers show the current value instead of overwriting it.
 */
class VersionConflict extends RuntimeException
{
    public function __construct(public readonly object $current)
    {
        parent::__construct('The document was changed by someone else.');
    }
}
