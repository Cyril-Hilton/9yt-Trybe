<?php

namespace Database\Seeders;

use App\Models\Admin;
use App\Models\Company;
use App\Models\SmsCredit;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AdminAccountSeeder extends Seeder
{
    public function run(): void
    {
        $email = trim((string) (getenv('TRYBE_BOOTSTRAP_ADMIN_EMAIL') ?: '9yttrybe@gmail.com'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Set a valid TRYBE_BOOTSTRAP_ADMIN_EMAIL before seeding.');
        }

        $admin = Admin::where('email', $email)->first();
        if ($admin) {
            // Re-running setup must never reset a live password or privilege state.
            $this->command->info('Existing admin account preserved.');
        } else {
            $password = (string) getenv('TRYBE_BOOTSTRAP_ADMIN_PASSWORD');
            if (strlen($password) < 16) {
                throw new RuntimeException('Set a unique TRYBE_BOOTSTRAP_ADMIN_PASSWORD of at least 16 characters for first-time setup.');
            }
            Admin::create([
                'name' => '9yt !Trybe Admin',
                'email' => $email,
                'password' => Hash::make($password),
                'role' => 'super_admin',
                'is_super_admin' => true,
                'is_active' => true,
            ]);
            $this->command->info('Admin account created. Its password was not printed.');
        }

        $platformCompany = Company::first();
        if ($platformCompany) {
            // Keep existing purchased, used and remaining credit balances intact.
            SmsCredit::firstOrCreate(
                ['owner_id' => $platformCompany->id, 'owner_type' => Company::class],
                ['balance' => 0, 'total_purchased' => 0, 'total_used' => 0]
            );
            $this->command->info('Platform SMS credit record checked without changing its balance.');
        }
    }
}
