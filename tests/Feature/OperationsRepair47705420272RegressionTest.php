<?php

namespace Tests\Feature;

use App\Models\Event;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class OperationsRepair47705420272RegressionTest extends TestCase
{
    public function test_public_date_panel_uses_announced_local_date_and_only_announced_clocks(): void
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            $view = file_get_contents(dirname(__DIR__, 2).'/resources/views/public/events/show.blade.php');
            $start = strpos($view, '<!-- Date & Time -->');
            $this->assertNotFalse($start);
            $end = strpos($view, '<!-- Location -->', $start);
            $this->assertNotFalse($end);
            $panel = substr($view, $start, $end - $start);
            $cases = [
                ['2026-12-09 01:00:00', '2026-12-10 04:59:59', 'America/Toronto', true, true, 'Tuesday, December 8, 2026', 'Time to be confirmed'],
                ['2026-12-09 13:30:00', '2026-12-09 14:30:00', 'Australia/Sydney', false, false, 'Thursday, December 10, 2026', '12:30 AM - 1:30 AM'],
                ['2026-12-09 13:30:00', '2026-12-10 12:59:59', 'Australia/Sydney', false, true, 'Thursday, December 10, 2026', '12:30 AM'],
            ];
            foreach ($cases as [$startUtc, $endUtc, $timezone, $startUnknown, $endUnknown, $date, $clocks]) {
                $event = new Event;
                $event->setDateFormat('Y-m-d H:i:s');
                $event->setRawAttributes(['start_date' => $startUtc, 'end_date' => $endUtc, 'timezone' => $timezone,
                    'time_to_be_confirmed' => $startUnknown, 'end_time_to_be_confirmed' => $endUnknown], true);
                $text = trim(preg_replace('/\s+/', ' ', strip_tags(Blade::render($panel, ['event' => $event], true))));
                $this->assertStringContainsString($date, $text, 'The public panel must agree with the event source timezone.');
                $this->assertStringContainsString($clocks, $text);
                if ($startUnknown) {
                    $this->assertStringNotContainsString('1:00 AM', $text);
                }
                if ($endUnknown) {
                    $this->assertStringNotContainsString(' - ', $text, 'Filtering bounds must never appear as an announced closing time.');
                }
                $this->assertSame($startUtc, $event->getRawOriginal('start_date'));
                $this->assertSame($endUtc, $event->getRawOriginal('end_date'));
            }
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }
}
