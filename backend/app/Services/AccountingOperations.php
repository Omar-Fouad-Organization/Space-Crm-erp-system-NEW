<?php
namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\{DB,Schema,Validator};

/** Typed operating sources share the existing GL boundary, never a parallel ledger. */
class AccountingOperations
{
    private function schemaReady():bool{foreach(['accounting_operations','accounting_operating_parties','accounting_party_exhibitions','accounting_operation_entries']as$t)if(!Schema::hasTable($t))return false;return true;}
    public function enabled(?string $domain=null):bool{return config('accounting.operations_enabled')&&app(AccountingLedger::class)->ready()&&$this->schemaReady()&&($domain!=='expenses'||app(AccountingEmployeeExpenses::class)->enabled())&&($domain!=='lifecycle'||app(AccountingLifecycle::class)->enabled())&&($domain!=='recognition'||app(AccountingRecognition::class)->enabled())&&($domain!=='budgets'||config('accounting.budgets_enabled'))&&($domain!=='payroll'||app(AccountingPayroll::class)->ready());}
    private function planner(string $domain):object{return match($domain){'expenses'=>app(AccountingEmployeeExpenses::class),'lifecycle'=>app(AccountingLifecycle::class),'purchases'=>app(AccountingPurchases::class),'budgets'=>app(AccountingBudgets::class),'payroll'=>app(AccountingPayroll::class),'recognition'=>app(AccountingRecognition::class),default=>abort(422)};}
    public function permission(object $actor,string $domain,string $action):void
    {
        abort_unless(in_array($domain,['purchases','budgets','payroll','recognition','lifecycle','expenses'],true),422);
        if($domain==='expenses')app(PermissionPolicy::class)->authorize('employees.view',$actor);if($domain==='payroll')foreach(['employees.view','employees.salary.view','commissions.view_all']as$p)app(PermissionPolicy::class)->authorize($p,$actor);
        foreach(['accounting.view','financial.fields.view','accounting.'.$domain.'_view','accounting.'.$domain.'_'.$action]as$p)app(PermissionPolicy::class)->authorize($p,$actor);
    }
    public function scope($query,object $actor)
    {
        if($actor->role!=='super_admin'){
            if(!$actor->all_exhibitions)$query->whereIn('exhibition_id',DB::table('exhibition_user')->where('user_id',$actor->id)->select('exhibition_id'));
            elseif(!app(PermissionPolicy::class)->allows('accounting.organization',$actor))$query->whereNotNull('exhibition_id');
            if(($actor->record_scope??'own')!=='all'&&!app(PermissionPolicy::class)->allows('accounting.view_all',$actor))$query->whereIn('created_by',app(PermissionPolicy::class)->owners($actor));
        }
        if($actor->role!=='super_admin')$query->where(fn($q)=>$q->whereNotIn('domain',['payroll','expenses'])->orWhereIn(DB::raw("CAST(JSON_UNQUOTE(JSON_EXTRACT(`input`,'$.employee_id')) AS UNSIGNED)"),app(RecordAccess::class)->query('employees',$actor)->select('id')));
        return $query;
    }
    public function document(int $entity,int $id,object $actor,bool $approved=true):object
    {
        $r=$this->scope(DB::table('accounting_operations')->where('entity_id',$entity),$actor)->where('id',$id)->lockForUpdate()->first();
        abort_unless($r,404);if($approved)app(AccountingHistoricalOperating::class)->guard($r);app(AccountingLedger::class)->exhibition($r->exhibition_id,$actor);
        if($approved)abort_unless($r->status==='approved'&&(!$r->journal_id||$this->posted($r)),422,'An approved, posted source is required.');
        return $r;
    }
    public function posted(object $r):bool{return ($r->journal_id&&DB::table('accounting_outbox')->where('journal_id',$r->journal_id)->exists())||app(AccountingHistoricalOperating::class)->posted($r);}
    public function records(int $entity,string $kind,?int $party=null,string $domain='purchases')
    {
        return DB::table('accounting_operations')->where('entity_id',$entity)->where('domain',$domain)->where('kind',$kind)->where('status','approved')->when($party!==null,fn($q)=>$q->where('party_id',$party))->orderBy('id')->lockForUpdate()->get();
    }
    public function dates(int $entity,array $v,bool $metadata=false):void
    {
        abort_unless($v['document_date']<=now('Africa/Cairo')->toDateString()&&$v['accounting_date']>=$v['document_date']&&$v['accounting_date']<=now('Africa/Cairo')->toDateString(),422,'Use actual nonfuture source and accounting dates.');
        $period=DB::table('accounting_periods')->where('entity_id',$entity)->where('id',$v['period_id'])->lockForUpdate()->first();
        $e=DB::table('accounting_entities')->find($entity);
        abort_unless((($e->cutover_approved_at&&$e->cutover_date&&$v['accounting_date']>=$e->cutover_date)||($metadata&&app(AccountingHistoricalOperating::class)->enabled()))&&$period&&$period->status==='open'&&$v['accounting_date']>=$period->starts_on&&$v['accounting_date']<=$period->ends_on,422,'An approved cutover and matching open period are required.');
        abort_unless((int)(app(AccountingGovernance::class)->effective('policy',$entity,$v['accounting_date'])?->id??0)===(int)$v['policy_id'],422,'Use the effective approved accounting policy.');
    }
    public function account(int $entity,int $id,string $type,?string $control=null,?string $normal=null):object
    {
        $a=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$id)->lockForUpdate()->first();
        $normal??=in_array($type,['asset','expense'],true)?'debit':'credit';
        abort_unless($a&&$a->posting&&$a->type===$type&&$a->control_ledger===$control&&$a->normal_balance===$normal,422,'Use a posting account with the correct entity, type, normal balance and subledger.');return $a;
    }
    public function prepare(int $entity,string $domain,string $kind,array $input,object $actor):int
    {
        $this->permission($actor,$domain,'prepare');app(AccountingLedger::class)->entity($entity,$actor,'prepare');
        abort_unless($this->enabled($domain),503,'Operating-source writes are disabled.');
        abort_if(array_diff(array_keys($input),['command_key','replaces_id','exhibition_id','period_id','policy_id','document_date','accounting_date','reference','reason','evidence_reference','data']),422);
        $v=Validator::make($input,['command_key'=>'required|uuid','exhibition_id'=>'nullable|integer|exists:exhibitions,id','period_id'=>'required|integer','policy_id'=>'required|integer','document_date'=>'required|date_format:Y-m-d','accounting_date'=>'required|date_format:Y-m-d','reference'=>'required|string|min:3|max:100','reason'=>'required|string|min:8|max:1500','evidence_reference'=>'required|string|min:8|max:1500','data'=>'required|array'])->validate();
        if(isset($input['replaces_id']))$v['replaces_id']=Validator::make($input,['replaces_id'=>'required|integer|min:1'])->validate()['replaces_id'];
        $v['exhibition_id']=$v['exhibition_id']??null;abort_unless($v['exhibition_id']||($domain==='lifecycle'&&in_array($kind,['statement_policy','year_end','year_end_reversal','cash_classification','approval_mandate'],true)),422,'Select the exhibition owning this source.');app(AccountingLedger::class)->exhibition($v['exhibition_id'],$actor);
        return DB::transaction(function()use($entity,$domain,$kind,$v,$actor){
            DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();app(AccountingLedger::class)->entity($entity,$actor,'prepare');
            $hash=AccountingSalesPosting::fingerprint(['actor'=>$actor->id,'kind'=>$kind,'domain'=>$domain,'request'=>$v]);
            $old=DB::table('accounting_operations')->where('entity_id',$entity)->where('command_key',$v['command_key'])->lockForUpdate()->first();if($old){abort_unless(hash_equals($old->request_sha256,$hash),409);return $old->id;}
            abort_if(DB::table('accounting_operations')->where('entity_id',$entity)->where('reference',$v['reference'])->exists(),409,'A source reference is permanent and cannot be reused.');
            $this->dates($entity,$v,$domain==='purchases'&&in_array($kind,['supplier','supplier_scope'],true));app(AccountingHistoricalOperating::class)->dependencies((object)['entity_id'=>$entity,'exhibition_id'=>$v['exhibition_id'],'document_date'=>$v['document_date'],'accounting_date'=>$v['accounting_date'],'input'=>json_encode($v['data'])],$actor);$plan=$this->planner($domain)->plan($entity,$kind,$v,$actor);
            if(isset($v['replaces_id'])){$old=$this->document($entity,$v['replaces_id'],$actor,false);abort_unless(in_array($old->status,['rejected','voided'],true)&&$old->domain===$domain&&$old->kind===$kind&&$old->exhibition_id===$v['exhibition_id']&&$old->party_id===($plan['party_id']??null),422,'Replace only the same retained rejected/voided source and counterparty.');}
            $id=DB::table('accounting_operations')->insertGetId(['entity_id'=>$entity,'domain'=>$domain,'kind'=>$kind,'replaces_id'=>$v['replaces_id']??null,'party_id'=>$plan['party_id']??null,'exhibition_id'=>$v['exhibition_id'],'reference'=>$v['reference'],'period_id'=>$v['period_id'],'policy_id'=>$v['policy_id'],'document_date'=>$v['document_date'],'accounting_date'=>$v['accounting_date'],'reason'=>$v['reason'],'evidence_reference'=>$v['evidence_reference'],'input'=>json_encode($v['data']),'plan'=>json_encode($plan),'plan_sha256'=>AccountingSalesPosting::fingerprint($plan),'command_key'=>$v['command_key'],'request_sha256'=>$hash,'created_by'=>$actor->id,'created_at'=>now()]);
            if($domain==='payroll')app(AccountingPayroll::class)->prepared($id);if(in_array($domain,['lifecycle','expenses'],true))app(AccountingLifecycle::class)->prepared($id);$this->audit($entity,$actor,'operations.prepared',$id,['domain'=>$domain,'kind'=>$kind]);return $id;
        },3);
    }
    private function payload(object $r):array
    {
        $plan=json_decode($r->plan,true);return ['command_key'=>$r->command_key,'period_id'=>$r->period_id,'policy_id'=>$r->policy_id,'document_date'=>$r->document_date,'accounting_date'=>$r->accounting_date,'exhibition_id'=>$r->exhibition_id,'source_reference'=>'Operating source '.$r->reference,'description'=>$r->reason,'lines'=>$plan['lines']];
    }
    public function review(int $entity,int $id,array $input,object $actor):void
    {
        abort_if(array_diff(array_keys($input),['decision','review_note']),422);$v=Validator::make($input,['decision'=>'required|in:approved,rejected','review_note'=>'required|string|min:8|max:1500'])->validate();
        DB::transaction(function()use($entity,$id,$v,$actor){
            $e=DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();app(AccountingLedger::class)->entity($entity,$actor,'approve');
            abort_unless($this->enabled(),503);$r=$this->document($entity,$id,$actor,false);app(AccountingHistoricalOperating::class)->dependencies($r,$actor);abort_unless($this->enabled($r->domain),503);$this->permission($actor,$r->domain,'approve');if($r->domain==='recognition')app(AccountingRecognition::class)->guard($r,$actor);if($r->domain==='lifecycle')app(AccountingLifecycle::class)->guard($r,$actor);if($r->domain==='expenses')app(AccountingEmployeeExpenses::class)->guard($r,$actor);if($r->domain==='expenses')app(AccountingEmployeeExpenses::class)->reviewer($r,$actor);if($r->domain==='payroll')app(AccountingPayroll::class)->reviewer($r,$actor);
            if($r->domain==='lifecycle'&&$r->kind==='cash_forecast')$this->permission($actor,'budgets','approve');$mandate=app(AccountingApprovalAuthority::class)->authorize($r,$actor);
            if($r->status===$v['decision']){abort_unless((int)$r->approved_by===(int)$actor->id&&$r->review_note===$v['review_note'],409);return;}
            abort_unless($r->status==='draft',409);$maker=User::findOrFail($r->created_by);abort_unless($maker->status==='active',403);
            if($v['decision']==='approved'){
                $this->permission($maker,$r->domain,'prepare');app(AccountingLedger::class)->entity($entity,$maker,'prepare');app(AccountingLedger::class)->exhibition($r->exhibition_id,$maker);
                $data=['reference'=>$r->reference,'reason'=>$r->reason,'evidence_reference'=>$r->evidence_reference,'replaces_id'=>$r->replaces_id,'data'=>json_decode($r->input,true),'exhibition_id'=>$r->exhibition_id,'document_date'=>$r->document_date,'accounting_date'=>$r->accounting_date,'period_id'=>$r->period_id,'policy_id'=>$r->policy_id];$this->dates($entity,$data,$r->domain==='purchases'&&in_array($r->kind,['supplier','supplier_scope'],true));
                $plan=$this->planner($r->domain)->plan($entity,$r->kind,$data,$maker,$r->id);abort_unless(hash_equals($r->plan_sha256,AccountingSalesPosting::fingerprint($plan)),409,'Source capacity or mappings changed; reject and prepare a new source.');
            }
            DB::table('accounting_operations')->where('id',$id)->update(['status'=>$v['decision'],'approved_by'=>$actor->id,'approved_at'=>now(),'review_note'=>$v['review_note']]);
            if($v['decision']==='approved'){
                $r=DB::table('accounting_operations')->find($id);$plan=json_decode($r->plan,true);
                $this->planner($r->domain)->approved($r,$actor);
                if($plan['lines']){$j=app(AccountingLedger::class)->draft($entity,$this->payload($r),$maker,null,null,null,null,$id);DB::table('accounting_operations')->where('id',$id)->update(['journal_id'=>$j]);}
            }
            $this->audit($entity,$actor,'operations.'.$v['decision'],$id,['review_note'=>$v['review_note'],...($mandate?['approval_mandate_id'=>$mandate]:[])]);
        },3);
    }
    public function authorizeDraft(int $entity,int $id,array $payload,object $actor):array
    {
        abort_unless($this->enabled(),503);$r=$this->document($entity,$id,$actor,false);$this->permission($actor,$r->domain,'prepare');abort_unless($this->enabled($r->domain),503);if($r->domain==='recognition')app(AccountingRecognition::class)->guard($r,$actor);if($r->domain==='lifecycle')app(AccountingLifecycle::class)->guard($r,$actor);if($r->domain==='expenses')app(AccountingEmployeeExpenses::class)->guard($r,$actor);if($r->domain==='payroll')app(AccountingPayrollAdjustments::class)->guard($r,$actor,'prepare');
        abort_unless($r->status==='approved'&&!$r->journal_id&&(int)$r->created_by===(int)$actor->id&&AccountingSalesPosting::fingerprint($payload)===AccountingSalesPosting::fingerprint($this->payload($r)),422,'Use the immutable independently approved source payload.');
        return array_map(fn($l)=>(int)$l['account_id'],$payload['lines']);
    }
    public function authorizeTransition(object $j,object $actor,string $action):void
    {
        abort_unless($this->enabled(),503);$r=$this->scope(DB::table('accounting_operations')->where('entity_id',$j->entity_id),$actor)->where('journal_id',$j->id)->lockForUpdate()->first();abort_unless($r&&$r->status==='approved',404);app(AccountingHistoricalOperating::class)->dependencies($r,$actor);app(AccountingAcquisitionReturns::class)->guard($r,$action);app(AccountingApprovalAuthority::class)->guard($r);if($r->domain==='recognition')app(AccountingRecognition::class)->guard($r,$actor);if($r->domain==='lifecycle')app(AccountingLifecycle::class)->guard($r,$actor);if($r->domain==='expenses')app(AccountingEmployeeExpenses::class)->guard($r,$actor);abort_unless($this->enabled($r->domain),503);if($r->domain==='payroll')app(AccountingPayrollAdjustments::class)->guard($r,$actor,$action);if(isset(json_decode($r->plan,true)['budget_key']))abort_unless(app(AccountingBudgets::class)->enabled(),503,'Linked budget continuity is disabled.');$this->permission($actor,$r->domain,$action==='approve'?'approve':($action==='post'?'post':'prepare'));app(AccountingLedger::class)->exhibition($r->exhibition_id,$actor);if($r->domain==='payroll'&&$action==='approve')app(AccountingPayroll::class)->reviewer($r,$actor);if($r->domain==='expenses'&&$action==='approve')app(AccountingEmployeeExpenses::class)->reviewer($r,$actor);if($action==='post'&&in_array($r->kind,['advance','payment','refund','direct_expense','deposit','deposit_refund','salary_payment','salary_return'],true))$this->permission($actor,$r->domain,'pay');
    }
    public function beforePost(object $j,object $actor):void
    {
        $this->authorizeTransition($j,$actor,'post');$r=DB::table('accounting_operations')->where('journal_id',$j->id)->lockForUpdate()->firstOrFail();$want=$this->payload($r);if($r->domain==='recognition')app(AccountingRecognition::class)->beforePost($r,$actor);if($r->domain==='lifecycle')app(AccountingLifecycle::class)->beforePost($r,$actor);if($r->domain==='expenses')app(AccountingEmployeeExpenses::class)->beforePost($r,$actor);if($r->domain==='payroll'&&$r->kind==='run'&&isset(json_decode($r->plan,true)['calculation_method'])){$maker=User::query()->sharedLock()->findOrFail($r->created_by);abort_unless($maker->status==='active',403);$p=app(AccountingPayroll::class)->plan($r->entity_id,$r->kind,['data'=>json_decode($r->input,true),'exhibition_id'=>$r->exhibition_id,'document_date'=>$r->document_date,'accounting_date'=>$r->accounting_date],$maker,$r->id);abort_unless(hash_equals($r->plan_sha256,AccountingSalesPosting::fingerprint($p)),409,'Reviewed employment/proration authority changed.');}if($r->domain==='payroll'&&$r->kind==='historical_run'){$maker=User::findOrFail($r->created_by);abort_unless($maker->status==='active',403);$v=['data'=>json_decode($r->input,true),'exhibition_id'=>$r->exhibition_id,'document_date'=>$r->document_date,'accounting_date'=>$r->accounting_date];$p=app(AccountingPayroll::class)->plan($r->entity_id,$r->kind,$v,$maker,$r->id);abort_unless(hash_equals($r->plan_sha256,AccountingSalesPosting::fingerprint($p)),409,'Historical salary opening evidence changed before posting.');}
        foreach(['command_key','period_id','policy_id','document_date','accounting_date','exhibition_id','source_reference','description']as$k)abort_unless((string)$j->$k===(string)$want[$k],409);
        $lines=DB::table('accounting_journal_lines')->where('journal_id',$j->id)->orderBy('line_number')->lockForUpdate()->get();abort_unless(count($lines)===count($want['lines']),409);
        foreach($lines as$i=>$line){$w=$want['lines'][$i];abort_unless((int)$line->account_id===(int)$w['account_id']&&(int)$line->debit_minor===AccountingLedger::minor($w['debit'])&&(int)$line->credit_minor===AccountingLedger::minor($w['credit'])&&($line->cost_center_id??null)===($w['cost_center_id']??null),409);
            if($r->domain==='recognition'&&DB::table('accounting_accounts')->where('id',$line->account_id)->value('control_ledger')==='customer'){app(AccountingRecognition::class)->customerEntry($r,$j,$line);}elseif(DB::table('accounting_accounts')->where('id',$line->account_id)->value('control_ledger'))DB::table('accounting_operation_entries')->insert(['entity_id'=>$j->entity_id,'operation_id'=>$r->id,'party_id'=>$r->party_id,'journal_id'=>$j->id,'journal_line_id'=>$line->id,'account_id'=>$line->account_id,'debit_minor'=>$line->debit_minor,'credit_minor'=>$line->credit_minor,'created_at'=>now()]);
        }
    }
    public function sourceView(int $entity,int $id,object $actor):array
    {
        abort_unless($this->schemaReady(),503,'Operating-source schema is unavailable.');
        app(AccountingLedger::class)->entity($entity,$actor);$r=$this->document($entity,$id,$actor,false);$this->permission($actor,$r->domain,'view');
        return ['id'=>$r->id,'kind'=>$r->kind,'reference'=>$r->reference,'data'=>json_decode($r->input,true),'details'=>json_decode($r->plan,true),'available_items'=>$r->domain==='purchases'?app(AccountingPurchases::class)->availableItems($r):[]];
    }
    public function overview(int $entity,string $domain,object $actor,array $input=[]):array
    {
        $this->permission($actor,$domain,'view');app(AccountingLedger::class)->entity($entity,$actor);
        if(!$this->schemaReady())return ['enabled'=>false,'documents'=>[],'parties'=>[],'lookups'=>[],'supplier_balances'=>[],'total'=>0,'page'=>1,'per_page'=>50,'basis'=>'Operating-source schema is unavailable.'];
        $v=Validator::make($input,['page'=>'nullable|integer|min:1','search'=>'nullable|string|max:100'])->validate();$query=$this->scope(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain',$domain),$actor);
        $total=(clone $query)->when(!empty($v['search']),fn($q)=>$q->where(fn($x)=>$x->where('reference','like','%'.$v['search'].'%')->orWhere('kind','like','%'.$v['search'].'%')->orWhere('status','like','%'.$v['search'].'%')->orWhereIn('party_id',DB::table('accounting_operating_parties')->where('name','like','%'.$v['search'].'%')->orWhere('code','like','%'.$v['search'].'%')->select('id'))))->count();
        $rows=(clone $query)->when(!empty($v['search']),fn($q)=>$q->where(fn($x)=>$x->where('reference','like','%'.$v['search'].'%')->orWhere('kind','like','%'.$v['search'].'%')->orWhere('status','like','%'.$v['search'].'%')->orWhereIn('party_id',DB::table('accounting_operating_parties')->where('name','like','%'.$v['search'].'%')->orWhere('code','like','%'.$v['search'].'%')->select('id'))))->orderByDesc('id')->offset((($v['page']??1)-1)*50)->limit(50)->get();
        $statuses=DB::table('accounting_journals')->whereIn('id',$rows->pluck('journal_id')->filter())->pluck('status','id');foreach($rows as$r){$r->can_review=app(AccountingApprovalAuthority::class)->canReview($r,$actor);$r->data=json_decode($r->input,true);$r->details=json_decode($r->plan,true);$r->journal_status=$r->journal_id?($statuses[$r->journal_id]??null):(app(AccountingHistoricalOperating::class)->posted($r)?'historical_opening':null);}
        $parties=$domain==='budgets'?collect():DB::table('accounting_operating_parties')->where('entity_id',$entity)->where('kind',in_array($domain,['payroll','expenses'],true)?'employee':'supplier')->when(in_array($domain,['payroll','expenses'],true),fn($q)=>$q->whereIn(DB::raw("CAST(JSON_UNQUOTE(JSON_EXTRACT(profile,'$.employee_id')) AS UNSIGNED)"),app(RecordAccess::class)->query('employees',$actor)->select('id')))->whereIn('id',DB::table('accounting_party_exhibitions')->when($actor->role!=='super_admin'&&!$actor->all_exhibitions,fn($q)=>$q->whereIn('exhibition_id',DB::table('exhibition_user')->where('user_id',$actor->id)->select('exhibition_id')))->select('party_id'))->get(['id','code','name']);
        $lookups=(clone $query)->where(fn($q)=>$q->where('status','approved')->when($domain==='payroll',fn($q)=>$q->orWhere(fn($x)=>$x->where('kind','run')->where('status','voided')->whereIn('id',DB::table('accounting_payroll_months')->select('operation_id')))))->orderByDesc('id')->get(['id','entity_id','kind','status','reference','party_id','journal_id']);$journals=DB::table('accounting_journals')->whereIn('id',$lookups->pluck('journal_id')->filter())->pluck('status','id');foreach($lookups as$r)$r->journal_status=$r->journal_id?($journals[$r->journal_id]??null):(app(AccountingHistoricalOperating::class)->posted($r)?'historical_opening':null);
        $entryQuery=DB::table('accounting_operation_entries')->select(['entity_id','operation_id','party_id','journal_id','account_id','debit_minor','credit_minor']);if(Schema::hasTable('accounting_historical_operating_entries'))$entryQuery->unionAll(DB::table('accounting_historical_operating_entries')->select(['entity_id','operation_id','party_id','journal_id','account_id','debit_minor','credit_minor']));$balances=DB::query()->fromSub($entryQuery,'e')->join('accounting_accounts as a','a.id','=','e.account_id')->join('accounting_outbox as o','o.journal_id','=','e.journal_id')->where('e.entity_id',$entity)->whereIn('e.operation_id',(clone $query)->select('id'))->groupBy('e.party_id','e.account_id','a.code','a.name','a.type')->selectRaw('e.party_id,e.account_id,a.code,a.name,a.type,SUM(e.debit_minor) AS debit_minor,SUM(e.credit_minor) AS credit_minor')->get();
        foreach($balances as$r)$r->balance=CommissionMath::money((int)$r->debit_minor-(int)$r->credit_minor);
        return ['enabled'=>$this->enabled($domain),'documents'=>$rows,'parties'=>$parties,'lookups'=>$lookups,'supplier_balances'=>$balances,'total'=>$total,'page'=>(int)($v['page']??1),'per_page'=>50,'historical_payroll_zero_enabled'=>$domain==='payroll'&&app(AccountingHistoricalPayroll::class)->zeroEnabled(),'historical_payroll_enabled'=>$domain==='payroll'&&app(AccountingHistoricalPayroll::class)->enabled(),'payroll_adjustments_enabled'=>$domain==='payroll'&&app(AccountingPayrollAdjustments::class)->enabled(),'basis'=>'Posted supplier controls within authorized entity, exhibition and record scope; reservations remain separate from cash and posted balances.'];
    }
    public function audit(int $entity,object $actor,string $action,int $id,array $payload=[]):void{DB::table('accounting_audit_events')->insert(['entity_id'=>$entity,'actor_id'=>$actor->id,'action'=>$action,'record_id'=>$id,'payload'=>json_encode($payload),'created_at'=>now()]);}
}
