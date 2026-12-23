<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ExternalEventBookingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('status');
            $table->boolean('is_external');
            $table->string('external_ticket_url')->nullable();
            $table->string('external_ussd_code')->nullable();
            $table->string('external_reservation_phone')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('phone')->nullable();
            $table->string('password');
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->string('session_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });
        DB::table('events')->insert([
            'slug' => 'official-show', 'status' => 'approved', 'is_external' => true,
            'external_ticket_url' => 'https://tickets.example/official-show',
        ]);
    }

    public function test_guest_returns_to_the_same_event_after_signing_in(): void
    {
        $return = route('events.show', 'official-show').'#booking';
        $this->post(route('events.external-booking', 'official-show'))
            ->assertRedirect(route('user.register', ['redirect' => $return]))
            ->assertSessionHas('url.intended', $return);

        User::create(['name' => 'Preview attendee', 'email' => 'preview@example.test', 'password' => 'password123']);
        $this->post(route('user.login'), [
            'email' => 'preview@example.test', 'password' => 'password123', 'redirect' => $return,
        ])->assertRedirect($return);

        $this->post(route('events.external-booking', 'official-show'))
            ->assertStatus(303)->assertRedirect('https://tickets.example/official-show');
    }

    public function test_new_account_returns_to_the_same_event(): void
    {
        Notification::fake();
        $return = route('events.show', 'official-show').'#booking';
        $this->post(route('events.external-booking', 'official-show'));
        $this->post(route('user.register'), [
            'name' => 'New attendee', 'email' => 'new@example.test', 'phone' => '+233201234567',
            'password' => 'password123', 'password_confirmation' => 'password123', 'redirect' => $return,
        ])->assertRedirect($return);
        $this->assertAuthenticated();
    }

    public function test_existing_member_can_choose_sign_in_from_booking_dialog(): void
    {
        $return = route('events.show', 'official-show').'#booking';
        $this->post(route('events.external-booking', 'official-show'), ['choice' => 'login'])
            ->assertRedirect(route('user.login', ['redirect' => $return]))
            ->assertSessionHas('url.intended', $return);
    }

    public function test_only_approved_external_events_with_safe_booking_links_can_redirect(): void
    {
        DB::table('events')->where('slug', 'official-show')->update(['external_ticket_url' => 'javascript:alert(1)']);
        $this->post(route('events.external-booking', 'official-show'))->assertNotFound();
        DB::table('events')->where('slug', 'official-show')->update(['external_ticket_url' => 'http://tickets.example/show']);
        $this->post(route('events.external-booking', 'official-show'))->assertNotFound();
        DB::table('events')->where('slug', 'official-show')->update(['external_ticket_url' => 'https://user:secret@tickets.example/show']);
        $this->post(route('events.external-booking', 'official-show'))->assertNotFound();
        DB::table('events')->where('slug', 'official-show')->update(['status' => 'pending', 'external_ticket_url' => 'https://tickets.example/show']);
        $this->post(route('events.external-booking', 'official-show'))->assertNotFound();
    }

    public function test_ussd_only_booking_details_are_shown_after_sign_in(): void
    {
        DB::table('events')->where('slug', 'official-show')->update(['external_ticket_url' => null, 'external_ussd_code' => '*123#']);
        $this->post(route('events.external-booking', 'official-show'))
            ->assertRedirect(route('user.register', ['redirect' => route('events.show', 'official-show').'#booking']));
        $this->actingAs(User::create(['name' => 'Preview attendee', 'email' => 'preview@example.test', 'password' => 'password123']))
            ->post(route('events.external-booking', 'official-show'))
            ->assertRedirect(route('events.show', 'official-show').'#booking');
    }
}
