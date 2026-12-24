<?php

namespace Tests\Feature;

use Database\Seeders\TestSeeder;
use RuntimeException;
use Tests\TestCase;

final class TestSeederProductionGuardTest extends TestCase
{
    public function test_demo_seeder_stops_before_touching_database_in_production(): void
    {
        $previousEnvironment = app()->environment();
        app()->instance('env', 'production');

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Demo accounts and events cannot be seeded in production.');
            (new TestSeeder)->run();
        } finally {
            app()->instance('env', $previousEnvironment);
        }
    }
}
