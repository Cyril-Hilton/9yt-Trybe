<?php

use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\OttawaLittleTheatreCalendar;
use App\Services\EventSources\SourceUrlPolicy;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$urls = [
    'https://www.ottawalittletheatre.com/little-women/' => 'Little Women',
    'https://www.ottawalittletheatre.com/the-39-steps/' => 'The 39 Steps',
];
$index = '<div class="fusion-post-grid category-2027-season"><h2 class="entry-title"><a href="'.array_key_first($urls).'">Little Women</a></h2></div>'
    .'<div class="fusion-post-grid category-2027-season"><h2 class="entry-title"><a href="'.array_key_last($urls).'">The 39 Steps</a></h2></div>';
$details = [];
foreach ($urls as $url => $title) {
    $slug = trim(parse_url($url, PHP_URL_PATH), '/');
    $art = 'https://www.ottawalittletheatre.com/wp-content/uploads/2026/09/'.$slug.'.jpg';
    $range = $title === 'Little Women' ? 'February 24 – March 13, 2027' : 'March 31 – April 17, 2027';
    $details[$url] = '<meta property="og:image" content="'.$art.'"><body><h1 class="entry-title">'.$title.'</h1>'
        .'<p>Performance Dates: '.$range.'</p><p>Wednesdays to Saturdays at 7:30 p.m.</p>'
        .'<p>Matinee: Sundays at 2:30 p.m.</p><img src="'.$art.'" srcset="'
        .str_replace('.jpg', '-600x750.jpg', $art).' 600w"></body>';
}
$fetcher = new class($index, $details) extends EventSourceFetcher {
    public function __construct(private string $index, private array $details) {}
    public function fetch(array $definition): string
    {
        $url = $definition['url'];
        if ($url === OttawaLittleTheatreCalendar::URL) return $this->index;
        if (isset($this->details[$url])) return $this->details[$url];
        throw new RuntimeException('Unreviewed URL fetched.');
    }
};
$defaults = ['url' => OttawaLittleTheatreCalendar::URL,
    'allowed_hosts' => ['www.ottawalittletheatre.com'],
    'country_code' => 'CA', 'city' => 'Ottawa', 'timezone' => 'America/Toronto',
    'verified_venue_identity' => ['name' => 'Ottawa Little Theatre'],
    '_dry_run' => true, '_timeout' => 20];
$adapter = new OttawaLittleTheatreCalendar(app(SourceUrlPolicy::class));
$rows = $adapter->parse($adapter->fetch($defaults, $fetcher), OttawaLittleTheatreCalendar::URL, $defaults);
$check = static function (bool $ok, string $message): void { if (! $ok) throw new RuntimeException($message); };
$check(count($rows) >= 25 && $adapter->reviewIssues() === [], 'Exact, source-backed performances were not expanded.');
$check($rows[0]['id'] === 'ottawa-little-theatre-little-women-20270224-1930', 'First performance identity changed.');
$check(str_ends_with($rows[0]['artwork_url'], '-600x750.jpg'), 'Publisher-generated smaller flyer was not selected.');
$check((new DateTimeImmutable($rows[0]['start_date']))->format('P') === '-05:00', 'Winter local time was not preserved.');
$march = array_values(array_filter($rows, static fn ($row) => $row['id'] === 'ottawa-little-theatre-the-39-steps-20270331-1930'));
$check(count($march) === 1 && (new DateTimeImmutable($march[0]['start_date']))->format('P') === '-04:00',
    'Toronto daylight saving time was not preserved.');
try {
    $adapter->parse(json_encode(['events' => $rows, 'review_issues' => []]), 'https://other.example/season/', $defaults);
    throw new RuntimeException('An unreviewed source URL was accepted.');
} catch (RuntimeException $error) {
    if (! str_contains($error->getMessage(), 'identity changed')) throw $error;
}
echo "PASS Ottawa official season: source pin, exact performances, DST and artwork.\n";
