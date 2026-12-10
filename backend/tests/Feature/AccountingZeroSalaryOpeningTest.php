<?php
namespace Tests\Feature;
use App\Services\{AccountingOperations,AccountingLedger,AccountingPayrollAdjustments};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PayrollFixture;
use Tests\TestCase;
class AccountingZeroSalaryOpeningTest extends TestCase
{
    use RefreshDatabase;
    private function fixture():array{$f=new PayrollFixture('SYNTH_ZERO_SALARY');config(['accounting.historical_payroll_enabled'=>true,'accounting.payroll_adjustments_enabled'=>true]);return [$f,['employee_id'=>$f->employee,'party_id'=>$f->party,'month'=>'2026-11','opening_id'=>DB::table('accounting_opening_postings')->where('entity_id',$f->entity)->where('status','posted')->value('id'),'historical_gross'=>'1000','historical_deductions'=>'100','historical_paid'=>'900','closing_payable'=>'0','closing_recoverable'=>'0','schedule_reference'=>'Synthetic private employee November closing salary schedule','schedule_sha256'=>hash('sha256','Synthetic November salary closing evidence')]];}
    public function test_independent_zero_enrollment_claims_month_without_any_financial_replay():void
    {
        [$f,$d]=$this->fixture();$tables=['accounting_journals','accounting_journal_lines','accounting_outbox','accounting_operation_entries','accounting_payroll_cash_references','accounting_payroll_commissions','commission_actions','commission_ledger_entries','employees','payments'];$before=[];foreach($tables as$t)$before[$t]=DB::table($t)->get()->toJson();$s=app(AccountingOperations::class);$header=$f->header($d);$id=$s->prepare($f->entity,'payroll','historical_zero',$header,$f->maker);$this->assertSame($id,$s->prepare($f->entity,'payroll','historical_zero',$header,$f->maker));$review=['decision'=>'approved','review_note'=>'Synthetic independent salary schedule confirms both closing balances zero'];$s->review($f->entity,$id,$review,$f->reviewer);$s->review($f->entity,$id,$review,$f->reviewer);
        $this->assertNull(DB::table('accounting_operations')->find($id)->journal_id);$this->assertSame(1,DB::table('accounting_payroll_zero_openings')->count());$this->assertSame($id,DB::table('accounting_payroll_months')->value('operation_id'));$this->assertSame(0,DB::table('accounting_payroll_openings')->count());foreach($before as$t=>$snapshot)$this->assertSame($snapshot,DB::table($t)->get()->toJson(),$t);
        $state=app(AccountingPayrollAdjustments::class)->summary($f->entity,$id,$f->maker)['current'];$this->assertTrue($state['active']);$this->assertSame(0,$state['available_minor']);$this->assertSame(0,$state['paid_minor']);$this->assertSame(0,$state['net_minor']);
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/operations/payroll/historical_zero',$f->header($d))->assertConflict();$this->postJson('/api/accounting/'.$f->entity.'/operations/payroll/run',$f->header(['employee_id'=>$f->employee,'party_id'=>$f->party,'contract_id'=>$f->contract,'month'=>$d['month'],'earnings'=>[],'deductions'=>[],'commission_actions'=>[]]))->assertConflict();$this->postJson('/api/accounting/'.$f->entity.'/operations/payroll/salary_payment',$f->header(['employee_id'=>$f->employee,'party_id'=>$f->party,'run_id'=>$id,'amount'=>'1','execution_reference'=>'SYNTH-ZERO-NO-SECOND-PAYMENT']))->assertUnprocessable();
    }
    public function test_zero_schedule_rejects_overpayments_netting_bad_boundaries_and_invented_opening():void
    {
        [$f,$d]=$this->fixture();$url='/api/accounting/'.$f->entity.'/operations/payroll/historical_zero';$this->actingAs($f->maker);foreach([['historical_paid'=>'901'],['historical_paid'=>'899'],['closing_payable'=>'1','closing_recoverable'=>'1'],['historical_gross'=>'0','historical_deductions'=>'0','historical_paid'=>'0'],['month'=>'2026-12'],['opening_id'=>999999],['schedule_sha256'=>'not-a-real-hash'],['commission_actions'=>[]]]as$bad)$this->postJson($url,$f->header([...$d,...$bad]))->assertUnprocessable();$this->assertSame(0,DB::table('accounting_payroll_months')->count());$this->assertSame(0,DB::table('accounting_payroll_zero_openings')->count());
    }
    public function test_competing_candidates_share_the_permanent_month_authority():void
    {
        [$f,$d]=$this->fixture();$s=app(AccountingOperations::class);$a=$s->prepare($f->entity,'payroll','historical_zero',$f->header($d),$f->maker);$b=$s->prepare($f->entity,'payroll','historical_zero',$f->header($d),$f->maker);$s->review($f->entity,$a,['decision'=>'approved','review_note'=>'Synthetic independent original closing salary approval'],$f->reviewer);$this->actingAs($f->reviewer)->postJson('/api/accounting/'.$f->entity.'/operations/'.$b.'/review',['decision'=>'approved','review_note'=>'Synthetic duplicate closing salary must be rejected'])->assertConflict();$this->assertSame(1,DB::table('accounting_payroll_months')->count());$this->assertSame(1,DB::table('accounting_payroll_zero_openings')->count());
    }
    public function test_feature_off_retains_history_and_blocks_creation_and_unauthorized_enrollment():void
    {
        [$f,$d]=$this->fixture();$id=$f->source('historical_zero',$d);config(['accounting.historical_payroll_enabled'=>false]);$this->actingAs($f->maker)->getJson('/api/accounting/'.$f->entity.'/payroll-summary/'.$id)->assertOk()->assertJsonPath('current.net_minor',0);$this->postJson('/api/accounting/'.$f->entity.'/operations/payroll/historical_zero',$f->header([...$d,'month'=>'2026-10']))->assertStatus(503);
        config(['accounting.historical_payroll_enabled'=>true]);$actor=\App\Models\User::factory()->create(['role'=>'finance','status'=>'active','all_exhibitions'=>true,'record_scope'=>'all']);foreach(['employees.view'=>true,'employees.salary.view'=>true,'accounting.payroll_prepare'=>true,'accounting.payroll_enroll'=>false]as$key=>$allowed)DB::table('user_permission_overrides')->insert(['user_id'=>$actor->id,'permission'=>$key,'allowed'=>$allowed,'granted_by'=>$f->reviewer->id,'created_at'=>now(),'updated_at'=>now()]);$actor->increment('auth_version');$actor->refresh();app(AccountingLedger::class)->membership($f->entity,['user_id'=>$actor->id,'access'=>true,'reason'=>'Synthetic restricted zero-salary reconciliation'],$f->reviewer);$this->actingAs($actor)->postJson('/api/accounting/'.$f->entity.'/operations/payroll/historical_zero',$f->header([...$d,'month'=>'2026-10']))->assertForbidden();$this->getJson('/api/accounting/'.$f->entity.'/payroll-options')->assertOk()->assertJsonCount(0,'posted_openings');
    }

    public function test_retained_zero_evidence_cannot_be_deleted_or_recast_as_salary_expense():void
    {
        [$f,$d]=$this->fixture();$id=$f->source('historical_zero',$d);try{DB::table('accounting_payroll_zero_openings')->where('operation_id',$id)->delete();$this->fail('Retained zero evidence must not be deleted');}catch(\Illuminate\Database\QueryException $e){$this->assertStringContainsString('Retain zero salary enrollment history',$e->getMessage());}
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/operations/payroll/correction',$f->header(['employee_id'=>$f->employee,'party_id'=>$f->party,'run_id'=>$id,'expected_revision_id'=>$id,'revised_base_salary'=>'1000','earnings'=>[],'deductions'=>[]]))->assertUnprocessable();$this->assertSame(1,DB::table('accounting_payroll_zero_openings')->where('operation_id',$id)->count());
    }
}
