<?php

use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;
use App\Services\EventSources\ReineBlancheCalendar;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$definition = app(ConfiguredEventSources::class)->definition('reine-blanche-paris-official');
$definition['_dry_run'] = true;
$defaults = ['timezone' => $definition['default_timezone'], 'country_code' => $definition['default_country_code'],
    'city' => $definition['default_city'], 'venue_name' => $definition['default_venue_name'],
    'allowed_hosts' => $definition['allowed_hosts'], 'verified_venue_identity' => $definition['verified_venue_identity']];
$zone = new DateTimeZone('Europe/Paris');
$date = (new DateTimeImmutable('first day of next month', $zone))->modify('+6 days')->setTime(20, 0);
$other = $date->modify('+1 day');
$months = [1 => 'janvier', 2 => 'février', 3 => 'mars', 4 => 'avril', 5 => 'mai', 6 => 'juin',
    7 => 'juillet', 8 => 'août', 9 => 'septembre', 10 => 'octobre', 11 => 'novembre', 12 => 'décembre'];
$short = [1 => 'janv.', 2 => 'févr.', 3 => 'mars', 4 => 'avr.', 5 => 'mai', 6 => 'juin',
    7 => 'juil.', 8 => 'août', 9 => 'sept.', 10 => 'oct.', 11 => 'nov.', 12 => 'déc.'];
$days = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche'];
$url = 'https://www.reineblanche.com/calendrier/theatre/reviewed-show';
$otherUrl = 'https://www.reineblanche.com/calendrier/theatre/other-show';
$poster = 'https://www.reineblanche.com/thumbs/calendrier/theatre/reviewed-show/reviewed-1000x1000.jpg';
$card = static fn ($url, $title) => '<div class="pages-grid--item"><a class="db" href="'.$url.'">'
    .'<div class="item-title">'.$title.'</div></a></div>';
$index = '<title>Index | Reine Blanche</title>'.$card($url, 'Reviewed Show').$card($otherUrl, 'Other Show');
$address = '<title>Informations | Reine Blanche</title><body><p>Théâtre La Reine Blanche — Paris<br>'
    .'2&nbsp;bis passage Ruelle, 75018&nbsp;Paris</p></body>';
$line = static fn ($date) => $days[(int) $date->format('N')].' '.$date->format('d').' '
    .$months[(int) $date->format('n')].' → '.$date->format('H\hi');
$details = '<div class="event-title">Reviewed Show</div>'
    .'<div class="event-date">du '.$date->format('d').' '.$short[(int) $date->format('n')]
    .' au '.$other->format('d').' '.$short[(int) $other->format('n')].' '.$other->format('Y').'</div>'
    .'<meta property="og:image" content="'.$poster.'">'
    .'<div class="event-infospratiques">SALLE MARIE CURIE</div>'
    .'<div class="event-representations"><div class="bb">Dates</div><div class="bb">'.$line($date)
    .'</div><div class="bb">'.$line($other).'</div></div>';
$offsite = str_replace('SALLE MARIE CURIE', 'AT ANOTHER VENUE', $details);
$fetcher = new class($index, $address, $details, $offsite, $url, $otherUrl) extends EventSourceFetcher {
    public function __construct(private string $index, private string $address, private string $details,
        private string $offsite, private string $url, private string $otherUrl) {}
    public function fetch(array $definition): string
    {
        return match ($definition['url']) {
            ReineBlancheCalendar::URL => $this->index,
            'https://www.reineblanche.com/informations' => $this->address,
            $this->url => $this->details,
            $this->otherUrl => $this->offsite,
            default => throw new RuntimeException('Unreviewed source URL fetched.'),
        };
    }
};
$reader = app(ReineBlancheCalendar::class);
$body = $reader->fetch($definition, $fetcher);
$rows = app(EventFeedParser::class)->parse($body, 'reine-blanche-public', ReineBlancheCalendar::URL, $defaults);
if (count($rows) !== 2 || $rows[0]['start_date'] !== $date->format(DATE_ATOM)
    || $rows[1]['start_date'] !== $other->format(DATE_ATOM)
    || $rows[0]['artwork_url'] !== $poster || $rows[0]['country_code'] !== 'FR') {
    throw new RuntimeException('The official Paris dates, poster or venue were lost.');
}
$forged = $rows;
$forged[0]['city'] = 'Avignon';
try {
    $reader->parse(json_encode(['events' => $forged, 'review_issues' => []]), ReineBlancheCalendar::URL, $defaults);
    throw new RuntimeException('A forged city was accepted.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'A forged city was accepted.') throw $error;
}
$badAddress = str_replace('passage Ruelle', 'another street', $address);
$badFetcher = new class($index, $badAddress) extends EventSourceFetcher {
    public function __construct(private string $index, private string $address) {}
    public function fetch(array $definition): string
    {
        return match ($definition['url']) {
            ReineBlancheCalendar::URL => $this->index,
            'https://www.reineblanche.com/informations' => $this->address,
            default => throw new RuntimeException('Unexpected detail fetched.'),
        };
    }
};
try {
    $reader->fetch($definition, $badFetcher);
    throw new RuntimeException('A changed official address was accepted.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'A changed official address was accepted.') throw $error;
}
echo "PASS Reine Blanche: exact Paris address, dated performances, specific art and offsite hold.\n";
