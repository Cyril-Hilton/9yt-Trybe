<?php

use App\Services\Operations\HostingCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Cache,DB,Http,Mail};
use Carbon\CarbonImmutable;

require dirname(__DIR__,2).'/vendor/autoload.php';
$app=require dirname(__DIR__,2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','cache.default'=>'array','mail.default'=>'array',
    'operations.hosting_case'=>['enabled'=>true,'ticket_address'=>'support.ticket@aveshost.com','registered_mailbox'=>'account@example.test',
        'message_id'=>'<case-root@example.test>','subject'=>'[Ticket ID: 885566] DNS issue','opened_at'=>'2026-12-05T09:00:00Z','followup_hours'=>24,
        'receiving_gateway'=>'mx.example.test','sender_verified'=>false]]);
DB::purge('sqlite');DB::setDefaultConnection('sqlite');
(require database_path('migrations/2026_12_06_130000_create_operations_agent_tables.php'))->up();
Http::preventStrayRequests();
Http::fake(['https://dns.google/*'=>Http::response(['Answer'=>[['type'=>1,'data'=>'104.243.37.71']]]),
    'https://cloudflare-dns.com/*'=>Http::response(['Answer'=>[['type'=>1,'data'=>'104.243.37.71']]]),'https://9yttrybe.com/'=>Http::response('<title>Own the Night</title>')]);
Mail::fake();$case=app(HostingCase::class);$checks=0;
$assert=function($ok,$message)use(&$checks){if(!$ok)throw new RuntimeException($message);$checks++;};
$clock=function($t){Carbon::setTestNow($t);CarbonImmutable::setTestNow($t);};
$clock('2026-12-06 10:00:00 UTC');
$case->receive('support.ticket@aveshost.com','[Ticket ID: 885566] DNS issue','<case-root@example.test>','',fn()=>'Ticket opened');
$case->check();$assert($case->summary()['reply']==='acknowledged' && $case->summary()['follow_up']==='none','Receipt/weekend budget failed.');
$clock('2026-12-07 10:30:00 UTC');
$case->observe('parked','2026-12-07T10:28:00Z');$case->check();$case->check();
$s=$case->summary();$assert($s['case']==='open' && $s['origin']==='live' && $s['carrier']==='parked' && $s['follow_up']==='ready','Public DNS falsely closed the carrier case or same half-hour duplicated.');
$item=$case->claim();$assert($item['to']==='support.ticket@aveshost.com' && $item['in_reply_to']==='<case-root@example.test>' && ! $case->claim(),'Follow-up did not claim once with the enrolled envelope.');
$case->accepted($item['key']);$assert($case->summary()['follow_up']==='accepted','Missing send receipt.');
$headers="References: <case-root@example.test>\r\nAuthentication-Results: mx.example.test; dkim=pass header.d=aveshost.com";
$case->receive('fake@example.test','[Ticket ID: 885566] DNS issue','<spoof@example.test>',$headers,fn()=>'Support technician');
$case->receive('support.ticket@aveshost.com','[Ticket ID: 885566] DNS issue','<untrusted@example.test>','References: <case-root@example.test>',fn()=>'Support technician');
$case->receive('support.ticket@aveshost.com','[Ticket ID: 885566] DNS issue','<untrusted@example.test>','References: <case-root@example.test>',fn()=>throw new RuntimeException('Body read without authentication'));
$assert($case->summary()['reply']==='acknowledged' && $case->summary()['unverified_replies']===1,'Missing authentication must produce just one tentative receipt and no staff assertion.');
$case->receive('support.ticket@aveshost.com','[Ticket ID: 885566] DNS issue','<untrusted@example.test>',$headers,fn()=>'We are continuing to investigate.');
$assert($case->summary()['reply']==='unclassified reply' && $case->summary()['unverified_replies']===0,'Later proof did not supersede the tentative receipt.');
$case->receive('support.ticket@aveshost.com','[Ticket ID: 885566] DNS issue','<reply@example.test>',$headers,fn()=>'Checking the carrier records. Technical support team.');
$assert($case->summary()['reply']==='staff-signed reply','Trusted, threaded staff reply not recorded.');
$case->receive('support.ticket@aveshost.com','[Ticket ID: 885566] DNS issue','<human@example.test>',$headers,fn()=>'Please grant permission to view further settings.');
$assert(DB::table('operations_incidents')->where('category','owner-decision')->count()===1,'Owner permission was not escalated.');
$clock('2026-12-08 10:00:00 UTC');$case->observe('live','2026-12-08T10:00:00Z');$case->check();
$assert($case->summary()['case']==='open' && !$case->claim(),'One carrier success closed the case or another email was sent while a decision is pending.');
$clock('2026-12-08 10:12:00 UTC');$case->observe('live','2026-12-08T10:12:00Z');
$clock('2026-12-08 10:30:00 UTC');$case->check();$assert($case->summary()['case']==='confirmed recovered','Independent live carrier confirmations did not close case.');
$clock('2026-12-08 10:33:00 UTC');$case->observe('parked','2026-12-08T10:33:00Z');
$assert($case->summary()['case']==='open','A later real carrier regression did not reopen the case.');
Mail::assertNothingSent();echo "PASS {$checks} private ticket-monitor checks. No network traffic or email.\n";
