<?php
namespace App\Services;

use Illuminate\Support\Facades\{DB,Schema,Validator};

/** Reviewed salary sources. Commission cash and expense remain owned by the native ledger. */
class AccountingPayroll
{
    private function o():AccountingOperations{return app(AccountingOperations::class);}
    public function ready():bool{return config('accounting.payroll_enabled')&&Schema::hasTable('accounting_payroll_months')&&Schema::hasTable('accounting_payroll_commissions')&&Schema::hasTable('accounting_payroll_cash_references');}
    private function validate(array $input,array $rules):array{abort_if(array_diff(array_keys($input),array_keys($rules)),422,'Unsupported payroll fields.');return Validator::make($input,$rules)->validate();}
    private function money(string $value):int{$n=AccountingLedger::minor($value);abort_unless($n>=0,422,'Payroll amounts cannot be negative.');return $n;}
    public function employee(int $id,object $actor):object
    {
        $e=app(RecordAccess::class)->query('employees',$actor)->where('id',$id)->lockForUpdate()->first();abort_unless($e,404);return $e;
    }
    private function party(int $entity,int $id,int $employee,int $expo,object $actor):object
    {
        $p=DB::table('accounting_operating_parties')->where('entity_id',$entity)->where('id',$id)->where('kind','employee')->lockForUpdate()->first();abort_unless($p,404);$p->mapping=json_decode($p->profile,true);abort_unless((int)$p->mapping['employee_id']===$employee&&DB::table('accounting_party_exhibitions')->where('party_id',$id)->where('exhibition_id',$expo)->exists(),404);$e=$this->employee($employee,$actor);abort_unless((int)$e->user_id===(int)$p->mapping['user_id']&&$e->currency==='EGP',409,'Employee identity/currency changed; reconcile before payroll.');return $p;
    }
    private function parent(int $entity,int $id,string $kind,int $party,array $v,object $actor):object
    {
        $r=$this->o()->document($entity,$id,$actor);abort_unless($r->domain==='payroll'&&$r->kind===$kind&&(int)$r->party_id===$party&&(int)$r->exhibition_id===$v['exhibition_id']&&$r->document_date<=$v['document_date'],422,'Select the matching approved payroll source.');return $r;
    }
    public function reviewer(object $r,object $actor):void
    {
        app(AccountingHistoricalPayroll::class)->guard($r,$actor);app(AccountingPayrollAdjustments::class)->guard($r,$actor,'approve');$d=json_decode($r->input,true);$employee=$this->employee((int)$d['employee_id'],$actor);$plan=json_decode($r->plan,true);abort_if((int)$employee->user_id===(int)$actor->id||(int)$plan['user_id']===(int)$actor->id,403,'Do not approve your own payroll or salary payment.');
    }
    public function commission(int $entity,string $id,int $employee,int $expo,string $month,object $actor,?int $own=null):array
    {
        app(CommissionAccess::class)->permission('view',$actor);app(PermissionPolicy::class)->authorize('commissions.view_all',$actor);
        $a=DB::table('commission_actions')->where('id',$id)->where('status','approved')->whereIn('kind',['payout','recovery'])->lockForUpdate()->first();abort_unless($a&&(int)$a->salesperson_id===$employee&&$a->currency==='EGP',422,'Only existing approved actual commission cash may be included.');app(CommissionAccess::class)->account($a->account_id,$actor);$deal=DB::table('deals')->find($a->deal_id);abort_unless((int)$deal->exhibition_id===$expo,422,'Commission must belong to the payroll exhibition.');$d=json_decode($a->payload,true);abort_unless(substr($d['paid_date']??'',0,7)===$month,422,'Use the actual commission settlement month.');
        abort_if(DB::table('accounting_payroll_commissions')->where('action_id',$id)->when($own,fn($q)=>$q->where('operation_id','<>',$own))->lockForUpdate()->first(),409,'This commission cash is already represented by a payroll statement.');
        $entries=DB::table('commission_ledger_entries')->where('action_id',$id)->orderBy('id')->get();abort_unless($entries->isNotEmpty(),422);$total=0;$evidence=[];
        foreach($entries as$entry){$amount=CommissionMath::cents($a->kind==='payout'?$entry->cash_paid_delta:$entry->cash_recovered_delta);abort_unless($amount>0,422);$total+=$amount;
            $effect=DB::table('accounting_commission_effects')->where('entity_id',$entity)->where('commission_entry_id',$entry->id)->first();
            if($effect){$booking=DB::table('accounting_commission_posts')->where('effect_id',$effect->id)->where('status','approved')->first();}
            else{$effect=DB::table('accounting_historical_commission_effects')->where('entity_id',$entity)->where('commission_entry_id',$entry->id)->first();$booking=$effect?DB::table('accounting_historical_commission_bookings')->where('effect_id',$effect->id)->where('status','posted')->first():null;}
            abort_unless($effect&&$booking&&DB::table('accounting_outbox')->where('journal_id',$booking->journal_id)->exists(),422,'Post the existing authoritative commission GL effect first; payroll never substitutes its own expense or cash.');$evidence[]=['entry_id'=>$entry->id,'journal_id'=>$booking->journal_id,'entry_sha256'=>AccountingSalesPosting::fingerprint((array)$entry)];
        }
        abort_unless($total===CommissionMath::cents($a->amount),409);return ['action_id'=>$id,'kind'=>$a->kind,'amount_minor'=>$total,'paid_on'=>$d['paid_date'],'reference'=>$d['reference'],'evidence'=>$evidence];
    }
    public function plan(int $entity,string $kind,array $v,object $actor,?int $own=null):array
    {
        abort_unless($this->ready(),503,'Payroll is disabled.');$d=$v['data'];$employee=$this->employee((int)($d['employee_id']??0),$actor);$plan=['lines'=>[],'items'=>[],'employee_id'=>$employee->id,'user_id'=>$employee->user_id];$lines=[];$add=function(int $account,int $debit,int $credit)use(&$lines){if($debit||$credit)$lines[]=['account_id'=>$account,'debit'=>CommissionMath::money($debit),'credit'=>CommissionMath::money($credit)];};
        if($kind==='employee_setup'){
            $d=$this->validate($d,['employee_id'=>'required|integer','code'=>'required|string|regex:/^[A-Z0-9_-]{2,30}$/D','expense_account_id'=>'required|integer','payable_account_id'=>'required|integer','bank_account_id'=>'required|integer','deduction_account_id'=>'required|integer']);abort_unless($employee->currency==='EGP'&&$employee->status==='active',422,'Use an active EGP employee; no employee or salary is created/changed by payroll.');
            foreach(['expense'=>['expense',null],'payable'=>['liability','employee'],'bank'=>['asset',null],'deduction'=>['liability',null]]as$key=>[$type,$control])$this->o()->account($entity,$d[$key.'_account_id'],$type,$control);
            abort_unless(count(array_unique(array_intersect_key($d,array_flip(['expense_account_id','payable_account_id','bank_account_id','deduction_account_id']))))===4,422);abort_if(DB::table('accounting_operating_parties')->where('entity_id',$entity)->where(fn($q)=>$q->where('code',$d['code'])->orWhere('registration','EMPLOYEE:'.$employee->id))->exists(),409,'Employee payroll mapping already exists.');return $plan+['employee_setup'=>$d+['user_id'=>$employee->user_id,'name'=>$employee->name]];
        }
        abort_unless(isset($d['party_id']),422);$p=$this->party($entity,(int)$d['party_id'],$employee->id,$v['exhibition_id'],$actor);$plan['party_id']=$p->id;$m=$p->mapping;
        foreach(['expense'=>['expense',null],'payable'=>['liability','employee'],'bank'=>['asset',null],'deduction'=>['liability',null]]as$key=>[$type,$control])$this->o()->account($entity,$m[$key.'_account_id'],$type,$control);
        if(!empty($v['replaces_id'])){abort_unless(app(AccountingPayrollAdjustments::class)->enabled(),503,'Linked payroll correction is disabled.');$this->o()->permission($actor,'payroll','correct');}
        if(in_array($kind,['correction','salary_return','void'],true))return app(AccountingPayrollAdjustments::class)->plan($entity,$kind,$v,$employee,$p,$actor,$own);
        if($kind==='historical_zero')return app(AccountingHistoricalPayroll::class)->zeroPlan($entity,$v,$employee,$p,$actor,$own);
        if($kind==='historical_run')return app(AccountingHistoricalPayroll::class)->plan($entity,$v,$employee,$p,$actor,$own);
        if($kind==='contract'){
            $d=$this->validate($d,['employee_id'=>'required|integer','party_id'=>'required|integer','base_salary'=>'required|string','effective_month'=>'required|date_format:Y-m','supersedes_id'=>'nullable|integer','proration_policy'=>'nullable|in:calendar_days','employment_ends_on'=>'nullable|date_format:Y-m-d','policy_reference'=>'nullable|string|min:12|max:500']);$base=$this->money($d['base_salary']);abort_unless($base>0,422);$prior=$this->o()->records($entity,'contract',$p->id,'payroll')->last();if($prior&&(int)$prior->id!==$own){abort_unless((int)($d['supersedes_id']??0)===(int)$prior->id&&$d['effective_month']>json_decode($prior->input,true)['effective_month'],409,'Use an explicit prospective contract revision.');}else abort_if(!$prior&&!empty($d['supersedes_id']),422);
            abort_if(DB::table('accounting_payroll_months')->where('entity_id',$entity)->where('employee_id',$employee->id)->where('month','>=',$d['effective_month'])->lockForUpdate()->first(),409,'Contract cannot rewrite an already approved payroll month.');return $plan+['base_minor'=>$base,'effective_month'=>$d['effective_month'],...app(AccountingPayrollProration::class)->contract($d,$employee)];
        }
        if($kind==='run'){
            $d=$this->validate($d,['employee_id'=>'required|integer','party_id'=>'required|integer','contract_id'=>'required|integer','month'=>'required|date_format:Y-m','earnings'=>'present|array|max:30','deductions'=>'present|array|max:30','commission_actions'=>'present|array|max:100','commission_actions.*'=>'required|uuid|distinct','earnings.*'=>'array:label,amount','deductions.*'=>'array:label,amount','earnings.*.label'=>'required|string|min:3|max:100','deductions.*.label'=>'required|string|min:3|max:100','earnings.*.amount'=>'required|string','deductions.*.amount'=>'required|string']);$start=$d['month'].'-01';$end=\Carbon\CarbonImmutable::parse($start)->endOfMonth()->toDateString();abort_unless($end<=$v['document_date'],422,'Use a completed employment month.');$contract=$this->parent($entity,$d['contract_id'],'contract',$p->id,$v,$actor);$eligible=$this->o()->records($entity,'contract',$p->id,'payroll')->filter(fn($r)=>json_decode($r->input,true)['effective_month']<=$d['month'])->last();abort_unless($eligible&&(int)$eligible->id===(int)$contract->id,409,'Select the effective independently approved contract.');abort_if(DB::table('accounting_payroll_months')->where('entity_id',$entity)->where('employee_id',$employee->id)->where('month',$d['month'])->when($own,fn($q)=>$q->where('operation_id','<>',$own))->lockForUpdate()->first(),409,'This employee month is already approved.');
            $calculation=app(AccountingPayrollProration::class)->month($employee,$contract,$start,$end,$v['document_date']);$gross=$calculation['base_minor'];$deduct=0;foreach($d['earnings']as$item)$gross+=$this->money($item['amount']);foreach($d['deductions']as$item)$deduct+=$this->money($item['amount']);abort_unless($gross>0&&$deduct<=$gross,422);$net=$gross-$deduct;$commissions=[];$commissionNet=0;foreach($d['commission_actions']as$id){$item=$this->commission($entity,$id,$employee->user_id,$v['exhibition_id'],$d['month'],$actor,$own);$commissions[]=$item;$commissionNet+=$item['amount_minor']*($item['kind']==='payout'?1:-1);}
            $add($m['expense_account_id'],$gross,0);$add($m['payable_account_id'],0,$net);$add($m['deduction_account_id'],0,$deduct);$plan+=['month'=>$d['month'],'gross_minor'=>$gross,'net_minor'=>$net,'deduction_minor'=>$deduct,'commission_cash_minor'=>$commissionNet,'commission_actions'=>$commissions,...$calculation,'basis'=>'Reviewed salary and explicit earnings/deductions only. Existing settled commission cash is a nonposting payslip reference, never salary expense or another bank payment. No statutory rate or proration is inferred.'];
        }elseif($kind==='salary_payment'){
            $this->o()->permission($actor,'payroll','pay');$d=$this->validate($d,['employee_id'=>'required|integer','party_id'=>'required|integer','run_id'=>'required|integer','amount'=>'required|string','execution_reference'=>'required|string|min:8|max:100']);$adjust=app(AccountingPayrollAdjustments::class);$run=$adjust->root($entity,$d['run_id'],$p->id,$v,$actor);$adjust->writable($run);$state=$adjust->state($entity,$run);$adjust->chronology($state,$v);abort_unless($state['active'],422,'Post the salary run or its replacement first.');$amount=$this->money($d['amount']);$used=0;foreach($this->o()->records($entity,'salary_payment',$p->id,'payroll')as$r)if((int)$r->id!==$own&&(int)json_decode($r->input,true)['run_id']===(int)$run->id)$used+=json_decode($r->plan,true)['gross_minor'];abort_unless($amount>0&&$used+$amount<=$state['net_minor']+$state['returned_minor'],422,'Pay only remaining salary net; commission cash is already recorded elsewhere.');$adjust->execution($entity,$kind,$v,$p->id,$own);if($adjust->history($entity,$run->id))$plan+=['settlement_revision_id'=>$state['revision_id'],'settlement_state_sha256'=>AccountingSalesPosting::fingerprint($state)];$add($m['payable_account_id'],$amount,0);$add($m['bank_account_id'],0,$amount);$plan['gross_minor']=$amount;
        }else abort(422,'Unsupported payroll source.');
        foreach(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','payroll')->where('party_id',$p->id)->where('status','approved')->when($own,fn($q)=>$q->where('id','<>',$own))->lockForUpdate()->get()as$r)if($r->journal_id)abort_unless($this->o()->posted($r),409,'Post earlier payroll financial sources first.');$plan['lines']=$lines;return $plan;
    }
    public function approved(object $r,object $actor):void
    {
        $plan=json_decode($r->plan,true);app(AccountingPayrollAdjustments::class)->approved($r);if($r->kind==='employee_setup'){$d=$plan['employee_setup'];$id=DB::table('accounting_operating_parties')->insertGetId(['entity_id'=>$r->entity_id,'kind'=>'employee','code'=>$d['code'],'name'=>$d['name'],'registration'=>'EMPLOYEE:'.$d['employee_id'],'setup_id'=>$r->id,'profile'=>json_encode($d),'created_by'=>$r->created_by,'created_at'=>now()]);DB::table('accounting_party_exhibitions')->insert(['party_id'=>$id,'exhibition_id'=>$r->exhibition_id]);DB::table('accounting_operations')->where('id',$r->id)->update(['party_id'=>$id]);}
        app(AccountingHistoricalPayroll::class)->approved($r);if(in_array($r->kind,['run','historical_run','historical_zero'],true)){try{DB::table('accounting_payroll_months')->insert(['entity_id'=>$r->entity_id,'employee_id'=>$plan['employee_id'],'month'=>$plan['month'],'operation_id'=>$r->id]);foreach($plan['commission_actions']as$action)DB::table('accounting_payroll_commissions')->insert(['action_id'=>$action['action_id'],'operation_id'=>$r->id]);}catch(\Illuminate\Database\UniqueConstraintViolationException $e){abort(409,'This employee month or commission cash already belongs to another approved payroll statement.');}}
    }
    public function options(int $entity,object $actor):array
    {
        $this->o()->permission($actor,'payroll','view');app(AccountingLedger::class)->entity($entity,$actor);
        $employees=app(RecordAccess::class)->query('employees',$actor)->get(['id','name','user_id']);
        $accounts=DB::table('accounting_sales_commission_profiles')->where('entity_id',$entity)->where('status','approved')->pluck('commission_account_id')->merge(DB::table('accounting_historical_commission_profiles')->where('entity_id',$entity)->pluck('commission_account_id'));
        $actions=DB::table('commission_actions')->whereIn('account_id',app(CommissionAccess::class)->accounts($actor)->whereIn('id',$accounts)->select('id'))->whereIn('salesperson_id',$employees->pluck('user_id'))->where('status','approved')->whereIn('kind',['payout','recovery'])->orderByDesc('created_at')->get(['id','kind','amount','salesperson_id','payload'])->map(function($r){$p=json_decode($r->payload,true);return ['id'=>$r->id,'kind'=>$r->kind,'amount'=>$r->amount,'user_id'=>$r->salesperson_id,'paid_on'=>$p['paid_date'],'reference'=>$p['reference']];});
        $openings=[];$historical=[];if(app(PermissionPolicy::class)->allows('accounting.payroll_enroll',$actor)&&app(PermissionPolicy::class)->allows('accounting.cutover_view',$actor)&&($actor->role==='super_admin'||$actor->all_exhibitions&&app(PermissionPolicy::class)->allows('accounting.organization',$actor)))$historical=DB::table('accounting_journal_lines as l')->join('accounting_journals as j','j.id','=','l.journal_id')->join('accounting_accounts as a','a.id','=','l.account_id')->where('j.entity_id',$entity)->where('j.source_type','historical_opening')->where('j.status','posted')->where('a.type','liability')->whereNull('a.control_ledger')->where('l.credit_minor','>',0)->get(['l.id','a.code','a.name','j.source_reference']);if(app(PermissionPolicy::class)->allows('accounting.payroll_enroll',$actor)&&app(PermissionPolicy::class)->allows('accounting.cutover_view',$actor)&&($actor->role==='super_admin'||$actor->all_exhibitions&&app(PermissionPolicy::class)->allows('accounting.organization',$actor)))$openings=DB::table('accounting_opening_postings as o')->join('accounting_journals as j','j.id','=','o.journal_id')->where('o.entity_id',$entity)->where('o.status','posted')->where('j.status','posted')->get(['o.id','j.source_reference','j.accounting_date']);return ['posted_openings'=>$openings,'opening_lines'=>$historical,'employees'=>$employees,'commission_actions'=>$actions,'basis'=>'Existing approved native commission cash. Inclusion additionally requires matching event/month and posted GL; payroll does not execute it again.'];
    }
    public function prepared(int $id):void
    {
        $r=DB::table('accounting_operations')->find($id);if(!in_array($r->kind,['salary_payment','salary_return'],true))return;if(app(AccountingPayrollAdjustments::class)->alias($r))return;$d=json_decode($r->input,true);$this->cashClaim(['reference_key'=>hash('sha256','EGP|bank_transfer|'.mb_strtoupper(trim($d['execution_reference']))),'operation_id'=>$id]);
    }
    public function claimNative(string $id,string $key,string $currency,string $method):void
    {
        if($currency==='EGP'&&$method==='bank_transfer'&&Schema::hasTable('accounting_payroll_cash_references'))$this->cashClaim(['reference_key'=>$key,'action_id'=>$id]);
    }
    private function cashClaim(array $row):void{try{DB::table('accounting_payroll_cash_references')->insert($row);}catch(\Illuminate\Database\UniqueConstraintViolationException $e){abort(409,'This bank reference already belongs to a salary or native commission command.');}}
    public function guardNativeReference(string $currency,string $reference,string $method):void
    {
        if($currency!=='EGP'||$method!=='bank_transfer'||!Schema::hasTable('accounting_operations'))return;
        abort_if(DB::table('accounting_operations')->where('domain','payroll')->whereIn('kind',['salary_payment','salary_return'])->whereRaw("UPPER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(`input`,'$.execution_reference')))) = ?",[mb_strtoupper(trim($reference))])->exists(),409,'This reference is retained by a salary transfer; do not record the same cash again as commission.');
    }
}
