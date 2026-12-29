<?php

use App\Services\EventSources\AnnouncedEventNormalizer;
use App\Services\EventSources\CineGlauberRochaCalendar;
use App\Services\EventSources\ConfiguredEventSources;
use App\Services\EventSources\EventFeedParser;
use App\Services\EventSources\EventSourceFetcher;

$root = getenv('TRYBE_APP_ROOT') ?: dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'App\\')) {
        $file = $root.'/app/'.str_replace('\\', '/', substr($class, 4)).'.php';
        if (is_file($file)) require $file;
    }
}, true, true);
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'FAIL '.get_class($error).': '.$error->getMessage()."\n");
    exit(1);
});
config(['cache.default' => 'array', 'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:']);
\Illuminate\Support\Facades\DB::purge('sqlite');

$definition = app(ConfiguredEventSources::class)->definition(CineGlauberRochaCalendar::EXISTING_SOURCE_KEY);
if (($definition['enabled'] ?? null) !== true || ($definition['fetch_enabled'] ?? null) !== true
    || ($definition['auto_publish'] ?? null) !== true || ! isset($definition['verified_at'])
    || ($definition['url'] ?? null) !== CineGlauberRochaCalendar::URL
    || ! in_array(CineGlauberRochaCalendar::EXISTING_SOURCE_KEY, app(ConfiguredEventSources::class)->enabledKeys(), true)) {
    throw new RuntimeException('Existing verified cinema source was not switched to the official feed.');
}
$zone = new DateTimeZone('America/Bahia');
$now = new DateTimeImmutable('now', $zone);
$start = $now->modify('+1 day')->setTime(19, 30);
$filmId = 'B2600293300000-1109';
$poster = 'https://www.cineglauberrocha.com.br/img/cartaz/'.$filmId.'.jpg';
$ticket = 'https://cineglauberrocha.tikt.com.br/compra_ingresso_online_new/?filial=001&filme=1109&sessao='.$start->format('dmY_Hi').'&sala=1';
$data = ['fonte' => 'vendabem', 'atualizado' => $now->format('Y-m-d\TH:i:sP'),
    'filmes' => [['id' => $filmId, 't' => 'A Test Film', 'd' => 120, 'cap' => 'img/cartaz/'.$filmId.'.jpg']],
    'sessoes' => [['filme' => $filmId, 'data' => $start->format('Y-m-d'), 'hora' => '19:30',
        'sala' => 1, 'tipo' => 'NAC', 'situacao' => 'venda', 'url' => $ticket]]];
$encode = static fn (array $payload): string => json_encode($payload, JSON_THROW_ON_ERROR);
$fake = new class($encode($data)) extends EventSourceFetcher {
    public array $calls = [];
    public function __construct(private string $body) {}
    public function fetch(array $definition): string
    {
        $this->calls[] = $definition['url'];
        if ($definition['url'] !== CineGlauberRochaCalendar::URL) throw new RuntimeException('Unexpected cinema fetch.');
        return $this->body;
    }
};
$body = $fake->fetch($definition);
$defaults = ['timezone' => 'America/Bahia', 'country_code' => 'BR',
    'city' => 'Salvador', 'venue_name' => 'Cine Glauber Rocha'];
$parser = app(EventFeedParser::class);
$rows = $parser->parse($body, 'cine-glauber-public', CineGlauberRochaCalendar::URL, $defaults);
if ($fake->calls !== [CineGlauberRochaCalendar::URL] || count($rows) !== 1
    || $rows[0]['artwork_url'] !== $poster || $rows[0]['external_ticket_url'] !== $ticket
    || $rows[0]['end_date'] !== $start->modify('+120 minutes')->format('Y-m-d\TH:i:sP')) {
    throw new RuntimeException('Official cinema film and session did not join through fake HTTP.');
}
$normalized = app(AnnouncedEventNormalizer::class)->normalize($rows[0], $definition);
if ($normalized['country_code'] !== 'BR' || $normalized['city'] !== 'Salvador'
    || $normalized['artwork_url'] !== $poster || $normalized['time_to_be_confirmed']) {
    throw new RuntimeException('Cinema session failed shared source normalization.');
}
$adapter = app(CineGlauberRochaCalendar::class);
if ($rows[0]['title'] !== 'A Test Film — Sala 1'
    || $rows[0]['source_url'] !== 'https://www.cineglauberrocha.com.br/') {
    throw new RuntimeException('A cinema session lost its room or public publisher page.');
}
$old = (object) ['external_id' => 'page-'.str_repeat('a', 64),
    'title' => 'A Test Film — Sala 1',
    'start_date' => $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
    'external_ticket_url' => $ticket, 'venue_name' => 'Cine Glauber Rocha',
    'city' => 'Salvador', 'country_code' => 'BR', 'status' => 'approved', 'is_external' => true];
