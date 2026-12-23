<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use RuntimeException;

class UpdateTransportCopy extends Command
{
    protected $signature = 'transport:update-vixens-copy {--apply}';

    protected $description = 'Update old Coaster wording while preserving unrelated live template changes.';

    public function handle(): int
    {
        $replacements = [
            'resources/views/public/events/checkout.blade.php' => [
                'Vixens and Velocity Coaster Bus' => 'Vixens and Velocity {{ $event->transport_seat_capacity }}-seat bus',
            ],
            'resources/views/emails/ticket-confirmation.blade.php' => [
                'Coaster Bus: Badge' => '{{ $order->event->transport_seat_capacity }}-seat bus: Badge',
                'Your Coaster Bus seat is reserved. The bus runs from 4:00 PM until midnight for trips to and from the event.' => 'Your seat on the {{ $order->event->transport_seat_capacity }}-seat bus is reserved.',
            ],
            'resources/views/emails/complementary-ticket.blade.php' => [
                'Coaster Bus</span>' => '{{ $event->transport_seat_capacity }}-seat bus</span>',
                'Your Coaster assignment is' => 'Your bus assignment is',
            ],
        ];

        foreach ($replacements as $relative => $changes) {
            $file = base_path($relative);
            $original = file_get_contents($file);
            if ($original === false) throw new RuntimeException('Cannot read '.$relative);
            $updated = $original;
            foreach ($changes as $old => $new) {
                if (str_contains($updated, $new)) continue;
                if (!str_contains($updated, $old)) throw new RuntimeException('Expected wording missing in '.$relative);
                $updated = str_replace($old, $new, $updated);
            }
            if ($this->option('apply') && $updated !== $original) {
                $backup = storage_path('app/private/'.basename($relative).'.before-transport-copy.gz');
                if (!is_dir(dirname($backup))) mkdir(dirname($backup), 0700, true);
                if (file_put_contents($backup, gzencode($original), LOCK_EX) === false) {
                    throw new RuntimeException('Cannot back up '.$relative);
                }
                chmod($backup, 0600);
                $temp = $file.'.transport-tmp';
                if (file_put_contents($temp, $updated, LOCK_EX) === false || !rename($temp, $file)) {
                    throw new RuntimeException('Cannot update '.$relative);
                }
            }
            $this->line(json_encode(['file' => $relative, 'change_needed' => $updated !== $original,
                'applied' => $this->option('apply') && $updated !== $original]));
        }
        return self::SUCCESS;
    }
}
