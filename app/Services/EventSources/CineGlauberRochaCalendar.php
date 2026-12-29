<?php

namespace App\Services\EventSources;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Official, dated first-party cinema sessions. Never roll demo dates forward. */
final class CineGlauberRochaCalendar
{
    public const URL = 'https://www.cineglauberrocha.com.br/programacao.json';
    public const EXISTING_SOURCE_KEY = 'venue-q37927481-7bfaad27';
    private const HOME = 'https://www.cineglauberrocha.com.br/';
    private const POSTER = 'https://www.cineglauberrocha.com.br/img/cartaz/';
    private const TICKET = 'https://cineglauberrocha.tikt.com.br/compra_ingresso_online_new/';
    private array $issues = [];

    public function reviewIssues(): array { return $this->issues; }

    public function parse(string $body, string $url, array $defaults, ?DateTimeImmutable $reference = null): array
    {
        $this->issues = [];
        if ($url !== self::URL || ($defaults['timezone'] ?? null) !== 'America/Bahia'
            || ($defaults['country_code'] ?? null) !== 'BR'
            || ($defaults['city'] ?? null) !== 'Salvador'
            || ($defaults['venue_name'] ?? null) !== 'Cine Glauber Rocha') {
            throw new RuntimeException('Cine Glauber Rocha requires its reviewed official identity.');
        }
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ($data['fonte'] ?? null) !== 'vendabem'
            || ! is_array($data['filmes'] ?? null) || ! array_is_list($data['filmes'])
            || ! is_array($data['sessoes'] ?? null) || ! array_is_list($data['sessoes'])
            || count($data['filmes']) > 80 || count($data['sessoes']) > 200) {
            throw new RuntimeException('Official cinema schedule is demo, changed or unbounded.');
        }
        $zone = new DateTimeZone('America/Bahia');
        $now = ($reference ?? new DateTimeImmutable('now', $zone))->setTimezone($zone);
        $updated = $this->updated($data['atualizado'] ?? null, $zone);
        if ($updated === null || $updated > $now->modify('+15 minutes') || $updated < $now->modify('-48 hours')) {
            throw new RuntimeException('Official cinema schedule is stale or lacks a valid update timestamp.');
        }
        $films = [];
        foreach ($data['filmes'] as $film) {
            if (! is_array($film) || ! is_string($film['id'] ?? null)
                || ! preg_match('/^[A-Z][0-9]{10,16}-[0-9]{1,6}$/D', $film['id'])
                || isset($films[$film['id']]) || ! is_string($film['t'] ?? null)
                || trim($film['t']) === '' || mb_strlen($film['t']) > 160
                || ! is_int($film['d'] ?? null) || $film['d'] < 30 || $film['d'] > 300
                || ($film['cap'] ?? null) !== 'img/cartaz/'.$film['id'].'.jpg') {
                throw new RuntimeException('Cinema film identity, duration or first-party poster changed.');
            }
            $films[$film['id']] = $film;
        }
        $rows = [];
        foreach ($data['sessoes'] as $session) {
            if (! is_array($session) || ($session['situacao'] ?? null) !== 'venda') continue;
            $film = $films[$session['filme'] ?? ''] ?? null;
            $date = $session['data'] ?? null;
            $hour = $session['hora'] ?? null;
            $room = $session['sala'] ?? null;
            if ($film === null || ! is_string($date) || ! preg_match('/^20\d{2}-\d{2}-\d{2}$/D', $date)
                || ! is_string($hour) || ! preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $hour)
                || ! is_int($room) || $room < 1 || $room > 20) {
                $this->issues[] = 'Cinema session lacks a film, valid local time or room.';
                continue;
            }
            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$hour, $zone);
            if (! $start || $start->format('Y-m-d H:i') !== $date.' '.$hour) {
                $this->issues[] = 'Cinema session has an invalid local date.';
                continue;
            }
            if ($start < $now || $start > $now->modify('+14 days')) continue;
            $ticket = $session['url'] ?? null;
            $parts = is_string($ticket) ? parse_url($ticket) : false;
            $query = [];
            if (is_array($parts) && isset($parts['query'])) parse_str($parts['query'], $query);
            if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
                || ($parts['host'] ?? null) !== 'cineglauberrocha.tikt.com.br'
                || ($parts['path'] ?? null) !== '/compra_ingresso_online_new/'
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])
                || count($query) !== 4 || ($query['filial'] ?? null) !== '001'
                || ($query['filme'] ?? null) !== substr($film['id'], strrpos($film['id'], '-') + 1)
                || ($query['sessao'] ?? null) !== $start->format('dmY_Hi')
                || ($query['sala'] ?? null) !== (string) $room
                || $ticket !== self::TICKET.'?filial=001&filme='.$query['filme'].'&sessao='.$query['sessao'].'&sala='.$query['sala']) {
                $this->issues[] = 'Cinema booking URL does not corroborate its film and session.';
                continue;
            }
            $poster = self::POSTER.$film['id'].'.jpg';
            if (! EventArtwork::isSpecific($poster)) continue;
            $id = 'cine-glauber-'.substr(hash('sha256', $film['id'].'|'.$date.'|'.$hour.'|'.$room), 0, 32);
            if (isset($rows[$id])) continue;
            $rows[$id] = [
                'id' => $id, 'source_url' => self::HOME,
                'title' => $film['t'].' — Sala '.$room, 'summary' => 'Film screening at Cine Glauber Rocha, Salvador.',
                'start_date' => $start->format('Y-m-d\TH:i:sP'),
                'end_date' => $start->modify('+'.$film['d'].' minutes')->format('Y-m-d\TH:i:sP'),
                'timezone' => 'America/Bahia', 'location_type' => 'venue',
                'venue_name' => 'Cine Glauber Rocha',
                'venue_address' => 'Praça Castro Alves, 5, Centro, Salvador, BA, Brazil',
                'city' => 'Salvador', 'region' => 'Bahia', 'country_code' => 'BR',
                'event_status' => 'scheduled', 'artwork_url' => $poster,
                'external_ticket_url' => $ticket,
            ];
        }
        if ($rows === []) throw new RuntimeException('No complete future official cinema sessions.');
        $rows = array_values($rows);
        if (($defaults['source_key'] ?? null) !== self::EXISTING_SOURCE_KEY) return $rows;

        // Only this existing signed venue may inherit its own old listing IDs.
        // An exact booking URL and UTC start identify one screening; titles and
        // artwork then refresh on the original event rather than making a copy.
        $existing = DB::table('event_source_records as r')
            ->join('event_sources as s', 's.id', '=', 'r.event_source_id')
            ->join('events as e', 'e.id', '=', 'r.event_id')
            ->where('s.key', self::EXISTING_SOURCE_KEY)->where('e.end_date', '>=', now())
            ->get(['r.external_id', 'e.title', 'e.start_date', 'e.external_ticket_url',
                'e.venue_name', 'e.city', 'e.country_code', 'e.status', 'e.is_external'])->all();
        return $this->reconcileRows($rows, $existing);
    }

    /** Pure identity join; conflicts are held instead of becoming duplicate shows. */
    public function reconcileRows(array $rows, array $existing): array
    {
        $byTicket = [];
        foreach ($existing as $event) {
            if (is_object($event) && is_string($event->external_ticket_url ?? null)) {
                $byTicket[$event->external_ticket_url][] = $event;
            }
        }
        $result = [];
        $reused = [];
        foreach ($rows as $row) {
            $matches = $byTicket[$row['external_ticket_url']] ?? [];
            if ($matches === []) {
                $result[] = $row;
                continue;
            }
            $room = null;
            parse_str((string) parse_url($row['external_ticket_url'], PHP_URL_QUERY), $query);
            if (isset($query['sala']) && preg_match('/^(?:[1-9]|1\d|20)$/D', (string) $query['sala'])) {
                $room = (int) $query['sala'];
            }
            $event = $matches[0];
            $startUtc = CarbonImmutable::parse($row['start_date'])->utc()->format('Y-m-d H:i:s');
            $oldId = is_string($event->external_id ?? null)
                && preg_match('/^page-[a-f0-9]{64}$/D', $event->external_id) === 1;
            $newId = is_string($event->external_id ?? null)
                && preg_match('/^cine-glauber-[a-f0-9]{32}$/D', $event->external_id) === 1
                && $event->external_id === $row['id'];
            if (count($matches) !== 1 || $room === null || ! ($oldId || $newId)
                || isset($reused[$event->external_id]) || (string) ($event->start_date ?? '') !== $startUtc
                || ($event->venue_name ?? null) !== 'Cine Glauber Rocha'
                || ($event->city ?? null) !== 'Salvador' || ($event->country_code ?? null) !== 'BR'
                || ($event->status ?? null) !== 'approved' || ! ($event->is_external ?? false)
                || ! is_string($event->title ?? null)
                || preg_match('/\s+[—–-]\s+Sala\s+'.preg_quote((string) $room, '/').'$/ui', $event->title) !== 1) {
                $this->issues[] = 'Official cinema session conflicts with an existing booking identity.';
                continue;
            }
            $reused[$event->external_id] = true;
            $row['id'] = $event->external_id;
            $result[] = $row;
        }
        return $result;
    }

    private function updated(mixed $value, DateTimeZone $zone): ?DateTimeImmutable
    {
        if (! is_string($value) || ! preg_match('/^20\d{2}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}-03:00$/D', $value)) return null;
        try { $date = new DateTimeImmutable($value); } catch (\Throwable) { return null; }
        return $date->setTimezone($zone)->format('Y-m-d\TH:i:sP') === $value ? $date : null;
    }
}
