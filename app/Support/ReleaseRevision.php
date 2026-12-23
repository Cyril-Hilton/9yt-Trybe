<?php

namespace App\Support;

/** A private installer-owned marker invalidates public caches without clearing quotas or cursors. */
final class ReleaseRevision
{
    public static function current(?string $path = null): string
    {
        $path ??= storage_path('framework/trybe-release.txt');
        if (!is_file($path) || is_link($path)) return '0';
        $handle = @fopen($path, 'rb');
        if ($handle === false) return '0';
        try { $value = fread($handle, 65); } finally { fclose($handle); }
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) ? $value : '0';
    }
}
