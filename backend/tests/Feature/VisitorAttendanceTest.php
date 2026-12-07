<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\{VisitorAttendance, VisitorAdmissionSource, UnavailableVisitorAdmissionSource, SessionRevocation};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Crypt};
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\SyntheticVisitorAdmissionSource;
use Tests\TestCase;

class VisitorAttendanceTest extends TestCase
{
    use RefreshDatabase;
    private User $admin;
    private int $event;
    private int $visitor;
    private string $uuid;
    private SyntheticVisitorAdmissionSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2027,1,2)->setTime(18,0));
        config(['authorization.enabled'=>true,'intake.enabled'=>true,'visitor_attendance.enabled'=>true]);
        $this->source = new SyntheticVisitorAdmissionSource;
        $this->app->instance(VisitorAdmissionSource::class,$this->source);
        $this->admin = User::factory()->create(['role'=>'super_admin','status'=>'active']);
        $this->event = DB::table('exhibitions')->insertGetId(['name'=>'Synthetic attendance','start_date'=>'2027-01-01','end_date'=>'2027-01-03','location'=>'Synthetic','currency'=>'EGP','status'=>'planning','created_by'=>$this->admin->id]);
        DB::table('registration_controls')->insert(['site'=>'green-life-expo','exhibition_id'=>$this->event,'type'=>'visitor','enabled'=>true,'dates_approved'=>true,'visit_dates'=>json_encode(['2027-01-01','2027-01-02']),'timezone'=>'Africa/Cairo','updated_by'=>$this->admin->id]);
        $this->uuid = (string) Str::uuid();
        $this->visitor = DB::table('intake_submissions')->insertGetId(['source_id'=>$this->uuid,'source_system'=>'green-life-website','site'=>'green-life-expo','source_form'=>'visitor','type'=>'visitor','exhibition_id'=>$this->event,'original_payload'=>Crypt::encryptString('{}'),'source_hash'=>str_repeat('0',64),'name'=>'Synthetic visitor','email'=>'synthetic@example.test','country'=>'Egypt','language'=>'ar','submitted_at'=>'2026-12-01 12:00:00','status'=>'registered','visitor_registration_version'=>1,'visitor_visit_date'=>'2027-01-02']);
    }

    private function evidence(array $changes=[]): array
    {
        return array_replace(['exhibition_id'=>$this->event,'site'=>'green-life-expo','source_id'=>$this->uuid,'external_identity'=>'synthetic-person','external_event_id'=>(string)Str::uuid(),'action'=>'entry','occurred_at'=>'2027-01-02T09:00:00Z','verification_method'=>'synthetic-receipt','device_reference'=>'synthetic-gate'],$changes);
    }
    private function receive(array $e): int
    {
        $body = json_encode($e,JSON_THROW_ON_ERROR);
        return app(VisitorAttendance::class)->receive($body,['proof'=>hash_hmac('sha256',$body,'synthetic-test-key')]);
    }
    private function process(array $e): int
    {
        $id = $this->receive($e); app(VisitorAttendance::class)->process($id); return $id;
    }
    private function rejected(callable $fn,int $status): void
    {
        try { $fn(); $this->fail('Rejected operation was accepted.'); }
        catch (HttpException $e) { $this->assertSame($status,$e->getStatusCode()); }
    }
    private function report(string $query='')
    {
        return $this->actingAs($this->admin)->getJson('/api/intake/attendance?exhibition_id='.$this->event.$query);
    }

    private function expoVisitors($user = null): ?array
    {
        // A fresh request-scoped projection must reflect committed registration changes.
        $this->app->forgetInstance(\App\Services\ExhibitionVisitors::class);
        return app(\App\Services\CrmService::class)->present('exhibitions', DB::table('exhibitions')->find($this->event), $user ?? $this->admin)['visitor_metrics'];
    }

    public function test_expo_counts_registration_separately_from_forecast_and_recorded_admission(): void
    {
        DB::table('exhibitions')->where('id', $this->event)->update(['attributes'=>json_encode(['expected_visitors'=>900, 'visitor_metrics'=>['registered'=>999]])]);
        $this->assertSame(['registered'=>1, 'recorded_check_ins'=>0, 'recorded_entry_events'=>0], $this->expoVisitors());
        $e = $this->evidence();
        $this->process($e); $this->process($e);
        $this->assertSame(['registered'=>1, 'recorded_check_ins'=>1, 'recorded_entry_events'=>1], $this->expoVisitors());
        DB::table('intake_submissions')->where('id', $this->visitor)->update(['status'=>'withdrawn','withdrawn_at'=>now()]);
        $this->assertSame(['registered'=>0, 'recorded_check_ins'=>1, 'recorded_entry_events'=>1], $this->expoVisitors());
        $this->assertSame(900, json_decode(DB::table('exhibitions')->where('id',$this->event)->value('attributes'), true)['expected_visitors']);
        config(['intake.enabled'=>false]);
        $this->assertNull($this->expoVisitors());
    }

    public function test_expo_counts_exclude_other_events_legacy_historical_and_redacted_visitors(): void
    {
        $copy=(array) DB::table('exhibitions')->find($this->event); unset($copy['id']);
        $other=DB::table('exhibitions')->insertGetId($copy);
        $copy=(array) DB::table('intake_submissions')->find($this->visitor); unset($copy['id']);
        foreach ([['exhibition_id'=>$other], ['visitor_registration_version'=>null], ['historical'=>true], ['redacted_at'=>now()], ['status'=>'cancelled']] as $change) {
            DB::table('intake_submissions')->insert(array_replace($copy, $change, ['source_id'=>(string)Str::uuid()]));
        }
        $this->assertSame(1,$this->expoVisitors()['registered']);
    }

    public function test_expo_counts_respect_event_ownership_and_denied_visitor_permissions(): void
    {
        $u=User::factory()->create(['role'=>'support','status'=>'active','authorization_scoped'=>true,'record_scope'=>'own']);
        DB::table('user_permission_overrides')->insert(['user_id'=>$u->id,'permission'=>'visitors.view','allowed'=>true,'granted_by'=>$this->admin->id]);
        DB::table('exhibition_user')->insert(['user_id'=>$u->id,'exhibition_id'=>$this->event,'granted_by'=>$this->admin->id]);
        $this->assertSame(['registered'=>0, 'recorded_check_ins'=>null, 'recorded_entry_events'=>null],$this->expoVisitors($u));
        DB::table('intake_submissions')->where('id',$this->visitor)->update(['assigned_user_id'=>$u->id]);
        $this->assertSame(1,$this->expoVisitors($u)['registered']);
        $denied=User::factory()->create(['role'=>'support','status'=>'active','authorization_scoped'=>true,'record_scope'=>'all']);
        DB::table('user_permission_overrides')->insert(['user_id'=>$denied->id,'permission'=>'visitors.view','allowed'=>false,'granted_by'=>$this->admin->id]);
        $this->assertNull($this->expoVisitors($denied));
    }

    public function test_registration_is_not_attendance_and_missing_contract_fails_closed(): void
    {
        $this->app->instance(VisitorAdmissionSource::class,new UnavailableVisitorAdmissionSource);
        $this->report()->assertOk()->assertJsonPath('available',false)->assertJsonPath('metrics.registered',1)->assertJsonPath('metrics.verified_visitors',null)->assertJsonPath('metrics.entry_events',null)->assertJsonPath('metrics.not_yet_checked_in',null);
        $this->rejected(fn()=>$this->receive($this->evidence()),503);
        $this->assertDatabaseCount('visitor_admission_inbox',0);
        $this->assertDatabaseCount('visitor_admissions',0);
        $this->report('&checked=no')->assertUnprocessable();
    }

    public function test_durable_acceptance_replay_reentry_and_exits_have_correct_metrics(): void
    {
        $e = $this->evidence(); $id = $this->receive($e);
        $this->assertDatabaseCount('visitor_admissions',0);
        $this->assertSame($id,$this->receive($e));
        app(VisitorAttendance::class)->process($id); app(VisitorAttendance::class)->process($id);
        $this->process($this->evidence(['occurred_at'=>'2027-01-02T11:00:00Z']));
        $this->process($this->evidence(['action'=>'exit','occurred_at'=>'2027-01-02T12:00:00Z']));
        $this->assertDatabaseCount('visitor_admissions',3); $this->assertDatabaseCount('visitor_identity_mappings',1);
        $this->report()->assertOk()->assertJsonPath('metrics.verified_visitors',1)->assertJsonPath('metrics.entry_events',2)->assertJsonPath('metrics.not_yet_checked_in',0);
        $this->assertStringNotContainsString('synthetic-person',DB::table('visitor_identity_mappings')->value('external_identity'));
        $this->assertStringNotContainsString('synthetic-person',DB::table('visitor_admission_inbox')->value('evidence'));
        $this->rejected(fn()=>$this->receive(array_replace($e,['action'=>'exit'])),409);
    }

    public function test_cancellation_blocks_future_entry_and_preserves_historical_admission(): void
    {
        $this->process($this->evidence());
        DB::table('intake_submissions')->where('id',$this->visitor)->update(['status'=>'cancelled']);
        $id = $this->process($this->evidence(['occurred_at'=>'2027-01-02T13:00:00Z']));
        $this->assertDatabaseHas('visitor_admission_inbox',['id'=>$id,'state'=>'exception','reason'=>'registration_ineligible']);
        $this->assertDatabaseCount('visitor_admissions',1);
        $this->report()->assertJsonPath('metrics.registered',0)->assertJsonPath('metrics.verified_visitors',1);
        config(['visitor_attendance.enabled'=>false]);
        $this->report()->assertJsonPath('metrics.verified_visitors',null)->assertJsonPath('data.0.entry_count',1);
    }

    public function test_wrong_event_missing_mapping_legacy_and_date_policy_never_create_admission(): void
    {
        $copy=(array)DB::table('exhibitions')->find($this->event);unset($copy['id']);
        $other=DB::table('exhibitions')->insertGetId($copy);
        $id=$this->process($this->evidence(['exhibition_id'=>$other]));
        $this->assertDatabaseHas('visitor_admission_inbox',['id'=>$id,'state'=>'exception','reason'=>'unmapped_identity']);
        foreach ([['source_id'=>(string)Str::uuid()],['source_id'=>null],['site'=>'different-site'],['occurred_at'=>'2027-01-01T09:00:00Z']] as $change) {
            $id=$this->process($this->evidence($change));
            $this->assertDatabaseHas('visitor_admission_inbox',['id'=>$id,'state'=>'exception']);
        }
        DB::table('intake_submissions')->where('id',$this->visitor)->update(['visitor_registration_version'=>null,'status'=>'confirmed']);
        $this->process($this->evidence()); $this->assertDatabaseCount('visitor_admissions',0);
    }

    public function test_authentication_tampering_and_unknown_fields_cannot_write_evidence(): void
    {
        $this->rejected(fn()=>app(VisitorAttendance::class)->receive('{}',['proof'=>'forged']),401);
        try { $this->receive($this->evidence(['qr_secret'=>'do-not-store'])); $this->fail(); }
        catch (HttpException $e) { $this->assertSame(422,$e->getStatusCode()); }
        $this->rejected(fn()=>app(VisitorAttendance::class)->receive(str_repeat('x',16385),[]),413);
        $this->assertDatabaseCount('visitor_admission_inbox',0);
    }

    public function test_outage_retry_is_durable_bounded_and_does_not_fabricate_attendance(): void
    {
        $this->source->online=false; $id=$this->process($this->evidence());
        $this->assertDatabaseHas('visitor_admission_inbox',['id'=>$id,'state'=>'pending','attempts'=>1,'reason'=>'provider_unavailable']);
        app(VisitorAttendance::class)->process($id);
        $this->assertDatabaseHas('visitor_admission_inbox',['id'=>$id,'attempts'=>1]);
        $this->assertDatabaseCount('visitor_admissions',0);
        $this->travel(2)->minutes(); $this->source->online=true; app(VisitorAttendance::class)->process($id);
        $this->assertDatabaseHas('visitor_admission_inbox',['id'=>$id,'state'=>'processed','attempts'=>2]);
        $this->source->valid=false; $id=$this->process($this->evidence());
        $this->assertDatabaseHas('visitor_admission_inbox',['id'=>$id,'state'=>'exception','reason'=>'verification_failed']);
        $this->assertDatabaseCount('visitor_admissions',1);
    }

    public function test_out_of_order_entries_preserve_provider_time_and_cairo_day(): void
    {
        $this->process($this->evidence(['occurred_at'=>'2027-01-02T11:00:00Z']));
        $this->process($this->evidence(['occurred_at'=>'2027-01-01T23:30:00Z']));
        $this->report('&day=2027-01-02')->assertJsonPath('metrics.verified_visitors',1)->assertJsonPath('metrics.entry_events',2)->assertJsonPath('data.0.first_entry_at','2027-01-01 23:30:00.000000');
        $this->assertSame(['2027-01-02'],DB::table('visitor_admissions')->distinct()->pluck('local_day')->all());
    }

    public function test_corrupted_evidence_and_exhausted_retries_never_become_verified(): void
    {
        $id=$this->receive($this->evidence());
        DB::table('visitor_admission_inbox')->where('id',$id)->update(['payload_hash'=>str_repeat('0',64)]);
        app(VisitorAttendance::class)->process($id);
        $this->assertDatabaseHas('visitor_admission_inbox',['id'=>$id,'state'=>'exception','reason'=>'evidence_integrity_failure']);
        $this->source->online=false;$id=$this->receive($this->evidence());
        for ($i=0;$i<5;$i++) { app(VisitorAttendance::class)->process($id);$this->travel(16)->minutes(); }
        $this->assertDatabaseHas('visitor_admission_inbox',['id'=>$id,'state'=>'exception','attempts'=>5,'reason'=>'retry_exhausted']);
        $this->assertDatabaseCount('visitor_admissions',0);
    }

    public function test_identity_ownership_conflict_is_not_silently_remapped(): void
    {
        $this->process($this->evidence());
        $uuid=(string)Str::uuid();
        $copy=(array)DB::table('intake_submissions')->find($this->visitor); unset($copy['id']); $copy['source_id']=$uuid;
        DB::table('intake_submissions')->insert($copy);
        $id=$this->process($this->evidence(['source_id'=>$uuid]));
        $this->assertDatabaseHas('visitor_admission_inbox',['id'=>$id,'reason'=>'identity_ownership_conflict']);
        $this->assertDatabaseCount('visitor_admissions',1); $this->assertDatabaseCount('visitor_identity_mappings',1);
    }

    public function test_scope_export_and_reconciliation_permissions_are_enforced(): void
    {
        $id=$this->process($this->evidence(['source_id'=>null]));
        $this->getJson('/api/intake/attendance?exhibition_id='.$this->event)->assertUnauthorized();
        $u=User::factory()->create(['role'=>'support','status'=>'active','authorization_scoped'=>true,'record_scope'=>'own']);
        foreach (['visitors.view','visitors.attendance.view','visitors.attendance.reconcile'] as $permission) {
            DB::table('user_permission_overrides')->insert(['user_id'=>$u->id,'permission'=>$permission,'allowed'=>true,'granted_by'=>$this->admin->id]);
        }
        $this->actingAs($u)->getJson('/api/intake/attendance?exhibition_id='.$this->event)->assertNotFound();
        DB::table('exhibition_user')->insert(['user_id'=>$u->id,'exhibition_id'=>$this->event,'granted_by'=>$this->admin->id]);
        app(SessionRevocation::class)->revoke($u->id);$u->refresh();$this->actingAs($u);
        $this->getJson('/api/intake/attendance?exhibition_id='.$this->event)->assertOk()->assertJsonPath('total',0);
        $this->getJson('/api/intake/attendance/visitors/'.$this->visitor)->assertNotFound();
        $this->getJson('/api/intake/attendance/exceptions?exhibition_id='.$this->event)->assertForbidden();
        $this->postJson('/api/intake/attendance/export',['exhibition_id'=>$this->event])->assertForbidden();
        $this->postJson('/api/intake/attendance/reviews/'.$id,['decision'=>'retry','reason'=>'Synthetic exact identity review'])->assertForbidden();
        DB::table('intake_submissions')->where('id',$this->visitor)->update(['assigned_user_id'=>$u->id]);
        $this->getJson('/api/intake/attendance?exhibition_id='.$this->event)->assertJsonPath('total',1);
        $this->actingAs($this->admin)->postJson('/api/intake/attendance/reviews/'.$id,['decision'=>'retry','reason'=>'Synthetic exact identity review'])->assertOk()->assertJsonPath('state','pending');
        $this->assertDatabaseCount('visitor_admission_reviews',1); $this->assertDatabaseCount('visitor_admissions',0);
        app(VisitorAttendance::class)->process($id);
        $this->assertDatabaseHas('visitor_admission_inbox',['id'=>$id,'state'=>'exception','reason'=>'unmapped_identity']);
    }

    public function test_venue_evidence_does_not_change_finance_booths_sponsors_or_b2b(): void
    {
        $this->travelTo(now()->setDate(2026,12,4)->setTime(12,0));
        $fixture=\Tests\Support\B2BFixture::create();
        app(\App\Services\B2BScheduler::class)->schedule(\Tests\Support\B2BFixture::booking($fixture,0),$fixture['user']);
        $this->travelTo(now()->setDate(2027,1,2)->setTime(18,0));
        $tables=['clients','deals','booths','payments','payment_schedules','invoices','commissions','sponsor_deliverables','b2b_meetings','b2b_meeting_attendance'];
        $before=[]; foreach ($tables as $table) { $before[$table]=DB::table($table)->get()->toJson(); }
        $this->process($this->evidence());
        foreach ($tables as $table) { $this->assertSame($before[$table],DB::table($table)->get()->toJson(),$table); }
        $this->assertSame('registered',DB::table('intake_submissions')->where('id',$this->visitor)->value('status'));
    }
}
