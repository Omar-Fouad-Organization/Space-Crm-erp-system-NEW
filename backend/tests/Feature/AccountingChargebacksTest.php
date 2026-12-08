<?php
namespace Tests\Feature;
use App\Services\{AccountingLedger,AccountingSalesPosting,CommissionLedger,WorkflowService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SalesLedgerFixture;
use Tests\TestCase;
class AccountingChargebacksTest extends TestCase {
 use RefreshDatabase;
 public function test_allocated_chargeback_reopens_ar_preserves_tax_and_reverses_original_commission_excluding_fee():void{
    $f=new SalesLedgerFixture;config(['accounting.sales_adjustments_enabled'=>true,'accounting.chargebacks_enabled'=>true,'commission_ledger.enabled'=>true]);$s=app(AccountingSalesPosting::class);$en=$f->enroll();
    $profile=$s->prepare($f->entity,'commission_profiles',['command_key'=>(string)Str::uuid(),'enrollment_id'=>$en,'reason'=>'Synthetic owner reviewed chargeback commission mapping','cost_treatment'=>'expense','cost_account_id'=>$f->accounts['5310'],'payable_account_id'=>$f->accounts['2410'],'recovery_account_id'=>$f->accounts['1310']],$f->maker);$s->approve($f->entity,'commission_profiles',$profile,$f->reviewer);
    [$invoice]=$f->invoice($en);[$clearing]=$f->clearing($en,$f->payment('10260'));
    $id=$s->prepare($f->entity,'allocations',$f->common($en)+['invoice_id'=>$invoice,'clearing_id'=>$clearing,'amount'=>'10260'],$f->maker);$f->post($s->approve($f->entity,'allocations',$id,$f->reviewer));
    $input=$f->common($en)+['clearing_id'=>$clearing,'amount'=>'2280','fee_amount'=>'50','fee_account_id'=>$f->accounts['5310'],'reversed_on'=>'2026-12-08','reversal_reference'=>'SYNTH-PROVIDER-REVERSAL','evidence_reference'=>'Synthetic actual provider withdrawal proof'];
    $id=$s->prepare($f->entity,'chargebacks',$input,$f->maker);$this->assertSame($id,$s->prepare($f->entity,'chargebacks',$input,$f->maker));$j=$s->approve($f->entity,'chargebacks',$id,$f->reviewer);$f->post($j);app(AccountingLedger::class)->transition($f->entity,$j,'post',$f->maker);
    $tb=collect(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['data'])->keyBy('code');
    $this->assertSame('7930.00',$tb['1010']->balance);$this->assertSame('2280.00',$tb['1100']->balance);$this->assertSame('-1260.00',$tb['2500']->balance);$this->assertSame('50.00',$tb['5310']->balance);
    $a=app(CommissionLedger::class)->account($f->deal);$this->assertSame(35000,app(CommissionLedger::class)->balances($a->id)['earned_delta']);
    $o=$s->overview($f->entity,$f->deal,$f->maker);$this->assertSame(228000,$o['invoices'][0]->remaining_minor);$this->assertSame(0,$o['clearings'][0]->remaining_minor);
    $this->assertSame(798000,app(WorkflowService::class)->received($f->deal));$this->assertSame(0,app(WorkflowService::class)->credit($f->deal));
    $this->assertSame(1,DB::table('accounting_outbox')->where('journal_id',$j)->count());
 }
 public function test_refund_reservation_cannot_be_reused_for_chargeback_and_disabled_writes_fail_closed():void{
    $f=new SalesLedgerFixture;config(['accounting.sales_adjustments_enabled'=>true,'accounting.chargebacks_enabled'=>true]);$s=app(AccountingSalesPosting::class);$en=$f->enroll();$f->invoice($en);[$clearing]=$f->clearing($en);
    $id=$s->prepare($f->entity,'refund_authorizations',$f->common($en)+['clearing_id'=>$clearing,'amount'=>'5000','refund_account_id'=>$f->accounts['2310']],$f->maker);$s->approve($f->entity,'refund_authorizations',$id,$f->reviewer);
    $url='/api/accounting/'.$f->entity.'/sales-sources/chargebacks';$input=$f->common($en)+['clearing_id'=>$clearing,'amount'=>'200','fee_amount'=>'0','reversed_on'=>'2026-12-08','reversal_reference'=>'SYNTH-CONFLICTING-REVERSAL','evidence_reference'=>'Synthetic actual provider reversal proof'];
    $this->actingAs($f->maker)->postJson($url,$input)->assertUnprocessable();config(['accounting.chargebacks_enabled'=>false]);$this->postJson($url,[...$input,'amount'=>'1'])->assertStatus(503);$this->assertSame(0,DB::table('accounting_sales_chargebacks')->count());
 }
}
