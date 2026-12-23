<?php

namespace App\Services\Operations;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

final class HostingCase
{
    public const JOB = 'operations:aveshost-885566';
    private const SITE = '9yttrybe.com';
    private const LIVE_IP = '104.243.37.71';

    public function enabled(): bool
    {
        return (bool) config('operations.hosting_case.enabled') && Schema::hasTable('operations_runs');
    }

    private function rows()
    {
        return DB::table('operations_runs')->where('job', self::JOB);
    }

    private function record(string $period, string $status, array $details): bool
    {
        return (bool) DB::table('operations_runs')->insertOrIgnore([
            'job'=>self::JOB, 'period'=>$period, 'status'=>$status, 'result'=>json_encode($details, JSON_THROW_ON_ERROR),
            'started_at'=>now(), 'finished_at'=>now(), 'created_at'=>now(), 'updated_at'=>now(),
        ]);
    }

    private function latest(string $prefix): ?array
    {
        $row = $this->rows()->where('period','like',$prefix.'%')->orderByDesc('id')->first();
        return $row ? ['status'=>$row->status,'at'=>$row->created_at]+json_decode($row->result,true,32,JSON_THROW_ON_ERROR) : null;
    }

    private function address(): ?string
    {
        $address = strtolower(trim((string) config('operations.hosting_case.ticket_address')));
        return filter_var($address, FILTER_VALIDATE_EMAIL) && preg_match('/@(?:[a-z0-9-]+\.)*aveshost\.com$/D',$address) ? $address : null;
    }

    public function matchesSubject(string $subject): bool
    {
        return (bool) preg_match('/(?:\bticket(?:\s+id)?[\s#:=-]*|#)885566\b/i',$subject);
    }

    private function validId(string $id): bool
    {
        return strlen($id)<=252 && preg_match('/^<[A-Za-z0-9!#$%&\x27*+\/=?^_`{|}~.:-]+@[A-Za-z0-9.-]+>$/D',$id);
    }

    private function threaded(string $headers, string $root): bool
    {
        $headers = preg_replace('/\r?\n[\t ]+/', ' ', $headers);
        preg_match_all('/^(?:References|In-Reply-To):([^\r\n]+)/mi', $headers, $m);
        preg_match_all('/<[^<>\s]+@[^<>\s]+>/',implode(' ', $m[1]),$ids);
        return in_array($root,$ids[0],true);
    }

    private function authenticatedForward(string $headers): bool
    {
        // Only trust an Authentication-Results header prepended by the configured receiving gateway.
        // Mirrored/Gmail copies without that trusted boundary stay unclassified until reconciled by an operator.
        $headers=preg_replace('/\r?\n[\t ]+/', ' ', $headers);
        if (!preg_match('/^Authentication-Results:\s*([^\s;]+);([^\r\n]+)/mi',$headers,$m)) return false;
        $gateway=strtolower((string) config('operations.hosting_case.receiving_gateway'));
        if ($gateway==='' || strtolower($m[1])!==$gateway) return false;
        return (bool) preg_match('/\bdkim=pass\b[^;]*\bheader\.(?:d|i)=(?:@)?aveshost\.com(?:\s|;|$)/i',$m[2]);
    }

