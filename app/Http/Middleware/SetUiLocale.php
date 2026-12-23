<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
class SetUiLocale
{
 public function handle(Request $request,Closure $next)
 {
  $released=config('localization.released_ui_locales',['en']);
  // A background request can save an older session after a language choice.
  // The encrypted preference cookie reflects the user's latest explicit choice.
  $cookie=$request->cookie('trybe_locale');
  $locale=in_array($cookie,$released,true)?$cookie:$request->session()->get('ui_locale','en');
  if(!in_array($locale,$released,true))$locale='en';
  app()->setLocale($locale);
  return $next($request);
 }
}
