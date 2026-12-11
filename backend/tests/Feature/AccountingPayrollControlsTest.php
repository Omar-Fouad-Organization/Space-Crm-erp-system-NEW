<?php
namespace Tests\Feature;
use App\Services\{AccountingOperations,AccountingPayrollControls};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PayrollFixture;
use Tests\TestCase;
class AccountingPayrollControlsTest extends TestCase {
 use RefreshDatabase;
 private function source($f,string $kind,array $data,bool $post=true):int {
  $id=app(AccountingOperations::class)->prepare($f->entity,'payroll',$kind,[...$f->header($data),'document_date'=>'2026-12-31','accounting_date'=>'2026-12-31'],$f->maker);
  app(AccountingOperations::class)->review($f->entity,$id,['decision'=>'approved','review_note'=>'Synthetic independent review of salary or beneficiary evidence'],$f->reviewer);
  $journal=DB::table('accounting_operations')->find($id)->journal_id;if($journal&&$post)$f->post($journal);return $id;
 }
 private function bank($f,array $extra=[]):array{return [...['employee_id'=>$f->employee,'party_id'=>$f->party,'beneficiary_name'=>'Synthetic salary beneficiary','bank_name'=>'Synthetic review bank','iban'=>'DE89370400440532013000','bic'=>'COBADEFFXXX','effective_on'=>'2026-12-31'],...$extra];}
 public function test_salary_variance_and_review_instructions_use_current_posted_capacity_and_never_repeat_commissions():void {
  $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-03'));$f=new PayrollFixture;
  $this->source($f,'run',['employee_id'=>$f->employee,'party_id'=>$f->party,'contract_id'=>$f->contract,'month'=>'2026-11','earnings'=>[],'deductions'=>[],'commission_actions'=>[]]);
  $contract=$this->source($f,'contract',['employee_id'=>$f->employee,'party_id'=>$f->party,'base_salary'=>'1500','effective_month'=>'2026-12','supersedes_id'=>$f->contract]);
  $run=$this->source($f,'run',['employee_id'=>$f->employee,'party_id'=>$f->party,'contract_id'=>$contract,'month'=>'2026-12','earnings'=>[['label'=>'Synthetic bonus','amount'=>'100']],'deductions'=>[['label'=>'Reviewed manual deduction','amount'=>'50']],'commission_actions'=>[]]);
  $this->source($f,'bank_beneficiary',$this->bank($f));$this->source($f,'salary_payment',['employee_id'=>$f->employee,'party_id'=>$f->party,'run_id'=>$run,'amount'=>'200','execution_reference'=>'SYNTH-PAYROLL-CONTROL-PAID']);
  $before=DB::table('accounting_journal_lines')->orderBy('id')->get()->toJson();$commissions=DB::table('commission_ledger_entries')->get()->toJson();$s=app(AccountingPayrollControls::class);$query=['month'=>'2026-12','execution_on'=>'2027-01-03'];$r=$s->report($f->entity,$query,$f->maker);
  $this->assertSame('1350.00',$r['instruction_total']);$this->assertSame('1000.00',$r['rows'][0]['previous_net']);$this->assertSame('550.00',$r['rows'][0]['net_variance']);$this->assertContains('net_variance_20_percent',$r['rows'][0]['flags']);$this->assertSame('0.00',$r['rows'][0]['commission_already_settled']);$csv=$s->csv($f->entity,$query,$f->maker);$this->assertStringContainsString('1350.00',$csv);$this->assertStringContainsString('DE89370400440532013000',$csv);$this->assertStringContainsString($r['snapshot_sha256'],$csv);$this->assertSame($before,DB::table('accounting_journal_lines')->orderBy('id')->get()->toJson());$this->assertSame($commissions,DB::table('commission_ledger_entries')->get()->toJson());
  $pending=$this->source($f,'salary_payment',['employee_id'=>$f->employee,'party_id'=>$f->party,'run_id'=>$run,'amount'=>'50','execution_reference'=>'SYNTH-PAYROLL-CONTROL-RESERVED'],false);$blocked=$s->report($f->entity,$query,$f->maker);$this->assertSame('0.00',$blocked['instruction_total']);$this->assertContains('pending_salary_payment',$blocked['rows'][0]['flags']);$f->post(DB::table('accounting_operations')->find($pending)->journal_id);$this->assertSame('1300.00',$s->report($f->entity,$query,$f->maker)['instruction_total']);
 }
 public function test_beneficiary_checksum_prospective_revision_and_source_ownership_are_enforced():void {
  $this->travelTo(\Illuminate\Support\Carbon::parse('2027-01-03'));$f=new PayrollFixture;$id=$this->source($f,'bank_beneficiary',$this->bank($f));$header=[...$f->header($this->bank($f,['iban'=>'DE00370400440532013000','supersedes_id'=>$id,'effective_on'=>'2027-01-01'])),'document_date'=>'2026-12-31','accounting_date'=>'2026-12-31'];
  $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/operations/payroll/bank_beneficiary',$header)->assertUnprocessable();
  $header['data']=$this->bank($f,['supersedes_id'=>$id+1000]);$this->postJson('/api/accounting/'.$f->entity.'/operations/payroll/bank_beneficiary',$header)->assertConflict();
  $this->source($f,'bank_beneficiary',$this->bank($f,['supersedes_id'=>$id,'effective_on'=>'2027-01-01','beneficiary_name'=>'Synthetic reviewed prospective destination']));$this->assertSame(2,DB::table('accounting_operations')->where('kind','bank_beneficiary')->where('status','approved')->count());$latest=DB::table('accounting_operations')->where('kind','bank_beneficiary')->where('status','approved')->max('id');$suspended=$this->source($f,'bank_beneficiary',$this->bank($f,['supersedes_id'=>$latest,'effective_on'=>'2027-01-01','beneficiary_status'=>'suspended']));$this->assertSame('suspended',json_decode(DB::table('accounting_operations')->find($suspended)->plan,true)['beneficiary']['beneficiary_status']);
 }
 public function test_payroll_review_and_bank_export_cannot_bypass_salary_permissions():void {
  $f=new PayrollFixture;$user=\App\Models\User::factory()->create(['role'=>'sales','status'=>'active']);$this->actingAs($user)->getJson('/api/accounting/'.$f->entity.'/payroll-controls?month=2026-12&execution_on=2027-01-03')->assertForbidden();$this->get('/api/accounting/'.$f->entity.'/payroll-instructions?month=2026-12&execution_on=2027-01-03')->assertForbidden();
 }
}
