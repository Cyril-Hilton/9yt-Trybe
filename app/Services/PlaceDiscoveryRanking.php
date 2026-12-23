<?php
namespace App\Services;
final class PlaceDiscoveryRanking
{
 public function rank(array $places): array
 {
  $band=static function(array $p): int {$d=(float)($p['distance_km']??INF);return $d<=1?0:($d<=3?1:($d<=5?2:($d<=10?3:4)));};
  $score=static function(array $p): float {
   $photo=!empty($p['photo_url'])&&empty($p['photo_is_placeholder']);
   $n=max(0,(int)($p['user_ratings_total']??0));$rating=$p['rating']??null;
   // Review volume moderates a single five-star review; unknown ratings stay unknown.
   $quality=is_numeric($rating)?(((float)$rating*$n+3.5*20)/($n+20)-3.5):0;
   return ($photo?3:0)+2*$quality+min(1,log10(1+$n)/4);
  };
  usort($places,static function($a,$b)use($band,$score){return ($band($a)<=>$band($b)) ?: ($score($b)<=>$score($a)) ?: (($a['distance_km']??INF)<=>($b['distance_km']??INF)) ?: strcmp($a['id']??$a['name']??'',$b['id']??$b['name']??'');});
  return $places;
 }
}
