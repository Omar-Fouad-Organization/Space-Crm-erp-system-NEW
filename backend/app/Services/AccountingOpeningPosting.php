<?php
namespace App\Services;

use Illuminate\Support\Facades\{DB,Schema,Validator};

/** First-book treasury/non-control openings only. Never adopts CRM history or creates purchases. */
class AccountingOpeningPosting
{
    public function enabled():bool
    {
        return (bool)config('accounting.historical_opening_enabled') && app(AccountingCutoverReview::class)->enabled()
            && Schema::hasTable('accounting_opening_postings');
    }
    private function hash(array $v):string { return AccountingSalesPosting::fingerprint($v); }
    private function access(int $entity,object $actor,string $action):object
    {
        $l=app(AccountingLedger::class);$e=$l->entity($entity,$actor,$action);
        $l->exhibition(null,$actor);
        foreach(['financial.fields.view','accounting.cutover_view','accounting.cutover_'.($action==='prepare'?'prepare':'post')] as $permission)app(PermissionPolicy::class)->authorize($permission,$actor);
        return $e;
    }
    private function lock(int $entity,object $actor,string $action):object
    {
        $this->access($entity,$actor,$action);abort_unless($this->enabled(),503,'Historical opening writes are disabled.');
        $e=DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();
        if($actor->role!=='super_admin')abort_unless(DB::table('accounting_entity_memberships')->where('entity_id',$entity)->where('user_id',$actor->id)->lockForUpdate()->first(),404);
        return $e;
    }
    private function scoped(int $entity,object $actor)
    {
        $q=DB::table('accounting_opening_postings')->where('entity_id',$entity);if(!app(PermissionPolicy::class)->allows('accounting.purchases_view',$actor)||!app(PermissionPolicy::class)->allows('accounting.lifecycle_view',$actor))$q->whereRaw("COALESCE(JSON_LENGTH(plan,'$.operating'),0)=0");if(!app(AccountingHistoricalCommissions::class)->canView($actor))$q->whereRaw("COALESCE(JSON_LENGTH(plan, '$.commissions'),0) = 0");if(!app(PermissionPolicy::class)->allows('accounting.customer_cutover_view',$actor))$q->whereRaw("COALESCE(JSON_LENGTH(plan, '$.customers'),0) = 0");
        if(!app(PermissionPolicy::class)->allows('accounting.fx_view',$actor))$q->whereRaw("JSON_LENGTH(plan, '$.fx') = 0");
        if($actor->role!=='super_admin'&&($actor->record_scope??'own')!=='all'&&!app(PermissionPolicy::class)->allows('accounting.view_all',$actor))$q->whereIn('created_by',app(PermissionPolicy::class)->owners($actor));
        return $q;
    }
    public function history(int $entity,object $actor):array
    {
        if(!Schema::hasTable('accounting_opening_postings'))return [];
        // Called only after the cutover overview has authorized entity, field and organization access.
        $rows=$this->scoped($entity,$actor)->orderByDesc('id')->get();foreach($rows as $row)$row->journal_status=$row->journal_id?DB::table('accounting_journals')->where('id',$row->journal_id)->value('status'):null;return $rows->all();
    }
    private function plan(int $entity,object $r,object $actor):array
    {
        abort_unless($r->mode==='openings_only'&&$r->cutover_date<=now('Africa/Cairo')->toDateString(),422,'Use a nonfuture opening-only boundary.');
        $operating=app(AccountingHistoricalOperating::class)->plans($entity,json_decode($r->opening_lines,true),$r->cutover_date,$actor);$operatingRows=[];foreach($operating as$p)foreach($p['controls']as$c)$operatingRows[$c['line_number']]=true;$plans=[];$accounts=[];$signed=[];$unrealized=[];$openingLines=json_decode($r->opening_lines,true);$customers=app(AccountingCustomerOpening::class)->plans($entity,$openingLines,$r->cutover_date,$actor);$commissions=app(AccountingHistoricalCommissions::class)->plans($entity,$openingLines,$r->cutover_date,$actor);$commissionRows=[];foreach($commissions as$p)foreach($p['control_lines']as$c)$commissionRows[]=$c['line_number'];$customerRows=[];foreach($customers as$customer){$customerRows[]=$customer['ar_line'];$customerRows[]=$customer['liability_line'];}
        foreach(json_decode($r->opening_lines,true) as $index=>$line){
            $a=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$line['account_id'])->lockForUpdate()->first();
            abort_unless($a&&$a->posting,422);$signed[$a->id]=($signed[$a->id]??0)+AccountingLedger::minor($line['debit'])-AccountingLedger::minor($line['credit']);
            $customerLine=in_array($index+1,$customerRows,true);
            $commissionLine=in_array($index+1,$commissionRows,true);
            if(!$customerLine&&!$commissionLine)abort_if(!empty($line['client_id'])||!empty($line['deal_id'])||!empty($line['employee_id'])||!empty($line['payment_id']),422,'This opening path cannot adopt customer, employee or receipt history.');
            if(isset($operatingRows[$index+1])){abort_unless(in_array($a->control_ledger,['supplier','asset'],true),422);$accounts[]=(int)$a->id;}elseif($commissionLine){abort_unless($a->control_ledger==='employee',422);$accounts[]=(int)$a->id;}elseif($customerLine){abort_unless($a->control_ledger==='customer',422);$accounts[]=(int)$a->id;}elseif($a->control_ledger==='fx'){
                abort_unless(app(AccountingFx::class)->enabled(),503,'The real FX posting dependency must be enabled.');
                abort_if(isset($plans[$a->id]),422,'Use exactly one opening row per FX bank.');
                $plan=app(AccountingFx::class)->openingPlan($entity,$line,$r->cutover_date,$actor);$plan['line_number']=$index+1;
                $plans[$a->id]=$plan;$accounts[]=(int)$a->id;$u=$plan['profile']['unrealized_account_id'];$unrealized[$u]=($unrealized[$u]??0)+$plan['cost_delta']-$plan['carrying_delta'];
            }else{
                abort_unless($a->control_ledger===null,422,'Customer, employee, supplier and asset openings require a separately tested continuity path.');
                abort_if(array_intersect(['fx_profile_id','foreign_amount','historical_cost','carrying_rate','rate_date'],array_keys($line)),422,'FX evidence is valid only on its approved foreign bank row.');
            }
        }
        foreach($unrealized as $account=>$amount)abort_unless(($signed[$account]??0)===$amount,422,'Opening net unrealized FX must equal evidenced carrying value less historical cost; reconcile the closing statement.');
        return [...($operating?['operating'=>$operating]:[]),'fx'=>array_values($plans),'accounts'=>$accounts,...($customers?['customers'=>$customers]:[]),...($commissions?['commissions'=>$commissions]:[])];
    }
    private function verify(int $entity,int $review,object $actor,object $e):array
    {
        $r=app(AccountingCutoverReview::class)->verified($entity,$review,$actor);
        abort_unless((int)$r->reviewed_by===(int)$e->finance_owner_id,409,'The current finance owner must review the opening evidence.');
        abort_if(DB::table('accounting_journals')->where('entity_id',$entity)->where('status','posted')->lockForUpdate()->first(),409,'Existing books cannot receive another opening.');
        abort_if($e->cutover_date&&$e->cutover_date!==$r->cutover_date,409,'Never replace an existing approved cutover boundary.');
        return [$r,$this->plan($entity,$r,$actor)];
    }
    public function prepare(int $entity,array $input,object $actor):int
    {
        abort_if(array_diff(array_keys($input),['command_key','review_id','period_id','policy_id','backup_reference','backup_sha256','restore_reference','restore_sha256','scope_acknowledgment']),422);
        $v=Validator::make($input,['command_key'=>'required|uuid','review_id'=>'required|integer','period_id'=>'required|integer','policy_id'=>'required|integer','backup_reference'=>'required|string|min:12|max:1000','backup_sha256'=>'required|regex:/^[a-f0-9]{64}$/D','restore_reference'=>'required|string|min:12|max:1000','restore_sha256'=>'required|regex:/^[a-f0-9]{64}$/D','scope_acknowledgment'=>'required|in:treasury_and_noncontrol_only,reviewed_customer_and_treasury,reviewed_commission_and_treasury,reviewed_financial_openings'])->validate();
        return DB::transaction(function()use($entity,$v,$actor){
            $e=$this->lock($entity,$actor,'prepare');$hash=$this->hash(['actor'=>$actor->id,'request'=>$v]);
            $old=$this->scoped($entity,$actor)->where('command_key',$v['command_key'])->lockForUpdate()->first();if($old){abort_unless(hash_equals($old->request_sha256,$hash),409);return $old->id;}
            [$r,$plan]=$this->verify($entity,$v['review_id'],$actor,$e);if(!empty($plan['operating'])){app(AccountingHistoricalOperating::class)->permission($actor,'prepare');abort_unless($v['scope_acknowledgment']==='reviewed_financial_openings',422,'Explicit supplier/asset financial scope acknowledgment is required.');}if(!empty($plan['customers'])){app(AccountingCustomerOpening::class)->permission($actor,'prepare');abort_unless(in_array($v['scope_acknowledgment'],['reviewed_customer_and_treasury','reviewed_financial_openings'],true),422,'Explicit customer opening scope acknowledgment is required.');}
            if(!empty($plan['commissions'])){app(AccountingHistoricalCommissions::class)->permission($actor,'prepare');abort_unless(in_array($v['scope_acknowledgment'],['reviewed_commission_and_treasury','reviewed_financial_openings'],true),422,'Explicit historical commission scope acknowledgment is required.');}
            abort_unless((int)$r->created_by===(int)$actor->id,403,'The original opening preparer creates its journal.');
            $payload=['command_key'=>$v['command_key'],'period_id'=>$v['period_id'],'policy_id'=>$v['policy_id'],'document_date'=>$r->cutover_date,'accounting_date'=>$r->cutover_date,'exhibition_id'=>null,'source_reference'=>'Historical opening review #'.$r->id,'description'=>'Reviewed treasury/non-control opening: '.$r->reason,'lines'=>array_map(fn($line)=>array_intersect_key($line,array_flip(['account_id','debit','credit'])),json_decode($r->opening_lines,true))];
            foreach($plan['operating']??[]as$source)if(!empty($source['plan']['cost_center_id']))foreach($source['controls']as$control)$payload['lines'][$control['line_number']-1]['cost_center_id']=$source['plan']['cost_center_id'];$this->dates($entity,$payload,$plan);
            $id=DB::table('accounting_opening_postings')->insertGetId(['entity_id'=>$entity,...$v,'request_sha256'=>$hash,'review_sha256'=>$this->hash((array)$r),'plan'=>json_encode($plan),'journal_payload'=>json_encode($payload),'payload_sha256'=>$this->hash($payload),'created_by'=>$actor->id,'created_at'=>now()]);
            $j=app(AccountingLedger::class)->draft($entity,$payload,$actor,null,null,$id);
            DB::table('accounting_opening_postings')->where('id',$id)->update(['journal_id'=>$j]);
            $this->audit($entity,$actor,'opening.prepared',$id,['review_id'=>$r->id,'journal_id'=>$j,'scope'=>$v['scope_acknowledgment'],'backup_restore'=>'owner_reviewed_attestation']);return $id;
        });
    }
    private function dates(int $entity,array $payload,array $plan):void
    {
        $p=DB::table('accounting_periods')->where('entity_id',$entity)->where('id',$payload['period_id'])->lockForUpdate()->first();
        $policy=app(AccountingGovernance::class)->effective('policy',$entity,$payload['accounting_date']);
        abort_unless($p&&$p->status==='open'&&$payload['accounting_date']>=$p->starts_on&&$payload['accounting_date']<=$p->ends_on&&$policy&&(int)$policy->id===(int)$payload['policy_id'],422,'Use an open period and the effective approved policy.');
        if($plan['fx'])abort_unless((json_decode($policy->rules,true)['fx_treasury']??null)==='weighted_average_net_pnl',422,'The approved policy must explicitly authorize the FX carrying basis.');
    }
    public function authorizeDraft(int $entity,int $id,array $payload,object $actor):array
    {
        $this->access($entity,$actor,'prepare');abort_unless($this->enabled(),503);
        $r=DB::table('accounting_opening_postings')->where('entity_id',$entity)->where('id',$id)->lockForUpdate()->first();
        abort_unless($r&&$r->status==='prepared'&&$r->journal_id===null&&(int)$r->created_by===(int)$actor->id&&hash_equals($r->payload_sha256,$this->hash($payload)),422,'Opening journal requires its exact independently reviewed source payload.');
        $plan=json_decode($r->plan,true);if(!empty($plan['operating']))app(AccountingHistoricalOperating::class)->permission($actor,'prepare');if(!empty($plan['commissions']))app(AccountingHistoricalCommissions::class)->permission($actor,'prepare');if(!empty($plan['customers']))app(AccountingCustomerOpening::class)->permission($actor,'prepare');if($plan['fx'])app(PermissionPolicy::class)->authorize('accounting.fx_prepare',$actor);return $plan['accounts'];
    }
    public function authorizeTransition(object $j,object $actor,string $action):void
    {
        $e=$this->access($j->entity_id,$actor,$action==='submit'?'prepare':$action);abort_unless($this->enabled(),503);
        $o=$this->scoped($j->entity_id,$actor)->where('journal_id',$j->id)->lockForUpdate()->first();abort_unless($o,404);
        if(!empty(json_decode($o->plan,true)['operating']))app(AccountingHistoricalOperating::class)->permission($actor,$action==='submit'?'prepare':($action==='post'?'post':'approve'));if(!empty(json_decode($o->plan,true)['customers']))app(AccountingCustomerOpening::class)->permission($actor,$action==='submit'?'prepare':$action);
        if(json_decode($o->plan,true)['fx'])app(PermissionPolicy::class)->authorize('accounting.fx_'.($action==='submit'?'prepare':$action),$actor);
        $commissions=json_decode($o->plan,true)['commissions']??[];if($commissions){app(AccountingHistoricalCommissions::class)->permission($actor,$action==='submit'?'prepare':$action);if($action==='approve')app(AccountingHistoricalCommissions::class)->independent($commissions,$actor);}
        if($action==='approve')abort_unless((int)$e->finance_owner_id===(int)$actor->id,403,'The designated finance owner approves the first opening journal.');
    }
    public function beforePost(object $j,object $actor):object
    {
        $e=$this->lock($j->entity_id,$actor,'post');abort_unless(config('accounting.posting_enabled'),503);
        $o=$this->scoped($j->entity_id,$actor)->where('journal_id',$j->id)->lockForUpdate()->first();abort_unless($o&&$o->status==='prepared',409);
        [$r,$plan]=$this->verify($j->entity_id,$o->review_id,$actor,$e);
        abort_unless((int)$j->approved_by===(int)$e->finance_owner_id&&(int)$j->created_by!==(int)$e->finance_owner_id&&hash_equals($o->review_sha256,$this->hash((array)$r))&&$this->hash($plan)===$this->hash(json_decode($o->plan,true)),409,'The reviewed opening owner or source snapshot changed.');
        if(!empty($plan['commissions']))app(AccountingHistoricalCommissions::class)->independent($plan['commissions'],\App\Models\User::findOrFail($j->approved_by));$payload=json_decode($o->journal_payload,true);$this->dates($j->entity_id,$payload,$plan);
        foreach(['period_id','policy_id','document_date','accounting_date','exhibition_id','source_reference','description','command_key'] as $key)abort_unless((string)$j->$key===(string)$payload[$key],409,'Opening journal header differs from the approved closing evidence.');
        $lines=DB::table('accounting_journal_lines')->where('journal_id',$j->id)->orderBy('line_number')->lockForUpdate()->get();abort_unless(count($lines)===count($payload['lines']),409);
        foreach($lines as $i=>$line){$want=$payload['lines'][$i];abort_unless((int)$line->account_id===(int)$want['account_id']&&(int)$line->debit_minor===AccountingLedger::minor($want['debit'])&&(int)$line->credit_minor===AccountingLedger::minor($want['credit'])&&($line->cost_center_id??null)===($want['cost_center_id']??null)&&$line->description===null,409,'Opening lines differ from the closing evidence.');}
        DB::table('accounting_opening_postings')->where('id',$o->id)->update(['status'=>'posting']);
        if(!empty($plan['operating'])){app(AccountingHistoricalOperating::class)->permission($actor,'post');app(AccountingHistoricalOperating::class)->record($j,$o,$plan['operating'],$lines,$e->finance_owner_id);}if(!empty($plan['customers']))app(AccountingCustomerOpening::class)->record($j,$o,$plan['customers'],$lines,$e->finance_owner_id);
        if(!empty($plan['commissions']))app(AccountingHistoricalCommissions::class)->record($j,$o,$plan['commissions'],$lines);
        app(AccountingJointOpening::class)->record($j,$o,$plan['customers']??[]);
        foreach($plan['fx'] as $fx)app(AccountingFx::class)->recordOpening($j,$fx,$lines[$fx['line_number']-1]->id,$o->created_by,$e->finance_owner_id);
        DB::table('accounting_entities')->where('id',$j->entity_id)->update(['cutover_date'=>$r->cutover_date,'cutover_approved_at'=>now(),'updated_at'=>now()]);
        return DB::table('accounting_entities')->find($j->entity_id);
    }
    public function afterPost(object $j):void
    {
        DB::table('accounting_opening_postings')->where('journal_id',$j->id)->where('status','posting')->update(['status'=>'posted','posted_at'=>now()]);
    }
    public function cancel(int $entity,int $id,array $input,object $actor):void
    {
        abort_if(array_diff(array_keys($input),['reason']),422);$v=Validator::make($input,['reason'=>'required|string|min:12|max:2000'])->validate();
        DB::transaction(function()use($entity,$id,$v,$actor){$e=$this->lock($entity,$actor,'approve');$o=$this->scoped($entity,$actor)->where('id',$id)->lockForUpdate()->first();abort_unless($o,404);
            abort_unless((int)$e->finance_owner_id===(int)$actor->id&&(int)$o->created_by!==(int)$actor->id,403);
            if(!empty(json_decode($o->plan,true)['customers']))app(AccountingCustomerOpening::class)->permission($actor,'approve');
        if(json_decode($o->plan,true)['fx'])app(PermissionPolicy::class)->authorize('accounting.fx_approve',$actor);
            $commissions=json_decode($o->plan,true)['commissions']??[];if($commissions){app(AccountingHistoricalCommissions::class)->permission($actor,'approve');app(AccountingHistoricalCommissions::class)->independent($commissions,$actor);}
            if($o->status==='cancelled'){abort_unless((int)$o->cancelled_by===(int)$actor->id&&$o->cancellation_reason===$v['reason'],409);return;}
            $j=DB::table('accounting_journals')->where('id',$o->journal_id)->lockForUpdate()->first();abort_unless($o->status==='prepared'&&$j&&in_array($j->status,['draft','submitted','approved'],true),422,'Only an unposted opening can be cancelled.');
            DB::table('accounting_opening_postings')->where('id',$id)->update(['status'=>'cancelled','cancelled_by'=>$actor->id,'cancelled_at'=>now(),'cancellation_reason'=>$v['reason']]);
            DB::table('accounting_journals')->where('id',$j->id)->update(['status'=>'voided','updated_at'=>now()]);
            $this->audit($entity,$actor,'opening.cancelled',$id,['reason'=>$v['reason'],'journal_id'=>$j->id]);
        });
    }
    private function audit(int $entity,object $actor,string $action,int $id,array $payload):void
    {
        DB::table('accounting_audit_events')->insert(['entity_id'=>$entity,'actor_id'=>$actor->id,'action'=>$action,'record_id'=>$id,'payload'=>json_encode($payload),'created_at'=>now()]);
    }
}