$joined = $adapter->reconcileRows($rows, [$old]);
if (count($joined) !== 1 || $joined[0]['id'] !== $old->external_id
    || $joined[0]['external_ticket_url'] !== $ticket || $joined[0]['artwork_url'] !== $poster) {
    throw new RuntimeException('Exact official booking and start did not retain the existing cinema listing identity.');
}
$new = clone $old;
$new->external_id = $rows[0]['id'];
$repeated = $adapter->reconcileRows($rows, [$new]);
if (count($repeated) !== 1 || $repeated[0]['id'] !== $rows[0]['id']) {
    throw new RuntimeException('A newly published cinema session failed its second refresh.');
}
$wrongNew = clone $new;
$wrongNew->external_id = 'cine-glauber-'.str_repeat('f', 32);
if ($adapter->reconcileRows($rows, [$wrongNew]) !== []) {
    throw new RuntimeException('An unrelated new cinema record was adopted by booking URL alone.');
}
$changed = clone $old; $changed->start_date = $start->modify('+1 minute')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
if ($adapter->reconcileRows($rows, [$changed]) !== []) {
    throw new RuntimeException('A changed cinema showtime reused the old listing or created a duplicate.');
}
if ($adapter->reconcileRows($rows, [$old, clone $old]) !== []) {
    throw new RuntimeException('Ambiguous old cinema bookings were not held.');
}
$unmatched = $adapter->reconcileRows($rows, []);
if (count($unmatched) !== 1 || $unmatched[0]['id'] !== $rows[0]['id']) {
    throw new RuntimeException('A genuinely new cinema screening lost its independent identity.');
}
$reject = static function (array $payload) use ($adapter, $encode, $defaults, $now): void {
    try {
        $adapter->parse($encode($payload), CineGlauberRochaCalendar::URL, $defaults, $now);
        throw new RuntimeException('Invalid cinema feed was accepted.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() === 'Invalid cinema feed was accepted.') throw $error;
    }
};
$bad = $data; $bad['fonte'] = 'exemplo'; $reject($bad);
$bad = $data; $bad['atualizado'] = $now->modify('-3 days')->format('Y-m-d\TH:i:sP'); $reject($bad);
$bad = $data; $bad['filmes'][0]['cap'] = 'https://outside.example/poster.jpg'; $reject($bad);
$bad = $data; $bad['sessoes'][0]['url'] = str_replace('filme=1109', 'filme=9999', $ticket); $reject($bad);
$bad = $data; $bad['sessoes'][0]['url'] = str_replace('sala=1', 'sala=2', $ticket); $reject($bad);
$bad = $data; $bad['sessoes'][0]['url'] = str_replace('cineglauberrocha.tikt.com.br', 'outside.example', $ticket); $reject($bad);
$bad = $data; $bad['sessoes'][0]['filme'] = 'B2600293300000-9999'; $reject($bad);
$bad = $data; $bad['sessoes'][0]['data'] = $now->modify('-1 day')->format('Y-m-d'); $reject($bad);
$bad = $data; $bad['sessoes'][0]['situacao'] = 'cancelada'; $reject($bad);
$bad = $data; $bad['sessoes'][] = $bad['sessoes'][0];
if (count($adapter->parse($encode($bad), CineGlauberRochaCalendar::URL, $defaults, $now)) !== 1) {
    throw new RuntimeException('Duplicate session was not deduplicated.');
}
try {
    $adapter->parse($encode($data), 'https://outside.example/programacao.json', $defaults, $now);
    throw new RuntimeException('Unreviewed cinema origin accepted.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'Unreviewed cinema origin accepted.') throw $error;
}
echo "PASS disabled Cine Glauber Rocha official live-session adapter and fake HTTP\n";
