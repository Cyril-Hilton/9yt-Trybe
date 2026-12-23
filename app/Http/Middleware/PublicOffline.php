<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
class PublicOffline {
 public function handle(Request $request,Closure $next){$response=$next($request);if(!$request->isMethod('GET')||$response->getStatusCode()!==200||!str_contains($response->headers->get('Content-Type',''),'text/html')||!$request->is('/','events','events/*','news','news/*','places','places/*','blog','blog/*','about','contact','gallery'))return $response;
 $html=$response->getContent();if(is_string($html)&&str_contains($html,'</body>'))$response->setContent(str_replace('</body>','<script src="/js/offline-shell.js?v=20261009" defer></script></body>',$html));
 $signedIn=false;foreach(array_keys(config('auth.guards',[])) as $guard){if(auth($guard)->check()){$signedIn=true;break;}}if(!$signedIn&&!$request->query())$response->headers->set('X-Trybe-Public-Offline','1');return $response;}
}
