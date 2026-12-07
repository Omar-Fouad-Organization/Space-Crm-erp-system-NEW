<?php
namespace App\Services;
use Illuminate\Support\Facades\{DB,Validator};

class VisitorGate
{
    public function __construct(private IntakeAccess $access,private VisitorTickets $tickets,private VisitorAttendance $attendance) {}
    public function scan(#[\SensitiveParameter] array $input,object $actor,bool $manual=false): array
    {
        $this->access->authorize($manual?'visitors.gate.manual':'visitors.gate.scan',$actor);
        abort_unless(config('visitor_tickets.gate_enabled')&&$this->tickets->enabled()&&$this->attendance->available(),503,'Online admission verification is unavailable. Do not admit.');
        $allowed=['request_id','exhibition_id','device_reference','reentry','reason',...($manual?['submission_id']:['credential'])];
        abort_if(array_diff(array_keys($input),$allowed),422);
        $v=Validator::make($input,['request_id'=>'required|uuid','exhibition_id'=>'required|integer|min:1','device_reference'=>'required|string|min:8|max:128',
            'credential'=>$manual?'prohibited':'required|string|max:128','submission_id'=>$manual?'required|integer|min:1':'prohibited',
            'reentry'=>'sometimes|boolean','reason'=>($manual||!empty($input['reentry']))?'required|string|min:10|max:1000':'nullable|string|max:1000'])->validate();
        $this->access->event((int)$v['exhibition_id'],$actor);
        if(!empty($v['reentry']))$this->access->authorize('visitors.gate.reenter',$actor);
        $tokenHash=$manual?null:hash('sha256',$v['credential']);
        $canonical=['request_id'=>$v['request_id'],'exhibition_id'=>(int)$v['exhibition_id'],'actor_id'=>(int)$actor->id,'token_hash'=>$tokenHash,
            'submission_id'=>$manual?(int)$v['submission_id']:null,'manual'=>$manual,'reentry'=>(bool)($v['reentry']??false),'reason'=>$v['reason']??null,
            'device_hash'=>hash_hmac('sha256',$v['device_reference'],config('app.key'))];
        $hash=IntakePayload::hash($canonical);
        return DB::transaction(function()use($v,$actor,$manual,$tokenHash,$canonical,$hash){
            $ticket=$manual?DB::table('visitor_qr_tickets')->where('active_submission_id',$v['submission_id'])->first()
                :DB::table('visitor_qr_tickets')->where('token_hash',$tokenHash)->first();
            $visitor=$ticket?$this->access->record((int)$ticket->submission_id,$actor,true):null;
            if($manual&&!$visitor)$this->access->record((int)$v['submission_id'],$actor,true);
            if($visitor)abort_unless((int)$visitor->exhibition_id===(int)$v['exhibition_id'],404);
            $prior=DB::table('visitor_gate_scans')->where('id',$v['request_id'])->lockForUpdate()->first();
            if($prior){abort_unless(hash_equals($prior->request_hash,$hash),409,'Scan request identity conflict.');return $this->present($prior,true);}
            $e=$visitor?$this->tickets->eligibility($visitor,true):['valid'=>false,'reason'=>'invalid_credential'];
            if($ticket)$ticket=DB::table('visitor_qr_tickets')->where('id',$ticket->id)->lockForUpdate()->first();
            $result=$e['valid']?'accepted':$e['reason'];
            if($e['valid']&&(!$ticket->active_submission_id||$ticket->revoked_at||now()->gte($ticket->expires_at)||$ticket->visit_date!==$visitor->visitor_visit_date||(int)$ticket->exhibition_id!==(int)$visitor->exhibition_id))$result='revoked_or_expired';
            if($result==='accepted'&&!app(VisitorWebsiteProof::class)->eligible($visitor))$result='source_registration_ineligible';
            $sequence=null;
            if($result==='accepted'){
                $last=DB::table('visitor_gate_scans')->where('submission_id',$visitor->id)->where('local_day',$e['day'])->whereNotNull('entry_sequence')->lockForUpdate()->orderByDesc('entry_sequence')->first();
                if($last&&!$canonical['reentry'])$result='already_entered';
                elseif($last&&!$e['policy']->allow_reentry)$result='reentry_not_approved';
                elseif($last&&now()->diffInSeconds($last->created_at,true)<60)$result='already_entered';
                else $sequence=($last?->entry_sequence??0)+1;
            }
            $at=now()->utc();
            $method=$manual?'staff_manual_exception':($sequence>1?'first_party_qr_reentry':'first_party_qr_online');
            DB::table('visitor_gate_scans')->insert(['id'=>$v['request_id'],'exhibition_id'=>$v['exhibition_id'],'actor_id'=>$actor->id,
                'submission_id'=>$visitor?->id,'ticket_id'=>$ticket?->id,'request_hash'=>$hash,'token_hash'=>$tokenHash,'device_hash'=>$canonical['device_hash'],
                'local_day'=>$e['day']??$at->format('Y-m-d'),'result'=>$result,'method'=>$method,'entry_sequence'=>$sequence,'reason'=>$v['reason']??null,'created_at'=>$at]);
            if($result==='accepted'){
                $evidence=['exhibition_id'=>(int)$visitor->exhibition_id,'site'=>$visitor->site,'source_id'=>$visitor->source_id,'external_identity'=>$ticket->id,
                    'external_event_id'=>$v['request_id'],'action'=>'entry','occurred_at'=>$at->format('Y-m-d\TH:i:s.u\Z'),'verification_method'=>$method,'device_reference'=>$canonical['device_hash']];
                $body=json_encode($evidence,JSON_THROW_ON_ERROR);$id=$this->attendance->receive($body,['local_proof'=>hash_hmac('sha256','GL-ADMISSION-V1\0'.$body,config('app.key'))]);
                $this->attendance->process($id);
                $admission=DB::table('visitor_admissions')->where('inbox_id',$id)->first();
                abort_unless($admission,503,'Authoritative attendance could not be verified. Do not admit; contact the organizer.');
                DB::table('visitor_gate_scans')->where('id',$v['request_id'])->update(['admission_id'=>$admission->id]);
            }
            return $this->present(DB::table('visitor_gate_scans')->find($v['request_id']),false);
        },3);
    }
    private function present(object $scan,bool $replayed): array
    {return ['scan_id'=>$scan->id,'result'=>$replayed&&$scan->result==='accepted'?'already_entered':$scan->result,'original_result'=>$scan->result,'admitted'=>$scan->result==='accepted'&&!$replayed,'replayed'=>$replayed,'entry_sequence'=>$scan->entry_sequence,
        'verified_at'=>$scan->admission_id?\Carbon\CarbonImmutable::parse($scan->created_at,'UTC')->toIso8601String():null,'source'=>'greenlife-first-party'];}
}
