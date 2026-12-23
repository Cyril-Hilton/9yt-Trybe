<?php
namespace App\Services;
use App\Models\OutreachProspect;
final class OutreachLanguage
{
 public function forEntity(array $entity): array
 {
  // Country suggests a language; it is never presented as a verified personal preference.
  $countries=['Q142'=>'fr','Q183'=>'de','Q148'=>'zh-Hans','Q29'=>'es','Q96'=>'es','Q414'=>'es','Q739'=>'es','Q298'=>'es','Q419'=>'es','Q155'=>'pt','Q45'=>'pt','Q38'=>'it','Q17'=>'ja','Q884'=>'ko','Q43'=>'tr','Q159'=>'ru','Q252'=>'id','Q881'=>'vi','Q794'=>'fa','Q902'=>'bn','Q843'=>'ur','Q851'=>'ar','Q878'=>'ar','Q79'=>'ar','Q1028'=>'ar','Q1041'=>'fr','Q1008'=>'fr'];
  $choices=[];foreach($entity['claims']['P17']??[] as $claim){if(($claim['rank']??'')==='deprecated')continue;$id=$claim['mainsnak']['datavalue']['value']['id']??null;if($id)$choices[]=$countries[$id]??'en';}
  $choices=array_unique($choices);return count($choices)===1?['locale'=>array_values($choices)[0],'language_source'=>'business_country']:['locale'=>'en','language_source'=>'unknown'];
 }
 public function message(OutreachProspect $p,string $unsubscribe): array
 {
  $all=json_decode(file_get_contents(resource_path('outreach/messages.json')),true,512,JSON_THROW_ON_ERROR);$locale=isset($all[$p->locale??'en'])?($p->locale??'en'):'en';$copy=$all[$locale];
  $fill=fn(string $s)=>str_replace('{organisation}',$p->organisation,$s);
  // A shared, non-personal campaign tag distinguishes agent outreach from unknown traffic.
  $campaignUrl='https://9yttrybe.com/?utm_source=trybe_agent&utm_medium=email&utm_campaign=organizer_outreach';
  $cta=str_replace('https://9yttrybe.com',$campaignUrl,$copy['cta']);
  return ['locale'=>$locale,'subject'=>$fill($copy['subject']),'body'=>$fill($copy['intro'])."\n\n".$copy['offer']."\n\n".$cta."\n\n9YT !TRYBE\n".$campaignUrl."\n\n".$copy['stop']."\n".$unsubscribe];
 }
}
