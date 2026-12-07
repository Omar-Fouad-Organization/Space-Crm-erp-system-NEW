<?php
namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Crypt,DB};
use Illuminate\Support\Str;

class VisitorTickets
{
    public function enabled(): bool { return config('visitor_tickets.enabled') && config('authorization.enabled') && config('intake.enabled'); }

    public function eligibility(object $visitor, bool $today=false): array
    {
        if(!$this->enabled())return ['valid'=>false,'reason'=>'unavailable'];
        if($visitor->type!=='visitor'||$visitor->status!=='registered'||$visitor->historical||$visitor->redacted_at||$visitor->withdrawn_at||(int)$visitor->visitor_registration_version!==1)
            return ['valid'=>false,'reason'=>'registration_ineligible'];
        $lock=DB::transactionLevel()>0;
        $event=DB::table('exhibitions')->where('id',$visitor->exhibition_id)->when($lock,fn($q)=>$q->sharedLock())->first();
        $policy=DB::table('visitor_ticket_policies')->where('exhibition_id',$visitor->exhibition_id)->when($lock,fn($q)=>$q->sharedLock())->first();
        $control=DB::table('registration_controls')->where('site',$visitor->site)->where('exhibition_id',$visitor->exhibition_id)->where('type','visitor')->when($lock,fn($q)=>$q->sharedLock())->first();
        if(!$event||!$policy||!$policy->enabled||!$control||!$control->dates_approved||in_array($event->status,['cancelled','postponed','completed'],true))return ['valid'=>false,'reason'=>'event_policy_unavailable'];
        $day=$visitor->visitor_visit_date;
        if(!$day||!in_array($day,json_decode($control->visit_dates??'[]',true),true)||$day<$event->start_date||$day>$event->end_date)return ['valid'=>false,'reason'=>'visit_date_ineligible'];
        $expires=CarbonImmutable::parse($day,$control->timezone)->endOfDay()->utc();
        if(now()->gte($expires))return ['valid'=>false,'reason'=>'expired'];
        if($today&&now($control->timezone)->format('Y-m-d')!==$day)return ['valid'=>false,'reason'=>'wrong_day'];
        return ['valid'=>true,'reason'=>null,'event'=>$event,'policy'=>$policy,'control'=>$control,'expires'=>$expires,'day'=>$day];
    }

    public function issue(string $site,int $event,string $source): array
    {
        abort_unless($this->enabled(),503,'Visitor tickets are unavailable.');
        return DB::transaction(function()use($site,$event,$source){
            $v=DB::table('intake_submissions')->where('site',$site)->where('exhibition_id',$event)->where('source_id',$source)->lockForUpdate()->first();
            abort_unless($v,404,'Accepted registration is not available yet.');$e=$this->eligibility($v);abort_unless($e['valid'],409,'Registration is not eligible for a ticket.');
            $ticket=DB::table('visitor_qr_tickets')->where('submission_id',$v->id)->orderByDesc('version')->lockForUpdate()->first();
            if(!$ticket)$ticket=$this->create($v,$e['expires'],1);
            abort_unless((int)$ticket->exhibition_id===(int)$v->exhibition_id,503,'Ticket event integrity check failed.');
            abort_unless(!$ticket->revoked_at&&$ticket->active_submission_id&&$ticket->visit_date===$v->visitor_visit_date&&now()->lt($ticket->expires_at),410,'Ticket expired or revoked; organizer review is required.');
            $token=Crypt::decryptString($ticket->encrypted_token);
            abort_unless(hash_equals($ticket->token_hash,hash('sha256',$token)),503,'Ticket integrity check failed.');
            $writer=new \BaconQrCode\Writer(new \BaconQrCode\Renderer\ImageRenderer(new \BaconQrCode\Renderer\RendererStyle\RendererStyle(320,4),new \BaconQrCode\Renderer\Image\SvgImageBackEnd));
            return ['ticket_id'=>$ticket->id,'version'=>$ticket->version,'credential'=>$token,'qr_svg'=>$writer->writeString($token),
                'exhibition_id'=>(int)$v->exhibition_id,'event_name'=>$e['event']->name,'visit_date'=>$v->visitor_visit_date,'timezone'=>$e['control']->timezone,
                'expires_at'=>CarbonImmutable::parse($ticket->expires_at,'UTC')->toIso8601String(),'delivery_allowed'=>(bool)$e['policy']->delivery_enabled,
                'automatic_delivery_allowed'=>(bool)($e['policy']->delivery_enabled&&$e['policy']->automatic_delivery_from&&CarbonImmutable::parse($v->submitted_at,'UTC')->gte(CarbonImmutable::parse($e['policy']->automatic_delivery_from,'UTC'))),
                'attendance_created'=>false];
        },3);
    }

    private function create(object $v,CarbonImmutable $expires,int $version): object
    {
        $id=(string)Str::uuid();$token='GLV1.'.$id.'.'.rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
        DB::table('visitor_qr_tickets')->insert(['id'=>$id,'submission_id'=>$v->id,'exhibition_id'=>$v->exhibition_id,'active_submission_id'=>$v->id,'version'=>$version,
            'token_hash'=>hash('sha256',$token),'encrypted_token'=>Crypt::encryptString($token),'visit_date'=>$v->visitor_visit_date,'expires_at'=>$expires,'created_at'=>now()]);
        $this->audit($v,'issued',null,null);return DB::table('visitor_qr_tickets')->find($id);
    }

    public function change(object $v,object $actor,string $action,string $reason): void
    {
        DB::transaction(function()use($v,$actor,$action,$reason){
            $v=DB::table('intake_submissions')->where('id',$v->id)->lockForUpdate()->firstOrFail();
            $old=DB::table('visitor_qr_tickets')->where('submission_id',$v->id)->orderByDesc('version')->lockForUpdate()->first();
            abort_unless($old,404);
            if($action==='rotate'){$e=$this->eligibility($v);abort_unless($e['valid'],409,'Registration is not eligible.');}
            DB::table('visitor_qr_tickets')->where('submission_id',$v->id)->whereNull('revoked_at')->update(['revoked_at'=>now(),'active_submission_id'=>null,'encrypted_token'=>null]);
            if($action==='rotate')$this->create($v,$e['expires'],$old->version+1);
            $this->audit($v,$action,$actor->id,$reason);
        },3);
    }

    public function audit(object $v,string $action,?int $actor,?string $reason): void
    { DB::table('visitor_ticket_audits')->insert(['exhibition_id'=>$v->exhibition_id,'submission_id'=>$v->id,'actor_id'=>$actor,'action'=>$action,'reason'=>$reason,'created_at'=>now()]); }
}
