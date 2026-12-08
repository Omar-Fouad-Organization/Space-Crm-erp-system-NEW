<?php
namespace Tests\Feature;
use App\Services\{AccountingHistoricalCommissions,AccountingLedger,CommissionLedger,WorkflowService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\HistoricalCommissionFixture;
use Tests\TestCase;

class AccountingHistoricalCommissionsTest extends TestCase
{
 use RefreshDatabase;
 protected function setUp():void{parent::setUp();\Illuminate\Support\Carbon::setTestNow('2026-12-08 12:00:00');}
 protected function tearDown():void{try{parent::tearDown();}finally{\Illuminate\Support\Carbon::setTestNow();}}
 private function book(HistoricalCommissionFixture $f):void{
    $s=app(AccountingHistoricalCommissions::class);foreach(DB::table('accounting_historical_commission_effects')->orderBy('id')->get()as$e){if(DB::table('accounting_historical_commission_bookings')->where('effect_id',$e->id)->where('status','posted')->exists())continue;
        $input=['effect_id'=>$e->id,'command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'accounting_date'=>'2026-12-08','reason'=>'Synthetic existing lot event independently reviewed for GL'];$prior=DB::table('accounting_historical_commission_bookings')->where('effect_id',$e->id)->where('status','prepared')->first();$b=$prior?->id??$s->prepare($f->entity,$input,$f->maker);if(!$prior)$this->assertSame($b,$s->prepare($f->entity,$input,$f->maker));$j=DB::table('accounting_historical_commission_bookings')->find($b)->journal_id;$l=app(AccountingLedger::class);$status=DB::table('accounting_journals')->find($j)->status;if($status==='draft')$l->transition($f->entity,$j,'submit',$f->maker);if(in_array($status,['draft','submitted']))$l->transition($f->entity,$j,'approve',$f->reviewer);$l->transition($f->entity,$j,'post',$f->maker);$l->transition($f->entity,$j,'post',$f->maker);
    }
 }
 private function balances(HistoricalCommissionFixture $f):array{return collect(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['data'])->pluck('balance','code')->all();}
 public function test_original_lots_policy_and_paid_history_are_preserved_and_future_payout_refund_and_recovery_reconcile_to_gl():void{
    $f=new HistoricalCommissionFixture;$before=[];foreach(['clients','deals','payments','invoices','commissions','commission_accounts','commission_policy_versions','commission_ledger_entries','commission_actions']as$t)$before[$t]=DB::table($t)->orderBy('id')->get()->toJson();$f->adopt();foreach($before as$t=>$hash)$this->assertSame($hash,DB::table($t)->orderBy('id')->get()->toJson(),$t);
    $tb=$this->balances($f);$this->assertSame('-150.00',$tb['2410']);$this->assertSame('150.00',$tb['5310']);$this->assertSame(0,DB::table('accounting_historical_commission_effects')->count());
    $f->command('approve','50');$f->command('payout','100');$this->book($f);$this->assertSame('-50.00',$this->balances($f)['2410']);
    $r=app(WorkflowService::class)->request(['kind'=>'refund','deal_id'=>$f->deal,'payment_id'=>$f->originalPayment,'amount'=>'2280','reason'=>'Synthetic executed original receipt return after GL cutover'],$f->maker);app(WorkflowService::class)->review($r['id'],['decision'=>'approved','review_note'=>'Synthetic verified customer return against original receipt'],$f->reviewer);$this->book($f);
    $tb=$this->balances($f);$this->assertSame('0.00',$tb['2410']);$this->assertSame('50.00',$tb['1310']);$this->assertSame('50.00',$tb['5310']);
    $f->command('recovery','50');$this->book($f);$tb=$this->balances($f);$this->assertSame('950.00',$tb['1010']);$this->assertSame('0.00',$tb['1310']);
    $lots=app(CommissionLedger::class)->lots($f->commissionAccount);$this->assertSame(0,array_sum(array_column($lots,'clawback')));$this->assertSame(0,array_sum(array_column($lots,'outstanding')));$this->assertSame(3,DB::table('accounting_historical_commission_effects')->count());
    foreach(['commissions','commission_accounts','commission_policy_versions','payments','invoices','deals']as$t)$this->assertSame($before[$t],DB::table($t)->orderBy('id')->get()->toJson(),$t.' original business/policy rows');
 }
 public function test_overpaid_opening_is_not_netted_against_new_lot_entitlements_and_old_cash_is_never_replayed():void{
    $f=new HistoricalCommissionFixture(true);$f->adopt();$this->assertSame('350.00',$this->balances($f)['1310']);$old=DB::table('commission_ledger_entries')->where('kind','opening')->first();app(AccountingHistoricalCommissions::class)->capture(app(CommissionLedger::class)->account($f->deal),$old->id);$this->assertSame(0,DB::table('accounting_historical_commission_effects')->count());
    $f->payment('6840');$this->book($f);$f->command('approve','100');$f->command('payout','100');$f->command('recovery','100');$this->book($f);
    $tb=$this->balances($f);$this->assertSame('-250.00',$tb['2410']);$this->assertSame('250.00',$tb['1310']);$this->assertSame('500.00',$tb['1010']);$this->assertSame('500.00',$tb['5310']);
    $lots=app(CommissionLedger::class)->lots($f->commissionAccount);$this->assertSame(25000,array_sum(array_column($lots,'outstanding')));$this->assertSame(25000,array_sum(array_column($lots,'clawback')));
 }
 public function test_changed_commission_command_and_wrong_opening_amount_block_adoption_without_touching_entitlements():void{
    $f=new HistoricalCommissionFixture;$root=$f->prepareOpening();$j=DB::table('accounting_opening_postings')->find($root)->journal_id;$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
    $f->command('approve','50');$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertConflict();$this->assertSame(0,DB::table('accounting_historical_commission_profiles')->count());$this->assertNull(DB::table('accounting_entities')->find($f->entity)->cutover_date);
 }
 public function test_feature_off_freezes_existing_payouts_and_native_writes_but_retains_history():void{
    $f=new HistoricalCommissionFixture;$f->adopt();config(['accounting.historical_commissions_enabled'=>false]);$this->actingAs($f->maker)->getJson('/api/accounting/'.$f->entity.'/historical-commissions')->assertOk()->assertJsonPath('enabled',false)->assertJsonCount(1,'profiles');
    $v=['kind'=>'payout','account_id'=>$f->commissionAccount,'salesperson_id'=>$f->maker->id,'amount'=>'10','idempotency_key'=>(string)Str::uuid(),'reason'=>'Synthetic feature-disabled payout attempt','method'=>'bank_transfer','reference'=>'SYNTH-DISABLED-PAYOUT','paid_date'=>'2026-12-08'];$this->postJson('/api/commission-ledger/requests',$v)->assertStatus(503);
    $this->postJson('/api/records/payments',['name'=>'Synthetic disabled financial source write','payment_schedule_id'=>$f->schedule,'amount'=>'10','method'=>'cash','paid_date'=>'2026-12-08'])->assertStatus(503);$this->assertSame(0,DB::table('accounting_historical_commission_effects')->count());
 }
 public function test_exact_opening_amounts_and_compensation_visibility_are_enforced_server_side():void{
    $f=new HistoricalCommissionFixture;$v=$f->reviewInput;$v['lines'][0]['credit']='149';$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/cutover-reviews',$v)->assertUnprocessable();$this->assertDatabaseCount('accounting_cutover_reviews',0);
    $outsider=\App\Models\User::factory()->create(['role'=>'sales','status'=>'active']);$this->actingAs($outsider)->getJson('/api/accounting/'.$f->entity.'/historical-commissions')->assertForbidden();
    $this->assertDatabaseCount('accounting_historical_commission_profiles',0);
 }
 public function test_cancelled_unposted_booking_preserves_source_and_rebinds_once_and_cannot_reject_or_reverse_source_gl():void{
    $f=new HistoricalCommissionFixture;$f->adopt();$f->command('payout','50');$s=app(AccountingHistoricalCommissions::class);$effect=DB::table('accounting_historical_commission_effects')->firstOrFail();$v=['effect_id'=>$effect->id,'command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'accounting_date'=>'2026-12-08','reason'=>'Synthetic payout independently matched to actual bank evidence'];$b=$s->prepare($f->entity,$v,$f->maker);$j=DB::table('accounting_historical_commission_bookings')->find($b)->journal_id;
    $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/historical-commissions/bookings/'.$b.'/cancel',['reason'=>'Synthetic own compensation cancellation attempt'])->assertForbidden();
    $s->cancel($f->entity,$b,['reason'=>'Synthetic reviewer requests correction to booking evidence'],$f->reviewer);$this->assertSame('voided',DB::table('accounting_journals')->find($j)->status);$this->assertSame(1,DB::table('accounting_historical_commission_effects')->count());$v['command_key']=(string)Str::uuid();$b2=$s->prepare($f->entity,$v,$f->maker);$this->assertNotSame($b,$b2);$this->book($f);$j2=DB::table('accounting_historical_commission_bookings')->find($b2)->journal_id;
    $this->actingAs($f->reviewer)->postJson('/api/accounting/'.$f->entity.'/journals/'.$j2.'/reversal',['period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-08','accounting_date'=>'2026-12-08','command_key'=>(string)Str::uuid(),'reason'=>'Synthetic generic reversal would lose commission source'])->assertUnprocessable()->assertJsonPath('message','A sales source requires a reconciled credit/refund workflow; a manual GL reversal cannot change customer balances.');$this->assertSame('950.00',$this->balances($f)['1010']);
 }
 public function test_fifo_and_disabled_posting_roll_back_all_employee_control_proofs():void{
    $f=new HistoricalCommissionFixture;$f->adopt();$f->command('payout','50');$f->command('payout','50');$s=app(AccountingHistoricalCommissions::class);$ids=[];foreach(DB::table('accounting_historical_commission_effects')->orderBy('id')->get()as$e){$b=$s->prepare($f->entity,['effect_id'=>$e->id,'command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'accounting_date'=>'2026-12-08','reason'=>'Synthetic exact bank settlement reviewed before posting'],$f->maker);$j=DB::table('accounting_historical_commission_bookings')->find($b)->journal_id;$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);$ids[]=$j;}
    $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$ids[1].'/post')->assertConflict();$this->assertSame(1,DB::table('accounting_historical_commission_entries')->count());
    config(['accounting.posting_enabled'=>false]);$this->postJson('/api/accounting/'.$f->entity.'/journals/'.$ids[0].'/post')->assertStatus(503);$this->assertSame(1,DB::table('accounting_historical_commission_entries')->count());config(['accounting.posting_enabled'=>true]);$this->book($f);$this->assertSame('900.00',$this->balances($f)['1010']);$this->assertSame(3,DB::table('accounting_historical_commission_entries')->count());
 }
 public function test_finance_owner_cannot_review_their_own_compensation_even_when_another_person_prepares_it():void{
    $f=new HistoricalCommissionFixture;DB::table('accounting_entities')->where('id',$f->entity)->update(['finance_owner_id'=>$f->maker->id]);$s=app(\App\Services\AccountingCutoverReview::class);$r=$s->prepare($f->entity,$f->reviewInput,$f->reviewer);
    $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/cutover-reviews/'.$r.'/review')->assertForbidden();$this->assertSame('draft',DB::table('accounting_cutover_reviews')->find($r)->status);
 }
 public function test_beneficiary_cannot_approve_another_creators_payout_journal_and_duplicate_effect_is_conflict():void{
    $f=new HistoricalCommissionFixture;$f->adopt();$f->command('payout','50');$s=app(AccountingHistoricalCommissions::class);$e=DB::table('accounting_historical_commission_effects')->firstOrFail();$v=['effect_id'=>$e->id,'command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'accounting_date'=>'2026-12-08','reason'=>'Synthetic finance-prepared employee payout evidence'];$b=$s->prepare($f->entity,$v,$f->reviewer);$j=DB::table('accounting_historical_commission_bookings')->find($b)->journal_id;app(AccountingLedger::class)->transition($f->entity,$j,'submit',$f->reviewer);
    $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/approve')->assertForbidden();$v['command_key']=(string)Str::uuid();$this->postJson('/api/accounting/'.$f->entity.'/historical-commissions/bookings',$v)->assertConflict();$this->assertSame('submitted',DB::table('accounting_journals')->find($j)->status);$this->assertSame(1,DB::table('accounting_historical_commission_bookings')->count());
 }
 public function test_reconciled_history_is_immutable_and_populated_migration_rollback_refuses_to_discard_it():void{
    $f=new HistoricalCommissionFixture;$f->adopt();$p=DB::table('accounting_historical_commission_profiles')->firstOrFail();try{DB::table('accounting_historical_commission_profiles')->where('id',$p->id)->update(['snapshot_sha256'=>str_repeat('0',64)]);$this->fail('Immutable original evidence was changed.');}catch(\Illuminate\Database\QueryException $e){$this->assertSame('45000',$e->errorInfo[0]);}
    $m=require database_path('migrations/2026_12_08_000009_accounting_historical_commissions.php');try{$m->down();$this->fail('Populated commission reconciliation was dropped.');}catch(\RuntimeException $e){$this->assertStringContainsString('Retain reconciled commission history',$e->getMessage());}$this->assertSame($p->snapshot_sha256,DB::table('accounting_historical_commission_profiles')->find($p->id)->snapshot_sha256);
 }
 public function test_post_cutover_adjustments_use_cairo_financial_day_across_the_utc_boundary():void{
    $f=new HistoricalCommissionFixture;$f->adopt();\Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-12-08 22:30:00','UTC'));try{$s=app(WorkflowService::class);$r=$s->request(['kind'=>'refund','deal_id'=>$f->deal,'payment_id'=>$f->originalPayment,'amount'=>'2280','reason'=>'Synthetic after-midnight Cairo original receipt return'],$f->maker);$s->review($r['id'],['decision'=>'approved','review_note'=>'Synthetic verified local financial day and receipt evidence'],$f->reviewer);$this->assertSame('2026-12-09',DB::table('accounting_historical_commission_effects')->firstOrFail()->effective_date);}finally{\Illuminate\Support\Carbon::setTestNow();}
 }
}
