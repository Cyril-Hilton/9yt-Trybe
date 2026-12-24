<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Company;
use App\Models\SmsCredit;
use Database\Seeders\AdminAccountSeeder;
use Database\Seeders\DefaultAdminSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class AdminBootstrapSeederTest extends TestCase
{
    private string|false $previousEmail;
    private string|false $previousPassword;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEmail = getenv('TRYBE_BOOTSTRAP_ADMIN_EMAIL');
        $this->previousPassword = getenv('TRYBE_BOOTSTRAP_ADMIN_PASSWORD');
        putenv('TRYBE_BOOTSTRAP_ADMIN_EMAIL=owner@example.test');
        putenv('TRYBE_BOOTSTRAP_ADMIN_PASSWORD');

        Schema::create('admins', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->boolean('is_super_admin');
            $table->boolean('is_active');
            $table->timestamps();
        });
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('email');
            $table->string('password');
            $table->timestamps();
        });
        Schema::create('sms_credits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('owner_type');
            $table->integer('balance');
            $table->integer('total_purchased');
            $table->integer('total_used');
            $table->timestamps();
            $table->unique(['owner_id', 'owner_type']);
        });
    }

    protected function tearDown(): void
    {
        foreach (['sms_credits', 'companies', 'admins'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->restoreEnv('TRYBE_BOOTSTRAP_ADMIN_EMAIL', $this->previousEmail);
        $this->restoreEnv('TRYBE_BOOTSTRAP_ADMIN_PASSWORD', $this->previousPassword);
        parent::tearDown();
    }

    private function restoreEnv(string $name, string|false $value): void
    {
        putenv($value === false ? $name : $name.'='.$value);
    }

    private function company(): void
    {
        DB::table('companies')->insert(['id' => 1, 'name' => 'Platform', 'slug' => 'platform',
            'email' => 'platform@example.test', 'password' => 'unused-test-hash']);
    }

    public function test_first_install_requires_private_password_and_starts_with_zero_sms_credits(): void
    {
        $this->company();
        try {
            Artisan::call('db:seed', ['--class' => AdminAccountSeeder::class, '--force' => true]);
            $this->fail('Bootstrap seeding must reject a missing private password.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('TRYBE_BOOTSTRAP_ADMIN_PASSWORD', $exception->getMessage());
        }
        $this->assertSame(0, Admin::count());

        $secret = 'unique-test-password-2026';
        putenv('TRYBE_BOOTSTRAP_ADMIN_PASSWORD='.$secret);
        $this->assertSame(0, Artisan::call('db:seed', ['--class' => AdminAccountSeeder::class, '--force' => true]));
        $admin = Admin::sole();
        $this->assertSame('owner@example.test', $admin->email);
        $this->assertTrue(Hash::check($secret, $admin->password));
        $this->assertStringNotContainsString($secret, Artisan::output());
        $credit = SmsCredit::sole();
        $this->assertSame(0, $credit->balance);
        $this->assertSame(0, $credit->total_purchased);
        $this->assertSame(0, $credit->total_used);
    }

    public function test_rerun_preserves_existing_password_privileges_and_sms_balance(): void
    {
        $this->company();
        $admin = Admin::create(['name' => 'Owner', 'email' => 'owner@example.test',
            'password' => Hash::make('existing-private-password'), 'role' => 'admin',
            'is_super_admin' => false, 'is_active' => false]);
        $credit = SmsCredit::create(['owner_id' => 1, 'owner_type' => Company::class,
            'balance' => 37, 'total_purchased' => 40, 'total_used' => 3]);
        $hash = $admin->password;
        putenv('TRYBE_BOOTSTRAP_ADMIN_PASSWORD=different-test-password-2026');

        $this->assertSame(0, Artisan::call('db:seed', ['--class' => AdminAccountSeeder::class, '--force' => true]));
        putenv('TRYBE_BOOTSTRAP_ADMIN_PASSWORD');
        $this->assertSame(0, Artisan::call('db:seed', ['--class' => AdminAccountSeeder::class, '--force' => true]));
        $admin->refresh();
        $credit->refresh();
        $this->assertSame($hash, $admin->password);
        $this->assertSame('admin', $admin->role);
        $this->assertFalse($admin->is_super_admin);
        $this->assertFalse($admin->is_active);
        $this->assertSame([37, 40, 3], [$credit->balance, $credit->total_purchased, $credit->total_used]);
        $this->assertSame(1, Admin::count());
        $this->assertSame(1, SmsCredit::count());
    }

    public function test_generic_default_admin_seeder_cannot_create_an_account(): void
    {
        try {
            Artisan::call('db:seed', ['--class' => DefaultAdminSeeder::class, '--force' => true]);
            $this->fail('Generic admin seeding must remain disabled.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Generic default admin accounts are disabled', $exception->getMessage());
        }
        $this->assertSame(0, Admin::count());
    }
}
