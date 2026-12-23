<?php

namespace App\Services\EventSources;

use RuntimeException;

/** Redirect metadata is exposed only for the verifier's explicit canonical-host policy. */
class SourceRedirect extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $location)
    {
        parent::__construct('Source returned HTTP '.$status.'; redirects are not followed.');
    }
}
