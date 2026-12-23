<?php

use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\GriananPublicCalendar;
use App\Services\EventSources\SourceUrlPolicy;
use App\Services\EventSources\VerifiedVenueIdentity;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$year = (int) date('Y') + 1;
$first = new DateTimeImmutable($year.'-07-17 19:30:00', new DateTimeZone('Europe/Dublin'));
$second = $first->modify('+1 day');
$show = 'https://angrianan.com/event/summer-show/';
$other = 'https://angrianan.com/event/another-show/';
$index = '<div class="jet-listing-grid__item" data-post-id="1"><span class="jet-listing-dynamic-terms__link">Live Event</span><h3><a href="'.$show.'">Summer Show</a></h3></div>'
    .'<div class="jet-listing-grid__item" data-post-id="2"><span class="jet-listing-dynamic-terms__link">Live Event</span><h3><a href="'.$other.'">Another Show</a></h3></div>';
$detail = '<meta property="og:image" content="https://angrianan.com/wp-content/uploads/2027/06/summer-show.jpg">'
    .'<h1>Summer Show</h1><div class="jet-listing-dynamic-field__content">'.$first->format('l F j, Y').'</div>'
    .'<h5>Show Date &amp; Time:</h5><div class="jet-listing-dynamic-field__content">'.$first->format('l F j, g:ia').'</div>'
    .'<div class="jet-listing-dynamic-repeater__item">'.$second->format('l F j, g:ia').'</div>'
    .'<h5>Ticket Price:</h5><div class="jet-listing-dynamic-repeater__item">'.$second->modify('+1 day')->format('l F j, g:ia').'</div>';
$fake = new class($index, $show, $detail, $other) extends EventSourceFetcher {
    public function __construct(private string $index, private string $show, private string $detail, private string $other) {}

    public function fetch(array $definition): string
    {
        return match ($definition['url']) {
            GriananPublicCalendar::URL => $this->index,
            $this->show => $this->detail,
            $this->other => '<h1>Wrong event title</h1>',
            default => throw new RuntimeException('Unreviewed URL fetched.'),
        };
    }
};
$defaults = ['url' => GriananPublicCalendar::URL, 'allowed_hosts' => ['angrianan.com'],
    'country_code' => 'IE', 'city' => 'Letterkenny', 'timezone' => 'Europe/Dublin',
    'verified_venue_identity' => ['name' => 'An Grianán Theatre',
        'names' => [VerifiedVenueIdentity::name('An Grianán Theatre')], 'country_code' => 'IE'],
    '_dry_run' => true, '_timeout' => 20];
$adapter = new GriananPublicCalendar(app(SourceUrlPolicy::class));
$rows = $adapter->parse($adapter->fetch($defaults, $fake), GriananPublicCalendar::URL, $defaults);
if (count($rows) !== 2 || count(array_unique(array_column($rows, 'id'))) !== 2
    || $rows[0]['start_date'] !== $first->format('Y-m-d\TH:i:sP')
    || $rows[1]['start_date'] !== $second->format('Y-m-d\TH:i:sP')
    || $first->format('P') !== '+01:00' || $adapter->reviewIssues() === []) {
    throw new RuntimeException('Irish summer time, repeat performances or wrong-title exclusion failed.');
}
try {
    $adapter->parse(json_encode(['events' => $rows, 'review_issues' => []]), 'https://other.example/events/', $defaults);
    throw new RuntimeException('An unreviewed source URL was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'identity changed')) throw $error;
}
echo "PASS 5 Irish event-guide checks: source pin, exact local times, DST, two performances and title hold.\n";
