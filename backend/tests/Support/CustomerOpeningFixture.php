<?php
namespace Tests\Support;
use App\Services\{AccountingCutoverReview,AccountingOpeningPosting,CrmService};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomerOpeningFixture extends SalesLedgerFixture
{
    public int $historicalPayment;public array $reviewInput;public array $openingInput;
    public function __construct(string $allocated='3420',string $entityCode='SYNTH_SALES',?string $fixtureLabel=null)
    {
        parent::__construct([], '0',$entityCode,$fixtureLabel);config(['accounting.cutover_review_enabled'=>true,'accounting.historical_opening_enabled'=>true,'accounting.customer_opening_enabled'=>true,'accounting.sales_adjustments_enabled'=>true,'accounting.chargebacks_enabled'=>true,'accounting.source_amendments_enabled'=>true]);
        DB::table('accounting_entities')->where('id',$this->entity)->update(['cutover_date'=>null,'cutover_approved_at'=>null]);
        $this->historicalPayment=app(CrmService::class)->save('payments',['name'=>$fixtureLabel?$fixtureLabel.' original receipt':'Synthetic original pre-cutover receipt','payment_schedule_id'=>$this->schedule,'amount'=>'3420','paid_date'=>'2026-12-02','method'=>'bank_transfer'],$this->maker)['id'];
        $client=DB::table('deals')->find($this->deal)->client_id;$allocation=\App\Services\AccountingLedger::minor($allocated);$ar=\App\Services\CommissionMath::money(1026000-$allocation);$deferred=\App\Services\CommissionMath::money(900000+342000-$allocation);
        $this->reviewInput=['command_key'=>(string)Str::uuid(),'cutover_date'=>'2026-12-08','mode'=>'openings_only','statement_reference'=>'Synthetic original customer closing trial balance and evidence','statement_sha256'=>hash('sha256','synthetic customer closing statement'),'reason'=>'Synthetic independently reconciled customer opening and original receipt schedule','lines'=>[
            ['source_key'=>'ORIGINAL-CUSTOMER-AR','account_id'=>$this->accounts['1100'],'client_id'=>$client,'deal_id'=>$this->deal,'debit'=>$ar,'credit'=>'0','customer_opening'=>['basis'=>'unperformed_unremitted_vat_no_commission','crm_invoice_id'=>$this->invoiceRef,'invoice_number'=>'SYNTH-ORIGINAL-2026-001','invoice_date'=>'2026-12-01','tax_version_id'=>$this->tax,'liability_account_id'=>$this->accounts['2300'],'bank_account_id'=>$this->accounts['1010'],'tax_account_id'=>$this->accounts['2500'],'receipts'=>[['payment_id'=>$this->historicalPayment,'cleared_on'=>'2026-12-03','clearing_reference'=>'SYNTH-ORIGINAL-CLEARING-001','evidence_reference'=>'Synthetic original private bank statement and allocation proof','allocated_amount'=>$allocated]]]],
            ['source_key'=>'ORIGINAL-CUSTOMER-DEFERRED','account_id'=>$this->accounts['2300'],'client_id'=>$client,'deal_id'=>$this->deal,'debit'=>'0','credit'=>$deferred],
            ['source_key'=>'ORIGINAL-CUSTOMER-VAT','account_id'=>$this->accounts['2500'],'debit'=>'0','credit'=>'1260'],
            ['source_key'=>'CLOSING-EGP-BANK','account_id'=>$this->accounts['1010'],'debit'=>'3420','credit'=>'0'],
        ]];
        $this->openingInput=['command_key'=>(string)Str::uuid(),'period_id'=>$this->period,'policy_id'=>$this->policy,'backup_reference'=>'Synthetic private paired backup evidence','backup_sha256'=>hash('sha256','synthetic backup'),'restore_reference'=>'Synthetic private isolated restore evidence','restore_sha256'=>hash('sha256','synthetic restore'),'scope_acknowledgment'=>'reviewed_customer_and_treasury'];
    }
    public function prepareOpening():int
    {
        $s=app(AccountingCutoverReview::class);$r=$s->prepare($this->entity,$this->reviewInput,$this->maker);$s->review($this->entity,$r,$this->reviewer);$this->openingInput['review_id']=$r;
        return app(AccountingOpeningPosting::class)->prepare($this->entity,$this->openingInput,$this->maker);
    }
    public function adopt():array
    {
        $root=$this->prepareOpening();$j=DB::table('accounting_opening_postings')->find($root)->journal_id;$this->post($j);
        return ['root'=>$root,'journal'=>$j,'enrollment'=>(int)DB::table('accounting_sales_enrollments')->where('deal_id',$this->deal)->value('id'),'invoice'=>(int)DB::table('accounting_sales_invoices')->where('crm_invoice_id',$this->invoiceRef)->value('id'),'clearing'=>(int)DB::table('accounting_sales_clearings')->where('payment_id',$this->historicalPayment)->value('id')];
    }
}
