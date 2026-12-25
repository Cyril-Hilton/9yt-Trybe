<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\OutreachProspect;
use App\Services\OutreachLanguage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class DiscoverOutreachProspects extends Command
{
    protected $signature = 'outreach:discover {--limit=300} {--scan-limit=3000} {--max-seconds=30 : Wall-clock budget, 1-120 seconds} {--dry-run : Inspect public candidates without changing contacts or discovery state}';

    protected $description = 'Discover bounded batches of public business role contacts from Wikidata and retain resumable progress.';

    private const OFFSET_KEY = 'outreach:discovery-offset:v3';

    private const STATUS_KEY = 'growth:discovery-status';

    private const API = 'https://www.wikidata.org/w/api.php';

    private const QUERY = 'haswbstatement:P968 haswbstatement:P856 (event OR concert OR venue OR theatre OR theater OR convention OR conference OR festival OR promoter OR nightclub OR arena OR auditorium OR exhibition OR wedding OR entertainment OR booking OR performing OR stadium OR opera OR cultural OR fair)';

    private const DESCRIPTION = '/event (management|planning|production)|event.*(company|business|organizer|organisation|organization)|concert.*(promot|venue|hall)|music venue|theat(re|er)|convention cent(re|er)|conference cent(re|er)|festival.*(organizer|company)|promot(er|ion company)|music festival|film festival|arts festival|jazz festival|performing arts|nightclub|night club|concert hall|event venue|exhibition cent(re|er)|entertainment (company|agency)|booking agency|wedding (venue|planner)|arena|auditorium|\b(festival|conference|stadium|opera house|arts cent(re|er)|cultural cent(re|er)|event space|trade fair|exhibition organi[sz]er)\b/i';

    public function handle(): int
    {
        foreach (['limit' => 300, 'scan-limit' => 3000, 'max-seconds' => 120] as $option => $maximum) {
            $value = (string) $this->option($option);
            if (! ctype_digit($value) || (int) $value < 1 || (int) $value > $maximum) {
                $this->error("{$option} must be between 1 and {$maximum}.");

                return self::FAILURE;
            }
        }
        $seconds = (int) $this->option('max-seconds');
        $lock = Cache::lock('outreach:discover', $seconds + 60);
        if (! $lock->get()) {
            $this->info('A discovery batch is already running.');

            return self::SUCCESS;
        }
        try {
            return $this->discover((int) $this->option('limit'), (int) $this->option('scan-limit'), $seconds);
        } finally {
            $lock->release();
        }
    }

    private function discover(int $limit, int $scanLimit, int $seconds): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $previous = (array) Cache::get(self::STATUS_KEY, []);
        if (! $dryRun && isset($previous['next_attempt_after']) && strtotime($previous['next_attempt_after']) > now()->getTimestamp()) {
            $this->info('Discovery provider requested a pause; the next scheduled batch will resume after '.$previous['next_attempt_after'].'.');

            return self::SUCCESS;
        }
        $offset = max(0, (int) Cache::get(self::OFFSET_KEY, 0));
        $started = microtime(true);
        $deadline = $started + $seconds;
        $report = ['status' => $dryRun ? 'dry_run' : 'completed', 'at' => now()->toIso8601String(), 'eligible' => 0, 'scanned' => 0, 'partial' => false,
            'start_offset' => $offset, 'next_offset' => $offset, 'completed_pages' => 0, 'requests' => 0, 'matched_entities' => 0,
            'existing_contacts' => 0, 'registered_businesses' => 0, 'rejected_description' => 0, 'rejected_role_address' => 0, 'rejected_website_or_label' => 0,
            'exhausted' => false, 'last_error' => null];
        $seen = [];
        try {
            for ($page = 0; $page < 60 && $report['scanned'] < $scanLimit && $report['eligible'] < $limit; $page++) {
                if (microtime(true) >= $deadline - 0.25) {
                    $report['partial'] = true;
                    break;
                }
                $size = min(50, $scanLimit - $report['scanned'], max(1, $limit - $report['eligible']));
                $search = $this->request(['action' => 'query', 'list' => 'search', 'srsearch' => self::QUERY, 'srnamespace' => 0, 'srlimit' => $size, 'sroffset' => $offset], $deadline, $report, 'search');
                $items = $search['query']['search'] ?? null;
                if (! is_array($items)) {
                    throw new RuntimeException('search:invalid_response');
                }
                $ids = array_column($items, 'title');
                foreach ($ids as $id) {
                    if (! is_string($id) || ! preg_match('/^Q\d+$/D', $id)) {
                        throw new RuntimeException('search:invalid_entity_id');
                    }
                }
                if ($ids === []) {
                    $offset = 0;
                    $report['exhausted'] = true;
                    if (! $dryRun) {
                        Cache::forever(self::OFFSET_KEY, 0);
                    }
                    break;
                }
                // Do not advance this page until its details request succeeds.
                $details = $this->request(['action' => 'wbgetentities', 'ids' => implode('|', $ids), 'props' => 'labels|descriptions|claims', 'languages' => 'en'], $deadline, $report, 'details');
                if (! is_array($details['entities'] ?? null)) {
                    throw new RuntimeException('details:invalid_response');
                }
                foreach ($details['entities'] as $id => $entity) {
                    if (! in_array($id, $ids, true) || ! is_array($entity)) {
                        continue;
                    }
                    if (microtime(true) >= $deadline) {
                        throw new RuntimeException('budget_exhausted');
                    }
                    $this->consider($id, $entity, $limit, $report, $seen, $dryRun);
                }
                $report['scanned'] += count($ids);
                $report['completed_pages']++;
                $continuation = $search['continue']['sroffset'] ?? null;
                if ($continuation !== null && (! is_numeric($continuation) || (int) $continuation <= $offset)) {
                    throw new RuntimeException('search:invalid_continuation');
                }
                $offset = $continuation === null ? 0 : (int) $continuation;
                $report['exhausted'] = $continuation === null;
                // Persist every completed page, even when it produces no qualifying or new contact.
                if (! $dryRun) {
                    Cache::forever(self::OFFSET_KEY, $offset);
                }
                if ($report['exhausted']) {
                    break;
                }
            }
            $report['partial'] = ! $report['exhausted'] && ($report['partial'] || $report['scanned'] >= $scanLimit || $report['eligible'] >= $limit || microtime(true) >= $deadline - 0.25);
            if (! $dryRun && $report['partial']) {
                $report['status'] = 'partial';
            }
        } catch (Throwable $exception) {
            $report['partial'] = true;
            $budgetExhausted = $exception->getMessage() === 'budget_exhausted';
            $providerPause = isset($report['next_attempt_after']);
            $report['status'] = $dryRun ? 'dry_run' : ($providerPause ? 'provider_backoff'
                : ($budgetExhausted || $report['completed_pages'] > 0 ? 'partial' : 'provider_unavailable'));
            $report['last_error'] = $budgetExhausted ? null : (preg_match('/^(search|details):[a-zA-Z0-9_:-]+$/D', $exception->getMessage()) ? $exception->getMessage() : 'storage:'.class_basename($exception));
            if ($budgetExhausted) {
                $report['stop_reason'] = 'time_budget';
            }
        }
        $report['next_offset'] = $offset;
        $report['duration_ms'] = round((microtime(true) - $started) * 1000);
        if (! $dryRun) {
            Cache::put(self::STATUS_KEY, $report, now()->addDays(7));
        }
        $this->line(json_encode($report, JSON_UNESCAPED_SLASHES));

        return $report['last_error'] === null || $report['status'] === 'provider_backoff' ? self::SUCCESS : self::FAILURE;
    }

    private function request(array $parameters, float $deadline, array &$report, string $stage): array
    {
        $remaining = $deadline - microtime(true);
        // Reserve time for the response and saved cursor. A request started at
        // the deadline can time out as a transport error after many good pages.
        if ($remaining <= 2) {
            throw new RuntimeException('budget_exhausted');
        }
        $report['requests']++;
        try {
            $response = Http::connectTimeout(min(3, $remaining - 0.5))->timeout(min(8, $remaining - 0.5))
                ->withHeaders(['User-Agent' => '9YT-Trybe/1.0 (https://9yttrybe.com; support@9yttrybe.com)'])
                ->get(self::API, [...$parameters, 'format' => 'json', 'maxlag' => 5]);
        } catch (Throwable $exception) {
            // The next hourly batch retries this same page; its offset was
            // deliberately not advanced. Preserve real provider failures when
            // there was still enough wall-clock budget to complete the call.
            if (microtime(true) >= $deadline - 0.5) {
                throw new RuntimeException('budget_exhausted', 0, $exception);
            }
            throw new RuntimeException($stage.':transport_'.class_basename($exception), 0, $exception);
        }
        if (! $response->successful() || $response->json('error')) {
            $code = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $response->json('error.code', ''));
            if (in_array($response->status(), [429, 503], true)
                || in_array($code, ['cirrussearch-too-busy-error', 'maxlag', 'ratelimited'], true)) {
                $retry = $response->header('Retry-After');
                $delay = is_string($retry) && ctype_digit($retry) ? (int) $retry
                    : (is_string($retry) && strtotime($retry) ? strtotime($retry) - now()->getTimestamp() : 900);
                $report['next_attempt_after'] = now()->addSeconds(max(60, min(86400, $delay)))->toIso8601String();
            }
            throw new RuntimeException($stage.':http_'.$response->status().($code ? ':'.$code : ''));
        }
        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException($stage.':invalid_json');
        }

        return $json;
    }

    private function consider(string $id, array $entity, int $limit, array &$report, array &$seen, bool $dryRun): void
    {
        if (! preg_match(self::DESCRIPTION, $entity['descriptions']['en']['value'] ?? '')) {
            $report['rejected_description']++;

            return;
        }
        $report['matched_entities']++;
        $website = '';
        foreach ($entity['claims']['P856'] ?? [] as $claim) {
            $candidate = $claim['mainsnak']['datavalue']['value'] ?? null;
            if (($claim['rank'] ?? '') !== 'deprecated' && is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_URL)
                && in_array(parse_url($candidate, PHP_URL_SCHEME), ['https', 'http'], true)) {
                $website = $candidate;
                break;
            }
        }
        $name = trim((string) ($entity['labels']['en']['value'] ?? ''));
        if (! $website || ! $name || preg_match('/^Q\d+$/D', $name)) {
            $report['rejected_website_or_label']++;

            return;
        }
        foreach ($entity['claims']['P968'] ?? [] as $claim) {
            if (($claim['rank'] ?? '') === 'deprecated' || $report['eligible'] >= $limit) {
                continue;
            }
            $value = $claim['mainsnak']['datavalue']['value'] ?? null;
            $email = is_string($value) ? strtolower(trim(preg_replace('/^mailto:/i', '', $value))) : '';
            if (! filter_var($email, FILTER_VALIDATE_EMAIL) || ! preg_match('/^(info|hello|contact|events?|bookings?|sales|enquiries|inquiries|office|business|venue)@/D', $email)) {
                $report['rejected_role_address']++;

                continue;
            }
            if (isset($seen[$email])) {
                continue;
            }
            $seen[$email] = true;
            $language = app(OutreachLanguage::class)->forEntity($entity);
            $existing = OutreachProspect::where('email', $email)->first();
            if ($existing) {
                $report['existing_contacts']++;
                if (! $dryRun && ! $existing->locale && ($language['language_source'] ?? '') === 'business_country') {
                    $existing->update($language);
                }

                continue;
            }
            if (Company::where('email', $email)->exists()) {
                $report['registered_businesses']++;

                continue;
            }
            if (! $dryRun) {
                OutreachProspect::create(['organisation' => $name, 'email' => $email, 'segment' => 'event businesses worldwide',
                    'source_url' => 'https://www.wikidata.org/wiki/'.$id, 'status' => 'ready', ...$language]);
            }
            $report['eligible']++;
        }
    }
}
