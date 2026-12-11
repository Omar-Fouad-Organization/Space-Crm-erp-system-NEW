<?php
namespace Tests\Feature;
use App\Services\{AccountingLedger,AccountingFx};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SalesLedgerFixture;
use Tests\TestCase;
class AccountingFxTest extends TestCase {
 use RefreshDatabase;
 private function fixture():array{
    $f=new SalesLedgerFixture(['fx_treasury'=>'weighted_average_net_pnl']);config(['accounting.fx_enabled'=>true]);$l=app(AccountingLedger::class);$fx=app(AccountingFx::class);
    $accounts=[];foreach(['foreign'=>['1045','Synthetic USD treasury','asset','debit'],'realized'=>['4750','Synthetic net realized FX','income','credit'],'unrealized'=>['4760','Synthetic net unrealized FX','income','credit']]as$k=>[$code,$name,$type,$normal]){$accounts[$k]=$l->configure($f->entity,'accounts',['code'=>$code,'name'=>$name,'type'=>$type,'normal_balance'=>$normal,'posting'=>true],$f->maker);}
    $profile=$fx->prepareProfile($f->entity,['command_key'=>(string)Str::uuid(),'currency'=>'USD','starts_on'=>'2026-12-08','foreign_bank_account_id'=>$accounts['foreign'],'base_bank_account_id'=>$f->accounts['1010'],'realized_account_id'=>$accounts['realized'],'unrealized_account_id'=>$accounts['unrealized'],'reason'=>'Synthetic independent treasury policy and bank mapping review'],$f->maker);$fx->approveProfile($f->entity,$profile,$f->reviewer);return [$f,$fx,$profile,$accounts];
 }
 private function source(SalesLedgerFixture $f,AccountingFx $fx,int $profile,string $kind,string $rate,?string $amount=null,bool $post=true):array{
    $v=['command_key'=>(string)Str::uuid(),'profile_id'=>$profile,'kind'=>$kind,'rate'=>$rate,'rate_date'=>'2026-12-08','document_date'=>'2026-12-08','accounting_date'=>'2026-12-08','period_id'=>$f->period,'policy_id'=>$f->policy,'statement_reference'=>'SYNTH-'.Str::uuid(),'evidence_reference'=>'Synthetic verified foreign bank statement reference','reason'=>'Synthetic independently reviewed treasury event'];if($amount!==null)$v['foreign_amount']=$amount;
    $id=$fx->prepare($f->entity,$v,$f->maker);$this->assertSame($id,$fx->prepare($f->entity,$v,$f->maker));$journal=$fx->approve($f->entity,$id,$f->reviewer);if($post)$f->post($journal);return [$id,$journal];
 }
 public function test_purchase_multiple_revaluations_and_partial_final_settlements_reconcile_units_cost_and_fx_gl():void{
    [$f,$fx,$profile,$accounts]=$this->fixture();$before=hash('sha256',DB::table('deals')->get()->toJson());
    $l=app(AccountingLedger::class);$fund=$l->draft($f->entity,['command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-08','accounting_date'=>'2026-12-08','source_reference'=>'Synthetic treasury funding','description'=>'Synthetic isolated EGP treasury opening capital','lines'=>[['account_id'=>$f->accounts['1010'],'debit'=>'5000','credit'=>'0'],['account_id'=>$f->accounts['3100'],'debit'=>'0','credit'=>'5000']]],$f->maker);$f->post($fund);
    $this->source($f,$fx,$profile,'purchase','50','100');$this->source($f,$fx,$profile,'revaluation','55');$this->source($f,$fx,$profile,'settlement','56','40');
    $this->assertSame(['foreign_minor'=>6000,'cost_minor'=>300000,'carrying_minor'=>330000,'last_date'=>'2026-12-08'],$fx->state($profile));
    $tb=collect($l->trialBalance($f->entity,$f->maker)['data'])->keyBy('code');$this->assertSame('3300.00',$tb['1045']->balance);$this->assertSame('-240.00',$tb['4750']->balance);$this->assertSame('-300.00',$tb['4760']->balance);
    $this->source($f,$fx,$profile,'revaluation','48');[$id,$j]=$this->source($f,$fx,$profile,'settlement','49','60');$l->transition($f->entity,$j,'post',$f->maker);
    $this->assertSame(['foreign_minor'=>0,'cost_minor'=>0,'carrying_minor'=>0,'last_date'=>'2026-12-08'],$fx->state($profile));
    $tb=collect($l->trialBalance($f->entity,$f->maker)['data'])->keyBy('code');$this->assertSame('5180.00',$tb['1010']->balance);$this->assertSame('0.00',$tb['1045']->balance);$this->assertSame('-180.00',$tb['4750']->balance);$this->assertSame('0.00',$tb['4760']->balance);
    $this->assertSame(5,DB::table('accounting_fx_entries')->count());$this->assertSame(5,DB::table('accounting_fx_control_entries')->count());$this->assertSame($before,hash('sha256',DB::table('deals')->get()->toJson()));
 }
 public function test_unposted_fx_void_retains_history_and_disabled_posting_rolls_back_controls():void{
    [$f,$fx,$profile]=$this->fixture();[$id,$j]=$this->source($f,$fx,$profile,'purchase','50','100',false);
    $request=['command_key'=>(string)Str::uuid(),'reason'=>'Synthetic mistaken unposted treasury reference correction'];$void=$fx->requestVoid($f->entity,$id,$request,$f->maker);$fx->approveVoid($f->entity,$void,$f->reviewer);$fx->approveVoid($f->entity,$void,$f->reviewer);$this->assertSame($void,$fx->requestVoid($f->entity,$id,$request,$f->maker));
    $this->assertSame('voided',DB::table('accounting_fx_documents')->find($id)->status);$this->assertSame(0,DB::table('accounting_fx_entries')->count());
    [$id,$j]=$this->source($f,$fx,$profile,'purchase','50','100',false);$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
    config(['accounting.fx_enabled'=>false]);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertStatus(503);$this->assertSame(0,DB::table('accounting_fx_control_entries')->count());
    $this->getJson('/api/accounting/'.$f->entity.'/fx')->assertOk()->assertJsonPath('enabled',false)->assertJsonCount(2,'documents');
    config(['accounting.fx_enabled'=>true]);$l->transition($f->entity,$j,'post',$f->maker);$this->assertSame(10000,$fx->state($profile)['foreign_minor']);
 }
 public function test_exact_rate_precision_and_unbound_manual_fx_control_rejection():void{
    [$f,$fx,$profile,$a]=$this->fixture();$this->assertSame(12346,AccountingFx::convert(10000,'1.23456789'));
    $url='/api/accounting/'.$f->entity.'/journals';$this->actingAs($f->maker)->postJson($url,['command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-08','accounting_date'=>'2026-12-08','source_reference'=>'Synthetic manual FX bypass','description'=>'Synthetic unbound control-account attempt','lines'=>[['account_id'=>$a['foreign'],'debit'=>'1','credit'=>'0'],['account_id'=>$f->accounts['3100'],'debit'=>'0','credit'=>'1']]])->assertUnprocessable();
    $this->assertSame(0,DB::table('accounting_journals')->count());
 }
 public function test_fx_action_and_exhibition_scopes_cannot_be_bypassed_by_general_accounting_post():void{
    [$f,$fx,$profile]=$this->fixture();$u=\App\Models\User::factory()->create(['role'=>'finance','status'=>'active','record_scope'=>'all','all_exhibitions'=>false,'authorization_scoped'=>true]);$l=app(AccountingLedger::class);$l->membership($f->entity,['user_id'=>$u->id,'access'=>true,'reason'=>'Synthetic FX permission boundary review'],$f->maker);
    $this->actingAs($u)->getJson('/api/accounting/'.$f->entity.'/fx')->assertOk()->assertJsonCount(0,'profiles');
    $u->forceFill(['all_exhibitions'=>true,'auth_version'=>$u->auth_version+1])->save();
    DB::table('user_permission_overrides')->insert(['user_id'=>$u->id,'permission'=>'accounting.fx_post','allowed'=>false,'granted_by'=>$f->maker->id,'created_at'=>now(),'updated_at'=>now()]);$u->forceFill(['auth_version'=>$u->auth_version+1])->save();
    [$id,$j]=$this->source($f,$fx,$profile,'purchase','50','100',false);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
    $this->actingAs($u->fresh())->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertForbidden();$this->assertSame(0,DB::table('accounting_fx_entries')->count());$this->assertSame('approved',DB::table('accounting_journals')->find($j)->status);
 }
 public function test_fx_overdraw_precision_and_database_control_bypass_fail_without_partial_effect():void{
    [$f,$fx,$profile,$a]=$this->fixture();$this->source($f,$fx,$profile,'purchase','50','10');
    $input=['command_key'=>(string)Str::uuid(),'profile_id'=>$profile,'kind'=>'settlement','foreign_amount'=>'20','rate'=>'51','rate_date'=>'2026-12-08','document_date'=>'2026-12-08','accounting_date'=>'2026-12-08','period_id'=>$f->period,'policy_id'=>$f->policy,'statement_reference'=>'SYNTH-FX-OVERDRAW','evidence_reference'=>'Synthetic documented rate and bank statement','reason'=>'Synthetic invalid treasury settlement rejection'];
    $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/fx/documents',$input)->assertUnprocessable();
    $this->postJson('/api/accounting/'.$f->entity.'/fx/documents',[...$input,'foreign_amount'=>'1','rate'=>'1.123456789'])->assertUnprocessable();
    $this->assertSame(1000,$fx->state($profile)['foreign_minor']);$this->assertSame(1,DB::table('accounting_fx_entries')->count());
    $l=app(AccountingLedger::class);$j=$l->draft($f->entity,['command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-08','accounting_date'=>'2026-12-08','source_reference'=>'Synthetic untrusted storage edit','description'=>'Synthetic database FX control protection','lines'=>[['account_id'=>$f->accounts['1010'],'debit'=>'1','credit'=>'0'],['account_id'=>$f->accounts['3100'],'debit'=>'0','credit'=>'1']]],$f->maker);
    DB::table('accounting_journal_lines')->where('journal_id',$j)->where('line_number',1)->update(['account_id'=>$a['foreign']]);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
    try{$l->transition($f->entity,$j,'post',$f->maker);$this->fail('Unbound FX control posted');}catch(\Illuminate\Database\QueryException $e){$this->assertStringContainsString('Invalid accounting posting',$e->getMessage());}
    $this->assertSame(0,DB::table('accounting_outbox')->where('journal_id',$j)->count());$this->assertSame(1,DB::table('accounting_fx_entries')->count());
 }
 public function test_new_purchase_after_revaluation_uses_weighted_cost_and_recycles_all_unrealized_amounts():void{
    [$f,$fx,$profile]=$this->fixture();$this->source($f,$fx,$profile,'purchase','50','100');$this->source($f,$fx,$profile,'revaluation','55');$this->source($f,$fx,$profile,'purchase','60','100');$this->source($f,$fx,$profile,'settlement','58','100');
    $this->assertSame(['foreign_minor'=>10000,'cost_minor'=>550000,'carrying_minor'=>575000,'last_date'=>'2026-12-08'],$fx->state($profile));
    $this->source($f,$fx,$profile,'revaluation','54');$this->source($f,$fx,$profile,'settlement','53','100');
    $this->assertSame(0,$fx->state($profile)['foreign_minor']);$tb=collect(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['data'])->keyBy('code');$this->assertSame('-100.00',$tb['4750']->balance);$this->assertSame('0.00',$tb['4760']->balance);$this->assertSame('0.00',$tb['1045']->balance);
 }
}
