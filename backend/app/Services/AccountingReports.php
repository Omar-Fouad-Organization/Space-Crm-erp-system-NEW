<?php
namespace App\Services;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\{DB,Validator};

/** Complete entity management books only; never silently return a partial private ledger. */
class AccountingReports
{
    private function decimal(string|int $minor):string{return (string)BigDecimal::of($minor)->dividedBy(100,2);}
    public function access(int $entity,object $actor):void
    {
        app(AccountingLedger::class)->entity($entity,$actor);app(AccountingLedger::class)->exhibition(null,$actor);app(PermissionPolicy::class)->authorize('accounting.reports_view',$actor);app(PermissionPolicy::class)->authorize('financial.fields.view',$actor);
        $all=DB::table('accounting_journals')->where('entity_id',$entity)->where('status','posted');$visible=app(AccountingLedger::class)->reportScope($entity,$actor)->where('status','posted');
        abort_unless((clone $all)->count()===(clone $visible)->count(),403,'Complete entity reports require visibility of every posted journal, including protected payroll.');
    }
    private function dates(array $input):array
    {
        abort_if(array_diff(array_keys($input),['from','to','compare_from','compare_to','account_id','page']),422,'Unsupported report fields.');
        return Validator::make($input,['from'=>'required|date_format:Y-m-d','to'=>'required|date_format:Y-m-d|after_or_equal:from','compare_from'=>'required_with:compare_to|date_format:Y-m-d','compare_to'=>'required_with:compare_from|date_format:Y-m-d|after_or_equal:compare_from','account_id'=>'sometimes|integer|min:1','page'=>'sometimes|integer|min:1|max:100000'])->validate();
    }
    private function rows(int $entity,string $from,string $to):array
    {
        $sums=DB::table('accounting_journal_lines as l')->join('accounting_journals as j','j.id','=','l.journal_id')->where('j.entity_id',$entity)->where('j.status','posted')->where('j.accounting_date','<=',$to)->groupBy('l.account_id')->selectRaw('l.account_id,SUM(l.debit_minor) AS debit_minor,SUM(l.credit_minor) AS credit_minor,SUM(CASE WHEN j.accounting_date < ? THEN CAST(l.debit_minor AS DECIMAL(38,0))-CAST(l.credit_minor AS DECIMAL(38,0)) ELSE 0 END) AS opening_minor',[$from])->get()->keyBy('account_id');
        $pl=DB::table('accounting_journal_lines as l')->join('accounting_journals as j','j.id','=','l.journal_id')->where('j.entity_id',$entity)->where('j.status','posted')->whereBetween('j.accounting_date',[$from,$to])->whereNotIn('j.id',DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','lifecycle')->whereIn('kind',['year_end','year_end_reversal'])->where('status','approved')->whereNotNull('journal_id')->select('journal_id'))->groupBy('l.account_id')->selectRaw('l.account_id,SUM(CAST(l.debit_minor AS DECIMAL(38,0))-CAST(l.credit_minor AS DECIMAL(38,0))) AS n')->get()->keyBy('account_id');$accounts=DB::table('accounting_accounts')->where('entity_id',$entity)->orderBy('code')->get();abort_if($accounts->count()>10000,422,'Use a separately reviewed large-chart export.');$rows=[];$totals=array_fill_keys(['asset','liability','equity','income','expense'],'0');$movementIncome=BigDecimal::zero();$movementExpense=BigDecimal::zero();$debit=BigDecimal::zero();$credit=BigDecimal::zero();
        foreach($accounts as$a){$s=$sums[$a->id]??null;if(!$s)continue;$d=BigDecimal::of($s->debit_minor);$c=BigDecimal::of($s->credit_minor);$closing=$d->minus($c);$opening=BigDecimal::of($s->opening_minor);$movement=$closing->minus($opening);$signed=in_array($a->type,['liability','equity','income'],true)?$closing->negated():$closing;$totals[$a->type]=(string)BigDecimal::of($totals[$a->type])->plus($signed);$operating=BigDecimal::of($pl[$a->id]->n??0);if($a->type==='income')$movementIncome=$movementIncome->minus($operating);if($a->type==='expense')$movementExpense=$movementExpense->plus($operating);$debit=$debit->plus($d);$credit=$credit->plus($c);
            $rows[]=['id'=>$a->id,'code'=>$a->code,'name'=>$a->name,'type'=>$a->type,'normal_balance'=>$a->normal_balance,'control_ledger'=>$a->control_ledger,'opening'=>$this->decimal((string)$opening),'debit'=>$this->decimal($s->debit_minor),'credit'=>$this->decimal($s->credit_minor),'movement'=>$this->decimal((string)$movement),'closing'=>$this->decimal((string)$closing)];}
        $profit=BigDecimal::of($totals['income'])->minus($totals['expense']);$difference=BigDecimal::of($totals['asset'])->minus($totals['liability'])->minus($totals['equity'])->minus($profit);
        return ['accounts'=>$rows,'trial_balance'=>['debit'=>$this->decimal((string)$debit),'credit'=>$this->decimal((string)$credit),'balanced'=>$debit->isEqualTo($credit)],'income_statement'=>['income'=>$this->decimal((string)$movementIncome),'expense'=>$this->decimal((string)$movementExpense),'profit'=>$this->decimal((string)$movementIncome->minus($movementExpense))],'balance_sheet'=>['assets'=>$this->decimal($totals['asset']),'liabilities'=>$this->decimal($totals['liability']),'posted_equity'=>$this->decimal($totals['equity']),'unclosed_profit'=>$this->decimal((string)$profit),'difference'=>$this->decimal((string)$difference),'balanced'=>$difference->isZero()]];
    }
    public function statements(int $entity,array $input,object $actor):array
    {
        $v=$this->dates($input);return DB::transaction(function()use($entity,$v,$actor){DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();$this->access($entity,$actor);$e=DB::table('accounting_entities')->find($entity);return ['currency'=>'EGP','from'=>$v['from'],'to'=>$v['to'],'cutover_date'=>$e->cutover_date,'basis'=>'Management books from posted accounting dates only. Opening income/expense accounts remain in cumulative unclosed profit. Historical CRM records are included only through explicit enrollment; external bank, statutory and disclosure completeness is not certified.','current'=>$this->rows($entity,$v['from'],$v['to']),'comparison'=>isset($v['compare_from'])?['from'=>$v['compare_from'],'to'=>$v['compare_to'],...$this->rows($entity,$v['compare_from'],$v['compare_to'])]:null];});
    }
    public function ledger(int $entity,array $input,object $actor):array
    {
        $v=$this->dates($input);abort_unless(isset($v['account_id']),422,'Select an account.');return DB::transaction(function()use($entity,$v,$actor){DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();$this->access($entity,$actor);$a=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$v['account_id'])->first();abort_unless($a,404);$q=DB::table('accounting_journal_lines as l')->join('accounting_journals as j','j.id','=','l.journal_id')->where('j.entity_id',$entity)->where('j.status','posted')->where('l.account_id',$a->id);$opening=(clone$q)->where('j.accounting_date','<',$v['from'])->selectRaw('COALESCE(SUM(CAST(l.debit_minor AS DECIMAL(38,0))-CAST(l.credit_minor AS DECIMAL(38,0))),0) AS amount')->first()->amount;$q->whereBetween('j.accounting_date',[$v['from'],$v['to']]);$page=$v['page']??1;$total=(clone$q)->count();$rows=$q->orderBy('j.accounting_date')->orderBy('j.id')->orderBy('l.line_number')->offset(($page-1)*100)->limit(100)->get(['j.id as journal_id','j.number','j.accounting_date','j.source_type','j.source_reference','l.id','l.debit_minor','l.credit_minor']);foreach($rows as$r){$r->debit=$this->decimal($r->debit_minor);$r->credit=$this->decimal($r->credit_minor);unset($r->debit_minor,$r->credit_minor);}return ['account'=>$a,'opening'=>$this->decimal($opening),'data'=>$rows,'page'=>$page,'per_page'=>100,'total'=>$total,'currency'=>'EGP'];});
    }
}
