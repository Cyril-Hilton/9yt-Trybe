<?php

namespace App\Console\Commands;

use App\Models\Event;
use App\Models\EventAttendee;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RebalanceTransportBookings extends Command
{
    protected $signature = 'transport:rebalance {slug} {--capacity=15} {--apply}';

    protected $description = 'Preview or apply group-preserving seats for one event.';

    public function handle(): int
    {
        $capacity = (int) $this->option('capacity');
        if ($capacity < 1 || $capacity > 100) {
            $this->error('Capacity must be between 1 and 100.');
            return self::FAILURE;
        }

        return DB::transaction(function () use ($capacity) {
            $event = Event::where('slug', $this->argument('slug'))->lockForUpdate()->firstOrFail();
            $attendees = EventAttendee::where('event_id', $event->id)
                ->where('transport_reserved', true)
                ->with('order')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // An order is one travelling party. Complimentary tickets have no
            // order, so each is its own party. Confirmed parties take priority.
            $groups = $attendees->groupBy(fn ($a) => $a->event_order_id ? 'order-'.$a->event_order_id : 'attendee-'.$a->id)
                ->sortBy(fn ($members) => $members->min('id'));
            $confirmed = $groups->filter(fn ($members) => $members->first()->status === 'valid'
                && ($members->first()->order === null || $members->first()->order->payment_status === 'completed'));
            $pending = $groups->diffKeys($confirmed);
            $orderedGroups = $confirmed->concat($pending);

            $occupancy = [];
            $assignments = [];
            foreach ($orderedGroups as $members) {
                if ($members->count() > $capacity) {
                    throw new RuntimeException('Booking group larger than a single bus: '.$members->count());
                }
                $badge = 1;
                while (($occupancy[$badge] ?? 0) + $members->count() > $capacity) {
                    $badge++;
                }
                foreach ($members as $member) {
                    $occupancy[$badge] = ($occupancy[$badge] ?? 0) + 1;
                    $assignments[$member->id] = [$badge, $occupancy[$badge]];
                }
            }

            $changes = $attendees->filter(fn ($a) => [$a->transport_badge_number, $a->transport_seat_number] !== $assignments[$a->id])->count();
            $summary = ['event_id' => $event->id, 'old_capacity' => $event->transport_seat_capacity,
                'new_capacity' => $capacity, 'reservations' => $attendees->count(),
                'confirmed' => $confirmed->sum(fn ($members) => $members->count()),
                'groups' => $groups->count(), 'badges' => $occupancy, 'changed_assignments' => $changes];

            if ($this->option('apply')) {
                $backupPath = storage_path('app/private/transport-backup-'.$event->id.'-'.now()->format('Ymd-His').'.json');
                if (!is_dir(dirname($backupPath))) mkdir(dirname($backupPath), 0700, true);
                $backup = ['capacity' => $event->transport_seat_capacity,
                    'pickup_details' => $event->transport_pickup_details,
                    'assignments' => $attendees->map(fn ($a) => [$a->id, $a->transport_badge_number, $a->transport_seat_number])->all()];
                if (file_put_contents($backupPath, json_encode($backup), LOCK_EX) === false) {
                    throw new RuntimeException('Could not write backup; no assignments changed.');
                }
                chmod($backupPath, 0600);
                $pickupDetails = $event->transport_pickup_details;
                if ($capacity === 15 && $pickupDetails) {
                    $pickupDetails = str_replace('Coaster', '15-seater bus', $pickupDetails);
                }
                $event->update(['transport_seat_capacity' => $capacity, 'transport_pickup_details' => $pickupDetails]);
                foreach ($attendees as $attendee) {
                    [$badge, $seat] = $assignments[$attendee->id];
                    $attendee->update(['transport_badge_number' => $badge, 'transport_seat_number' => $seat]);
                }
                $summary['applied'] = true;
                $summary['backup_file'] = basename($backupPath);
            } else {
                $summary['applied'] = false;
            }

            $this->line(json_encode($summary));
            return self::SUCCESS;
        });
    }
}
