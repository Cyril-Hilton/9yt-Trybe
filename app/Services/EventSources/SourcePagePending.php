<?php

namespace App\Services\EventSources;

use RuntimeException;

/** A bounded public page has saved its partial detail reads and must resume. */
class SourcePagePending extends RuntimeException
{
    public function __construct(public readonly bool $failed = false)
    {
        parent::__construct($failed ? 'A public calendar detail is temporarily unavailable; saved progress will resume.' : 'Public calendar detail progress was saved for the next bounded pass.');
    }
}
