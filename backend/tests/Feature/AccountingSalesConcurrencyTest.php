<?php

namespace Tests\Feature;

use App\Services\{AccountingLedger, AccountingSalesPosting};
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\{Artisan, DB};
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\SalesLedgerFixture;
use Tests\TestCase;

class AccountingSalesConcurrencyTest extends TestCase
{
    use DatabaseMigrations;
    protected function tearDown(): void
    {
        if (!$this->app?->environment('testing') || config('database.connections.mysql.host') !== '127.0.0.1'
            || DB::selectOne('SELECT DATABASE() AS n')->n !== 'space_crm_test') { throw new \RuntimeException('Refusing non-disposable cleanup.'); }
        Artisan::call('migrate:fresh', ['--force' => true]); parent::tearDown();
        \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
    }

    public function test_historical_commission_payout_booking_and_post_retries_have_one_cash_and_gl_effect():void
    {
        $f=new \Tests\Support\HistoricalCommissionFixture;$f->adopt();
        $r=app(\App\Services\CommissionOperations::class)->request(['kind'=>'payout','account_id'=>$f->commissionAccount,'salesperson_id'=>$f->maker->id,'amount'=>'100','idempotency_key'=>(string)Str::uuid(),'reason'=>'Synthetic competing independent payout reviews','method'=>'bank_transfer','reference'=>'SYNTH-CONCURRENT-COMMISSION','paid_date'=>'2026-12-08'],$f->maker);
        $command=['action'=>'commission_review','entity'=>$f->entity,'source'=>$r['id'],'actor'=>$f->reviewer->id];$this->assertSame(['approved','approved'],$this->race([$command,$command]));
        $this->assertSame(1,DB::table('commission_ledger_entries')->where('action_id',$r['id'])->count());$this->assertSame(1,DB::table('accounting_historical_commission_effects')->count());$effect=DB::table('accounting_historical_commission_effects')->firstOrFail();
        $payload=['effect_id'=>$effect->id,'command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'accounting_date'=>'2026-12-08','reason'=>'Synthetic concurrent exact source booking retries'];$command=['action'=>'commission_booking','entity'=>$f->entity,'payload'=>$payload,'actor'=>$f->maker->id];$this->assertSame(['prepared','prepared'],$this->race([$command,$command]));
        $this->assertSame(1,DB::table('accounting_historical_commission_bookings')->count());$b=DB::table('accounting_historical_commission_bookings')->firstOrFail();$l=app(AccountingLedger::class);$l->transition($f->entity,$b->journal_id,'submit',$f->maker);$l->transition($f->entity,$b->journal_id,'approve',$f->reviewer);
        $command=['action'=>'post','entity'=>$f->entity,'source'=>$b->journal_id,'actor'=>$f->maker->id];$this->assertSame(['posted','posted'],$this->race([$command,$command]));$this->assertSame(1,DB::table('accounting_outbox')->where('journal_id',$b->journal_id)->count());$this->assertSame(2,DB::table('accounting_historical_commission_entries')->count());$this->assertSame('posted',DB::table('accounting_historical_commission_bookings')->first()->status);
    }

    public function test_competing_joint_openings_and_clearing_replays_have_one_customer_and_employee_authority():void
    {
        $f=new \Tests\Support\JointOpeningFixture;$l=app(AccountingLedger::class);$journals=[];
        foreach([1,2]as$i){$f->reviewInput['command_key']=(string)Str::uuid();$f->reviewInput['statement_reference']='Synthetic competing joint original closing '.$i;$f->reviewInput['statement_sha256']=hash('sha256','Synthetic competing closing evidence '.$i);$f->openingInput['command_key']=(string)Str::uuid();$root=$f->prepareOpening();$j=DB::table('accounting_opening_postings')->find($root)->journal_id;$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);$journals[]=$j;}
        $commands=array_map(fn($j)=>['action'=>'post','entity'=>$f->entity,'source'=>$j,'actor'=>$f->maker->id],$journals);$out=$this->race($commands);sort($out);$this->assertSame(['blocked','posted'],$out);
        foreach(['accounting_joint_opening_links','accounting_customer_opening_adoptions','accounting_historical_commission_profiles','accounting_sales_enrollments','accounting_sales_invoices','accounting_sales_clearings','accounting_sales_allocations','accounting_outbox']as$t)$this->assertSame(1,DB::table($t)->count(),$t);
        $winner=DB::table('accounting_journals')->where('status','posted')->firstOrFail();$command=['action'=>'post','entity'=>$f->entity,'source'=>$winner->id,'actor'=>$f->maker->id];$this->assertSame(['posted','posted'],$this->race([$command,$command]));
        $en=DB::table('accounting_sales_enrollments')->first()->id;$payment=$f->payment('6840');$s=app(AccountingSalesPosting::class);$c=$s->prepare($f->entity,'clearings',[...$f->common($en),'payment_id'=>$payment,'cleared_on'=>'2026-12-08','clearing_reference'=>'SYNTH-JOINT-CONCURRENT-CLEARING','evidence_reference'=>'Synthetic independently verified concurrent bank clearing'],$f->maker);$j=$s->approve($f->entity,'clearings',$c,$f->reviewer);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);$command=['action'=>'post','entity'=>$f->entity,'source'=>$j,'actor'=>$f->maker->id];$this->assertSame(['posted','posted'],$this->race([$command,$command]));
        $this->assertSame(1,DB::table('accounting_historical_commission_effects')->count());$this->assertSame(1,DB::table('commission_ledger_entries')->where('event_key','joint:clearing:'.$c)->count());$this->assertSame(50000,app(\App\Services\CommissionLedger::class)->balances($f->commissionAccount)['earned_delta']);$this->assertSame(2,DB::table('accounting_outbox')->count());
    }

    public function test_joint_adoption_and_a_preexisting_transaction_payout_use_current_ownership_reads():void
    {
        $f=new \Tests\Support\JointOpeningFixture;$root=$f->prepareOpening();$j=DB::table('accounting_opening_postings')->find($root)->journal_id;$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
        $post=['action'=>'post','entity'=>$f->entity,'source'=>$j,'actor'=>$f->maker->id];$pay=['action'=>'commission_new_payout','entity'=>$f->entity,'actor'=>$f->reviewer->id,'requester'=>$f->maker->id,'delay_us'=>500000,'payload'=>['kind'=>'payout','account_id'=>$f->commissionAccount,'salesperson_id'=>$f->maker->id,'amount'=>'50','idempotency_key'=>(string)Str::uuid(),'reason'=>'Synthetic independently verified payout after original snapshot','method'=>'bank_transfer','reference'=>'SYNTH-JOINT-CUTOVER-PAYOUT-RACE','paid_date'=>'2026-12-08']];
        $out=$this->race([$post,$pay]);$this->assertSame(['posted','approved'],$out);$this->assertSame(1,DB::table('accounting_joint_opening_links')->count());$this->assertSame(1,DB::table('accounting_historical_commission_effects')->count());$this->assertSame(5000,app(\App\Services\CommissionLedger::class)->balances($f->commissionAccount)['cash_paid_delta']);$this->assertSame(1,DB::table('accounting_outbox')->count());
    }

    public function test_zero_balance_candidates_have_one_ownership_and_no_employee_opening_or_paid_cash_replay():void
    {
        $f=new \Tests\Support\ZeroCommissionOpeningFixture;$l=app(AccountingLedger::class);$journals=[];
        foreach([1,2]as$i){$f->reviewInput['command_key']=(string)Str::uuid();$f->reviewInput['statement_reference']='Synthetic competing settled closing '.$i;$f->reviewInput['statement_sha256']=hash('sha256','Synthetic settled evidence '.$i);$f->openingInput['command_key']=(string)Str::uuid();$o=$f->prepareOpening();$j=DB::table('accounting_opening_postings')->find($o)->journal_id;$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);$journals[]=$j;}
        $out=$this->race(array_map(fn($j)=>['action'=>'post','entity'=>$f->entity,'source'=>$j,'actor'=>$f->maker->id],$journals));sort($out);$this->assertSame(['blocked','posted'],$out);foreach(['accounting_joint_opening_links','accounting_historical_commission_profiles','accounting_customer_opening_adoptions','accounting_sales_invoices','accounting_sales_clearings','accounting_outbox']as$t)$this->assertSame(1,DB::table($t)->count(),$t);$this->assertSame(0,DB::table('accounting_historical_commission_entries')->count());$this->assertSame(0,DB::table('accounting_historical_commission_effects')->count());
        $winner=DB::table('accounting_journals')->where('status','posted')->firstOrFail();$command=['action'=>'post','entity'=>$f->entity,'source'=>$winner->id,'actor'=>$f->maker->id];$this->assertSame(['posted','posted'],$this->race([$command,$command]));$this->assertSame(15000,app(\App\Services\CommissionLedger::class)->balances($f->commissionAccount)['cash_paid_delta']);$this->assertSame(1,DB::table('accounting_outbox')->count());
    }
    public function test_preexisting_receipt_transaction_sees_zero_opening_ownership_and_does_not_earn_pending_cash():void
    {
        $f=new \Tests\Support\ZeroCommissionOpeningFixture;$o=$f->prepareOpening();$j=DB::table('accounting_opening_postings')->find($o)->journal_id;$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
        $post=['action'=>'post','entity'=>$f->entity,'source'=>$j,'actor'=>$f->maker->id];$receipt=['action'=>'joint_new_receipt','actor'=>$f->maker->id,'delay_us'=>500000,'payload'=>['name'=>'Synthetic pending receipt racing settled cutover','payment_schedule_id'=>$f->schedule,'amount'=>'6840','paid_date'=>'2026-12-08','method'=>'bank_transfer']];$this->assertSame(['posted','recorded'],$this->race([$post,$receipt]));$this->assertSame(2,DB::table('payments')->count());$this->assertSame(1,DB::table('accounting_joint_opening_links')->count());$this->assertSame(0,DB::table('accounting_historical_commission_effects')->count());$this->assertSame(0,DB::table('accounting_historical_commission_entries')->count());$ledger=app(\App\Services\CommissionLedger::class);$this->assertSame(15000,$ledger->balances($f->commissionAccount)['earned_delta']);$this->assertSame(15000,$ledger->balances($f->commissionAccount)['cash_paid_delta']);$this->assertSame(342000,$ledger->cash($f->deal)['gross']);
    }

    public function test_competing_adjusted_customer_openings_adopt_each_original_approval_once():void
    {
        $f=new \Tests\Support\AdjustedCustomerOpeningFixture;$l=app(AccountingLedger::class);$journals=[];
        foreach([1,2]as$i){$f->reviewInput['command_key']=(string)Str::uuid();$f->reviewInput['statement_reference']='Synthetic competing adjusted customer closing '.$i;$f->reviewInput['statement_sha256']=hash('sha256','Synthetic adjusted closing '.$i);$f->openingInput['command_key']=(string)Str::uuid();$root=$f->prepareOpening();$j=DB::table('accounting_opening_postings')->find($root)->journal_id;$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);$journals[]=$j;}
        $out=$this->race(array_map(fn($j)=>['action'=>'post','entity'=>$f->entity,'source'=>$j,'actor'=>$f->maker->id],$journals));sort($out);$this->assertSame(['blocked','posted'],$out);
        $this->assertSame(3,DB::table('accounting_customer_opening_adjustments')->count());foreach(['accounting_sales_enrollments','accounting_sales_credit_notes','accounting_sales_chargebacks','accounting_outbox']as$t)$this->assertSame(1,DB::table($t)->count(),$t);$j=DB::table('accounting_journals')->where('status','posted')->value('id');$command=['action'=>'post','entity'=>$f->entity,'source'=>$j,'actor'=>$f->maker->id];$this->assertSame(['posted','posted'],$this->race([$command,$command]));$this->assertSame(1,DB::table('accounting_outbox')->count());
    }

    public function test_competing_pricing_amendment_openings_bind_each_original_audit_once():void
    {
        $f=new \Tests\Support\PricingOpeningFixture;$l=app(AccountingLedger::class);$journals=[];
        foreach([1,2]as$i){$f->reviewInput['command_key']=(string)Str::uuid();$f->reviewInput['statement_reference']='Synthetic competing original pricing closing '.$i;$f->reviewInput['statement_sha256']=hash('sha256','Synthetic original pricing closing '.$i);$f->openingInput['command_key']=(string)Str::uuid();$root=$f->prepareOpening();$j=DB::table('accounting_opening_postings')->find($root)->journal_id;$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);$journals[]=$j;}
        $out=$this->race(array_map(fn($j)=>['action'=>'post','entity'=>$f->entity,'source'=>$j,'actor'=>$f->maker->id],$journals));sort($out);$this->assertSame(['blocked','posted'],$out);$this->assertSame(2,DB::table('accounting_opening_amendment_audits')->count());$this->assertSame(1,DB::table('accounting_customer_opening_adjustments')->count());$this->assertSame(1,DB::table('accounting_outbox')->count());$j=DB::table('accounting_journals')->where('status','posted')->value('id');$command=['action'=>'post','entity'=>$f->entity,'source'=>$j,'actor'=>$f->maker->id];$this->assertSame(['posted','posted'],$this->race([$command,$command]));$this->assertSame(2,DB::table('accounting_opening_amendment_audits')->count());
    }

    public function test_competing_future_policies_create_one_native_version_and_keep_the_original_lot():void
    {
        $f=new \Tests\Support\JointOpeningFixture;$f->jointAdopt();config(['accounting.prospective_policies_enabled'=>true]);$s=app(\App\Services\AccountingProspectivePolicies::class);$ids=[];foreach(['6','7']as$rate)$ids[]=$s->preparePolicy($f->entity,$f->deal,['command_key'=>(string)Str::uuid(),'rate'=>$rate,'reason'=>'Synthetic competing original prospective commission requests'],$f->maker);$before=DB::table('commission_policy_versions')->count();$out=$this->race(array_map(fn($id)=>['action'=>'future_policy_review','entity'=>$f->entity,'source'=>$id,'actor'=>$f->reviewer->id],$ids));sort($out);$this->assertSame(['applied','blocked'],$out);$this->assertSame($before+1,DB::table('commission_policy_versions')->count());$winner=DB::table('accounting_prospective_policies')->where('status','applied')->firstOrFail();$command=['action'=>'future_policy_review','entity'=>$f->entity,'source'=>$winner->id,'actor'=>$f->reviewer->id];$this->assertSame(['applied','applied'],$this->race([$command,$command]));$this->assertSame($before+1,DB::table('commission_policy_versions')->count());$this->assertSame(15000,app(\App\Services\CommissionLedger::class)->balances($f->commissionAccount)['earned_delta']);$this->assertSame(0,DB::table('accounting_historical_commission_effects')->count());
    }
    public function test_competing_price_reviews_and_post_retries_have_one_credit_and_one_gl_effect():void
    {
        $f=new \Tests\Support\CustomerOpeningFixture;$a=$f->adopt();config(['accounting.post_invoice_prices_enabled'=>true]);$s=app(\App\Services\AccountingPostInvoicePrices::class);$ids=[];foreach([1,2]as$i)$ids[]=$s->prepareReduction($f->entity,$f->deal,['command_key'=>(string)Str::uuid(),'invoice_id'=>$a['invoice'],'target_gross'=>'9120','period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','reason'=>'Synthetic competing original price reduction '.$i,'evidence_reference'=>'Synthetic signed original price reduction evidence'],$f->maker);$out=$this->race(array_map(fn($id)=>['action'=>'pricing_review','entity'=>$f->entity,'source'=>$id,'actor'=>$f->reviewer->id],$ids));sort($out);$this->assertSame(['approved','blocked'],$out);$this->assertSame(1,DB::table('accounting_sales_credit_notes')->count());$r=DB::table('accounting_post_invoice_prices')->where('status','approved')->firstOrFail();$l=app(AccountingLedger::class);$l->transition($f->entity,$r->journal_id,'submit',$f->maker);$l->transition($f->entity,$r->journal_id,'approve',$f->reviewer);$command=['action'=>'post','entity'=>$f->entity,'source'=>$r->journal_id,'actor'=>$f->maker->id];$this->assertSame(['posted','posted'],$this->race([$command,$command]));$this->assertSame(1,DB::table('accounting_outbox')->where('journal_id',$r->journal_id)->count());$this->assertSame('posted',DB::table('accounting_post_invoice_prices')->find($r->id)->status);$this->assertSame(114000,app(\App\Services\WorkflowService::class)->credit($f->deal));
    }

    public function test_supplementary_debit_review_and_post_retries_have_one_source_journal_and_effect():void
    {
        $f=new \Tests\Support\JointOpeningFixture;$a=$f->jointAdopt();config(['accounting.debit_notes_enabled'=>true,'accounting.prospective_policies_enabled'=>true]);$s=app(AccountingSalesPosting::class);
        $id=$s->prepare($f->entity,'debit_notes',[...$f->common($a['enrollment']),'invoice_id'=>$a['invoice'],'tax_version_id'=>$f->tax,'amount'=>'1140','document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','debit_reference'=>'SYNTH-DEBIT-CONCURRENT','evidence_reference'=>'Synthetic independently signed additive consideration'],$f->maker);
        $c=['entity'=>$f->entity,'actor'=>$f->reviewer->id,'action'=>'debit_notes','source'=>$id];$this->assertSame(['approved','approved'],$this->race([$c,$c]));$r=DB::table('accounting_sales_debit_notes')->find($id);$this->assertSame(1,DB::table('accounting_sales_events')->where('kind','debit_note')->count());
        $l=app(AccountingLedger::class);$l->transition($f->entity,$r->journal_id,'submit',$f->maker);$l->transition($f->entity,$r->journal_id,'approve',$f->reviewer);$c=['entity'=>$f->entity,'actor'=>$f->maker->id,'action'=>'post','source'=>$r->journal_id];$this->assertSame(['posted','posted'],$this->race([$c,$c]));$this->assertSame(1,DB::table('accounting_outbox')->where('journal_id',$r->journal_id)->count());$this->assertSame(1140000,app(\App\Services\AccountingDebitNotes::class)->gross($f->deal));
    }

    public function test_supplier_settlement_concurrency_and_exact_review_retries_preserve_one_payable_effect():void
    {
        $f=new \Tests\Support\PurchasingFixture;$invoice=$f->purchaseInvoice($f->order());$f->source('payment',['invoice_id'=>$invoice,'amount'=>'100000','execution_reference'=>'SYNTH-RACE-INITIAL']);$a=$f->prepareSource('payment',['invoice_id'=>$invoice,'amount'=>'50000','execution_reference'=>'SYNTH-RACE-A']);$b=$f->prepareSource('payment',['invoice_id'=>$invoice,'amount'=>'50000','execution_reference'=>'SYNTH-RACE-B']);$base=['entity'=>$f->entity,'actor'=>$f->reviewer->id,'action'=>'purchase_review'];$result=$this->race([[...$base,'source'=>$a],[...$base,'source'=>$b]]);sort($result);$this->assertSame(['approved','blocked'],$result);$winner=DB::table('accounting_operations')->whereIn('id',[$a,$b])->where('status','approved')->first();$command=[...$base,'source'=>$winner->id];$this->assertSame(['approved','approved'],$this->race([$command,$command]));$l=app(AccountingLedger::class);$l->transition($f->entity,$winner->journal_id,'submit',$f->maker);$l->transition($f->entity,$winner->journal_id,'approve',$f->reviewer);$command=['entity'=>$f->entity,'actor'=>$f->maker->id,'action'=>'post','source'=>$winner->journal_id];$this->assertSame(['posted','posted'],$this->race([$command,$command]));$this->assertSame(1,DB::table('accounting_outbox')->where('journal_id',$winner->journal_id)->count());$this->assertSame(0,app(\App\Services\AccountingPurchases::class)->invoiceAvailable($f->entity,DB::table('accounting_operations')->find($invoice)));
    }

    public function test_payroll_competing_month_reviews_and_post_replays_have_one_salary_liability():void
    {
        $f=new \Tests\Support\PayrollFixture;$s=app(\App\Services\AccountingOperations::class);$data=['employee_id'=>$f->employee,'party_id'=>$f->party,'contract_id'=>$f->contract,'month'=>'2026-11','earnings'=>[],'deductions'=>[],'commission_actions'=>[]];$ids=[];foreach([1,2]as$i)$ids[]=$s->prepare($f->entity,'payroll','run',$f->header($data),$f->maker);$out=$this->race(array_map(fn($id)=>['action'=>'payroll_review','entity'=>$f->entity,'source'=>$id,'actor'=>$f->reviewer->id],$ids));sort($out);$this->assertSame(['approved','blocked'],$out);$this->assertSame(1,DB::table('accounting_payroll_months')->count());$run=DB::table('accounting_operations')->where('kind','run')->where('status','approved')->firstOrFail();$l=app(AccountingLedger::class);$l->transition($f->entity,$run->journal_id,'submit',$f->maker);$l->transition($f->entity,$run->journal_id,'approve',$f->reviewer);$command=['action'=>'post','entity'=>$f->entity,'source'=>$run->journal_id,'actor'=>$f->maker->id];$this->assertSame(['posted','posted'],$this->race([$command,$command]));$this->assertSame(1,DB::table('accounting_outbox')->where('journal_id',$run->journal_id)->count());$this->assertSame('1000.00',collect($l->trialBalance($f->entity,$f->maker)['data'])->firstWhere('code','W5100')->balance);
    }
    public function test_payroll_salary_and_native_commission_cannot_concurrently_claim_one_bank_transfer():void
    {
        $f=new \Tests\Support\PayrollFixture;$run=$f->source('run',['employee_id'=>$f->employee,'party_id'=>$f->party,'contract_id'=>$f->contract,'month'=>'2026-11','earnings'=>[],'deductions'=>[],'commission_actions'=>[]]);$reference='SYNTH-SHARED-BANK-CASH';$salary=$f->header(['employee_id'=>$f->employee,'party_id'=>$f->party,'run_id'=>$run,'amount'=>'100','execution_reference'=>$reference]);$native=['kind'=>'payout','account_id'=>$f->commissionAccount,'salesperson_id'=>$f->maker->id,'amount'=>'10','idempotency_key'=>(string)Str::uuid(),'reason'=>'Synthetic racing one bank reference across salary and commission','method'=>'bank_transfer','reference'=>$reference,'paid_date'=>'2026-12-09'];$out=$this->race([['action'=>'payroll_prepare','kind'=>'salary_payment','entity'=>$f->entity,'payload'=>$salary,'actor'=>$f->maker->id],['action'=>'native_commission_request','payload'=>$native,'actor'=>$f->maker->id]]);sort($out);$this->assertSame(['blocked','prepared'],$out);$this->assertSame(1,DB::table('accounting_payroll_cash_references')->count());$this->assertSame(0,DB::table('commission_ledger_entries')->where('kind','payout')->count());
    }
    public function test_payroll_competing_corrections_have_one_revision_and_competing_returns_cannot_exceed_paid_cash():void
    {
        $f=new \Tests\Support\PayrollFixture;config(['accounting.payroll_adjustments_enabled'=>true]);$base=['employee_id'=>$f->employee,'party_id'=>$f->party];$run=$f->source('run',$base+['contract_id'=>$f->contract,'month'=>'2026-11','earnings'=>[],'deductions'=>[],'commission_actions'=>[]]);$s=app(\App\Services\AccountingOperations::class);$ids=[];foreach(['1100','1200']as$amount)$ids[]=$s->prepare($f->entity,'payroll','correction',$f->header($base+['run_id'=>$run,'expected_revision_id'=>$run,'revised_base_salary'=>$amount,'earnings'=>[],'deductions'=>[]]),$f->maker);$out=$this->race(array_map(fn($id)=>['action'=>'payroll_review','entity'=>$f->entity,'source'=>$id,'actor'=>$f->reviewer->id],$ids));sort($out);$this->assertSame(['approved','blocked'],$out);$this->assertSame(1,DB::table('accounting_payroll_adjustments')->where('kind','correction')->count());$revision=DB::table('accounting_operations')->where('kind','correction')->where('status','approved')->first();$f->post($revision->journal_id);$pay=$f->source('salary_payment',$base+['run_id'=>$run,'amount'=>'100','execution_reference'=>'SYNTH-RACE-ORIGINAL-SALARY']);$returns=[];foreach([1,2]as$i)$returns[]=$s->prepare($f->entity,'payroll','salary_return',$f->header($base+['payment_id'=>$pay,'amount'=>'80','execution_reference'=>'SYNTH-RACE-RETURN-'.$i]),$f->maker);$out=$this->race(array_map(fn($id)=>['action'=>'payroll_review','entity'=>$f->entity,'source'=>$id,'actor'=>$f->reviewer->id],$returns));sort($out);$this->assertSame(['approved','blocked'],$out);$return=DB::table('accounting_operations')->where('kind','salary_return')->where('status','approved')->first();$l=app(AccountingLedger::class);$l->transition($f->entity,$return->journal_id,'submit',$f->maker);$l->transition($f->entity,$return->journal_id,'approve',$f->reviewer);$command=['action'=>'post','entity'=>$f->entity,'source'=>$return->journal_id,'actor'=>$f->maker->id];$this->assertSame(['posted','posted'],$this->race([$command,$command]));$this->assertSame(1,DB::table('accounting_outbox')->where('journal_id',$return->journal_id)->count());
    }
    public function test_competing_bank_reconciliations_and_matching_retries_use_current_authority_without_posting_cash():void
    {
        $f=new SalesLedgerFixture;config(['accounting.bank_reconciliation_enabled'=>true]);$l=app(AccountingLedger::class);$j=$l->draft($f->entity,['command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','exhibition_id'=>DB::table('deals')->find($f->deal)->exhibition_id,'source_reference'=>'Synthetic bank race posting','description'=>'Synthetic independently reviewed original bank entry','lines'=>[['account_id'=>$f->accounts['1010'],'debit'=>'200','credit'=>'0'],['account_id'=>$f->accounts['3100'],'debit'=>'0','credit'=>'200']]],$f->maker);$f->post($j);$line=DB::table('accounting_journal_lines')->where('journal_id',$j)->where('account_id',$f->accounts['1010'])->value('id');$s=app(\App\Services\AccountingBankReconciliation::class);$ids=[];
        foreach(['A','B']as$ref)$ids[]=$s->prepare($f->entity,['currency'=>'EGP','command_key'=>(string)Str::uuid(),'account_id'=>$f->accounts['1010'],'from'=>'2026-12-09','to'=>'2026-12-09','opening_balance'=>'0','closing_balance'=>'200','reference'=>'SYNTH-BANK-RACE-'.$ref,'csv'=>"date,reference,debit,credit\n2026-12-09,SYNTH-BANK-ENTRY,200,0\n",'evidence_reference'=>'Synthetic controlled original bank statement evidence'],$f->maker);
        $bankLine=fn($id)=>DB::table('accounting_bank_statement_lines')->where('statement_id',$id)->value('id');$command=['action'=>'bank_match','entity'=>$f->entity,'source'=>$ids[0],'actor'=>$f->maker->id,'payload'=>['statement_line_id'=>$bankLine($ids[0]),'journal_line_id'=>$line]];$this->assertSame(['matched','matched'],$this->race([$command,$command]));$s->match($f->entity,$ids[1],['statement_line_id'=>$bankLine($ids[1]),'journal_line_id'=>$line],$f->maker);$base=['action'=>'bank_review','entity'=>$f->entity,'actor'=>$f->reviewer->id];$result=$this->race([[...$base,'source'=>$ids[0]],[...$base,'source'=>$ids[1]]]);sort($result);$this->assertSame(['approved','blocked'],$result);$winner=DB::table('accounting_bank_statements')->where('status','approved')->value('id');$command=[...$base,'source'=>$winner];$this->assertSame(['approved','approved'],$this->race([$command,$command]));$this->assertSame(1,DB::table('accounting_bank_statements')->where('status','approved')->count());$this->assertSame(2,DB::table('accounting_bank_matches')->count());$this->assertSame(1,DB::table('accounting_journals')->count());$this->assertSame(1,DB::table('accounting_outbox')->count());
    }
    public function test_competing_revenue_recognition_and_post_replays_have_one_customer_control_effect():void
    {
        $f=new SalesLedgerFixture;config(['accounting.operations_enabled'=>true,'accounting.recognition_enabled'=>true]);$sales=app(AccountingSalesPosting::class);$en=$f->enroll();$invoice=$sales->prepare($f->entity,'invoices',$f->common($en)+['crm_invoice_id'=>$f->invoiceRef,'tax_version_id'=>$f->tax],$f->maker);$f->post($sales->approve($f->entity,'invoices',$invoice,$f->reviewer));$ops=app(\App\Services\AccountingOperations::class);$ids=[];foreach(['A','B']as$ref)$ids[]=$ops->prepare($f->entity,'recognition','revenue',['command_key'=>(string)Str::uuid(),'exhibition_id'=>DB::table('deals')->find($f->deal)->exhibition_id,'period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','reference'=>'SYNTH-REVENUE-RACE-'.$ref,'reason'=>'Synthetic independent performed service recognition race','evidence_reference'=>'Synthetic original performed-service milestone '.$ref,'data'=>['enrollment_id'=>$en,'amount'=>'6000','income_account_id'=>$f->accounts['4100'],'performed_on'=>'2026-12-09','performance_reference'=>'SYNTH-PERFORMED-SERVICE-'.$ref]],$f->maker);$base=['entity'=>$f->entity,'actor'=>$f->reviewer->id,'action'=>'recognition_review'];$result=$this->race([[...$base,'source'=>$ids[0]],[...$base,'source'=>$ids[1]]]);sort($result);$this->assertSame(['approved','blocked'],$result);$winner=DB::table('accounting_operations')->where('domain','recognition')->where('status','approved')->first();$this->assertSame(1,DB::table('accounting_recognition_claims')->count());$l=app(AccountingLedger::class);$l->transition($f->entity,$winner->journal_id,'submit',$f->maker);$l->transition($f->entity,$winner->journal_id,'approve',$f->reviewer);$cmd=['entity'=>$f->entity,'actor'=>$f->maker->id,'action'=>'post','source'=>$winner->journal_id];$this->assertSame(['posted','posted'],$this->race([$cmd,$cmd]));$this->assertSame(1,DB::table('accounting_sales_events')->where('kind','revenue_recognition')->count());$this->assertSame(1,DB::table('accounting_customer_entries')->where('journal_id',$winner->journal_id)->count());$this->assertSame(1,DB::table('accounting_outbox')->where('journal_id',$winner->journal_id)->count());$this->assertSame(0,DB::table('payments')->count());
    }
    private function race(array $commands): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0'); $this->assertNotFalse($server);
        $barrier = 'tcp://'.stream_socket_get_name($server, false); $db = config('database.connections.mysql');
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => 'space_crm_test', 'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => $db['password'], 'CACHE_STORE' => 'array'];
        $workers = []; $connections = []; $out = [];
        try {
            foreach ($commands as $index => $command) {
                $p = new Process([PHP_BINARY, base_path('tests/Support/sales-posting-worker.php')], base_path(), $env);
                $p->setInput(json_encode(['barrier' => $barrier, 'worker_index' => $index, ...$command], JSON_THROW_ON_ERROR)); $p->setTimeout(45); $p->start(); $workers[] = $p;
            }
            foreach ($workers as $p) {
                $c = stream_socket_accept($server, 20); $this->assertNotFalse($c); stream_set_timeout($c, 10);
                $ready = trim(fgets($c)); $this->assertMatchesRegularExpression('/^ready:[0-9]+$/D', $ready); $index = (int) substr($ready, 6);
                $this->assertArrayHasKey($index, $workers); $this->assertArrayNotHasKey($index, $connections); $connections[$index] = $c;
            }
            foreach ($connections as $c) { fwrite($c, "go\n"); }
            foreach ($workers as $p) { $p->wait(); $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput()); $out[] = trim($p->getOutput()); }
            return $out;
        } finally {
            foreach ($connections as $c) { fclose($c); } fclose($server);
            foreach ($workers as $p) { if ($p->isRunning()) { $p->stop(); } }
        }
    }
    public function test_competing_first_openings_and_replayed_posts_have_one_cutover_and_journal_effect():void
    {
        $f=new SalesLedgerFixture;config(['accounting.cutover_review_enabled'=>true,'accounting.historical_opening_enabled'=>true]);DB::table('accounting_entities')->where('id',$f->entity)->update(['cutover_date'=>null,'cutover_approved_at'=>null]);
        $c=app(\App\Services\AccountingCutoverReview::class);$s=app(\App\Services\AccountingOpeningPosting::class);$l=app(AccountingLedger::class);$journals=[];
        foreach(['A','B']as$reference){
            $review=$c->prepare($f->entity,['command_key'=>(string)Str::uuid(),'cutover_date'=>'2026-12-08','mode'=>'openings_only','statement_reference'=>'Synthetic closing trial balance '.$reference,'statement_sha256'=>hash('sha256','Synthetic closing '.$reference),'reason'=>'Synthetic competing first opening evidence packages','lines'=>[['source_key'=>'BANK','account_id'=>$f->accounts['1010'],'debit'=>'1000','credit'=>'0'],['source_key'=>'CAPITAL','account_id'=>$f->accounts['3100'],'debit'=>'0','credit'=>'1000']]],$f->maker);$c->review($f->entity,$review,$f->reviewer);
            $o=$s->prepare($f->entity,['command_key'=>(string)Str::uuid(),'review_id'=>$review,'period_id'=>$f->period,'policy_id'=>$f->policy,'backup_reference'=>'Synthetic isolated backup reference','backup_sha256'=>hash('sha256','synthetic backup'),'restore_reference'=>'Synthetic isolated restore reference','restore_sha256'=>hash('sha256','synthetic restore'),'scope_acknowledgment'=>'treasury_and_noncontrol_only'],$f->maker);$j=DB::table('accounting_opening_postings')->find($o)->journal_id;$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);$journals[]=$j;
        }
        $base=['entity'=>$f->entity,'actor'=>$f->maker->id,'action'=>'post'];$r=$this->race([[...$base,'source'=>$journals[0]],[...$base,'source'=>$journals[1]]]);sort($r);$this->assertSame(['blocked','posted'],$r);
        $j=DB::table('accounting_journals')->where('status','posted')->first();$r=$this->race([[...$base,'source'=>$j->id],[...$base,'source'=>$j->id]]);$this->assertSame(['posted','posted'],$r);
        $this->assertSame(1,DB::table('accounting_journals')->where('status','posted')->count());$this->assertSame(1,DB::table('accounting_opening_postings')->where('status','posted')->count());$this->assertSame(1,DB::table('accounting_outbox')->count());$this->assertSame('2026-12-08',DB::table('accounting_entities')->find($f->entity)->cutover_date);
    }
    public function test_competing_customer_adoptions_have_one_original_invoice_receipt_allocation_and_no_duplicate_cash():void
    {
        $f=new \Tests\Support\CustomerOpeningFixture;$first=$f->prepareOpening();$l=app(AccountingLedger::class);$s=app(\App\Services\AccountingOpeningPosting::class);$c=app(\App\Services\AccountingCutoverReview::class);
        $v=$f->reviewInput;$v['command_key']=(string)Str::uuid();$v['statement_reference'].=' independent candidate';$review=$c->prepare($f->entity,$v,$f->maker);$c->review($f->entity,$review,$f->reviewer);$second=$s->prepare($f->entity,[...$f->openingInput,'command_key'=>(string)Str::uuid(),'review_id'=>$review],$f->maker);$journals=[];
        foreach([$first,$second]as$root){$j=DB::table('accounting_opening_postings')->find($root)->journal_id;$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);$journals[]=$j;}
        $base=['entity'=>$f->entity,'actor'=>$f->maker->id,'action'=>'post'];$r=$this->race([[...$base,'source'=>$journals[0]],[...$base,'source'=>$journals[1]]]);sort($r);$this->assertSame(['blocked','posted'],$r);
        $j=DB::table('accounting_journals')->where('status','posted')->first();$this->assertSame(['posted','posted'],$this->race([[...$base,'source'=>$j->id],[...$base,'source'=>$j->id]]));
        foreach(['accounting_customer_opening_adoptions','accounting_sales_enrollments','accounting_sales_invoices','accounting_sales_clearings','accounting_sales_allocations','accounting_outbox']as$t)$this->assertSame(1,DB::table($t)->count(),$t);$this->assertSame(3,DB::table('accounting_customer_opening_sources')->count());$this->assertSame(2,DB::table('accounting_customer_opening_entries')->count());$this->assertSame(0,DB::table('accounting_sales_events')->count());
        $tb=collect($l->trialBalance($f->entity,$f->maker)['data'])->pluck('balance','code');$this->assertSame('3420.00',$tb['1010']);$this->assertSame('6840.00',$tb['1100']);$this->assertSame(1,DB::table('payments')->count());
    }
    public function test_competing_fx_approvals_and_duplicate_posts_have_one_position_effect():void{
        $f=new SalesLedgerFixture(['fx_treasury'=>'weighted_average_net_pnl']);config(['accounting.fx_enabled'=>true]);$l=app(AccountingLedger::class);$fx=app(\App\Services\AccountingFx::class);$accounts=[];
        foreach(['foreign'=>['1045','Synthetic USD bank','asset','debit'],'realized'=>['4750','Synthetic net realized FX','income','credit'],'unrealized'=>['4760','Synthetic net unrealized FX','income','credit']]as$k=>[$code,$name,$type,$normal])$accounts[$k]=$l->configure($f->entity,'accounts',['code'=>$code,'name'=>$name,'type'=>$type,'normal_balance'=>$normal,'posting'=>true],$f->maker);
        $profile=$fx->prepareProfile($f->entity,['command_key'=>(string)Str::uuid(),'currency'=>'USD','starts_on'=>'2026-12-08','foreign_bank_account_id'=>$accounts['foreign'],'base_bank_account_id'=>$f->accounts['1010'],'realized_account_id'=>$accounts['realized'],'unrealized_account_id'=>$accounts['unrealized'],'reason'=>'Synthetic race mapping independently reviewed'],$f->maker);$fx->approveProfile($f->entity,$profile,$f->reviewer);
        $v=['profile_id'=>$profile,'kind'=>'purchase','foreign_amount'=>'100','rate'=>'50','rate_date'=>'2026-12-08','document_date'=>'2026-12-08','accounting_date'=>'2026-12-08','period_id'=>$f->period,'policy_id'=>$f->policy,'evidence_reference'=>'Synthetic actual bank exchange proof','reason'=>'Synthetic concurrent treasury approval review'];
        $a=$fx->prepare($f->entity,['command_key'=>(string)Str::uuid(),'statement_reference'=>'SYNTH-FX-RACE-A',...$v],$f->maker);$b=$fx->prepare($f->entity,['command_key'=>(string)Str::uuid(),'statement_reference'=>'SYNTH-FX-RACE-B',...$v],$f->maker);
        $base=['entity'=>$f->entity,'actor'=>$f->reviewer->id];$r=$this->race([[...$base,'action'=>'fx_approve','source'=>$a],[...$base,'action'=>'fx_approve','source'=>$b]]);sort($r);$this->assertSame(['approved','blocked'],$r);
        $d=DB::table('accounting_fx_documents')->where('status','approved')->first();$l->transition($f->entity,$d->journal_id,'submit',$f->maker);$l->transition($f->entity,$d->journal_id,'approve',$f->reviewer);
        $r=$this->race([[...$base,'action'=>'post','source'=>$d->journal_id],[...$base,'action'=>'post','source'=>$d->journal_id]]);$this->assertSame(['posted','posted'],$r);$this->assertSame(10000,$fx->state($profile)['foreign_minor']);$this->assertSame(1,DB::table('accounting_fx_entries')->count());$this->assertSame(1,DB::table('accounting_outbox')->count());
    }

    public function test_credit_refund_approvals_executions_and_duplicate_posts_serialize_current_capacity(): void
    {
        $f = new SalesLedgerFixture; config(['accounting.sales_adjustments_enabled' => true]);
        $s = app(AccountingSalesPosting::class); $en = $f->enroll(); [$invoice] = $f->invoice($en); [$clearing] = $f->clearing($en);
        $input = ['clearing_id' => $clearing, 'amount' => '4000', 'refund_account_id' => $f->accounts['2310']];
        $a = $s->prepare($f->entity, 'refund_authorizations', $f->common($en) + $input, $f->maker);
        $b = $s->prepare($f->entity, 'refund_authorizations', $f->common($en) + $input, $f->maker);
        $base = ['entity' => $f->entity, 'actor' => $f->reviewer->id];
        $r = $this->race([[...$base, 'action' => 'refund_authorizations', 'source' => $a], [...$base, 'action' => 'refund_authorizations', 'source' => $b]]);
        sort($r); $this->assertSame(['approved', 'blocked'], $r);
        $auth = DB::table('accounting_refund_authorizations')->where('status', 'approved')->first(); $f->post($auth->journal_id);
        $input = ['authorization_id' => $auth->id, 'amount' => '4000', 'executed_on' => '2026-12-08', 'evidence_reference' => 'Synthetic separately verified actual execution'];
        $a = $s->prepare($f->entity, 'refunds', $f->common($en) + $input + ['execution_reference' => 'SYNTH-RACE-EXEC-A'], $f->maker);
        $b = $s->prepare($f->entity, 'refunds', $f->common($en) + $input + ['execution_reference' => 'SYNTH-RACE-EXEC-B'], $f->maker);
        $r = $this->race([[...$base, 'action' => 'refunds', 'source' => $a], [...$base, 'action' => 'refunds', 'source' => $b]]);
        sort($r); $this->assertSame(['approved', 'blocked'], $r);
        $refund = DB::table('accounting_sales_refunds')->where('status', 'confirmed')->first();
        $l = app(AccountingLedger::class); $l->transition($f->entity, $refund->journal_id, 'submit', $f->maker); $l->transition($f->entity, $refund->journal_id, 'approve', $f->reviewer);
        $r = $this->race([[...$base, 'action' => 'post', 'source' => $refund->journal_id], [...$base, 'action' => 'post', 'source' => $refund->journal_id]]);
        $this->assertSame(['posted', 'posted'], $r); $this->assertSame(1, DB::table('accounting_outbox')->where('journal_id', $refund->journal_id)->count());
        $input = ['invoice_id' => $invoice, 'amount' => '8000'];
        $a = $s->prepare($f->entity, 'credit_notes', $f->common($en) + $input, $f->maker);
        $b = $s->prepare($f->entity, 'credit_notes', $f->common($en) + $input, $f->maker);
        $r = $this->race([[...$base, 'action' => 'credit_notes', 'source' => $a], [...$base, 'action' => 'credit_notes', 'source' => $b]]);
        sort($r); $this->assertSame(['approved', 'blocked'], $r); $this->assertSame(1, DB::table('accounting_sales_credit_notes')->where('status', 'issued')->count());
    }

    public function test_competing_enrollment_allocation_and_duplicate_post_use_current_locked_sources(): void
    {
        $f = new SalesLedgerFixture; $s = app(AccountingSalesPosting::class); $l = app(AccountingLedger::class);
        $a = $s->prepare($f->entity, 'enrollments', $f->enrollInput, $f->maker);
        $b = $s->prepare($f->entity, 'enrollments', [...$f->enrollInput, 'command_key' => (string) Str::uuid()], $f->maker);
        $base = ['entity' => $f->entity, 'actor' => $f->reviewer->id];
        $results = $this->race([[...$base, 'action' => 'enrollments', 'source' => $a], [...$base, 'action' => 'enrollments', 'source' => $b]]);
        sort($results); $this->assertSame(['approved', 'blocked'], $results);
        $this->assertSame(1, DB::table('accounting_sales_enrollments')->where('status', 'approved')->count());
        $en = DB::table('accounting_sales_enrollments')->where('status', 'approved')->value('id');
        $a = $s->prepare($f->entity, 'invoices', $f->common($en) + ['crm_invoice_id' => $f->invoiceRef, 'tax_version_id' => $f->tax], $f->maker);
        $b = $s->prepare($f->entity, 'invoices', $f->common($en) + ['crm_invoice_id' => $f->invoiceRef, 'tax_version_id' => $f->tax], $f->maker);
        $results = $this->race([[...$base, 'action' => 'invoices', 'source' => $a], [...$base, 'action' => 'invoices', 'source' => $b]]);
        sort($results); $this->assertSame(['approved', 'blocked'], $results);
        $invoice = DB::table('accounting_sales_invoices')->where('status', 'issued')->value('id');
        $journal = DB::table('accounting_sales_events')->where('kind', 'invoice')->where('source_id', $invoice)->value('journal_id'); $f->post($journal);
        $payment = $f->payment();
        $clearInput = ['payment_id' => $payment, 'cleared_on' => '2026-12-08', 'evidence_reference' => 'Synthetic independent clearing proof reference'];
        $a = $s->prepare($f->entity, 'clearings', $f->common($en) + $clearInput + ['clearing_reference' => 'SYNTHETIC-CLEAR-RACE-A'], $f->maker);
        $b = $s->prepare($f->entity, 'clearings', $f->common($en) + $clearInput + ['clearing_reference' => 'SYNTHETIC-CLEAR-RACE-B'], $f->maker);
        $results = $this->race([[...$base, 'action' => 'clearings', 'source' => $a], [...$base, 'action' => 'clearings', 'source' => $b]]);
        sort($results); $this->assertSame(['approved', 'blocked'], $results);
        $clearing = DB::table('accounting_sales_clearings')->where('status', 'confirmed')->value('id');
        $journal = DB::table('accounting_sales_events')->where('kind', 'clearing')->where('source_id', $clearing)->value('journal_id'); $f->post($journal);
        $a = $s->prepare($f->entity, 'allocations', $f->common($en) + ['invoice_id' => $invoice, 'clearing_id' => $clearing, 'amount' => '4000'], $f->maker);
        $b = $s->prepare($f->entity, 'allocations', $f->common($en) + ['invoice_id' => $invoice, 'clearing_id' => $clearing, 'amount' => '4000'], $f->maker);
        $results = $this->race([[...$base, 'action' => 'allocations', 'source' => $a], [...$base, 'action' => 'allocations', 'source' => $b]]);
        sort($results); $this->assertSame(['approved', 'blocked'], $results);
        $this->assertSame(400000, (int) DB::table('accounting_sales_allocations')->where('status', 'approved')->sum('gross_minor'));
        $this->assertSame(3, DB::table('accounting_customer_entries')->count());
        $allocation = DB::table('accounting_sales_allocations')->where('status', 'approved')->value('id');
        $journal = DB::table('accounting_sales_events')->where('kind', 'allocation')->where('source_id', $allocation)->value('journal_id');
        $l->transition($f->entity, $journal, 'submit', $f->maker); $l->transition($f->entity, $journal, 'approve', $f->reviewer);
        $command = ['entity' => $f->entity, 'actor' => $f->maker->id, 'action' => 'post', 'source' => $journal];
        $this->assertSame(['posted', 'posted'], $this->race([$command, $command]));
        $this->assertSame(3, DB::table('accounting_outbox')->count()); $this->assertSame(5, DB::table('accounting_customer_entries')->count());
        $this->assertTrue($l->trialBalance($f->entity, $f->maker)['balanced']);
    }

    public function test_competing_partial_accrual_settlements_cannot_exceed_the_original_estimate():void
    {
        $f=new \Tests\Support\PurchasingFixture;config(['accounting.recognition_enabled'=>true]);$o=app(\App\Services\AccountingOperations::class);$root=$o->prepare($f->entity,'recognition','accrual',$f->header(['party_id'=>$f->supplier,'amount'=>'100','expense_account_id'=>$f->accounts['P5900'],'accrued_account_id'=>$f->accounts['2200'],'service_on'=>'2026-12-09','obligation_reference'=>'SYNTH-RACED-ESTIMATE']),$f->maker);$o->review($f->entity,$root,['decision'=>'approved','review_note'=>'Synthetic independent original obligation evidence'],$f->reviewer);$f->post(DB::table('accounting_operations')->find($root)->journal_id);$ids=[];foreach([1,2]as$i)$ids[]=$o->prepare($f->entity,'recognition','accrual_clear',$f->header(['root_id'=>$root,'settlement_basis'=>'cancel_estimate','amount'=>'60']),$f->maker);$base=['entity'=>$f->entity,'actor'=>$f->reviewer->id,'action'=>'recognition_review'];$results=$this->race([[...$base,'source'=>$ids[0]],[...$base,'source'=>$ids[1]]]);sort($results);$this->assertSame(['approved','blocked'],$results);$approved=DB::table('accounting_operations')->where('domain','recognition')->where('kind','accrual_clear')->where('status','approved')->get();$this->assertCount(1,$approved);$this->assertSame(6000,json_decode($approved->first()->plan,true)['gross_minor']);$this->assertNull(DB::table('accounting_recognition_claims')->where('operation_id',$approved->first()->id)->value('closed_root_id'));
    }

 public function test_competing_shared_invoice_portions_have_one_actual_cost_owner():void{
  $f=new \Tests\Support\PurchasingFixture;config(['accounting.recognition_enabled'=>true]);$o=app(\App\Services\AccountingOperations::class);$roots=[];foreach(['60','40']as$n){$r=$o->prepare($f->entity,'recognition','accrual',$f->header(['party_id'=>$f->supplier,'amount'=>$n,'expense_account_id'=>$f->accounts['P5900'],'accrued_account_id'=>$f->accounts['2200'],'service_on'=>'2026-12-09','obligation_reference'=>'SYNTH-SHARED-RACE-'.$n]),$f->maker);$o->review($f->entity,$r,['decision'=>'approved','review_note'=>'Synthetic independently evidenced original obligation'],$f->reviewer);$f->post(DB::table('accounting_operations')->find($r)->journal_id);$roots[]=$r;}$invoice=$f->purchaseInvoice($f->order('1','115'),'1','SYNTH-SHARED-RACE-INVOICE');$ids=[];foreach($roots as$i=>$root)$ids[]=$o->prepare($f->entity,'recognition','accrual_clear',$f->header(['root_id'=>$root,'settlement_basis'=>'shared_invoice','purchase_invoice_id'=>$invoice,'amount'=>$i===0?'60':'40','invoice_amount'=>'80']),$f->maker);$base=['entity'=>$f->entity,'actor'=>$f->reviewer->id,'action'=>'recognition_review'];$results=$this->race([[...$base,'source'=>$ids[0]],[...$base,'source'=>$ids[1]]]);sort($results);$this->assertSame(['approved','blocked'],$results);$this->assertSame(1,DB::table('accounting_recognition_allocations')->count());$this->assertSame(8000,(int)DB::table('accounting_recognition_allocations')->sum('actual_minor'));
 }
}
