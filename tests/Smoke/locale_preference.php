<?php
require dirname(__DIR__,2).'/vendor/autoload.php';
$app=require dirname(__DIR__,2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['session.driver'=>'array','localization.released_ui_locales'=>['en','fr','ar']]);
$session=app('session')->driver();$session->start();
$middleware=new App\Http\Middleware\SetUiLocale;
foreach ([['fr','ar','ar'],['ar','en','en'],['fr',null,'fr'],['ar','invalid','ar'],['invalid','invalid','en']]as[$old,$cookie,$expected]) {
 $session->put('ui_locale',$old);$request=Illuminate\Http\Request::create('/','GET',[],['trybe_locale'=>$cookie]);$request->setLaravelSession($session);
 $middleware->handle($request,fn()=>response('ok'));
 if(app()->getLocale()!==$expected)throw new RuntimeException('Stale language preference was restored.');
}
echo "PASS language preference: explicit cookie beats stale sessions; English restoration and invalid values handled.\n";
