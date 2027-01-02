<?php

namespace App\Exceptions;

use InvalidArgumentException;

/**
 * An import was started without a choice for every text that both the file and Locally changed.
 */
class UnresolvedImportConflicts extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('Some texts changed both in the file and in Locally. Preview the file and choose which text to keep for each.');
    }
}
