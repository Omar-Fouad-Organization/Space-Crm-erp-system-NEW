<?php
namespace Tests\Feature;
use App\Services\{AccountingLedger,AccountingFx,AccountingCutoverReview,AccountingOpeningPosting};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SalesLedgerFixture;
use Tests\TestCase;

class AccountingOpeningPostingTest extends TestCase
{
 use RefreshDatabase;
 private function fixture(bool $fx=true):array{
    $f=new SalesLedgerFixture(['fx_treasury'=>'weighted_average_net_pnl']);config(['accounting.cutover_review_enabled'=>true,'accounting.historical_opening_enabled'=>true,'accounting.fx_enabled'=>true]);
    DB::table('accounting_entities')->where('id',$f->entity)->update(['cutover_date'=>null,'cutover_approved_at'=>null]);
    $l=app(AccountingLedger::class);$a=[];$profiles=[];$lines=[];
    if($fx){foreach(['USD','EUR']as$i=>$currency){$map=[];foreach(['foreign'=>['asset','debit'],'realized'=>['income','credit'],'unrealized'=>['income','credit']]as$k=>[$type,$normal])$map[$k]=$l->configure($f->entity,'accounts',['code'=>($i?'6':'5').$k,'name'=>'Synthetic '.$currency.' '.$k,'type'=>$type,'normal_balance'=>$normal,'posting'=>true],$f->maker);
        $profile=app(AccountingFx::class)->prepareProfile($f->entity,['command_key'=>(string)Str::uuid(),'currency'=>$currency,'starts_on'=>'2026-12-08','foreign_bank_account_id'=>$map['foreign'],'base_bank_account_id'=>$f->accounts['1010'],'realized_account_id'=>$map['realized'],'unrealized_account_id'=>$map['unrealized'],'reason'=>'Synthetic reviewed historical treasury bank mappings'],$f->maker);app(AccountingFx::class)->approveProfile($f->entity,$profile,$f->reviewer);$profiles[]=$profile;$a[]=$map;
        $lines[]=['source_key'=>$currency.'-BANK','account_id'=>$map['foreign'],'debit'=>'5500','credit'=>'0','fx_profile_id'=>$profile,'foreign_amount'=>'100','historical_cost'=>'5000','carrying_rate'=>'55','rate_date'=>'2026-12-08'];
        $lines[]=['source_key'=>$currency.'-UNREALIZED','account_id'=>$map['unrealized'],'debit'=>'0','credit'=>'500'];
    }}
    $lines[]=['source_key'=>'EGP-BANK','account_id'=>$f->accounts['1010'],'debit'=>'1000','credit'=>'0'];$lines[]=['source_key'=>'CAPITAL','account_id'=>$f->accounts['3100'],'debit'=>'0','credit'=>$fx?'11000':'1000'];
    $review=['command_key'=>(string)Str::uuid(),'cutover_date'=>'2026-12-08','mode'=>'openings_only','statement_reference'=>'Synthetic closing trial balance privately retained','statement_sha256'=>hash('sha256','synthetic closing TB'),'reason'=>'Synthetic reviewed opening balances and forward continuity','lines'=>$lines];
    return [$f,$review,$profiles,$a];
 }
 private function staged(SalesLedgerFixture $f,array $review):array{
    $s=app(AccountingCutoverReview::class);$id=$s->prepare($f->entity,$review,$f->maker);$s->review($f->entity,$id,$f->reviewer);
    $input=['command_key'=>(string)Str::uuid(),'review_id'=>$id,'period_id'=>$f->period,'policy_id'=>$f->policy,'backup_reference'=>'Synthetic isolated schema backup reference','backup_sha256'=>hash('sha256','synthetic backup'),'restore_reference'=>'Synthetic isolated restore rehearsal evidence','restore_sha256'=>hash('sha256','synthetic restore evidence'),'scope_acknowledgment'=>'treasury_and_noncontrol_only'];
    return [$id,$input];
 }
 public function test_opening_initializes_two_fx_banks_and_later_revaluation_settlements_reconcile_without_replaying_history():void{
    [$f,$review,$profiles,$accounts]=$this->fixture();$before=[];foreach(['clients','deals','payments','commissions','payment_schedules']as$t)$before[$t]=DB::table($t)->get()->toJson();
    [$id,$input]=$this->staged($f,$review);$s=app(AccountingOpeningPosting::class);$o=$s->prepare($f->entity,$input,$f->maker);$this->assertSame($o,$s->prepare($f->entity,$input,$f->maker));$j=DB::table('accounting_opening_postings')->find($o)->journal_id;
    $this->assertNull(DB::table('accounting_entities')->find($f->entity)->cutover_date);$this->assertSame(0,DB::table('accounting_fx_entries')->count());$f->post($j);$s->prepare($f->entity,$input,$f->maker);
    $this->assertSame('posted',DB::table('accounting_opening_postings')->find($o)->status);$this->assertSame('2026-12-08',DB::table('accounting_entities')->find($f->entity)->cutover_date);$this->assertSame(2,DB::table('accounting_fx_entries')->where('journal_id',$j)->count());
    $fx=app(AccountingFx::class);$this->assertSame(['foreign_minor'=>10000,'cost_minor'=>500000,'carrying_minor'=>550000,'last_date'=>'2026-12-08'],$fx->state($profiles[0]));
    foreach([['settlement','56','40'],['revaluation','48',null],['settlement','49','60']]as[$kind,$rate,$amount]){
        $v=['command_key'=>(string)Str::uuid(),'profile_id'=>$profiles[0],'kind'=>$kind,'rate'=>$rate,'rate_date'=>'2026-12-08','document_date'=>'2026-12-08','accounting_date'=>'2026-12-08','period_id'=>$f->period,'policy_id'=>$f->policy,'statement_reference'=>'SYNTH-FORWARD-'.Str::uuid(),'evidence_reference'=>'Synthetic actual forward bank settlement statement','reason'=>'Synthetic post-opening continuity verification'];if($amount!==null)$v['foreign_amount']=$amount;
        $doc=$fx->prepare($f->entity,$v,$f->maker);$f->post($fx->approve($f->entity,$doc,$f->reviewer));
    }
    $this->assertSame(0,$fx->state($profiles[0])['foreign_minor']);$this->assertSame(0,$fx->state($profiles[0])['cost_minor']);$this->assertSame(0,$fx->state($profiles[0])['carrying_minor']);
    $tb=collect(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['data'])->keyBy('id');$this->assertSame('0.00',$tb[$accounts[0]['foreign']]->balance);$this->assertSame('0.00',$tb[$accounts[0]['unrealized']]->balance);$this->assertSame('-180.00',$tb[$accounts[0]['realized']]->balance);
    $this->assertSame('6180.00',$tb[$f->accounts['1010']]->balance);$this->assertSame(1,DB::table('accounting_outbox')->where('journal_id',$j)->count());
    // New funding joins imported cost/carrying at weighted average, without replaying the opening purchase.
    foreach([['purchase','60','100'],['settlement','58','100'],['revaluation','54',null],['settlement','53','100']]as[$kind,$rate,$amount]){
        $v=['command_key'=>(string)Str::uuid(),'profile_id'=>$profiles[1],'kind'=>$kind,'rate'=>$rate,'rate_date'=>'2026-12-08','document_date'=>'2026-12-08','accounting_date'=>'2026-12-08','period_id'=>$f->period,'policy_id'=>$f->policy,'statement_reference'=>'SYNTH-MIXED-'.Str::uuid(),'evidence_reference'=>'Synthetic actual post-opening bank transaction evidence','reason'=>'Synthetic weighted-cost continuity of imported and purchased units'];if($amount!==null)$v['foreign_amount']=$amount;
        $doc=$fx->prepare($f->entity,$v,$f->maker);$f->post($fx->approve($f->entity,$doc,$f->reviewer));
        if($kind==='purchase')$this->assertSame(['foreign_minor'=>20000,'cost_minor'=>1100000,'carrying_minor'=>1150000,'last_date'=>'2026-12-08'],$fx->state($profiles[1]));
    }
    $this->assertSame(['foreign_minor'=>0,'cost_minor'=>0,'carrying_minor'=>0,'last_date'=>'2026-12-08'],$fx->state($profiles[1]));$tb=collect(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['data'])->keyBy('id');
    $this->assertSame('0.00',$tb[$accounts[1]['foreign']]->balance);$this->assertSame('0.00',$tb[$accounts[1]['unrealized']]->balance);$this->assertSame('-100.00',$tb[$accounts[1]['realized']]->balance);$this->assertSame('11280.00',$tb[$f->accounts['1010']]->balance);
    foreach($before as$t=>$snapshot)$this->assertSame($snapshot,DB::table($t)->get()->toJson(),$t);
    $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/opening-postings',[...$input,'command_key'=>(string)Str::uuid()])->assertConflict();
    $this->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/reversal',['command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-08','accounting_date'=>'2026-12-08','reason'=>'Synthetic forbidden historical opening reversal'])->assertUnprocessable();
 }
 public function test_owner_cancel_preserves_evidence_and_releases_unposted_candidate_without_adopting_balances():void{
    [$f,$review]=$this->fixture(false);[$id,$input]=$this->staged($f,$review);$s=app(AccountingOpeningPosting::class);$o=$s->prepare($f->entity,$input,$f->maker);$j=DB::table('accounting_opening_postings')->find($o)->journal_id;
    $reason=['reason'=>'Synthetic mistaken pending opening cancelled by owner'];$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/opening-postings/'.$o.'/cancel',$reason)->assertForbidden();
    $s->cancel($f->entity,$o,$reason,$f->reviewer);$s->cancel($f->entity,$o,$reason,$f->reviewer);$this->assertSame('voided',DB::table('accounting_journals')->find($j)->status);$this->assertNull(DB::table('accounting_entities')->find($f->entity)->cutover_date);
    $replacement=$s->prepare($f->entity,[...$input,'command_key'=>(string)Str::uuid()],$f->maker);$this->assertNotSame($o,$replacement);$f->post(DB::table('accounting_opening_postings')->find($replacement)->journal_id);$this->assertSame(1,DB::table('accounting_journals')->where('status','posted')->count());
 }
 public function test_closed_period_disabled_flags_and_changed_header_fail_atomically():void{
    [$f,$review,$profiles]=$this->fixture();[$id,$input]=$this->staged($f,$review);$s=app(AccountingOpeningPosting::class);$o=$s->prepare($f->entity,$input,$f->maker);$j=DB::table('accounting_opening_postings')->find($o)->journal_id;$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
    config(['accounting.historical_opening_enabled'=>false]);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertStatus(503);$this->getJson('/api/accounting/'.$f->entity.'/cutover-reviews')->assertOk()->assertJsonCount(1,'openings');config(['accounting.historical_opening_enabled'=>true]);
    DB::table('accounting_periods')->where('id',$f->period)->update(['status'=>'closed']);$this->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertUnprocessable();
    $this->assertNull(DB::table('accounting_entities')->find($f->entity)->cutover_date);$this->assertSame(0,DB::table('accounting_fx_entries')->count());$this->assertSame(0,DB::table('accounting_outbox')->count());$this->assertSame('prepared',DB::table('accounting_opening_postings')->find($o)->status);
 }
 public function test_unreconciled_fx_and_unsupported_customer_openings_cannot_create_a_journal():void{
    [$f,$review]=$this->fixture();$review['lines'][1]['credit']='400';$review['lines'][count($review['lines'])-1]['credit']='11100';[$id,$input]=$this->staged($f,$review);
    $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/opening-postings',$input)->assertUnprocessable();$this->assertSame(0,DB::table('accounting_journals')->count());
    $review['command_key']=(string)Str::uuid();$review['lines']=[['source_key'=>'CUSTOMER-OPENING','account_id'=>$f->accounts['1100'],'debit'=>'100','credit'=>'0','client_id'=>DB::table('deals')->find($f->deal)->client_id,'deal_id'=>$f->deal],['source_key'=>'CAPITAL','account_id'=>$f->accounts['3100'],'debit'=>'0','credit'=>'100']];[$id,$input]=$this->staged($f,$review);
    $this->postJson('/api/accounting/'.$f->entity.'/opening-postings',$input)->assertUnprocessable();$this->assertSame(0,DB::table('accounting_opening_postings')->count());
 }
 public function test_failed_final_journal_write_rolls_back_cutover_and_every_fx_effect():void{
    [$f,$review]=$this->fixture();[$id,$input]=$this->staged($f,$review);$o=app(AccountingOpeningPosting::class)->prepare($f->entity,$input,$f->maker);$j=DB::table('accounting_opening_postings')->find($o)->journal_id;$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
    $armed=true;DB::listen(function($query)use(&$armed){if($armed&&str_starts_with($query->sql,'insert into `accounting_outbox`')){$armed=false;throw new \RuntimeException('Synthetic final write failure');}});
    try{$l->transition($f->entity,$j,'post',$f->maker);$this->fail('Injected final write was not reached');}catch(\RuntimeException $e){$this->assertStringContainsString('Synthetic final write failure',$e->getMessage());}finally{$armed=false;}
    $this->assertNull(DB::table('accounting_entities')->find($f->entity)->cutover_date);$this->assertSame('prepared',DB::table('accounting_opening_postings')->find($o)->status);
    foreach(['accounting_fx_documents','accounting_fx_entries','accounting_fx_control_entries','accounting_outbox']as$t)$this->assertSame(0,DB::table($t)->count(),$t);
    $l->transition($f->entity,$j,'post',$f->maker);$this->assertSame(2,DB::table('accounting_fx_entries')->count());
 }
 public function test_future_boundary_changed_owner_and_missing_action_permission_fail_closed():void{
    [$f,$review]=$this->fixture(false);$review['cutover_date']='2099-01-01';[$id,$input]=$this->staged($f,$review);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/opening-postings',$input)->assertUnprocessable();
    $review['cutover_date']='2026-12-08';$review['command_key']=(string)Str::uuid();[$id,$input]=$this->staged($f,$review);$s=app(AccountingOpeningPosting::class);$o=$s->prepare($f->entity,$input,$f->maker);$j=DB::table('accounting_opening_postings')->find($o)->journal_id;$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);
    $other=\App\Models\User::factory()->create(['role'=>'super_admin','status'=>'active']);$this->actingAs($other)->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/approve')->assertForbidden();$l->transition($f->entity,$j,'approve',$f->reviewer);
    DB::table('accounting_entities')->where('id',$f->entity)->update(['finance_owner_id'=>$other->id]);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertConflict();$this->assertNull(DB::table('accounting_entities')->find($f->entity)->cutover_date);
    DB::table('accounting_entities')->where('id',$f->entity)->update(['finance_owner_id'=>$f->reviewer->id]);
    $u=\App\Models\User::factory()->create(['role'=>'finance','status'=>'active','record_scope'=>'all','all_exhibitions'=>true,'authorization_scoped'=>true]);$l->membership($f->entity,['user_id'=>$u->id,'access'=>true,'reason'=>'Synthetic scoped opening poster validation'],$f->maker);
    DB::table('user_permission_overrides')->insert(['user_id'=>$u->id,'permission'=>'accounting.cutover_post','allowed'=>false,'granted_by'=>$f->maker->id,'created_at'=>now(),'updated_at'=>now()]);$u->forceFill(['auth_version'=>$u->auth_version+1])->save();
    $this->actingAs($u->fresh())->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertForbidden();$this->assertSame(0,DB::table('accounting_outbox')->count());
 }
 public function test_source_snapshot_and_database_authority_cannot_be_bypassed_by_a_manual_journal():void{
    [$f,$review]=$this->fixture(false);[$id,$input]=$this->staged($f,$review);$o=app(AccountingOpeningPosting::class)->prepare($f->entity,$input,$f->maker);$j=DB::table('accounting_opening_postings')->find($o)->journal_id;
    DB::table('accounting_journal_lines')->where('journal_id',$j)->where('line_number',1)->update(['description'=>'Unreviewed cost attribution']);$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
    $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertConflict();$this->assertNull(DB::table('accounting_entities')->find($f->entity)->cutover_date);
    $manual=$l->draft($f->entity,['command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-08','accounting_date'=>'2026-12-08','source_reference'=>'Synthetic forged source identity','description'=>'Synthetic database authority bypass attempt','lines'=>[['account_id'=>$f->accounts['1010'],'debit'=>'1','credit'=>'0'],['account_id'=>$f->accounts['3100'],'debit'=>'0','credit'=>'1']]],$f->maker);$l->transition($f->entity,$manual,'submit',$f->maker);$l->transition($f->entity,$manual,'approve',$f->reviewer);
    try{DB::table('accounting_journals')->where('id',$manual)->update(['source_type'=>'historical_opening','status'=>'posted','posted_by'=>$f->maker->id,'posted_at'=>now()]);$this->fail('Forged opening posted');}catch(\Illuminate\Database\QueryException $e){$this->assertStringContainsString('Opening requires',$e->getMessage());}
    $this->assertSame(0,DB::table('accounting_outbox')->count());
 }
 public function test_fx_opening_permissions_and_entity_bindings_cannot_be_bypassed_through_cutover():void{
    [$f,$review]=$this->fixture();[$id,$input]=$this->staged($f,$review);$o=app(AccountingOpeningPosting::class)->prepare($f->entity,$input,$f->maker);$j=DB::table('accounting_opening_postings')->find($o)->journal_id;$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
    $u=\App\Models\User::factory()->create(['role'=>'finance','status'=>'active','record_scope'=>'all','all_exhibitions'=>true,'authorization_scoped'=>true]);$l->membership($f->entity,['user_id'=>$u->id,'access'=>true,'reason'=>'Synthetic FX opening permission review'],$f->maker);
    DB::table('user_permission_overrides')->insert(['user_id'=>$u->id,'permission'=>'accounting.fx_post','allowed'=>false,'granted_by'=>$f->maker->id,'created_at'=>now(),'updated_at'=>now()]);$u->forceFill(['auth_version'=>$u->auth_version+1])->save();
    $this->actingAs($u->fresh())->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertForbidden();$this->assertSame(0,DB::table('accounting_fx_entries')->count());
    DB::table('user_permission_overrides')->insert(['user_id'=>$u->id,'permission'=>'accounting.fx_view','allowed'=>false,'granted_by'=>$f->maker->id,'created_at'=>now(),'updated_at'=>now()]);$u->forceFill(['auth_version'=>$u->auth_version+1])->save();
    $this->actingAs($u->fresh())->getJson('/api/accounting/'.$f->entity.'/cutover-reviews')->assertOk()->assertJsonCount(0,'reviews')->assertJsonCount(0,'openings')->assertJsonCount(0,'fx_profiles');
    $other=$l->createEntity(['code'=>'SYNTH_OTHER','name'=>'Synthetic separate opening entity','finance_owner_id'=>$f->reviewer->id],$f->maker);$l->installChart($other,$f->maker);
    $this->actingAs($f->maker)->postJson('/api/accounting/'.$other.'/cutover-reviews',$review)->assertNotFound();
    unset($review['lines'][0]['rate_date']);$review['command_key']=(string)Str::uuid();$this->postJson('/api/accounting/'.$f->entity.'/cutover-reviews',$review)->assertUnprocessable();
 }
}