    /** This is receipt classification only. No message body, recipient override, instructions or PIN is persisted. */
    public function receive(string $from, string $subject, string $id, string $headers, callable $readBody): void
    {
        if (! $this->enabled() || ! $this->matchesSubject($subject) || strtolower($from)!==$this->address() || ! $this->validId($id)) return;
        $root = (string) config('operations.hosting_case.message_id');
        if (! $this->validId($root) || ($id!==$root && ! $this->threaded($headers,$root))) return;
        $key = 'mail-'.hash('sha256',$id);
        if ($this->rows()->where('period',$key)->exists()) return;
        if ($id!==$root && ! $this->authenticatedForward($headers)) {
            // The headers match the enrolled thread, but sender authentication could not be confirmed.
            // This row never participates in response timing, closure, permission review or dispatch.
            $this->record('pending-'.hash('sha256',$id),'unverified',['kind'=>'received, authenticity unverified']);
            return;
        }
        $this->rows()->where('period','pending-'.hash('sha256',$id))->where('status','unverified')->update(['status'=>'verified','updated_at'=>now()]);
        $text = $readBody();
        $ack = $id===$root || preg_match('/\b(?:automated (?:acknowledg(?:e)?ment|response)|ticket (?:has been )?(?:created|opened)|we (?:have )?received your (?:support )?(?:request|ticket)|virtual assistant)\b/i',$text);
        $staff = ! $ack && preg_match('/\b(?:support (?:engineer|technician)|technical support (?:team|engineer)|support technician)\b/i',$text);
        $type = $ack ? 'acknowledged' : ($staff ? 'staff-signed reply' : 'unclassified reply');
        $decision = ! $ack && preg_match('/\b(?:payment|fee|charge|partnership|authorize access|grant permission|support PIN)\b/i',$text);
        if ($this->record($key,$decision?'owner_review':'received',['kind'=>$type]) && $decision) {
            app(OperationsAgent::class)->incident('owner-decision','Aveshost ticket #885566 requests a decision or access. Review the existing support thread.',['job'=>self::JOB]);
        }
    }

    /** Invoked solely through authenticated host CLI. Never accepts web or email attestations. */
    public function observe(string $state, string $at): void
    {
        if (! in_array($state,['live','parked','unavailable'],true)) throw new \InvalidArgumentException('Unknown carrier observation.');
        $seen = CarbonImmutable::parse($at)->utc();
        if ($seen->gt(now()) || $seen->lt(now()->subMinutes(20))) throw new \InvalidArgumentException('An independent hotspot observation within the last 20 minutes is required.');
        $this->record('carrier-'.$seen->format('YmdHis'),'observed',['state'=>$state,'observed_at'=>$seen->toIso8601String()]);
    }

    /** Import a verified owner-sent response into the cadence ledger without sending another copy. */
    public function noteSent(string $at): void
    {
        $seen=CarbonImmutable::parse($at)->utc();
        if ($seen->gt(now()) || $seen->lt(CarbonImmutable::parse(config('operations.hosting_case.opened_at')))) throw new \InvalidArgumentException('Invalid sent message date.');
        $this->record('out-'.$seen->format('Ymd'),'accepted',['sent_at'=>$seen->toIso8601String(),'via'=>'registered mailbox']);
    }

    /** An authenticated operator with access to the original Gmail thread may import classification only. */
    public function noteThread(string $kind, string $id, string $at): void
    {
        $allowed=['acknowledged','staff-signed reply','unclassified reply','owner-review'];
        if (!in_array($kind,$allowed,true) || !$this->validId($id)) throw new \InvalidArgumentException('Invalid support-thread observation.');
        if ($kind==='acknowledged' && $id!==config('operations.hosting_case.message_id')) throw new \InvalidArgumentException('Acknowledgment does not match the enrolled original message.');
        $seen=CarbonImmutable::parse($at)->utc();
        if ($seen->gt(now()) || $seen->lt(CarbonImmutable::parse(config('operations.hosting_case.opened_at')))) throw new \InvalidArgumentException('Invalid reply date.');
        $this->rows()->where('period','pending-'.hash('sha256',$id))->where('status','unverified')->update(['status'=>'verified','updated_at'=>now()]);
        $decision=$kind==='owner-review';
        if ($this->record('mail-'.hash('sha256',$id),$decision?'owner_review':'received',['kind'=>$kind,'received_at'=>$seen->toIso8601String()]) && $decision) {
            app(OperationsAgent::class)->incident('owner-decision','Aveshost ticket #885566 requests a decision or access. Review the existing support thread.',['job'=>self::JOB]);
        }
    }

