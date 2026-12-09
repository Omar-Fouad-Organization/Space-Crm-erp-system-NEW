<?php
namespace App\Services;
use Illuminate\Support\Facades\{DB,Schema,Validator};

/** Allocate an already posted salary opening. Never replay historical expense or cash. */
class AccountingHistoricalPayroll
{
    public function enabled():bool{return config('accounting.historical_payroll_enabled')&&app(AccountingPayroll::class)->ready()&&Schema::hasTable('accounting_payroll_openings');}
    public function guard(object $r,object $actor):void
    {
        if($r->kind!=='historical_run')return;
        abort_unless($this->enabled(),503,'Historical salary continuity is disabled.');
        app(AccountingOperations::class)->permission($actor,'payroll','enroll');app(PermissionPolicy::class)->authorize('accounting.cutover_view',$actor);app(AccountingLedger::class)->exhibition(null,$actor);
    }
    public function plan(int $entity,array $v,object $employee,object $party,object $actor,?int $own):array
    {
        abort_unless($this->enabled(),503,'Historical salary enrollment is disabled.');
        app(AccountingOperations::class)->permission($actor,'payroll','enroll');
        $rules=['employee_id'=>'required|integer','party_id'=>'required|integer','month'=>'required|date_format:Y-m','opening_line_id'=>'required|integer','historical_gross'=>'required|string','historical_deductions'=>'required|string','historical_paid'=>'required|string'];
        abort_if(array_diff(array_keys($v['data']),array_keys($rules)),422,'Unsupported historical salary fields.');$d=Validator::make($v['data'],$rules)->validate();
        $e=DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();
        $end=\Carbon\CarbonImmutable::parse($d['month'].'-01')->endOfMonth()->toDateString();
        abort_unless($e->cutover_approved_at&&$e->cutover_date&&$end<=$e->cutover_date&&$employee->hire_date<=$d['month'].'-01'&&$v['accounting_date']>=$e->cutover_date&&$v['document_date']>=$e->cutover_date,422,'Enroll only a completed pre-cutover employment month against the approved opening boundary.');
        abort_if(DB::table('accounting_payroll_months')->where('entity_id',$entity)->where('employee_id',$employee->id)->where('month',$d['month'])->when($own,fn($q)=>$q->where('operation_id','<>',$own))->lockForUpdate()->first(),409,'This employee month already has a salary authority.');
        $gross=AccountingLedger::minor($d['historical_gross']);$deduction=AccountingLedger::minor($d['historical_deductions']);$paid=AccountingLedger::minor($d['historical_paid']);
        abort_unless($gross>0&&$deduction>=0&&$paid>=0&&$deduction+$paid<=$gross,422,'Reconcile gross less prior deductions and actual salary cash; do not include commission cash.');$remaining=$gross-$deduction-$paid;
        abort_unless($remaining>0,422,'This path enrolls an unpaid opening liability; zero-balance histories require separate evidence without fabricated GL.');
        $line=DB::table('accounting_journal_lines as l')->join('accounting_journals as j','j.id','=','l.journal_id')->where('l.id',$d['opening_line_id'])->where('j.entity_id',$entity)->where('j.source_type','historical_opening')->where('j.status','posted')->where('j.accounting_date',$e->cutover_date)->select('l.*')->lockForUpdate()->first();
        abort_unless($line&&$line->debit_minor===0&&(int)$line->credit_minor>0&&DB::table('accounting_opening_postings')->where('journal_id',$line->journal_id)->where('status','posted')->exists(),422,'Select an actual posted, reviewed salary opening liability line.');
        $account=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$line->account_id)->lockForUpdate()->first();abort_unless($account&&$account->type==='liability'&&$account->normal_balance==='credit'&&$account->posting&&$account->control_ledger===null,422,'Use a dedicated noncontrol salary opening liability; never commission, customer or employee control balances.');
        $used=0;foreach(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','payroll')->where('kind','historical_run')->where('status','approved')->when($own,fn($q)=>$q->where('id','<>',$own))->lockForUpdate()->get()as$r){$p=json_decode($r->plan,true);if((int)$p['opening_line_id']===(int)$line->id)$used+=$p['net_minor'];}
        abort_unless($used+$remaining<=(int)$line->credit_minor,409,'Historical salary allocations exceed the retained opening line.');
        // The account must contain only this opening and this path's posted allocations.
        $ids=DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','payroll')->where('kind','historical_run')->where('status','approved')->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(plan,'$.opening_line_id')) AS UNSIGNED) = ?",[$line->id])->whereNotNull('journal_id')->pluck('journal_id');
        abort_if(DB::table('accounting_journal_lines as l')->join('accounting_journals as j','j.id','=','l.journal_id')->where('j.entity_id',$entity)->where('j.status','posted')->where('l.account_id',$line->account_id)->where('l.id','<>',$line->id)->whereNotIn('j.id',$ids)->exists(),409,'Opening account has other activity; independently reconcile it before salary enrollment.');
        $m=$party->mapping;
        return ['employee_id'=>$employee->id,'user_id'=>$employee->user_id,'party_id'=>$party->id,'month'=>$d['month'],'opening_line_id'=>$line->id,'opening_sha256'=>AccountingSalesPosting::fingerprint((array)$line),'cutover_date'=>$e->cutover_date,'historical_gross_minor'=>$gross,'historical_deduction_minor'=>$deduction,'historical_paid_minor'=>$paid,'gross_minor'=>$remaining,'net_minor'=>$remaining,'deduction_minor'=>0,'base_minor'=>$remaining,'commission_cash_minor'=>0,'commission_actions'=>[],'items'=>[],'lines'=>[['account_id'=>$line->account_id,'debit'=>CommissionMath::money($remaining),'credit'=>'0.00'],['account_id'=>$m['payable_account_id'],'debit'=>'0.00','credit'=>CommissionMath::money($remaining)]],'basis'=>'Unpaid salary opening reclassification only. Prior salary cost, deductions, cash and commission remain in their original books; none are posted again.'];
    }
    public function approved(object $r):void
    {
        if($r->kind!=='historical_run')return;$p=json_decode($r->plan,true);DB::table('accounting_payroll_openings')->insert(['operation_id'=>$r->id,'opening_line_id'=>$p['opening_line_id']]);
    }
}
