<?php

namespace App\Console\Commands;

use App\Models\Event;
use Illuminate\Console\Command;

class ReportTransportBookings extends Command
{
    protected $signature = 'transport:report {slug} {--export=}';

    protected $description = 'Read-only transport reservation summary and optional private CSV export.';

    public function handle(): int
    {
        $event = Event::where('slug', $this->argument('slug'))->firstOrFail();
        $attendees = $event->transportReservations()
            ->with('order')
            ->orderBy('id')
            ->get();
        $confirmed = $attendees->filter(fn ($a) => $a->status === 'valid'
            && ($a->order === null || $a->order->payment_status === 'completed'));
        $groups = $confirmed->groupBy(fn ($a) => $a->event_order_id ? 'order-'.$a->event_order_id : 'attendee-'.$a->id);

        $summary = [
            'event_id' => $event->id,
            'event_title' => $event->title,
            'transport_enabled' => (bool) $event->transportation_enabled,
            'capacity_per_badge' => $event->transport_seat_capacity,
            'pickup_details' => $event->transport_pickup_details,
            'all_reserved_records' => $attendees->count(),
            'confirmed_reservations' => $confirmed->count(),
            'excluded_unconfirmed' => $attendees->count() - $confirmed->count(),
            'groups' => $groups->count(),
            'group_sizes' => $groups->map->count()->values()->all(),
            'badges' => $confirmed->groupBy('transport_badge_number')->map->count()->all(),
            'missing_name' => $confirmed->filter(fn ($a) => blank($a->attendee_name))->count(),
            'missing_email' => $confirmed->filter(fn ($a) => blank($a->attendee_email))->count(),
            'missing_phone' => $confirmed->filter(fn ($a) => blank($a->attendee_phone))->count(),
            'individual_pickup_field_exists' => false,
        ];
        $this->line(json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        if ($this->option('export')) {
            $path = storage_path('app/private/'.$this->option('export'));
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }
            $file = fopen($path, 'wb');
            \App\Support\CsvWriter::writeRow($file, ['Group', 'Name', 'Email', 'Phone', 'Booking contact phone', 'Selected pickup location', 'Badge', 'Seat', 'Ticket code', 'Order number']);
            foreach ($confirmed as $attendee) {
                $cells = [
                    $attendee->event_order_id ? 'order-'.$attendee->event_order_id : 'attendee-'.$attendee->id,
                    $attendee->attendee_name,
                    $attendee->attendee_email,
                    $attendee->attendee_phone,
                    $attendee->order?->customer_phone,
                    '',
                    $attendee->transport_badge_number,
                    $attendee->transport_seat_number,
                    $attendee->ticket_code,
                    $attendee->order?->order_number,
                ];
                \App\Support\CsvWriter::writeRow($file, array_map(function ($cell) {
                    $value = (string) $cell;
                    return preg_match('/^[=+@\-]/', $value) ? "'".$value : $value;
                }, $cells));
            }
            fclose($file);
            chmod($path, 0600);
            $this->info('Private export written.');
        }

        return self::SUCCESS;
    }
}
