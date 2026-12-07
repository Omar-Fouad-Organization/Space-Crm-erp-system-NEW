<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\{VisitorTickets,IntakePayload};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Crypt,Http};
use Illuminate\Support\Str;
use Tests\TestCase;

class VisitorTicketTest extends TestCase
{
    use RefreshDatabase;
    private User $admin;private int $event;private int $visitor;private string $source;
    protected function setUp(): void
    {
        parent::setUp();$this->travelTo(now()->setDate(2027,1,2)->setTime(10,0));
        config(['authorization.enabled'=>true,'intake.enabled'=>true,'intake.site'=>'green-life-expo','visitor_tickets.enabled'=>true,'visitor_tickets.gate_enabled'=>true,'visitor_attendance.enabled'=>true,
            'intake.key'=>str_repeat('k',40),'intake.peer_url'=>'http://127.0.0.1:19999','intake.role'=>'erp','intake.peer'=>'website','intake.key_id'=>'synthetic']);
        $this->admin=User::factory()->create(['role'=>'super_admin','status'=>'active']);
        $this->event=DB::table('exhibitions')->insertGetId(['name'=>'Synthetic QR event','start_date'=>'2027-01-01','end_date'=>'2027-01-03','location'=>'Synthetic','currency'=>'EGP','status'=>'planning','created_by'=>$this->admin->id]);config(['intake.exhibition_id'=>$this->event]);
        DB::table('registration_controls')->insert(['site'=>'green-life-expo','exhibition_id'=>$this->event,'type'=>'visitor','dates_approved'=>true,'visit_dates'=>json_encode(['2027-01-02','2027-01-03']),'timezone'=>'Africa/Cairo','updated_by'=>$this->admin->id]);
        DB::table('visitor_ticket_policies')->insert(['exhibition_id'=>$this->event,'enabled'=>true,'allow_reentry'=>true,'delivery_enabled'=>false,'approved_by'=>$this->admin->id,'reason'=>'Synthetic fixture event approval','created_at'=>now(),'updated_at'=>now()]);
        $this->source=(string)Str::uuid();$this->visitor=DB::table('intake_submissions')->insertGetId(['source_id'=>$this->source,'source_system'=>'green-life-website','site'=>'green-life-expo','source_form'=>'visitor','type'=>'visitor',
            'exhibition_id'=>$this->event,'original_payload'=>Crypt::encryptString('{}'),'source_hash'=>str_repeat('0',64),'name'=>'Synthetic visitor','email'=>'synthetic@example.test','country'=>'Egypt','language'=>'ar','submitted_at'=>now()->subDay(),
            'status'=>'registered','visitor_registration_version'=>1,'visitor_visit_date'=>'2027-01-02']);
        Http::preventStrayRequests();$this->proof();
    }
    private function proof(bool $eligible=true): void
    {Http::swap(new \Illuminate\Http\Client\Factory);Http::preventStrayRequests();Http::fake(['http://127.0.0.1:19999/*'=>fn()=>Http::response(['source_id'=>$this->source,'site'=>'green-life-expo','exhibition_id'=>$this->event,'source_hash'=>str_repeat('0',64),'eligible'=>$eligible,'visit_date'=>'2027-01-02'])]);}
    private function issue(): array {return app(VisitorTickets::class)->issue('green-life-expo',$this->event,$this->source);}
    private function scan(string $token,array $extra=[])
    {return $this->actingAs($this->admin)->postJson('/api/intake/gate/scan',['request_id'=>(string)Str::uuid(),'exhibition_id'=>$this->event,'credential'=>$token,'device_reference'=>'synthetic-gate-device',...$extra]);}
    private function rejected(callable $fn,int $code): void
    {try{$fn();$this->fail('Expected rejection');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){$this->assertSame($code,$e->getStatusCode());}}
    public function test_issuance_is_private_idempotent_and_never_counts_as_attendance(): void
    {
        $one=$this->issue();$two=$this->issue();$this->assertSame($one['credential'],$two['credential']);$this->assertStringStartsWith('GLV1.',$one['credential']);
        $this->assertStringNotContainsString('synthetic',$one['credential']);$this->assertStringContainsString('<svg',$one['qr_svg']);
        $row=DB::table('visitor_qr_tickets')->first();$this->assertSame(hash('sha256',$one['credential']),$row->token_hash);$this->assertNotSame($one['credential'],$row->encrypted_token);
        $this->assertDatabaseCount('visitor_qr_tickets',1);$this->assertDatabaseCount('visitor_admissions',0);
    }
    public function test_event_mail_approval_never_automatically_enrolls_older_registrations_for_email(): void
    {
        DB::table('visitor_ticket_policies')->update(['delivery_enabled'=>true,'automatic_delivery_from'=>now()]);
        $this->assertTrue($this->issue()['delivery_allowed']);$this->assertFalse($this->issue()['automatic_delivery_allowed']);
        DB::table('intake_submissions')->where('id',$this->visitor)->update(['submitted_at'=>now()]);
        $this->assertTrue($this->issue()['automatic_delivery_allowed']);$this->assertDatabaseCount('visitor_admissions',0);
    }

