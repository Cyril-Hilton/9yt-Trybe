<?php
namespace App\Services;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
final class GeoapifyPlaces
{
 public function resolve(string $query): array
 {
  $parts=array_map('trim',explode(',',$query));if(count($parts)>2)$query=$parts[0].', '.end($parts);
  $key='geoapify:geocode:v2:'.hash('sha256',mb_strtolower($query));return Cache::remember($key,now()->addDays(7),function()use($query){
   $apiKey=config('services.geoapify.key');if(!$apiKey)throw new \RuntimeException('Unavailable');
   $allowed=Cache::lock('places:geoapify:budget-lock',10)->block(2,function(){ $day='places:geoapify:budget:'.gmdate('Y-m-d');$used=(int)Cache::get($day,0);if($used>=1800)return false;Cache::put($day,$used+1,now()->addDays(2));return true; });if(!$allowed)throw new \RuntimeException('Unavailable');
   $v=Http::connectTimeout(3)->timeout(7)->get('https://api.geoapify.com/v1/geocode/search',['text'=>$query,'type'=>'locality','limit'=>5,'apiKey'=>$apiKey])->throw()->json('features',[]);$wanted=mb_strtolower(trim(explode(',',$query)[0]));$matching=array_values(array_filter($v,fn($f)=>mb_strtolower($f['properties']['name']??'')===$wanted));$v=$matching[0]['properties']??null;if(!isset($v['lat'],$v['lon']))throw new \RuntimeException('Not found');return ['label'=>$v['name']??$query,'address'=>$v['formatted']??'','latitude'=>$v['lat'],'longitude'=>$v['lon']];
  });
 }
 public function nearby(array $p): array
 {
  $lat=(float)$p['lat'];$lon=(float)$p['lng'];$radius=(int)($p['radius']??15000);$category=$p['category'];
  $categories=['bar'=>['catering.bar','catering.pub'],'lounge'=>['catering.bar'],'club'=>['adult.nightclub'],'restaurant'=>['catering.restaurant','catering.fast_food'],'hotel'=>['accommodation.hotel'],'lodging'=>['accommodation.guest_house','accommodation.apartment'],'arcade'=>['entertainment','tourism'],'all'=>['catering.bar','catering.pub','catering.restaurant','catering.fast_food','adult.nightclub','accommodation.hotel','entertainment']];
  $key='places:geoapify:v1:'.hash('sha256',json_encode([round($lat,4),round($lon,4),$radius,$category]));$raw=Cache::get($key);$stale=false;
  if($raw===null){
   try{
    $apiKey=config('services.geoapify.key');if(!$apiKey)throw new \RuntimeException('Provider unavailable');
    $allowed=Cache::lock('places:geoapify:budget-lock',10)->block(2,function(){ $day='places:geoapify:budget:'.gmdate('Y-m-d');$used=(int)Cache::get($day,0);if($used>=1800)return false;Cache::put($day,$used+1,now()->addDays(2));return true; });
    if(!$allowed)throw new \RuntimeException('Daily budget reached');
    $raw=Cache::lock('places:geoapify:request-lock',12)->block(2,function()use($apiKey,$categories,$category,$lat,$lon,$radius){$last=(float)Cache::get('places:geoapify:last-request',0);$wait=0.21-(microtime(true)-$last);if($wait>0)usleep((int)($wait*1000000));Cache::put('places:geoapify:last-request',microtime(true),60);return Http::withHeaders(['x-api-key'=>$apiKey])->acceptJson()->connectTimeout(3)->timeout(8)->post('https://api.geoapify.com/v2/places',['categories'=>$categories[$category],'filter'=>['type'=>'circle','lat'=>$lat,'lon'=>$lon,'radius'=>$radius],'bias'=>['type'=>'proximity','lat'=>$lat,'lon'=>$lon],'limit'=>20])->throw()->json('features');});
    if(!is_array($raw))throw new \RuntimeException('Invalid response');Cache::put($key,$raw,now()->addHours(6));Cache::put($key.':last-good',$raw,now()->addDays(7));
   }catch(\Throwable $e){$raw=Cache::get($key.':last-good',[]);$stale=true;}
  }
  $places=[];
  // The preview image is cached publicly for seven days. Keep its signed URL
  // stable during the same week so repeat visits can reuse the browser copy.
  $mapExpiry=CarbonImmutable::now('UTC')->startOfWeek()->addWeeks(2);
  foreach($raw as $feature){$v=$feature['properties']??[];$coords=$feature['geometry']['coordinates']??[];$vlat=$v['lat']??($coords[1]??null);$vlon=$v['lon']??($coords[0]??null);if($vlat===null||$vlon===null||empty($v['name']))continue;
   $a=sin(deg2rad($vlat-$lat)/2)**2+cos(deg2rad($lat))*cos(deg2rad($vlat))*sin(deg2rad($vlon-$lon)/2)**2;$distance=6371*2*asin(min(1,sqrt($a)));if($distance*1000>$radius)continue;
   $tags=$v['categories']??[];$kind=$category;if($category==='all'){$kind=in_array('adult.nightclub',$tags,true)?'club':(in_array('catering.bar',$tags,true)||in_array('catering.pub',$tags,true)?'bar':(in_array('accommodation.hotel',$tags,true)?'hotel':(in_array('catering.restaurant',$tags,true)||in_array('catering.fast_food',$tags,true)?'restaurant':'experience')));}
   $places[]=['id'=>$v['place_id']??sha1(json_encode($coords)),'name'=>$v['name'],'address'=>$v['formatted']??'','latitude'=>$vlat,'longitude'=>$vlon,'distance_km'=>round($distance,2),'category'=>$kind,'rating'=>null,'user_ratings_total'=>0,'provider'=>'geoapify','photo_url'=>null,'photo_is_placeholder'=>true,
    'map_preview_url'=>URL::temporarySignedRoute('api.venue.map-preview',$mapExpiry,['lat'=>number_format((float)$vlat,5,'.',''),'lng'=>number_format((float)$vlon,5,'.','')]),
    'maps_url'=>'https://www.google.com/maps/search/?api=1&query='.rawurlencode((string)$vlat.','.(string)$vlon)];
  }
  usort($places,fn($a,$b)=>$a['distance_km']<=>$b['distance_km']);return ['places'=>$places,'total_results'=>count($places),'provider'=>'geoapify','stale'=>$stale,'status'=>$stale&&!$places?'UNAVAILABLE':'OK','error'=>$stale&&!$places?'Nearby discovery is temporarily unavailable. Please try again shortly.':null];
 }
}
