<?php
namespace App\Http\Controllers\Localization;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Services\Localization\LanguageSuggestion;
class LanguageController extends Controller
{
 public function update(Request $request)
 {
  $data=$request->validate(['locale'=>['required',Rule::in(config('localization.released_ui_locales',['en']))]]);
  $request->session()->put('ui_locale',$data['locale']);
  $request->session()->put('language_choice_made',true);
  return redirect()->back()->withCookie(cookie('trybe_locale',$data['locale'],525600,null,null,$request->isSecure(),true,false,'lax'))->withCookie(cookie('trybe_language_decided','1',525600,null,null,$request->isSecure(),true,false,'lax'));
 }
 public function dismiss(Request $request)
 {
  $request->session()->put('language_choice_made',true);
  return response()->json(['dismissed'=>true])->withCookie(cookie('trybe_language_decided','1',525600,null,null,$request->isSecure(),true,false,'lax'));
 }
 public function country(Request $request)
 {
  $country=app(\App\Services\Localization\CountryLookup::class)->country($request->ip());
  $response=response()->json(['country'=>$country])->header('Cache-Control','private, no-store');
  $origin=$request->header('Origin');
  if(in_array($origin,['http://127.0.0.1:8000','http://localhost:8000'],true))$response->header('Access-Control-Allow-Origin',$origin)->header('Vary','Origin');
  return $response;
 }
 public function suggestion(Request $request,LanguageSuggestion $service)
 {
  if($request->session()->get('language_choice_made')||$request->cookie('trybe_language_decided')==='1')return response()->json(['suggestion'=>null])->header('Cache-Control','private, no-store');
  // Use server GeoIP data only; never trust a client-provided country header.
  $country=$request->server('GEOIP_COUNTRY_CODE');
  if(app()->environment('local')&&preg_match('/^[A-Z]{2}$/',(string)$request->query('preview_country')))$country=$request->query('preview_country');
  if(!is_string($country)||!preg_match('/^[A-Z]{2}$/',$country))$country=app(\App\Services\Localization\CountryLookup::class)->country($request->ip());
  return response()->json(['suggestion'=>$service->suggest(is_string($country)?$country:null,app()->getLocale())])->header('Cache-Control','private, no-store');
 }
}