    public function test_scanning_twice_and_same_command_replay_create_one_verified_entry(): void
    {
        $t=$this->issue();$id=(string)Str::uuid();$this->scan($t['credential'],['request_id'=>$id])->assertOk()->assertJsonPath('result','accepted')->assertJsonPath('entry_sequence',1);
        $this->scan($t['credential'],['request_id'=>$id])->assertOk()->assertJsonPath('replayed',true);
        $this->scan($t['credential'])->assertOk()->assertJsonPath('result','already_entered')->assertJsonPath('admitted',false);
        $this->assertDatabaseCount('visitor_admissions',1);$this->assertDatabaseCount('visitor_identity_mappings',1);
        $this->assertSame('greenlife-first-party',DB::table('visitor_admissions')->value('source'));
        $this->assertStringNotContainsString($t['credential'],DB::table('visitor_gate_scans')->get()->toJson());
        $this->assertStringNotContainsString($t['credential'],DB::table('visitor_admission_inbox')->get()->toJson());
    }
    public function test_reviewed_reentry_preserves_daily_and_event_uniques(): void
    {
        $t=$this->issue();$this->scan($t['credential'])->assertOk();$this->travel(2)->minutes();
        $this->scan($t['credential'],['reentry'=>true,'reason'=>'Synthetic identity and reentry policy checked'])->assertOk()->assertJsonPath('entry_sequence',2);
        $this->getJson('/api/intake/attendance?exhibition_id='.$this->event)->assertOk()->assertJsonPath('metrics.verified_visitors',1)->assertJsonPath('metrics.entry_events',2);
        $this->getJson('/api/intake/attendance?exhibition_id='.$this->event.'&day=2027-01-02')->assertOk()->assertJsonPath('metrics.verified_visitors',1)->assertJsonPath('metrics.entry_events',2);
    }
    public function test_reentry_requires_reason_policy_and_permission_and_has_no_rapid_double_entry(): void
    {
        $t=$this->issue();$this->scan($t['credential'])->assertOk();
        $this->scan($t['credential'],['reentry'=>true])->assertUnprocessable();
        $this->scan($t['credential'],['reentry'=>true,'reason'=>'Synthetic rapid duplicate reentry'])->assertOk()->assertJsonPath('result','already_entered');
        $this->travel(2)->minutes();DB::table('visitor_ticket_policies')->update(['allow_reentry'=>false]);
        $this->scan($t['credential'],['reentry'=>true,'reason'=>'Synthetic unapproved reentry policy'])->assertOk()->assertJsonPath('result','reentry_not_approved');$this->assertDatabaseCount('visitor_admissions',1);
    }
    public function test_cancellation_and_withdrawal_before_outbox_delivery_are_not_admission(): void
    {
        $t=$this->issue();$this->proof(false);$this->scan($t['credential'])->assertOk()->assertJsonPath('result','source_registration_ineligible');
        DB::table('intake_submissions')->where('id',$this->visitor)->update(['status'=>'cancelled']);$this->proof();
        $this->scan($t['credential'])->assertOk()->assertJsonPath('result','registration_ineligible');$this->assertDatabaseCount('visitor_admissions',0);
        $this->rejected(fn()=>$this->issue(),409);
    }
    public function test_revocation_and_rotation_invalidate_previous_credential_without_erasing_history(): void
    {
        $old=$this->issue();$v=DB::table('intake_submissions')->find($this->visitor);$s=app(VisitorTickets::class);
        $s->change($v,$this->admin,'revoke','Synthetic security revocation');$this->scan($old['credential'])->assertOk()->assertJsonPath('result','revoked_or_expired');$this->rejected(fn()=>$this->issue(),410);
        $s->change($v,$this->admin,'rotate','Synthetic reviewed replacement');$new=$this->issue();$this->assertNotSame($old['credential'],$new['credential']);$this->assertSame(2,$new['version']);
        $this->scan($old['credential'])->assertOk()->assertJsonPath('admitted',false);$this->scan($new['credential'])->assertOk()->assertJsonPath('admitted',true);$this->assertDatabaseCount('visitor_qr_tickets',2);
    }
    public function test_invalid_random_token_and_expiry_never_admit(): void
    {
        $this->scan('not-a-valid-ticket')->assertOk()->assertJsonPath('result','invalid_credential');$t=$this->issue();DB::table('visitor_qr_tickets')->update(['expires_at'=>now()->subSecond()]);
        $this->scan($t['credential'])->assertOk()->assertJsonPath('result','revoked_or_expired');$this->assertDatabaseCount('visitor_admissions',0);
    }
    public function test_wrong_event_or_day_are_rejected_without_changing_registration(): void
    {
        $t=$this->issue();$this->scan($t['credential'],['exhibition_id'=>$this->event+999])->assertNotFound();
        $this->travelTo(now()->setDate(2027,1,1));$this->scan($t['credential'])->assertOk()->assertJsonPath('result','wrong_day');
        $this->assertSame('registered',DB::table('intake_submissions')->find($this->visitor)->status);$this->assertDatabaseCount('visitor_admissions',0);
    }
    public function test_missing_online_source_fails_closed_and_never_accepts_a_manual_bypass(): void
    {
        $t=$this->issue();Http::swap(new \Illuminate\Http\Client\Factory);Http::fake(['*'=>fn()=>throw new \RuntimeException('Synthetic unavailable source')]);
        $this->scan($t['credential'])->assertStatus(503);$this->assertDatabaseCount('visitor_admissions',0);
    }
    public function test_staff_without_permission_and_anonymous_visitors_cannot_scan(): void
    {
        $t=$this->issue();$staff=User::factory()->create(['role'=>'sales','status'=>'active']);$payload=['request_id'=>(string)Str::uuid(),'exhibition_id'=>$this->event,'credential'=>$t['credential'],'device_reference'=>'synthetic-device'];
        $this->actingAs($staff)->postJson('/api/intake/gate/scan',$payload)->assertForbidden();
        auth()->forgetGuards();$this->flushSession();$this->postJson('/api/intake/gate/scan',$payload)->assertUnauthorized();$this->assertDatabaseCount('visitor_admissions',0);
    }
    public function test_scanner_grant_does_not_bypass_exhibition_record_or_manual_reentry_permissions(): void
    {
        $t=$this->issue();$u=User::factory()->create(['role'=>'support','status'=>'active','authorization_scoped'=>true,'record_scope'=>'own','all_exhibitions'=>false]);
        foreach(['visitors.view','visitors.gate.scan']as$p)DB::table('user_permission_overrides')->insert(['user_id'=>$u->id,'permission'=>$p,'allowed'=>true,'granted_by'=>$this->admin->id]);
        $payload=['request_id'=>(string)Str::uuid(),'exhibition_id'=>$this->event,'credential'=>$t['credential'],'device_reference'=>'synthetic-scoped-device'];
        $this->actingAs($u)->postJson('/api/intake/gate/scan',$payload)->assertNotFound();
        DB::table('exhibition_user')->insert(['user_id'=>$u->id,'exhibition_id'=>$this->event,'granted_by'=>$this->admin->id]);app(\App\Services\SessionRevocation::class)->revoke($u->id);$u->refresh();
        $this->actingAs($u)->postJson('/api/intake/gate/scan',$payload)->assertNotFound();
        DB::table('intake_submissions')->where('id',$this->visitor)->update(['assigned_user_id'=>$u->id]);
        $this->postJson('/api/intake/gate/scan',$payload)->assertOk()->assertJsonPath('admitted',true);
        $this->postJson('/api/intake/gate/scan',[...$payload,'request_id'=>(string)Str::uuid(),'reentry'=>true,'reason'=>'Synthetic unauthorized reentry request'])->assertForbidden();
        $this->postJson('/api/intake/gate/manual',['request_id'=>(string)Str::uuid(),'exhibition_id'=>$this->event,'submission_id'=>$this->visitor,'device_reference'=>'synthetic-scoped-device','reason'=>'Synthetic unauthorized manual request'])->assertForbidden();
        $this->assertDatabaseCount('visitor_admissions',1);
    }

