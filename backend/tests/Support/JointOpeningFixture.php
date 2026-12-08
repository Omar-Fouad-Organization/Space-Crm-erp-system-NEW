<?php
namespace Tests\Support;
use App\Services\AccountingJointOpening;
use Illuminate\Support\Facades\DB;

class JointOpeningFixture extends HistoricalCommissionFixture
{
 public function __construct(string $entityCode='SYNTH_SALES',string $allocated='3420',?string $fixtureLabel=null){
    parent::__construct(false,$entityCode,$fixtureLabel??($entityCode==='SYNTH_SALES'?null:'Synthetic joint historical'));
    config(['accounting.joint_opening_enabled'=>true,'accounting.customer_opening_enabled'=>true,'accounting.sales_adjustments_enabled'=>true,'accounting.chargebacks_enabled'=>true,'accounting.source_amendments_enabled'=>true]);
    $client=DB::table('deals')->find($this->deal)->client_id;$employee=$this->reviewInput['lines'][0];
    $this->reviewInput['statement_reference']='Synthetic original customer and employee joint closing statement';$this->reviewInput['statement_sha256']=hash('sha256','synthetic joint closing');
    $this->reviewInput['lines']=[
        ['source_key'=>'ORIGINAL-CUSTOMER-AR','account_id'=>$this->accounts['1100'],'client_id'=>$client,'deal_id'=>$this->deal,'debit'=>'6840','credit'=>'0','customer_opening'=>['basis'=>AccountingJointOpening::BASIS,'commission_account_id'=>$this->commissionAccount,'crm_invoice_id'=>$this->invoiceRef,'invoice_number'=>'SYNTH-JOINT-ORIGINAL-001','invoice_date'=>'2026-12-01','tax_version_id'=>$this->tax,'liability_account_id'=>$this->accounts['2300'],'bank_account_id'=>$this->accounts['1010'],'tax_account_id'=>$this->accounts['2500'],'receipts'=>[['payment_id'=>$this->originalPayment,'cleared_on'=>'2026-12-03','clearing_reference'=>'SYNTH-JOINT-ORIGINAL-CLEARING','evidence_reference'=>'Synthetic original cleared bank receipt and customer allocation','allocated_amount'=>'3420']]]],
        ['source_key'=>'ORIGINAL-DEFERRED','account_id'=>$this->accounts['2300'],'client_id'=>$client,'deal_id'=>$this->deal,'debit'=>'0','credit'=>'9000'],
        ['source_key'=>'ORIGINAL-VAT','account_id'=>$this->accounts['2500'],'debit'=>'0','credit'=>'1260'],
        $employee,
        ['source_key'=>'CLOSING-BANK','account_id'=>$this->accounts['1010'],'debit'=>'3420','credit'=>'0'],
        ['source_key'=>'ORIGINAL-COMMISSION-COST','account_id'=>$this->accounts['5310'],'debit'=>'150','credit'=>'0'],
    ];$minor=\App\Services\AccountingLedger::minor($allocated);$this->reviewInput['lines'][0]['debit']=\App\Services\CommissionMath::money(1026000-$minor);$this->reviewInput['lines'][0]['customer_opening']['receipts'][0]['allocated_amount']=$allocated;$this->reviewInput['lines'][1]['credit']=\App\Services\CommissionMath::money(1242000-$minor);$this->openingInput['scope_acknowledgment']='reviewed_financial_openings';
 }
 public function jointAdopt():array{
    $root=parent::adopt();return ['root'=>$root,'enrollment'=>(int)DB::table('accounting_sales_enrollments')->where('deal_id',$this->deal)->value('id'),'invoice'=>(int)DB::table('accounting_sales_invoices')->where('crm_invoice_id',$this->invoiceRef)->value('id'),'clearing'=>(int)DB::table('accounting_sales_clearings')->where('payment_id',$this->originalPayment)->value('id')];
 }
}
