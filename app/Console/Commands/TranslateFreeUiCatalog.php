<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use App\Services\Localization\FreeCatalogTranslator;
class TranslateFreeUiCatalog extends Command
{
    protected $signature = 'language:translate-free {locale} {--source=} {--limit=30}';
    protected $description = 'Build saved static UI translations within the anonymous free daily quota.';
    public function handle(FreeCatalogTranslator $translator): int
    {
        $locale=$this->argument('locale');$source=$this->option('source');
        if($locale==='en'||!isset(config('localization.languages',[])[$locale])||!$source||!is_file($source))return self::FAILURE;
        $inventory=json_decode(file_get_contents($source),true,512,JSON_THROW_ON_ERROR);
        $path=lang_path($locale.'.json');$catalog=is_file($path)?json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR):[];
        $keys=array_slice(array_values(array_diff(array_keys($inventory),array_keys($catalog))),0,min(100,max(1,(int)$this->option('limit'))));$saved=0;
        foreach($keys as $key){$translated=$translator->translate($key,$locale);if($translated===null){$this->warn('Provider limit or unavailable translation; saved progress retained.');break;}$catalog[$key]=$translated;
            $temporary=$path.'.tmp';file_put_contents($temporary,json_encode($catalog,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");rename($temporary,$path);$saved++;
        }
        $this->info($saved.' translations saved. Locale activation requires coverage and visual checks.');return $saved||!$keys?self::SUCCESS:self::FAILURE;
    }
}
