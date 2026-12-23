<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use App\Services\AI\AIClient;
class TranslateUiCatalog extends Command
{
 protected $signature='language:translate-catalog {locale} {--source=} {--limit=40}';
 protected $description='Build a resumable static UI translation catalog; never translates customer records.';
 public function handle(AIClient $client):int
 {
  $locale=$this->argument('locale');$language=config('localization.languages.'.$locale);
  if(!$language||$locale==='en'){ $this->error('Choose a catalog locale.');return self::FAILURE; }
  $source=$this->option('source');if(!$source||!is_file($source)){ $this->error('Static UI inventory required.');return self::FAILURE; }
  $inventory=json_decode(file_get_contents($source),true,512,JSON_THROW_ON_ERROR);$path=lang_path($locale.'.json');$existing=is_file($path)?json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR):[];
  $keys=array_values(array_filter(array_keys($inventory),fn($key)=>!array_key_exists($key,$existing)));$keys=array_slice($keys,0,min(120,max(1,(int)$this->option('limit'))));
  if(!$keys){$this->info('Catalog has no missing inventory entries.');return self::SUCCESS;}
  $input=array_combine($keys,$keys);
  $result=app(\App\Services\Localization\AzureCatalogTranslator::class)->translate($input,$locale);
  if (!$result) $result=$client->generateJson('Translate static application interface strings. Return a JSON object with EXACT original English keys and translated string values. Preserve brands, people/company names,URLs,email addresses, placeholder tokens and numeric amounts. Do not add explanations.', 'Target language: '.$language['name']."\nInput:\n".json_encode($input,JSON_UNESCAPED_UNICODE),['model'=>config('services.translation.catalog_model','gemini-3.1-flash-lite'),'combine_instructions'=>true,'max_tokens'=>16384,'temperature'=>0.1]);
  if(!is_array($result)){ $this->warn('Translation provider unavailable. Existing catalog preserved.');return self::FAILURE; }
  foreach($input as $key=>$value){if(!isset($result[$key])||!is_string($result[$key])||trim($result[$key])===''){ $this->error('Incomplete translation batch; nothing saved.');return self::FAILURE;} }
  foreach($input as $key=>$value)$existing[$key]=$result[$key];@mkdir(dirname($path),0755,true);file_put_contents($path,json_encode($existing,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");$this->info(count($keys).' static labels translated; UI release remains gated by full coverage tests.');return self::SUCCESS;
 }
}
