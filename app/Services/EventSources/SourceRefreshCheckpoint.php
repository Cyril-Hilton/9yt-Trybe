<?php

namespace App\Services\EventSources;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/** Source page cursors and provider delays survive ordinary cache resets. */
final class SourceRefreshCheckpoint
{
    private ?bool $hasTable = null;

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->getMany([$key], $default)[$key];
    }

    /** Read a full source rotation's retry keys with a few bounded queries. */
    public function getMany(array $keys, mixed $default = null): array
    {
        $keys = array_values(array_unique($keys));
        if ($keys === []) return [];
        $encodedByKey = [];
        if ($this->hasTable()) {
            // SQLite limits a single statement's bound parameters. This also
            // avoids one database round trip for each of 1,000 source keys.
            foreach (array_chunk($keys, 400) as $chunk) {
                foreach (DB::table('event_discovery_state')->whereIn('name', $chunk)
                    ->pluck('payload', 'name') as $key => $encoded) {
                    $encodedByKey[$key] = $encoded;
                }
            }
        }
        $values = [];
        foreach ($keys as $key) {
            if (isset($encodedByKey[$key])) {
                $values[$key] = $this->decode((string) $encodedByKey[$key], $default);
            } else {
                // Preserve pre-release progress until each source has written
                // its first durable checkpoint. Database state then wins.
                $values[$key] = Cache::get($key, $default);
            }
        }

        return $values;
    }

    public function put(string $key, mixed $value, ?int $expiresAt = null): void
    {
        if ($this->hasTable()) {
            $payload = json_encode(['value' => $value, 'expires_at' => $expiresAt], JSON_THROW_ON_ERROR);
            DB::table('event_discovery_state')->upsert([[
                'name' => $key, 'payload' => $payload, 'created_at' => now(), 'updated_at' => now(),
            ]], ['name'], ['payload', 'updated_at']);
        }
        if ($expiresAt === null) {
            Cache::forever($key, $value);
        } else {
            Cache::put($key, $value, max(1, $expiresAt - now()->timestamp));
        }
    }

    public function forget(string $key): void
    {
        if ($this->hasTable()) {
            DB::table('event_discovery_state')->where('name', $key)->delete();
        }
        Cache::forget($key);
    }

    private function hasTable(): bool
    {
        return $this->hasTable ??= Schema::hasTable('event_discovery_state');
    }

    private function decode(string $encoded, mixed $default): mixed
    {
        try {
            $saved = json_decode($encoded, true, 64, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            throw new RuntimeException('Stored source refresh checkpoint needs review.');
        }
        if (! is_array($saved) || ! array_key_exists('value', $saved)) {
            throw new RuntimeException('Stored source refresh checkpoint needs review.');
        }

        return isset($saved['expires_at']) && (int) $saved['expires_at'] <= now()->timestamp
            ? $default : $saved['value'];
    }
}
