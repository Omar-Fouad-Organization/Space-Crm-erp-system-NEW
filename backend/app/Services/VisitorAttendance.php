<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Crypt, DB, Validator};

class VisitorAttendance
{
    public function __construct(private VisitorAdmissionSource $source) {}

    public function available(): bool
    {
        return config('visitor_attendance.enabled') && config('intake.enabled') && config('authorization.enabled') && $this->source->available();
    }

    /** Internal service only. There is deliberately no provider route or speculative transport. */
    public function receive(string $body, array $headers): int
    {
        abort_unless($this->available(), 503, 'Verified check-in data unavailable.');
        abort_if(strlen($body) > 16384, 413);
        $e = $this->source->authenticate($body, $headers);
        $keys = ['exhibition_id','site','source_id','external_identity','external_event_id','action','occurred_at','verification_method','device_reference'];
        abort_if(array_diff(array_keys($e), $keys), 422, 'Unexpected normalized evidence fields.');
        Validator::make($e, [
            'exhibition_id'=>'required|integer|min:1|exists:exhibitions,id', 'site'=>'required|string|max:80',
            'source_id'=>'nullable|uuid', 'external_identity'=>'required|string|max:128',
            'external_event_id'=>'required|string|max:128', 'action'=>'required|in:entry,exit',
            'occurred_at'=>['required','string','date','regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/'],
            'verification_method'=>'required|string|max:80', 'device_reference'=>'nullable|string|max:128',
        ])->validate();
        $time = CarbonImmutable::parse($e['occurred_at']);
        abort_if($time->gt(now()->addSeconds(60)), 422, 'Future evidence is not admission.');
        $name = $this->source->name();
        abort_unless(preg_match('/^[a-z0-9_-]{1,60}$/D', $name), 503);
        $hash = IntakePayload::hash($e);
        // Commit durable authenticated evidence BEFORE provider verification/business processing.
        return DB::transaction(function () use ($e, $name, $hash): int {
            DB::table('visitor_admission_inbox')->insertOrIgnore([
                'exhibition_id'=>$e['exhibition_id'], 'source'=>$name, 'external_event_id'=>$e['external_event_id'],
                'payload_hash'=>$hash, 'evidence'=>Crypt::encryptString(json_encode($e, JSON_THROW_ON_ERROR)),
                'state'=>'pending', 'received_at'=>now(),
            ]);
            $row = DB::table('visitor_admission_inbox')->where('exhibition_id',$e['exhibition_id'])->where('source',$name)->where('external_event_id',$e['external_event_id'])->lockForUpdate()->first();
            abort_unless($row && hash_equals($row->payload_hash,$hash), 409, 'Source event identity conflict.');
            return (int) $row->id;
        }, 3);
    }

