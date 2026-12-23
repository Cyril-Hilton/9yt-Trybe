<?php
namespace App\Services\Localization;
class LanguageSuggestion
{
 public function suggest(?string $country, string $current='en', array $dismissed=[]): ?array
 {
  $country=strtoupper(trim((string)$country));
  if(!preg_match('/^[A-Z]{2}$/',$country)||$country==='GH')return null;
  $locale=config('localization.country_languages.'.$country);
  if(!$locale||$locale===$current||in_array($locale,$dismissed,true)||!in_array($locale,config('localization.released_ui_locales',['en']),true))return null;
  $language=config('localization.languages.'.$locale);if(!$language)return null;
  return ['locale'=>$locale,'native'=>$language['native'],'direction'=>$language['direction'],'country'=>$country,'prompt'=>__('Would you like to use this language?', [], $locale),'accept'=>__('Change language', [], $locale),'decline'=>__('Keep English', [], $locale)];
 }
}