    private function publicChecks(): array
    {
        $addresses = [];
        foreach (['google'=>'https://dns.google/resolve','cloudflare'=>'https://cloudflare-dns.com/dns-query'] as $name=>$uri) {
            try {
                $reply=Http::accept('application/dns-json')->timeout(4)->connectTimeout(2)->withOptions(['allow_redirects'=>false])->get($uri,['name'=>self::SITE,'type'=>'A'])->throw()->json();
                $answers=array_column(array_filter($reply['Answer']??[],static fn($v)=>($v['type']??0)===1),'data');
                $addresses[$name]=array_values(array_unique($answers))===[self::LIVE_IP] ? 'live' : ($answers ? 'other' : 'unknown');
            } catch (\Throwable) { $addresses[$name]='unknown'; }
        }
        try {
            // Keep SNI/certificate verification on the public hostname while addressing the live origin.
            $page=Http::timeout(5)->connectTimeout(2)->withOptions(['allow_redirects'=>false,'curl'=>[CURLOPT_RESOLVE=>[self::SITE.':443:'.self::LIVE_IP]]])->get('https://'.self::SITE.'/');
            $origin=$page->ok() && stripos($page->body(),'own the night')!==false ? 'live' : 'unverified';
        } catch (\Throwable) { $origin='unavailable'; }
        return ['resolvers'=>$addresses,'origin'=>$origin];
    }

    private function verifiedOnCarrier(): bool
    {
        // The carrier briefly served the app then reverted. Require two samples at least ten minutes apart.
        $rows=$this->rows()->where('period','like','carrier-%')->orderByDesc('period')->limit(20)->get();
        $latest=null;
        foreach ($rows as $row) {
            $v=json_decode($row->result,true);
            if (($v['state']??'')!=='live') break;
            $time=CarbonImmutable::parse($v['observed_at']);
            $latest??=$time;
            if ($time->lt(now()->subHours(2))) break;
            if ($time->lte($latest->subMinutes(10))) return true;
        }
        return false;
    }

    public function check(): void
    {
        if (! $this->enabled()) return;
        $closed=$this->latest('resolved');
        $carrier=$this->latest('carrier-');
        if ($closed && (! $carrier || $carrier['at'] <= $closed['at'] || $carrier['state']==='live')) return;
        $halfHour=now()->utc()->format('YmdH').(now()->minute<30?'00':'30');
        if ($this->rows()->where('period','check-'.$halfHour)->exists()) return;
        $checks=$this->publicChecks();
        if (! $this->record('check-'.$halfHour,'completed',$checks)) return;
        if ($checks['origin']==='live' && $checks['resolvers']===['google'=>'live','cloudflare'=>'live'] && $this->verifiedOnCarrier()) {
            $this->record('resolved-'.$halfHour,'resolved',[]);
            return;
        }
        $this->followUp($checks,$carrier);
    }

    private function followUp(array $checks, ?array $carrier): void
    {
        $now=now('Africa/Accra');
        if (! $now->isWeekday() || $now->hour<9 || $now->hour>=17) return;
        $root=(string) config('operations.hosting_case.message_id');
        $subject=(string) config('operations.hosting_case.subject');
        $address=$this->address();
        if (! $address || ! $this->validId($root) || ! $this->matchesSubject($subject) || strlen($subject)>220 || preg_match('/[\x00-\x1f]/',$subject)) return;
        $opened=config('operations.hosting_case.opened_at');
        if (! $opened) return;
        $contact=$this->latest('mail-');
        $last=$this->latest('out-');
        if (($last['status']??'')==='ready' && $contact && $contact['at']>=$last['at']) {
            $this->rows()->where('period','like','out-%')->where('status','ready')->update(['status'=>'superseded','updated_at'=>now()]);
            $last=$this->latest('out-');
        }
        if (($contact['status']??'')==='owner_review' || in_array($last['status']??'',['ready','sending','uncertain'],true)) return;
        $after=max(CarbonImmutable::parse($opened)->timestamp,strtotime($contact['received_at']??$contact['at']??'')?:0,strtotime($last['sent_at']??$last['at']??'')?:0);
        $hours=max(24,(int)config('operations.hosting_case.followup_hours',24));
        if ($after>$now->copy()->subHours($hours)->timestamp) return;
        $key='out-'.$now->format('Ymd');
        $state=$carrier ? $carrier['state'].' at '.$carrier['observed_at'] : 'independent carrier confirmation pending';
        $body="Hello Aveshost Support,\n\nCould you update existing ticket #885566 about the previous expiry parking for 9yttrybe.com? Our latest checks: Google DNS {$checks['resolvers']['google']}, Cloudflare DNS {$checks['resolvers']['cloudflare']}, HTTPS origin {$checks['origin']}. Affected hotspot: {$state}. Please advise on the existing ticket.\n\n9YT !TRYBE Operations";
        $mailbox=strtolower((string) config('operations.hosting_case.registered_mailbox'));
        if (! filter_var($mailbox,FILTER_VALIDATE_EMAIL)) return;
        $envelope=['to'=>$address,'from'=>$mailbox,'subject'=>preg_match('/^re:/i',$subject)?$subject:'Re: '.$subject,
            'in_reply_to'=>$root,'references'=>$root,'body'=>$body];
        if (! $this->record($key,'ready',$envelope)) return;
        $sender=strtolower((string)config('mail.from.address'));
        $delegate=strtolower((string)config('operations.hosting_case.authorized_delegate'));
        if (! config('operations.hosting_case.sender_verified') || ($sender!==$mailbox && ($delegate!=='support@9yttrybe.com' || $sender!==$delegate))) return;
        $item=$this->claim();
        if (! $item) return;
        try {
            Mail::raw($item['body'],function($mail)use($item){
                $mail->to($item['to'])->subject($item['subject']);
                $h=$mail->getSymfonyMessage()->getHeaders();$h->addIdHeader('In-Reply-To',trim($item['in_reply_to'],'<>'));$h->addIdHeader('References',[trim($item['references'],'<>')]);
                $h->addTextHeader('Auto-Submitted','auto-generated');
            });
        } catch (\Throwable) {
            $this->rows()->where('period',$key)->update(['status'=>'uncertain','updated_at'=>now()]);
            return;
        }
        $this->accepted($key);
    }

