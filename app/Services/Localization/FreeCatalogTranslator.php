<?php
namespace App\Services\Localization;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
class FreeCatalogTranslator
{
    public function translate(string $text, string $locale): ?string
    {
        if (!isset(config('localization.languages', [])[$locale]) || strlen($text) > 500) return null;
        // Only public static UI copy is permitted. Customer records never enter this builder.
        $protected = [];
        foreach (config('localization.protected_names', []) as $brand) {
            if (str_contains($text, $brand)) return null; // Keep branded strings in reviewed catalogs.
        }
        if (preg_match('/(?<![\w]):[A-Za-z_]|https?:\/\/|\S+@\S+/', $text)) return null;
        $cacheKey = 'translation:mymemory:daily:'.now('UTC')->format('Y-m-d');
        $lock = Cache::lock($cacheKey.':lock', 30);
        if (!$lock->get()) return null;
        try {
            $count = (int) Cache::get($cacheKey, 0);
            $characters = mb_strlen($text);
            if ($count + $characters > 4500) return null;
            Cache::put($cacheKey, $count + $characters, now()->addDays(2));
            $target = $locale === 'zh-Hans' ? 'zh-CN' : $locale;
            $response = Http::connectTimeout(5)->timeout(15)->get('https://api.mymemory.translated.net/get', ['q'=>$text,'langpair'=>'en|'.$target]);
            if (!$response->successful() || (int)$response->json('responseStatus') !== 200 || $response->json('quotaFinished')) return null;
            $translated = $response->json('responseData.translatedText');
            return is_string($translated) && trim($translated) !== '' ? html_entity_decode($translated, ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
        } catch (\Illuminate\Http\Client\ConnectionException $e) { return null; }
        finally { $lock->release(); }
    }
}