    public function process(int $id): void
    {
        // Disabling synchronization never removes already accepted history.
        if (!$this->available()) { return; }
        $claim = DB::transaction(function () use ($id) {
            $row = DB::table('visitor_admission_inbox')->where('id',$id)->lockForUpdate()->first();
            if (!$row || $row->source !== $this->source->name() || !in_array($row->state,['pending','processing'],true)
                || ($row->next_attempt_at && now()->lt($row->next_attempt_at))) { return null; }
            if ($row->attempts >= 5) { DB::table('visitor_admission_inbox')->where('id',$id)->update(['state'=>'exception','reason'=>'retry_exhausted']); return null; }
            DB::table('visitor_admission_inbox')->where('id',$id)->update(['state'=>'processing','attempts'=>$row->attempts+1,'next_attempt_at'=>now()->addMinutes(5)]);
            return ['row'=>$row,'attempt'=>$row->attempts+1];
        }, 3);
        if (!$claim) { return; }
        $row = $claim['row'];
        $e = json_decode(Crypt::decryptString($row->evidence),true, flags:JSON_THROW_ON_ERROR);
        if (!hash_equals($row->payload_hash,IntakePayload::hash($e))) {
            $this->finish($id,$claim['attempt'],'exception','evidence_integrity_failure'); return;
        }
        try { $verified = $this->source->verify($e); }
        catch (\Throwable) { $this->finish($id,$claim['attempt'],'pending','provider_unavailable'); return; }
        if (!$verified) { $this->finish($id,$claim['attempt'],'exception','verification_failed'); return; }
        DB::transaction(function () use ($id,$claim,$row,$e): void {
            $current = DB::table('visitor_admission_inbox')->where('id',$id)->lockForUpdate()->first();
            if ($current->state !== 'processing' || $current->attempts !== $claim['attempt'] || !$this->available()) { return; }
            $reject = function (string $reason) use ($id): void { DB::table('visitor_admission_inbox')->where('id',$id)->update(['state'=>'exception','reason'=>$reason,'next_attempt_at'=>null]); };
            if (empty($e['source_id'])) { $reject('unmapped_identity'); return; }
            $visitor = DB::table('intake_submissions')->where('site',$e['site'])->where('source_id',$e['source_id'])->where('exhibition_id',$e['exhibition_id'])->where('type','visitor')->lockForUpdate()->first();
            if (!$visitor) { $reject('unmapped_identity'); return; }
            if ($visitor->status !== 'registered' || $visitor->visitor_registration_version !== 1 || $visitor->historical || $visitor->redacted_at) { $reject('registration_ineligible'); return; }
            $control = DB::table('registration_controls')->where('site',$e['site'])->where('exhibition_id',$e['exhibition_id'])->where('type','visitor')->first();
            $event = DB::table('exhibitions')->find($e['exhibition_id']);
            if (!$control || !$control->dates_approved || in_array($event->status,['cancelled','postponed'],true)) { $reject('event_policy_unavailable'); return; }
            $occurred = CarbonImmutable::parse($e['occurred_at']);
            $day = $occurred->setTimezone($control->timezone)->format('Y-m-d');
            if (!in_array($day,json_decode($control->visit_dates ?? '[]',true),true) || !$visitor->visitor_visit_date || $visitor->visitor_visit_date !== $day
                || $occurred->lt(CarbonImmutable::parse($visitor->submitted_at,'UTC'))) { $reject('visit_date_mismatch'); return; }
            $identityHash = hash_hmac('sha256',$row->source."\0".$visitor->exhibition_id."\0".$e['external_identity'],config('app.key'));
            DB::table('visitor_identity_mappings')->insertOrIgnore([
                'exhibition_id'=>$visitor->exhibition_id, 'submission_id'=>$visitor->id, 'source_id'=>$visitor->source_id,
                'site'=>$visitor->site, 'source'=>$row->source, 'external_identity_hash'=>$identityHash,
                'external_identity'=>Crypt::encryptString($e['external_identity']), 'created_at'=>now(),
            ]);
            $mapping = DB::table('visitor_identity_mappings')->where('exhibition_id',$visitor->exhibition_id)->where('source',$row->source)->where('external_identity_hash',$identityHash)->lockForUpdate()->first();
            if (!$mapping || $mapping->submission_id !== $visitor->id || $mapping->source_id !== $visitor->source_id || $mapping->site !== $visitor->site) { $reject('identity_ownership_conflict'); return; }
            DB::table('visitor_admissions')->insert([
                'inbox_id'=>$id,'exhibition_id'=>$visitor->exhibition_id,'submission_id'=>$visitor->id,'mapping_id'=>$mapping->id,
                'action'=>$e['action'],'source'=>$row->source,'external_event_id'=>$row->external_event_id,
                'provider_time'=>$e['occurred_at'],'occurred_at'=>$occurred->utc()->format('Y-m-d H:i:s.u'),
                'received_at'=>$row->received_at,'local_day'=>$day,'timezone'=>$control->timezone,
                'verification_method'=>$e['verification_method'],'device_reference'=>isset($e['device_reference'])?Crypt::encryptString($e['device_reference']):null,
                'evidence_hash'=>$row->payload_hash,'created_at'=>now(),
            ]);
            DB::table('visitor_admission_inbox')->where('id',$id)->update(['state'=>'processed','reason'=>null,'processed_at'=>now(),'next_attempt_at'=>null]);
        }, 3);
    }

    private function finish(int $id, int $attempt, string $state, string $reason): void
    {
        if ($state==='pending' && $attempt>=5) { $state='exception'; $reason='retry_exhausted'; }
        DB::table('visitor_admission_inbox')->where('id',$id)->where('state','processing')->where('attempts',$attempt)->update([
            'state'=>$state,'reason'=>$reason,'next_attempt_at'=>$state==='pending'?now()->addSeconds(min(900,30 * (2 ** $attempt))):null,
        ]);
    }
}
