<?php

namespace App\Exceptions;

use InvalidArgumentException;

/**
 * A branch merge would overwrite texts that changed on main since the branch took them, and no one chose, for the
 * main version the preview showed, which text to keep. Nothing was merged (data-model.md#branch-merge).
 */
class UnresolvedMergeConflicts extends InvalidArgumentException
{
    /**
     * @param  list<array{key: string, locale: string, branch: string, main: string|null, version: int|null}>  $conflicts  current main text and version of each
     */
    public function __construct(public readonly array $conflicts)
    {
        parent::__construct('Some texts changed on main since the branch took them. Preview the merge again and choose which text to keep for each.');
    }
}
