<?php
namespace Tests\Support;
use App\Services\{AccountingCutoverReview,AccountingOpeningPosting,CommissionLedger,CommissionOperations,CommissionReconciliation,CrmService,WorkflowService};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Extends the guarded synthetic fixture; baseline creation uses the existing independent review workflow. */
class HistoricalCommissionFixture extends SalesLedgerFixture
{
    public int $commissionAccount;public int $originalPayment;public array $reviewInput;public array $openingInput;
    public function __construct(bool $overpaid=false,string $entityCode='SYNTH_SALES',?string $fixtureLabel=null)
    {
        $previousClock=\Illuminate\Support\Carbon::getTestNow();\Illuminate\Support\Carbon::setTestNow('2026-12-04 12:00:00');try{parent::__construct([], '5',$entityCode,$fixtureLabel??($entityCode==='SYNTH_SALES'?null:'Synthetic historical commission'));
        config(['commission_ledger.enabled'=>false,'commission_ledger.payouts_enabled'=>true,'commission_ledger.historical_baselines_enabled'=>true,'accounting.cutover_review_enabled'=>true,'accounting.historical_opening_enabled'=>true,'accounting.historical_commissions_enabled'=>true]);
        DB::table('accounting_entities')->where('id',$this->entity)->update(['cutover_date'=>null,'cutover_approved_at'=>null]);$crm=app(CrmService::class);
        $this->originalPayment=$crm->save('payments',['name'=>$fixtureLabel?$fixtureLabel.' original receipt':'Synthetic original commission receipt','payment_schedule_id'=>$this->schedule,'amount'=>$overpaid?'10260':'3420','paid_date'=>'2026-12-02','method'=>'bank_transfer'],$this->maker)['id'];
        $commission=DB::table('commissions')->where('deal_id',$this->deal)->firstOrFail();
        if($overpaid){$input=['name'=>$commission->name,'deal_id'=>$this->deal,'salesperson_id'=>$commission->salesperson_id,'amount'=>$commission->amount];$crm->save('commissions',[...$input,'status'=>'approved'],$this->maker,$commission->id);$crm->save('commissions',[...$input,'status'=>'paid'],$this->maker,$commission->id);
            $r=app(WorkflowService::class)->request(['kind'=>'refund','deal_id'=>$this->deal,'payment_id'=>$this->originalPayment,'amount'=>'6840','reason'=>'Synthetic original return before commission reconciliation'],$this->maker);app(WorkflowService::class)->review($r['id'],['decision'=>'approved','review_note'=>'Synthetic verified original customer refund evidence'],$this->reviewer);
        }
        config(['commission_ledger.enabled'=>true]);$row=collect(app(CommissionReconciliation::class)->report()['deals'])->firstWhere('deal_id',$this->deal);
        $r=app(CommissionOperations::class)->request(['kind'=>'historical_baseline','commission_id'=>$commission->id,'salesperson_id'=>$this->maker->id,'snapshot_sha256'=>$row['snapshot_sha256'],'baseline_lots'=>[['payment_id'=>$this->originalPayment,'earned'=>'150','approved'=>$overpaid?'150':'100','paid'=>$overpaid?'500':'0','recovered'=>'0']],'idempotency_key'=>(string)Str::uuid(),'reason'=>'Synthetic owner-reviewed existing historical commission lots'],$this->maker);
        app(CommissionOperations::class)->review($r['id'],['decision'=>'approved','review_note'=>'Synthetic independent original employee and cash history review'],$this->reviewer);$this->commissionAccount=app(CommissionLedger::class)->account($this->deal)->id;
        $control=$overpaid?'1310':'2410';$this->reviewInput=['command_key'=>(string)Str::uuid(),'cutover_date'=>'2026-12-08','mode'=>'openings_only','statement_reference'=>'Synthetic original commission closing trial balance','statement_sha256'=>hash('sha256','synthetic commission closing statement'),'reason'=>'Synthetic reviewed employee lot reconciliation and future settlement continuity','lines'=>[
            ['source_key'=>'ORIGINAL-EMPLOYEE-COMMISSION','account_id'=>$this->accounts[$control],'employee_id'=>$this->maker->id,'commission_account_id'=>$this->commissionAccount,'debit'=>$overpaid?'350':'0','credit'=>$overpaid?'0':'150','commission_opening'=>['account_id'=>$this->commissionAccount,'cost_account_id'=>$this->accounts['5310'],'payable_account_id'=>$this->accounts['2410'],'recovery_account_id'=>$this->accounts['1310'],'bank_account_id'=>$this->accounts['1010'],'cost_treatment'=>'expense']],
            ['source_key'=>'CLOSING-COMMISSION-BANK','account_id'=>$this->accounts['1010'],'debit'=>$overpaid?'500':'1000','credit'=>'0'],
            ['source_key'=>'ORIGINAL-COMMISSION-COST','account_id'=>$this->accounts['5310'],'debit'=>'150','credit'=>'0'],
            ['source_key'=>'CLOSING-CAPITAL','account_id'=>$this->accounts['3100'],'debit'=>'0','credit'=>'1000'],
        ]];
        $this->openingInput=['command_key'=>(string)Str::uuid(),'period_id'=>$this->period,'policy_id'=>$this->policy,'backup_reference'=>'Synthetic private paired backup evidence','backup_sha256'=>hash('sha256','synthetic backup'),'restore_reference'=>'Synthetic private isolated restore evidence','restore_sha256'=>hash('sha256','synthetic restore'),'scope_acknowledgment'=>'reviewed_commission_and_treasury'];
        }finally{\Illuminate\Support\Carbon::setTestNow($previousClock);}
    }
    public function prepareOpening():int
    {
        $c=app(AccountingCutoverReview::class);$r=$c->prepare($this->entity,$this->reviewInput,$this->maker);$c->review($this->entity,$r,$this->reviewer);$this->openingInput['review_id']=$r;return app(AccountingOpeningPosting::class)->prepare($this->entity,$this->openingInput,$this->maker);
    }
    public function adopt():int
    {
        $root=$this->prepareOpening();$this->post(DB::table('accounting_opening_postings')->find($root)->journal_id);return $root;
    }
    public function command(string $kind,string $amount):array
    {
        $v=['kind'=>$kind,'account_id'=>$this->commissionAccount,'salesperson_id'=>$this->maker->id,'amount'=>$amount,'idempotency_key'=>(string)Str::uuid(),'reason'=>'Synthetic independently reviewed commission '.$kind];
        if(in_array($kind,['payout','recovery']))$v+=['method'=>'bank_transfer','reference'=>'SYNTH-COMMISSION-'.Str::uuid(),'paid_date'=>'2026-12-08'];
        $r=app(CommissionOperations::class)->request($v,$this->maker);return app(CommissionOperations::class)->review($r['id'],['decision'=>'approved','review_note'=>'Synthetic independently verified original settlement evidence'],$this->reviewer);
    }
}
