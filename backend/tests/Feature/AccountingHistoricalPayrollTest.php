<?php
namespace Tests\Feature;
use App\Services\{AccountingOperations,AccountingLedger,AccountingPayrollAdjustments};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PayrollFixture;
use Tests\TestCase;
class AccountingHistoricalPayrollTest extends TestCase
{
    use RefreshDatabase;
    private function fixture():array{$f=new PayrollFixture('SYNTH_SALARY_OPENING',false,'600');config(['accounting.historical_payroll_enabled'=>true]);$line=DB::table('accounting_journal_lines')->where('account_id',$f->accounts['W2390'])->value('id');return [$f,['employee_id'=>$f->employee,'party_id'=>$f->party,'month'=>'2026-11','opening_line_id'=>$line,'historical_gross'=>'1000','historical_deductions'=>'100','historical_paid'=>'300']];}
    public function test_enrollment_transfers_only_unpaid_opening_and_settlement_never_replays_cost_cash_or_commissions():void
    {
        [$f,$d]=$this->fixture();$before=DB::table('commission_ledger_entries')->get()->toJson();$id=$f->source('historical_run',$d);$p=json_decode(DB::table('accounting_operations')->find($id)->plan,true);$this->assertSame(60000,$p['net_minor']);$this->assertSame(2,count($p['lines']));$this->assertSame(1,DB::table('accounting_payroll_months')->count());$this->assertSame(1,DB::table('accounting_payroll_openings')->count());
        $f->source('salary_payment',['employee_id'=>$f->employee,'party_id'=>$f->party,'run_id'=>$id,'amount'=>'400','execution_reference'=>'SYNTH-HISTORICAL-SALARY-400']);$state=app(AccountingPayrollAdjustments::class)->summary($f->entity,$id,$f->maker)['current'];$this->assertSame(20000,$state['available_minor']);$this->assertSame($before,DB::table('commission_ledger_entries')->get()->toJson());$b=collect(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['data'])->pluck('balance','code');$this->assertSame('0.00',$b['W2390']);$this->assertSame('-200.00',$b['W2400']);$this->assertSame('0.00',$b['W5100']??'0.00');$this->assertSame('-150.00',$b['2410']);
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/operations/payroll/historical_run',$f->header($d))->assertConflict();
        $this->postJson('/api/accounting/'.$f->entity.'/operations/payroll/run',$f->header(['employee_id'=>$f->employee,'party_id'=>$f->party,'contract_id'=>$f->contract,'month'=>'2026-11','earnings'=>[],'deductions'=>[],'commission_actions'=>[]]))->assertConflict();
    }
    public function test_opening_capacity_is_reserved_at_approval_and_invalid_arithmetic_or_foreign_authority_is_rejected():void
    {
        [$f,$d]=$this->fixture();$s=app(AccountingOperations::class);$a=$s->prepare($f->entity,'payroll','historical_run',$f->header($d),$f->maker);$b=$s->prepare($f->entity,'payroll','historical_run',$f->header([...$d,'month'=>'2026-10']),$f->maker);$s->review($f->entity,$a,['decision'=>'approved','review_note'=>'Synthetic independent reviewed salary opening reconciliation'],$f->reviewer);
        $this->actingAs($f->reviewer)->postJson('/api/accounting/'.$f->entity.'/operations/'.$b.'/review',['decision'=>'approved','review_note'=>'Synthetic second opening must not consume the same balance'])->assertConflict();
        $url='/api/accounting/'.$f->entity.'/operations/payroll/historical_run';$this->actingAs($f->maker)->postJson($url,$f->header([...$d,'month'=>'2026-10','historical_paid'=>'1001']))->assertUnprocessable();$this->postJson($url,$f->header([...$d,'month'=>'2026-12']))->assertUnprocessable();$this->postJson($url,$f->header([...$d,'month'=>'2026-10','opening_line_id'=>DB::table('accounting_journal_lines')->where('account_id',$f->accounts['2410'])->value('id')]))->assertUnprocessable();
    }
    public function test_enrollment_requires_specific_grant_and_organization_opening_visibility():void
    {
        [$f,$d]=$this->fixture();$actor=\App\Models\User::factory()->create(['role'=>'finance','status'=>'active','all_exhibitions'=>true,'record_scope'=>'all']);foreach(['employees.view'=>true,'employees.salary.view'=>true,'accounting.payroll_prepare'=>true,'accounting.payroll_enroll'=>false]as$key=>$allowed)DB::table('user_permission_overrides')->insert(['user_id'=>$actor->id,'permission'=>$key,'allowed'=>$allowed,'granted_by'=>$f->reviewer->id,'created_at'=>now(),'updated_at'=>now()]);$actor->increment('auth_version');$actor->refresh();app(AccountingLedger::class)->membership($f->entity,['user_id'=>$actor->id,'access'=>true,'reason'=>'Synthetic restricted salary enrollment review'],$f->reviewer);$this->actingAs($actor)->postJson('/api/accounting/'.$f->entity.'/operations/payroll/historical_run',$f->header($d))->assertForbidden();$this->getJson('/api/accounting/'.$f->entity.'/payroll-options')->assertOk()->assertJsonCount(0,'opening_lines');
    }
    public function test_post_approval_opening_activity_blocks_enrollment_post_and_existing_commissions_are_not_repurposed():void
    {
        [$f,$d]=$this->fixture();$s=app(AccountingOperations::class);$id=$s->prepare($f->entity,'payroll','historical_run',$f->header($d),$f->maker);$s->review($f->entity,$id,['decision'=>'approved','review_note'=>'Synthetic independent salary reconciliation review'],$f->reviewer);$j=DB::table('accounting_operations')->find($id)->journal_id;$l=app(AccountingLedger::class);
        $manual=$l->draft($f->entity,['command_key'=>(string)\Illuminate\Support\Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','exhibition_id'=>$f->expo,'source_reference'=>'SYNTH-OPENING-OTHER-ACTIVITY','description'=>'Synthetic independently reviewed opening discrepancy','lines'=>[['account_id'=>$f->accounts['W2390'],'debit'=>'1','credit'=>'0'],['account_id'=>$f->accounts['1010'],'debit'=>'0','credit'=>'1']]],$f->maker);$f->post($manual);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertConflict();$this->assertFalse(DB::table('accounting_outbox')->where('journal_id',$j)->exists());
    }
    public function test_default_off_preserves_enrolled_history_but_blocks_new_enrollment_and_settlement():void
    {
        [$f,$d]=$this->fixture();$id=$f->source('historical_run',$d);config(['accounting.historical_payroll_enabled'=>false]);$this->actingAs($f->maker)->getJson('/api/accounting/'.$f->entity.'/payroll-summary/'.$id)->assertOk();$this->postJson('/api/accounting/'.$f->entity.'/operations/payroll/historical_run',$f->header([...$d,'month'=>'2026-10']))->assertStatus(503);$this->postJson('/api/accounting/'.$f->entity.'/operations/payroll/salary_payment',$f->header(['employee_id'=>$f->employee,'party_id'=>$f->party,'run_id'=>$id,'amount'=>'1','execution_reference'=>'SYNTH-HISTORY-DISABLED']))->assertStatus(503);
    }
}
