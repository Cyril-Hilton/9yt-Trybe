<?php
namespace App\Services\Localization;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
class AzureCatalogTranslator
{
 public function translate(array $strings,string $locale):?array
 {
  if(!isset(config('localization.languages',[])[$locale]))return null;
  $key=config('services.translation.azure.key');if(!$key)return null;
  // Translate only static labels; preserve brand names and Laravel placeholders.
  $protected=[];$payloadStrings=[];foreach($strings as $original=>$text){
   foreach(config('localization.protected_names',[]) as $name){if(str_contains($text,$name)){$token='TRYBEPROTECTED'.count($protected).'TOKEN';$protected[$token]=$name;$text=str_replace($name,$token,$text);}}
   $text=preg_replace_callback('/(?<![\w]):[A-Za-z_][A-Za-z0-9_]*/',function($m)use(&$protected){$token='TRYBEPROTECTED'.count($protected).'TOKEN';$protected[$token]=$m[0];return $token;},$text);$payloadStrings[$original]=$text;
  }
  $characters=array_sum(array_map(fn($s)=>mb_strlen($s),$strings));$cacheKey='translation:azure:characters:'.now()->format('Y-m');$lock=Cache::lock($cacheKey.':lock',60);
  if(!$lock->get())return null;
  try{
   $used=(int)Cache::get($cacheKey,0);$budget=min(2000000,(int)config('services.translation.azure.monthly_budget',1800000));if($used+$characters>$budget)return null;
   Cache::put($cacheKey,$used+$characters,now()->addMonths(2));
   $response=Http::connectTimeout(5)->timeout(25)->withHeaders(['Ocp-Apim-Subscription-Key'=>$key,'Ocp-Apim-Subscription-Region'=>config('services.translation.azure.region'),'Content-Type'=>'application/json'])->post('https://api.cognitive.microsofttranslator.com/translate?api-version=3.0&from=en&to='.rawurlencode(strtolower($locale)),array_map(fn($text)=>['Text'=>$text],array_values($payloadStrings)));
   if(!$response->successful())return null;$rows=$response->json();if(!is_array($rows)||count($rows)!==count($strings))return null;$result=[];foreach(array_keys($strings) as $i=>$original){$translated=$rows[$i]['translations'][0]['text']??null;if(!is_string($translated)||trim($translated)==='')return null;foreach($protected as $token=>$value){if(str_contains($payloadStrings[$original],$token)&&!str_contains($translated,$token))return null;}$result[$original]=strtr($translated,$protected);}return $result;
  }catch(\Illuminate\Http\Client\ConnectionException $e){return null;}finally{$lock->release();}
 }
}
