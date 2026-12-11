<?php
namespace Tests\Support;
use App\Services\{AccountingCutoverReview,AccountingOpeningPosting,CrmService};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PricingOpeningFixture extends CustomerOpeningFixture
{
    public int $historicalPayment;public array $reviewInput;public array $openingInput;
    public function __construct(string $allocated='3420',string $entityCode='SYNTH_SALES',?string $fixtureLabel=null)
    {
        \Illuminate\Support\Carbon::setTestNow('2026-11-28 12:00:00');try{SalesLedgerFixture::__construct([], '0',$entityCode,$fixtureLabel);config(['accounting.cutover_review_enabled'=>true,'accounting.historical_opening_enabled'=>true,'accounting.customer_opening_enabled'=>true,'accounting.sales_adjustments_enabled'=>true,'accounting.chargebacks_enabled'=>true,'accounting.source_amendments_enabled'=>true]);
        DB::table('accounting_entities')->where('id',$this->entity)->update(['cutover_date'=>null,'cutover_approved_at'=>null]);
        config(['accounting.historical_adjustments_enabled'=>true,'accounting.historical_amendments_enabled'=>true]);
        \Illuminate\Support\Carbon::setTestNow('2026-11-30 12:00:00');$crm=app(CrmService::class);$schedule=DB::table('payment_schedules')->find($this->schedule);$crm->save('payment_schedules',['name'=>$schedule->name,'deal_id'=>$this->deal,'amount'=>'9120','due_date'=>$schedule->due_date],$this->maker,$this->schedule);
        $workflow=app(\App\Services\WorkflowService::class);$request=$workflow->request(['kind'=>'discount','deal_id'=>$this->deal,'reason'=>'Synthetic approved original pricing before invoice issuance','payload'=>['discount_percentage'=>'20']],$this->maker);$workflow->review($request['id'],['decision'=>'approved','review_note'=>'Synthetic independent original negotiated price approval'],$this->reviewer);$w=DB::table('workflow_requests')->find($request['id']);$evidence=['workflow_id'=>$w->id,'occurred_on'=>'2026-11-30','reference'=>'SYNTH-ORIGINAL-PRICING','evidence_reference'=>'Synthetic original signed pricing and approval evidence',...app(\App\Services\AccountingOpeningAmendments::class)->suggestions($w)];
        \Illuminate\Support\Carbon::setTestNow('2026-12-02 12:00:00');$this->historicalPayment=app(CrmService::class)->save('payments',['name'=>$fixtureLabel?$fixtureLabel.' original receipt':'Synthetic original pre-cutover receipt','payment_schedule_id'=>$this->schedule,'amount'=>'3420','paid_date'=>'2026-12-02','method'=>'bank_transfer'],$this->maker)['id'];
        $client=DB::table('deals')->find($this->deal)->client_id;$allocation=\App\Services\AccountingLedger::minor($allocated);$ar=\App\Services\CommissionMath::money(912000-$allocation);$deferred=\App\Services\CommissionMath::money(800000+342000-$allocation);
        $this->reviewInput=['command_key'=>(string)Str::uuid(),'cutover_date'=>'2026-12-08','mode'=>'openings_only','statement_reference'=>'Synthetic original customer closing trial balance and evidence','statement_sha256'=>hash('sha256','synthetic customer closing statement'),'reason'=>'Synthetic independently reconciled customer opening and original receipt schedule','lines'=>[
            ['source_key'=>'ORIGINAL-CUSTOMER-AR','account_id'=>$this->accounts['1100'],'client_id'=>$client,'deal_id'=>$this->deal,'debit'=>$ar,'credit'=>'0','customer_opening'=>['basis'=>'unperformed_unremitted_vat_no_commission','crm_invoice_id'=>$this->invoiceRef,'invoice_number'=>'SYNTH-PRICED-ORIGINAL-001','invoice_date'=>'2026-12-01','tax_version_id'=>$this->tax,'liability_account_id'=>$this->accounts['2300'],'bank_account_id'=>$this->accounts['1010'],'tax_account_id'=>$this->accounts['2500'],'receipts'=>[['payment_id'=>$this->historicalPayment,'cleared_on'=>'2026-12-03','clearing_reference'=>'SYNTH-ORIGINAL-CLEARING-001','evidence_reference'=>'Synthetic original private bank statement and allocation proof','allocated_amount'=>$allocated]]]],
            ['source_key'=>'ORIGINAL-CUSTOMER-DEFERRED','account_id'=>$this->accounts['2300'],'client_id'=>$client,'deal_id'=>$this->deal,'debit'=>'0','credit'=>$deferred],
            ['source_key'=>'ORIGINAL-CUSTOMER-VAT','account_id'=>$this->accounts['2500'],'debit'=>'0','credit'=>'1120'],
            ['source_key'=>'CLOSING-EGP-BANK','account_id'=>$this->accounts['1010'],'debit'=>'3420','credit'=>'0'],
        ]];
        $this->reviewInput['lines'][0]['customer_opening']['prior_adjustments']=[$evidence];$this->openingInput=['command_key'=>(string)Str::uuid(),'period_id'=>$this->period,'policy_id'=>$this->policy,'backup_reference'=>'Synthetic private paired backup evidence','backup_sha256'=>hash('sha256','synthetic backup'),'restore_reference'=>'Synthetic private isolated restore evidence','restore_sha256'=>hash('sha256','synthetic restore'),'scope_acknowledgment'=>'reviewed_customer_and_treasury'];
        }finally{\Illuminate\Support\Carbon::setTestNow();}
    }
}
