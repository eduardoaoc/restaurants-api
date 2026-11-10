<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The client tried to save a 3D floor layout on top of a revision that is no longer the current one.
 * Nothing was written. `currentRevision` is what the client must reload before it can save again.
 */
class FloorLayoutRevisionConflictException extends RuntimeException
{
    public function __construct(public readonly int $currentRevision)
    {
        parent::__construct('The floor layout was changed by someone else. Reload the latest layout before saving.');
    }
}
