<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

/** Local authenticated staff decisions, never external-provider verification. */
class FirstPartyVisitorAdmissionSource implements VisitorAdmissionSource
{
    public function available(): bool { return config('visitor_tickets.gate_enabled') && app(VisitorTickets::class)->enabled(); }
    public function name(): string { return 'greenlife-first-party'; }
    public function authenticate(string $body,array $headers): array
    {
        abort_unless($this->available()&&isset($headers['local_proof'])&&hash_equals(hash_hmac('sha256','GL-ADMISSION-V1\0'.$body,config('app.key')),$headers['local_proof']),401);
        return json_decode($body,true,32,JSON_THROW_ON_ERROR);
    }
    public function verify(array $evidence): bool
    {
        $scan=DB::table('visitor_gate_scans')->where('id',$evidence['external_event_id'])->first();
        if(!$scan||$scan->result!=='accepted'||!$scan->entry_sequence||$scan->ticket_id!==$evidence['external_identity']||(int)$scan->exhibition_id!==$evidence['exhibition_id'])return false;
        $v=DB::table('intake_submissions')->find($scan->submission_id);$ticket=DB::table('visitor_qr_tickets')->find($scan->ticket_id);
        return $v&&$ticket&&$v->source_id===$evidence['source_id']&&$v->site===$evidence['site']
            &&$ticket->active_submission_id==$v->id&&!$ticket->revoked_at&&now()->lt($ticket->expires_at)
            &&app(VisitorTickets::class)->eligibility($v,true)['valid']
            &&$scan->method===$evidence['verification_method']&&$scan->device_hash===($evidence['device_reference']??null);
    }
}
