<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class AIClient
{
    public function isAvailable(): bool
    {
        return $this->resolveProvider() !== null;
    }

    public function generateText(string $system, string $user, array $options = []): ?string
    {
        $providers = $this->resolveProviders();
        if (empty($providers)) {
            return null;
        }

        $temperature = isset($options['temperature']) ? (float) $options['temperature'] : 0.4;
        $maxTokens = isset($options['max_tokens']) ? (int) $options['max_tokens'] : 400;

        foreach ($providers as $provider) {
            try {
                if ($provider === 'openai') {
                    $result = $this->callOpenAI($system, $user, $temperature, $maxTokens, $options);
                } elseif (in_array($provider, ['gemini', 'gemini_secondary'], true)) {
                    $options['gemini_key_slot'] = $provider;
                    $result = $this->callGemini($system, $user, $temperature, $maxTokens, $options);
                    // Service failures may use a stable Gemini model before the secondary provider.
                    // A rate-limit backoff is respected across Gemini models.
                    if ($result === null && empty($options['skip_gemini_model_fallback']) && !Cache::has('ai_backoff_gemini')) {
                        $fallbackModel = (string) config('services.gemini.fallback_model', '');
                        $primaryModel = $options['model'] ?? config('services.gemini.model');
                        if ($fallbackModel !== '' && $fallbackModel !== $primaryModel) {
                            $result = $this->callGemini($system, $user, $temperature, $maxTokens,
                                array_merge($options, ['model' => $fallbackModel, 'combine_instructions' => true]));
                        }
                    }

                } else {
                    $result = null;
                }

                if ($result !== null && $result !== '') {
                    return $result;
                }
            } catch (\Throwable $e) {
                \Log::warning('AI request failed.', [
                    'provider' => $provider,
                    'error_type' => class_basename($e),
                ]);
            }
        }

        return null;
    }

    public function generateJson(string $system, string $user, array $options = []): ?array
    {
        $options['json_output'] = true;
        $text = $this->generateText($system, $user, $options);
        if (!$text) {
            return null;
        }

        return $this->extractJson($text);
    }

    private function resolveProvider(): ?string
    {
        $preferred = strtolower((string) config('services.ai.provider', 'auto'));
        $hasOpenAi = !empty(config('services.openai.api_key'));
        $hasGemini = !empty(config('services.gemini.api_key'));

        if ($preferred === 'auto') {
            if ($hasOpenAi) {
                return 'openai';
            }
            if ($hasGemini) {
                return 'gemini';
            }
            return null;
        }

        if ($preferred === 'openai') {
            if ($hasOpenAi) {
                return 'openai';
            }
            return $hasGemini ? 'gemini' : null;
        }

        if ($preferred === 'gemini') {
            if ($hasGemini) {
                return 'gemini';
            }
            return $hasOpenAi ? 'openai' : null;
        }

        return null;
    }

    private function resolveProviders(): array
    {
        return array_values(array_filter(['gemini', 'gemini_secondary', 'openai'], fn ($provider) => (bool) config(match ($provider) {
            'gemini' => 'services.gemini.api_key',
            'gemini_secondary' => 'services.gemini.secondary_api_key',
            default => 'services.openai.api_key',
        })));
    }

    private function resolveFallbackProvider(string $primary): ?string
    {
        $hasOpenAi = !empty(config('services.openai.api_key'));
        $hasGemini = !empty(config('services.gemini.api_key'));

        if ($primary === 'openai') {
            return $hasGemini ? 'gemini' : null;
        }

        if ($primary === 'gemini') {
            return $hasOpenAi ? 'openai' : null;
        }

        return null;
    }

    private function callOpenAI(string $system, string $user, float $temperature, int $maxTokens, array $options): ?string
    {
        $apiKey = (string) config('services.openai.api_key');
        if ($apiKey === '') {
            return null;
        }

        $baseUrl = rtrim((string) config('services.openai.api_base_url', 'https://api.openai.com'), '/');
        $endpoint = $baseUrl . '/v1/chat/completions';
        $model = $options['model'] ?? config('services.openai.model', config('services.ai.model', 'gpt-4o-mini'));

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'temperature' => $temperature,
            'max_tokens' => $maxTokens,
        ];

        // Check if we are in a backoff period
        if (Cache::has('ai_backoff_openai')) {
            return null;
        }

        $response = Http::connectTimeout(min(5, (int) ($options['timeout_seconds'] ?? 30)))
            ->timeout(max(5, min(60, (int) ($options['timeout_seconds'] ?? config('services.ai.timeout', 30)))))
            ->retry((int) ($options['retry_times'] ?? 1), 100, throw: false)
            ->when(app()->environment('local') && config('services.ai.insecure', false), fn($h) => $h->withoutVerifying())
            ->withToken($apiKey)
            ->acceptJson()
            ->post($endpoint, $payload);

        if (!$response->successful()) {
            if ($response->status() === 429) {
                Cache::put('ai_backoff_openai', true, now()->addMinutes(2));
                \Log::warning('Rate limited by OpenAI. Backing off for 2 minutes.');
            } else {
                \Log::warning('OpenAI response failed.', [
                    'status' => $response->status(),
                    'provider' => 'openai',
                ]);
            }
            return null;
        }

        $content = $response->json('choices.0.message.content');

        return is_string($content) ? trim($content) : null;
    }

    private function callGemini(string $system, string $user, float $temperature, int $maxTokens, array $options): ?string
    {
        $apiKey = (string) config(($options['gemini_key_slot'] ?? 'gemini') === 'gemini_secondary' ? 'services.gemini.secondary_api_key' : 'services.gemini.api_key');
        $backoffKey = 'ai_backoff_gemini_' . substr(hash('sha256', $apiKey), 0, 16);
        if ($apiKey === '') {
            return null;
        }

        $baseUrl = rtrim((string) config('services.gemini.api_base_url', 'https://generativelanguage.googleapis.com'), '/');
        $model = $options['gemini_model'] ?? $options['model'] ?? config('services.gemini.model', config('services.ai.model', 'gemini-flash-latest'));
        $endpoint = $baseUrl . '/v1beta/models/' . $model . ':generateContent';

        $payload = [
            'systemInstruction' => [
                'parts' => [
                    ['text' => $system],
                ],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        ['text' => $user],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature' => $temperature,
                'maxOutputTokens' => $maxTokens,
            ],
        ];

        // Catalog builds use a single self-contained instruction to support lightweight models.
        if (!empty($options['combine_instructions'])) {
            $payload['contents'][0]['parts'][0]['text'] = $system . "\n\n" . $user;
            unset($payload['systemInstruction']);
        }

        if (!empty($options['json_output'])) {
            $payload['generationConfig']['responseMimeType'] = 'application/json';
            $payload['generationConfig']['maxOutputTokens'] = max(2048, $maxTokens);
        }

        // Check if we are in a backoff period
        if (Cache::has($backoffKey)) {
            return null;
        }

        $response = Http::connectTimeout(min(5, (int) ($options['timeout_seconds'] ?? 30)))
            ->timeout(max(5, min(60, (int) ($options['timeout_seconds'] ?? config('services.ai.timeout', 30)))))
            ->retry((int) ($options['retry_times'] ?? 1), 100, throw: false)
            ->when(app()->environment('local') && config('services.ai.insecure', false), fn($h) => $h->withoutVerifying())
            ->acceptJson()
            ->withHeaders(['x-goog-api-key' => $apiKey])
            ->post($endpoint, $payload);

        if (!$response->successful()) {
            if ($response->status() === 429) {
                Cache::put($backoffKey, true, now()->addMinutes(2));
                \Log::warning('Rate limited by Gemini. Backing off for 2 minutes.');
            } else {
                \Log::warning('Gemini response failed.', [
                    'status' => $response->status(),
                    'provider' => 'gemini',
                    'model' => $model,
                    'endpoint_mask' => Str::before($endpoint, '?'),
                ]);
            }
            return null;
        }

        if ($response->json('candidates.0.finishReason') === 'MAX_TOKENS') {
            \Log::warning('Gemini draft exceeded its output budget.', ['model' => $model]);
            return null;
        }

        $content = $response->json('candidates.0.content.parts.0.text');
        if (!is_string($content)) {
            $content = $response->json('candidates.0.content.parts');
            if (is_array($content)) {
                $content = collect($content)
                    ->pluck('text')
                    ->filter()
                    ->implode("\n");
            }
        }

        if (is_string($content) && trim($content) !== '') {
            return trim($content);
        }

        $finishReason = $response->json('candidates.0.finishReason');
        \Log::debug('Gemini returned success but no text content found.', [
            'finish_reason' => $finishReason
        ]);

        return null;
    }

    private function extractJson(string $text): ?array
    {
        $clean = trim($text);
        
        // 1. Try direct decode (cleanest case)
        $decoded = json_decode($clean, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        // 2. Greedy search for the outermost { ... }
        $start = strpos($clean, '{');
        $end = strrpos($clean, '}');

        if ($start !== false && $end !== false && $end > $start) {
            $snippet = substr($clean, $start, $end - $start + 1);
            
            // Clean up common LLM JSON junk
            // Remove trailing commas before closing braces/brackets
            $snippet = preg_replace('/,\s*([\}\]])/', '$1', $snippet);
            // Remove potential control characters that break json_decode
            $snippet = preg_replace('/[\x00-\x1F\x7F]/u', '', $snippet);

            $decoded = json_decode($snippet, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }
            
            // Log if we found a snippet but it still failed (helpful for debugging)
            \Log::debug('AI JSON snippet decode failed.', [
                'error' => json_last_error_msg(),
                'snippet_start' => substr($snippet, 0, 50),
            ]);
        }

        // 3. Fallback for arrays [ ... ]
        if (Str::startsWith($clean, '[') || strpos($clean, '[') !== false) {
            $startArr = strpos($clean, '[');
            $endArr = strrpos($clean, ']');
            if ($startArr !== false && $endArr !== false && $endArr > $startArr) {
                $snippet = substr($clean, $startArr, $endArr - $startArr + 1);
                $decoded = json_decode($snippet, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    return $decoded;
                }
            }
        }
        
        \Log::debug('AI JSON extraction failed completely.', ['raw_len' => strlen($clean)]);
        return null;
    }
}
