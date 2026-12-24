<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use RuntimeException;

class DefaultAdminSeeder extends Seeder
{
    public function run(): void
    {
        throw new RuntimeException('Generic default admin accounts are disabled. Use AdminAccountSeeder with a private bootstrap password.');
    }
}
