<?php

namespace App\Console\Commands;

use App\Mail\EventCongratulatoryEmail;
use App\Models\Event;
use App\Models\EventPayout;
use App\Services\FeeCalculatorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class SendEventCongratulatoryEmails extends Command
{
    protected $signature = 'events:send-congratulatory-emails';

    protected $description = 'Prepare one payout and email for each completed, paid organizer event';

    public function handle(FeeCalculatorService $feeCalculator): int
    {
        // A bounded lookback catches jobs missed during a short outage. Imported
        // external events and free orders cannot create an organizer liability.
        $events = Event::query()
            ->where('status', 'approved')
            ->where('is_external', false)
            ->whereNotNull('company_id')
            ->whereBetween('end_date', [now()->subDays(30), now()->subHours(24)])
            ->whereHas('company')
            ->whereHas('orders', fn ($query) => $query->where('payment_status', 'completed')->where('subtotal', '>', 0))
            ->whereDoesntHave('payouts', fn ($query) => $query->whereNotNull('congratulatory_email_sent_at'))
            ->orderBy('id')
            ->limit(100)
            ->get();

        if ($events->isEmpty()) {
            $this->info('No completed, paid organizer events need an email.');
            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;
        foreach ($events as $event) {
            $lock = Cache::lock('event-congratulations:'.$event->id, 180);
            if (! $lock->get()) {
                continue;
            }
            try {
                $payout = DB::transaction(function () use ($event, $feeCalculator): ?EventPayout {
                    $current = Event::query()->whereKey($event->id)->lockForUpdate()->first();
                    if (! $current || $current->status !== 'approved' || $current->is_external
                        || ! $current->company_id || ! $current->end_date
                        || $current->end_date->gt(now()->subHours(24))) {
                        return null;
                    }
                    $company = $current->company()->first();
                    if (! $company || ! filter_var($company->email, FILTER_VALIDATE_EMAIL)) {
                        throw new RuntimeException('An organizer email address is unavailable.');
                    }
                    $payouts = $current->payouts()->limit(2)->get();
                    if ($payouts->count() > 1) {
                        throw new RuntimeException('More than one payout exists for an event.');
                    }
                    if ($payouts->isNotEmpty()) {
                        $existing = $payouts->first();
                        // Never recalculate or reopen a previously recorded payout.
                        return $existing->status === 'pending' && ! $existing->congratulatoryEmailSent()
                            ? $existing : null;
                    }
                    $gross = (float) $current->orders()
                        ->where('payment_status', 'completed')->where('subtotal', '>', 0)->sum('subtotal');
                    if ($gross <= 0) {
                        return null;
                    }
                    $calculation = $feeCalculator->calculatePayout($gross, $current->fee_bearer ?? 'attendee');
                    $ticketsSold = DB::table('event_attendees')
                        ->join('event_orders', 'event_attendees.event_order_id', '=', 'event_orders.id')
                        ->where('event_orders.event_id', $current->id)
                        ->where('event_orders.payment_status', 'completed')
                        ->count();
                    $checkedIn = $current->attendees()->where('checked_in', true)->count();

                    return EventPayout::create([
                        'company_id' => $current->company_id,
                        'event_id' => $current->id,
                        'gross_amount' => $gross,
                        'platform_fees' => $calculation['platform_commission'],
                        'net_amount' => $calculation['net_payout'],
                        'currency' => 'GHS',
                        'status' => 'pending',
                        'payout_method' => null,
                        'total_tickets_sold' => $ticketsSold,
                        'total_attendees' => $checkedIn,
                    ]);
                });
                if (! $payout) {
                    continue;
                }
                // The committed payout survives a mail failure and is reused on
                // the next run. Do not roll back financial state after delivery.
                Mail::to($payout->company->email)->send(new EventCongratulatoryEmail($payout));
                $payout->markCongratulatoryEmailSent();
                $sent++;
            } catch (Throwable $error) {
                $failed++;
                Log::error('Congratulatory payout email job failed.', [
                    'event_id' => $event->id,
                    'error_type' => $error::class,
                ]);
                $this->error('A completed event could not be processed; see the application log.');
            } finally {
                $lock->release();
            }
        }

        $this->info("Congratulatory emails sent: {$sent}; failed: {$failed}.");
        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
