<?php

namespace Tests\Feature;

use App\Mail\EventCongratulatoryEmail;
use App\Services\FeeCalculatorService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class EventCongratulatoryJobTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
        });
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable();
            $table->string('title');
            $table->string('status');
            $table->boolean('is_external')->default(false);
            $table->string('fee_bearer')->default('attendee');
            $table->dateTime('end_date');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('event_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event_id');
            $table->string('payment_status');
            $table->decimal('subtotal', 15, 2);
        });
        Schema::create('event_attendees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('event_id');
            $table->unsignedBigInteger('event_order_id');
            $table->boolean('checked_in')->default(false);
        });
        Schema::create('event_payouts', function (Blueprint $table) {
            $table->id();
            $table->string('payout_number')->unique();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('event_id')->nullable();
            $table->decimal('gross_amount', 15, 2);
            $table->decimal('platform_fees', 15, 2);
            $table->decimal('net_amount', 15, 2);
            $table->string('currency');
            $table->string('status');
            $table->string('payout_method')->nullable();
            $table->integer('total_tickets_sold')->default(0);
            $table->integer('total_attendees')->default(0);
            $table->timestamp('congratulatory_email_sent_at')->nullable();
            $table->timestamps();
        });
        DB::table('companies')->insert(['id' => 1, 'name' => 'Example Organizer', 'email' => 'organizer@example.test']);
    }

    private function event(int $id, bool $external = false): void
    {
        DB::table('events')->insert([
            'id' => $id, 'company_id' => 1, 'title' => 'Live event '.$id,
            'status' => 'approved', 'is_external' => $external,
            'fee_bearer' => 'attendee', 'end_date' => now()->subDays(2),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function order(int $id, int $eventId, float $subtotal): void
    {
        DB::table('event_orders')->insert([
            'id' => $id, 'event_id' => $eventId,
            'payment_status' => 'completed', 'subtotal' => $subtotal,
        ]);
    }

    public function test_only_real_paid_internal_event_gets_one_payout_and_email_even_after_rerun(): void
    {
        $this->event(1);
        $this->event(2, true);
        $this->event(3);
        $this->order(1, 1, 100);
        $this->order(2, 2, 100);
        $this->order(3, 3, 0);
        DB::table('event_attendees')->insert([
            'event_id' => 1, 'event_order_id' => 1, 'checked_in' => true,
        ]);
        $fee = Mockery::mock(FeeCalculatorService::class);
        $fee->shouldReceive('calculatePayout')->once()->with(100.0, 'attendee')
            ->andReturn(['platform_commission' => 4.0, 'net_payout' => 96.0]);
        $this->app->instance(FeeCalculatorService::class, $fee);
        Mail::fake();

        $this->assertSame(0, Artisan::call('events:send-congratulatory-emails'));
        $this->assertSame(0, Artisan::call('events:send-congratulatory-emails'));
        $this->assertSame(1, DB::table('event_payouts')->count());
        $this->assertSame(1, (int) DB::table('event_payouts')->value('event_id'));
        $this->assertNotNull(DB::table('event_payouts')->value('congratulatory_email_sent_at'));
        Mail::assertSent(EventCongratulatoryEmail::class, 1);
    }

    public function test_mail_failure_keeps_one_pending_payout_for_retry_and_reports_failure(): void
    {
        $this->event(1);
        $this->order(1, 1, 100);
        $fee = Mockery::mock(FeeCalculatorService::class);
        $fee->shouldReceive('calculatePayout')->once()
            ->andReturn(['platform_commission' => 4.0, 'net_payout' => 96.0]);
        $this->app->instance(FeeCalculatorService::class, $fee);
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('mail unavailable'));

        $this->assertSame(1, Artisan::call('events:send-congratulatory-emails'));
        $this->assertSame(1, DB::table('event_payouts')->count());
        $this->assertNull(DB::table('event_payouts')->value('congratulatory_email_sent_at'));

        $this->app->forgetInstance('mail.manager');
        Mail::clearResolvedInstance('mail.manager');
        Mail::fake();
        $this->assertSame(0, Artisan::call('events:send-congratulatory-emails'));
        $this->assertSame(1, DB::table('event_payouts')->count());
        Mail::assertSent(EventCongratulatoryEmail::class, 1);
    }

    public function test_unique_guard_prevents_duplicate_payout_records(): void
    {
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_23_200000_unique_event_payout_per_event.php';
        $migration->up();
        DB::table('event_payouts')->insert([
            'payout_number' => 'PAYOUT-ONE', 'company_id' => 1, 'event_id' => 7,
            'gross_amount' => 100, 'platform_fees' => 4, 'net_amount' => 96,
            'currency' => 'GHS', 'status' => 'pending',
        ]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('event_payouts')->insert([
            'payout_number' => 'PAYOUT-TWO', 'company_id' => 1, 'event_id' => 7,
            'gross_amount' => 100, 'platform_fees' => 4, 'net_amount' => 96,
            'currency' => 'GHS', 'status' => 'pending',
        ]);
    }
}
