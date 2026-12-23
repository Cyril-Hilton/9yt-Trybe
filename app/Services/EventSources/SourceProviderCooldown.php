<?php

namespace App\Services\EventSources;

use RuntimeException;

class SourceProviderCooldown extends RuntimeException
{
    public function __construct(public readonly int $retryAt)
    {
        parent::__construct('Source provider cooldown is active until '.gmdate('Y-m-d H:i:s', $retryAt).' UTC.');
    }
}