    public function test_manual_exception_is_explicit_audited_and_uses_the_same_duplicate_and_revocation_rules(): void
    {
        $this->issue();$this->actingAs($this->admin)->postJson('/api/intake/gate/lookup',['exhibition_id'=>$this->event,'email'=>'synthetic@example.test','reason'=>'Synthetic identity lookup evidence'])->assertOk()->assertJsonCount(1,'data');
        $payload=['request_id'=>(string)Str::uuid(),'exhibition_id'=>$this->event,'submission_id'=>$this->visitor,'device_reference'=>'synthetic-device','reason'=>'Synthetic manual identity inspection'];
        $this->postJson('/api/intake/gate/manual',$payload)->assertOk()->assertJsonPath('admitted',true);
        $this->postJson('/api/intake/gate/manual',[...$payload,'request_id'=>(string)Str::uuid()])->assertOk()->assertJsonPath('result','already_entered');
        $this->assertSame('staff_manual_exception',DB::table('visitor_admissions')->value('verification_method'));$this->assertDatabaseHas('visitor_ticket_audits',['action'=>'manual_lookup']);
    }
    public function test_disabled_feature_never_issues_tickets_or_accepts_entries(): void
    {
        config(['visitor_tickets.enabled'=>false]);$this->rejected(fn()=>$this->issue(),503);$this->scan('x')->assertStatus(503);$this->assertDatabaseCount('visitor_qr_tickets',0);
    }
    public function test_request_identity_cannot_be_rebound_and_populated_schema_refuses_down(): void
    {
        $t=$this->issue();$id=(string)Str::uuid();$this->scan($t['credential'],['request_id'=>$id])->assertOk();$this->scan('changed-token',['request_id'=>$id])->assertConflict();
        $migration=require database_path('migrations/2026_12_07_000001_create_first_party_visitor_tickets.php');
        $this->expectException(\RuntimeException::class);$migration->down();
    }
}
