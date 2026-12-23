<?php

namespace App\Services\EventSources;

final class EventArtwork
{
    /** A venue logo is not the artwork for an announced event. */
    public static function isSpecific(?string $path): bool
    {
        if (!$path) {
            return false;
        }
        $name = rawurldecode(basename(parse_url($path, PHP_URL_PATH) ?: $path));

        return !preg_match('/(?:^|[-_. ])(?:logo|placeholder|default|no[-_ ]?image)(?:[-_. ]|$)/i', $name);
    }
}
