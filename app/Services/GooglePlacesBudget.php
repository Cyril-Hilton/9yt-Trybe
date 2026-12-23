<?php
namespace App\Services;
final class GooglePlacesBudget
{
 public function reserve(string $kind): bool { return $this->access($kind, true); }
 public function available(string $kind): bool { return $this->access($kind, false); }
 private function access(string $kind, bool $reserve): bool
 {
  // A private durable ledger survives application cache clears and deployments.
  $limit=match($kind){'nearby'=>4000,'rated_nearby'=>900,'photo'=>900,'legacy'=>300,default=>0};if(!$limit)return false;
  $path=storage_path('app/private/google-places-budget.json');if(!is_dir(dirname($path)))mkdir(dirname($path),0700,true);
  $f=fopen($path,'c+');if(!$f)return false;
  try{if(!flock($f,LOCK_EX))return false;$usage=json_decode(stream_get_contents($f),true)?:[];$month=gmdate('Y-m');$row=$usage[$month]??[];if(($row[$kind]??0)>=$limit)return false;if(!$reserve)return true;$row[$kind]=($row[$kind]??0)+1;ftruncate($f,0);rewind($f);$ok=fwrite($f,json_encode([$month=>$row]))!==false;fflush($f);chmod($path,0600);return $ok;}finally{flock($f,LOCK_UN);fclose($f);}
 }
}
