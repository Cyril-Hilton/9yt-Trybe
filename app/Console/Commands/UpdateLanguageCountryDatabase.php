<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
class UpdateLanguageCountryDatabase extends Command
{
 protected $signature='language:update-country-db';
 protected $description='Refresh the free attributed country database without sending visitor addresses externally.';
 public function handle():int
 {
  $directory=storage_path('app/geoip');if(!is_dir($directory))mkdir($directory,0700,true);$temporary=$directory.'/update-'.bin2hex(random_bytes(6));mkdir($temporary,0700);
  $handles=[];$stream=null;
  try{
   $response=Http::connectTimeout(5)->timeout(90)->sink($temporary.'/country.csv.gz')->get('https://download.db-ip.com/free/dbip-country-lite-'.now('UTC')->format('Y-m').'.csv.gz');
   if(!$response->successful())throw new \RuntimeException('Download unavailable');
   $stream=gzopen($temporary.'/country.csv.gz','rb');if(!$stream)throw new \RuntimeException('Invalid archive');
   $handles=[4=>fopen($temporary.'/country-v4.bin','wb'),6=>fopen($temporary.'/country-v6.bin','wb')];$previous=[];$counts=[4=>0,6=>0];
   while(($line=gzgets($stream))!==false){$row=str_getcsv(trim($line),',','"','');if(count($row)!==3||!preg_match('/^[A-Z]{2}$/',$row[2]))throw new \RuntimeException('Invalid country row');$start=inet_pton($row[0]);$end=inet_pton($row[1]);if($start===false||$end===false||strlen($start)!==strlen($end)||strcmp($start,$end)>0)throw new \RuntimeException('Invalid address range');$version=strlen($start)===4?4:6;if(isset($previous[$version])&&strcmp($start,$previous[$version])<=0)throw new \RuntimeException('Unsorted country ranges');$previous[$version]=$end;fwrite($handles[$version],$start.$end.$row[2]);$counts[$version]++;}
   if(min($counts)<100000)throw new \RuntimeException('Incomplete country database');
   gzclose($stream);$stream=null;foreach($handles as $handle)fclose($handle);$handles=[];
   foreach([4,6] as $version)rename($temporary.'/country-v'.$version.'.bin',$directory.'/country-v'.$version.'.bin');
   file_put_contents($directory.'/LICENSE.txt','IP Geolocation by DB-IP https://db-ip.com — Creative Commons Attribution 4.0 https://creativecommons.org/licenses/by/4.0/'.PHP_EOL);
   $this->info('Country database refreshed; visitor IP addresses stay on the server.');return self::SUCCESS;
  }catch(\Throwable $e){$this->warn('Country database refresh unavailable; existing data retained.');return self::FAILURE;}
  finally{if(is_resource($stream))gzclose($stream);foreach($handles as $handle)if(is_resource($handle))fclose($handle);foreach(glob($temporary.'/*') as $file)unlink($file);rmdir($temporary);}
 }
}
