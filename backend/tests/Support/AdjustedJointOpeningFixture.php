<?php
namespace Tests\Support;
use App\Services\AccountingJointOpening;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
class AdjustedJointOpeningFixture extends HistoricalCommissionFixture
{
 public function __construct(){
    Carbon::setTestNow('2026-12-04 12:00:00');try{parent::__construct(true);}finally{Carbon::setTestNow();}
    config(['accounting.joint_opening_enabled'=>true,'accounting.customer_opening_enabled'=>true,'accounting.sales_adjustments_enabled'=>true,'accounting.chargebacks_enabled'=>true,'accounting.source_amendments_enabled'=>true,'accounting.historical_adjustments_enabled'=>true]);
    $client=DB::table('deals')->find($this->deal)->client_id;$employee=$this->reviewInput['lines'][0];$w=DB::table('workflow_requests')->where('deal_id',$this->deal)->where('kind','refund')->firstOrFail();
    $this->reviewInput['lines']=[
        ['source_key'=>'ORIGINAL-CUSTOMER-AR','account_id'=>$this->accounts['1100'],'client_id'=>$client,'deal_id'=>$this->deal,'debit'=>'6840','credit'=>'0','customer_opening'=>['basis'=>AccountingJointOpening::BASIS,'commission_account_id'=>$this->commissionAccount,'crm_invoice_id'=>$this->invoiceRef,'invoice_number'=>'SYNTH-ADJUSTED-JOINT-001','invoice_date'=>'2026-12-01','tax_version_id'=>$this->tax,'liability_account_id'=>$this->accounts['2300'],'bank_account_id'=>$this->accounts['1010'],'tax_account_id'=>$this->accounts['2500'],'receipts'=>[['payment_id'=>$this->originalPayment,'cleared_on'=>'2026-12-03','clearing_reference'=>'SYNTH-ADJUSTED-JOINT-CLEAR','evidence_reference'=>'Synthetic original bank receipt and customer allocation','allocated_amount'=>'10260']],'prior_adjustments'=>[['workflow_id'=>$w->id,'occurred_on'=>'2026-12-04','reference'=>'SYNTH-ADJUSTED-JOINT-REFUND','evidence_reference'=>'Synthetic independently reviewed original refund execution']]]],
        ['source_key'=>'ORIGINAL-DEFERRED','account_id'=>$this->accounts['2300'],'client_id'=>$client,'deal_id'=>$this->deal,'debit'=>'0','credit'=>'9000'],
        ['source_key'=>'ORIGINAL-VAT','account_id'=>$this->accounts['2500'],'debit'=>'0','credit'=>'1260'],$employee,
        ['source_key'=>'CLOSING-BANK','account_id'=>$this->accounts['1010'],'debit'=>'2920','credit'=>'0'],
        ['source_key'=>'ORIGINAL-COMMISSION-COST','account_id'=>$this->accounts['5310'],'debit'=>'150','credit'=>'0'],
    ];$this->openingInput['scope_acknowledgment']='reviewed_financial_openings';
 }
 public function jointAdopt():array{$root=$this->adopt();return ['root'=>$root,'enrollment'=>(int)DB::table('accounting_sales_enrollments')->where('deal_id',$this->deal)->value('id'),'invoice'=>(int)DB::table('accounting_sales_invoices')->where('crm_invoice_id',$this->invoiceRef)->value('id'),'clearing'=>(int)DB::table('accounting_sales_clearings')->where('payment_id',$this->originalPayment)->value('id')];}
}
