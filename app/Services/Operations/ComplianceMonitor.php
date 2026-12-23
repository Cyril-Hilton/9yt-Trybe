<?php

namespace App\Services\Operations;

use App\Http\Controllers\LegalController;
use App\Http\Controllers\Public\OutreachOptOutController;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

final class ComplianceMonitor
{
    // Regulator-owned references, verified when this monitor was added.
    // Never accept fetch destinations from messages, database records or config.
    public const SOURCES = [
        'ghana' => 'https://dpc.gov.gh/documents/',
        'eu' => 'https://commission.europa.eu/law/law-topic/data-protection_en',
        'uk' => 'https://ico.org.uk/for-organisations/',
    ];

    public function weekly(): array
    {
        if (! config('operations.enabled', true) || ! config('compliance.enabled', true)) {
            return ['status' => 'paused'];
        }
        if (! Schema::hasTable('operations_runs') || ! filter_var(config('operations.escalation_email'), FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'unavailable'];
        }
        $lock = Cache::lock('operations:weekly-compliance-review', 180);
        if (! $lock->get()) {
            return ['status' => 'busy'];
        }

        try {
            $key = ['job' => 'weekly-compliance-review', 'period' => now('UTC')->format('o-W')];
            $claimed = DB::table('operations_runs')->insertOrIgnore($key + [
                'status' => 'preparing', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $claimed) {
                return ['status' => 'already-recorded'];
            }
            try {
                $draft = $this->build();
                DB::table('operations_runs')->where($key)->update(['status' => 'sending', 'result' => json_encode(['monitor_state' => $draft['monitor_state']]), 'updated_at' => now()]);
                Mail::raw($draft['body'], fn ($mail) => $mail->to(config('operations.escalation_email'))
                    ->subject('9YT !TRYBE weekly compliance review gaps — '.$key['period']));
            } catch (\Throwable $exception) {
                // Delivery may have succeeded before an SMTP error. Never auto-resend.
                DB::table('operations_runs')->where($key)->update([
                    'status' => 'review_required', 'result' => json_encode(['error_type' => class_basename($exception)]),
                    'finished_at' => now(), 'updated_at' => now(),
                ]);

                return ['status' => 'review-required'];
            }
            DB::table('operations_runs')->where($key)->update(['status' => 'completed', 'finished_at' => now(), 'updated_at' => now()]);
            Cache::put('operations:compliance:last-state', $draft['monitor_state'], now()->addWeeks(12));

            return ['status' => 'sent'];
        } finally {
            $lock->release();
        }
    }

    /** Read-only review draft: no mail, customer record changes or weekly claim. */
    public function build(): array
    {
        $previous = Cache::get('operations:compliance:last-state');
        if (! is_array($previous)) {
            $stored = Schema::hasTable('operations_runs') ? DB::table('operations_runs')->where('job', 'weekly-compliance-review')->where('status', 'completed')->orderByDesc('id')->value('result') : null;
            $previous = json_decode($stored ?? '{}', true)['monitor_state'] ?? [];
        }
        $countries = array_values(array_filter(array_unique(array_map('strtoupper', config('compliance.operating_countries', []))), fn ($country) => preg_match('/^[A-Z]{2}$/D', $country)));
        $lines = [
            '9YT !TRYBE weekly compliance review gaps', 'Checked at: '.now('UTC')->toIso8601String(),
            'This monitor identifies review gaps and reference changes. It does not determine applicable law, certify legal compliance or provide complete legal coverage.', '',
            'Application safeguards — structural checks only',
        ];
        $checks = $this->applicationChecks();
        foreach ($checks as $name => $available) {
            $lines[] = $name.': '.($available ? 'observed' : 'NEEDS REVIEW / unavailable');
        }
        $lines[] = 'These checks inspect the current route registration, view files and opt-out code markers. They do not prove that live pages render, notices are adequate, consent is valid or suppression works in every delivery path.';
        $lines[] = '';
        $lines[] = 'Active country observations — aggregate counts only';
        foreach (['events', 'outreach_prospects'] as $table) {
            $observation = $this->countryCounts($table);
            $lines[] = $table.': '.$observation['status'].'; unknown country records='.($observation['unknown'] ?? 'unavailable').'.';
            foreach ($observation['counts'] as $country => $count) {
                $countries[] = $country;
                $lines[] = '- '.$country.': '.$count.' active records.';
            }
        }
        $countries = array_values(array_unique($countries));
        sort($countries);
        $state = ['countries' => array_values(array_unique(array_merge($previous['countries'] ?? [], $countries))), 'source_hashes' => $previous['source_hashes'] ?? []];
        $lines[] = 'Countries explicitly configured as operating scope: '.implode(', ', config('compliance.operating_countries', [])).'.';
        $lines[] = 'Country fields indicate recorded activity, not residence, targeting, legal jurisdiction or all countries where duties may arise. Locale, holiday location and email domains are not used to guess a country.';
        foreach ($countries as $country) {
            $new = ! in_array($country, $previous['countries'] ?? [], true);
            $review = $this->vettedReview($country);
            $lines[] = '- '.$country.($new ? ' (newly observed/configured)' : ' (previously observed)').': '.($review
                ? 'a current review record is configured for a limited scope; reviewed '.$review['reviewed_at'].', valid until '.$review['valid_until'].'. Scope and applicable law still require human confirmation.'
                : 'NEEDS LEGAL REVIEW: no current vetted review record is configured. Review applicable requirements before expanding or contacting this market.');
        }
        $lines[] = '';
        $lines[] = 'Official regulatory references — availability and change detection only';
        foreach (self::SOURCES as $id => $url) {
            $source = $this->source($url);
            $lines[] = $id.': '.$url;
            $lines[] = 'Checked: '.$source['checked_at'].'; HTTP status='.($source['status'] ?? 'unavailable').'; server Last-Modified='.($source['last_modified'] ?? 'not provided / not verified').'.';
            if (! $source['available']) {
                $lines[] = 'UNAVAILABLE: this reference could not be checked. No change or legal conclusion is inferred.';

                continue;
            }
            $oldHash = $previous['source_hashes'][$id] ?? null;
            $lines[] = $oldHash === null ? 'First reference observation recorded; qualified review is required.' : ($oldHash === $source['hash']
                ? 'Reference fingerprint unchanged since the last successful report; this is not proof that law is unchanged.'
                : 'REFERENCE CHANGED: page fingerprint differs; ask a qualified reviewer to assess the change. A changed page does not establish a change in law.');
            $state['source_hashes'][$id] = $source['hash'];
        }
        $lines[] = '';
        $lines[] = 'Required human review: legal applicability across active markets; notice and contract adequacy; outreach permissions and suppression; registrations, retention and data-subject request handling. These topics are review prompts, not statements of specific legal duties. The three sources are a limited watchlist and do not cover every jurisdiction or regulatory subject.';
        $lines[] = 'External pages are treated as untrusted reference material. Their text is neither executed nor used to change app code, contracts, payments, permissions or security settings. No customer identities, messages, addresses or payment details are included.';

        return ['body' => implode("\n", $lines), 'monitor_state' => $state, 'checks' => $checks];
    }

    private function applicationChecks(): array
    {
        $route = fn ($name) => Route::getRoutes()->getByName($name);
        $publicGet = function ($name, $view, $method) use ($route): bool {
            $registered = $route($name);

            return $registered && in_array('GET', $registered->methods(), true)
                && $registered->getActionName() === LegalController::class.'@'.$method
                && ! collect($registered->gatherMiddleware())->contains(fn ($middleware) => preg_match('/^auth(?::|$)/', $middleware))
                && view()->exists($view);
        };
        $signed = function ($name, $method, $action) use ($route): bool {
            $registered = $route($name);

            return $registered && in_array($method, $registered->methods(), true)
                && $registered->getActionName() === OutreachOptOutController::class.'@'.$action
                && in_array('signed', $registered->gatherMiddleware(), true);
        };
        $file = app_path('Console/Commands/SendDailyOutreach.php');
        $code = is_file($file) ? file_get_contents($file) : '';

        return [
            'Public privacy route and view' => (bool) $publicGet('legal.privacy', 'legal.privacy', 'privacyPolicy'),
            'Public terms route and view' => (bool) $publicGet('legal.terms', 'legal.terms', 'termsAndConditions'),
            'Signed outreach opt-out GET route' => $signed('outreach.unsubscribe', 'GET', 'show'),
            'Signed outreach opt-out POST route' => $signed('outreach.unsubscribe.confirm', 'POST', 'update'),
            'Outreach opt-out view' => view()->exists('public.outreach-unsubscribe'),
            'Outreach suppression timestamp storage' => Schema::hasTable('outreach_prospects') && Schema::hasColumn('outreach_prospects', 'opted_out_at'),
            'Existing outreach suppression query marker' => (bool) preg_match('/whereNull\(\s*[\'\"]opted_out_at[\'\"]\s*\)/', $code),
            'Existing outreach signed-link marker' => str_contains($code, "signedRoute('outreach.unsubscribe'"),
        ];
    }

    private function countryCounts(string $table): array
    {
        $result = ['status' => 'country coverage unavailable', 'unknown' => null, 'counts' => []];
        if (! Schema::hasTable($table)) {
            return $result;
        }
        $query = DB::table($table);
        if ($table === 'events') {
            if (! Schema::hasColumn($table, 'status') || ! Schema::hasColumn($table, 'end_date')) {
                return $result;
            }
            $query->where('status', 'approved')->where('end_date', '>=', now());
            if (Schema::hasColumn($table, 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
        } else {
            if (! Schema::hasColumn($table, 'status') || ! Schema::hasColumn($table, 'opted_out_at')) {
                return $result;
            }
            $query->whereIn('status', ['ready', 'contacted'])->whereNull('opted_out_at');
        }
        if (! Schema::hasColumn($table, 'country_code')) {
            $result['unknown'] = $query->count();

            return $result;
        }
        $result['status'] = 'explicit country field observed';
        $result['unknown'] = 0;
        // Group in the database; never load names, emails, venues or source URLs.
        foreach ($query->select('country_code')->selectRaw('COUNT(*) AS aggregate')->groupBy('country_code')->get() as $row) {
            $country = strtoupper(trim((string) $row->country_code));
            if (preg_match('/^[A-Z]{2}$/D', $country)) {
                $result['counts'][$country] = ($result['counts'][$country] ?? 0) + (int) $row->aggregate;
            } else {
                $result['unknown'] += (int) $row->aggregate;
            }
        }

        return $result;
    }

    private function vettedReview(string $country): ?array
    {
        $review = config('compliance.country_reviews.'.$country);
        if (! is_array($review) || empty($review['scope']) || empty($review['reference_ids']) || array_diff($review['reference_ids'], array_keys(self::SOURCES))) {
            return null;
        }
        foreach (['reviewed_at', 'valid_until'] as $field) {
            $value = $review[$field] ?? '';
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                return null;
            }
            $date = date_parse($value);
            if ($date['warning_count'] || $date['error_count']) {
                return null;
            }
        }
        if ($review['reviewed_at'] > now('UTC')->toDateString() || $review['valid_until'] < now('UTC')->toDateString() || $review['valid_until'] < $review['reviewed_at']) {
            return null;
        }

        return $review;
    }

    private function source(string $url): array
    {
        return Cache::remember('operations:compliance:source:'.hash('sha256', $url), now()->addHours(6), function () use ($url) {
            $result = ['available' => false, 'checked_at' => now('UTC')->toIso8601String(), 'status' => null, 'last_modified' => null];
            try {
                $response = Http::connectTimeout(3)->timeout(8)->withOptions([
                    'allow_redirects' => false,
                    'progress' => function ($total, $downloaded): void {
                        if ($downloaded > 1048576) {
                            throw new \RuntimeException('Reference exceeds the response limit.');
                        }
                    },
                ])->withHeaders(['User-Agent' => '9YT-Trybe-ComplianceMonitor/1.0'])->get($url);
                $result['status'] = $response->status();
                $body = $response->body();
                if (! $response->successful() || trim($body) === '' || strlen($body) > 1048576) {
                    return $result;
                }
                $text = html_entity_decode(strip_tags(preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', '', $body)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $text = trim(preg_replace('/\s+/u', ' ', $text));
                if (mb_strlen($text) < 50) {
                    return $result;
                }
                $result['hash'] = hash('sha256', $text);
                $modified = $response->header('Last-Modified');
                if ($modified && preg_match('/^[A-Za-z]{3}, \d{2} [A-Za-z]{3} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $modified)) {
                    $parsed = date_parse($modified);
                    if (! $parsed['warning_count'] && ! $parsed['error_count']) {
                        $date = Carbon::parse($modified, 'UTC');
                        if ($date->lessThanOrEqualTo(now('UTC'))) {
                            $result['last_modified'] = $date->toIso8601String();
                        }
                    }
                }
                $result['available'] = true;
            } catch (\Throwable) {
                // No source body or exception detail enters the report.
            }

            return $result;
        });
    }
}