    /** Private operator CLI only. Claim before sending, so ambiguous transport delivery can never cause a repeat. */
    public function claim(): array
    {
        $row=$this->rows()->where('period','like','out-%')->where('status','ready')->orderBy('id')->first();
        if (! $row) return [];
        $latest=$this->latest('mail-');
        if ($this->summary()['case']!=='open' || ($latest && ($latest['at']>=$row->created_at || $latest['status']==='owner_review'))) {
            $this->rows()->where('period',$row->period)->where('status','ready')->update(['status'=>'superseded','updated_at'=>now()]);
            return [];
        }
        $claimed=$this->rows()->where('period',$row->period)->where('status','ready')->update(['status'=>'sending','updated_at'=>now()]);
        return $claimed ? ['key'=>$row->period]+json_decode($row->result,true,16,JSON_THROW_ON_ERROR) : [];
    }

    public function accepted(string $key): void
    {
        if (! preg_match('/^out-\d{8}$/D',$key)) throw new \InvalidArgumentException('Invalid follow-up identifier.');
        $this->rows()->where('period',$key)->where('status','sending')->update(['status'=>'accepted','updated_at'=>now()]);
    }

    public function summary(): array
    {
        if (! $this->enabled()) return [];
        $verified=$this->latest('resolved');
        $carrier=$this->latest('carrier-');
        $open=!$verified || ($carrier && $carrier['at']>$verified['at'] && $carrier['state']!=='live');
        $checks=$this->latest('check-');$mail=$this->latest('mail-');
        return ['case'=>$open?'open':'confirmed recovered','public'=>$checks['resolvers']??[],'origin'=>$checks['origin']??'pending',
            'carrier'=>$carrier['state']??'unverified','observed_at'=>$carrier['observed_at']??null,'reply'=>$mail['kind']??'no threaded reply recorded','unverified_replies'=>$this->rows()->where('period','like','pending-%')->where('status','unverified')->count(),
            'follow_up'=>$this->latest('out-')['status']??'none','checked_at'=>$checks['at']??null];
    }

    public static function reportLine(array $v): string
    {
        return sprintf('Aveshost #885566 %s. Public DNS: Google %s, Cloudflare %s; origin %s. Affected hotspot %s (%s). Support: %s. Received without verified sender authentication: %d. Follow-up: %s.',
            $v['case'],$v['public']['google']??'pending',$v['public']['cloudflare']??'pending',$v['origin'],$v['carrier'],$v['observed_at']??'pending',$v['reply'],$v['unverified_replies'],$v['follow_up']);
    }
}
