<?php
namespace App\Services;

use Illuminate\Support\Facades\{DB,Schema,Validator};

/** Reconcile existing receipt lots to GL; never recreate entitlements, payouts or employee identities. */
class AccountingHistoricalCommissions
{
    public function enabled():bool
    {
        return (bool)config('accounting.historical_commissions_enabled')&&app(AccountingLedger::class)->ready()
            &&app(CommissionLedger::class)->enabled()&&Schema::hasTable('accounting_historical_commission_profiles');
    }
    private function hash(array $v):string { return AccountingSalesPosting::fingerprint($v); }
    public function canView(object $actor):bool
    {
        $p=app(PermissionPolicy::class);
        return $p->allows('accounting.commission_cutover_view',$actor)&&$p->allows('commissions.view',$actor)
            &&$p->allows('commissions.view_all',$actor)&&$p->allows('financial.fields.view',$actor);
    }
    public function permission(object $actor,string $action='view'):void
    {
        abort_unless($this->canView($actor),403,'Entity-wide commission reconciliation requires authorized compensation visibility.');
        if($action!=='view'){app(PermissionPolicy::class)->authorize('accounting.commission_cutover_'.$action,$actor);abort_unless($this->enabled(),503,'Historical commission continuity writes are disabled.');}
    }
    public function profile(int $account):?object
    {
        if(!Schema::hasTable('accounting_historical_commission_profiles'))return null;
        return DB::table('accounting_historical_commission_profiles as p')->join('accounting_opening_postings as o','o.id','=','p.opening_id')
            ->where('p.commission_account_id',$account)->where('o.status','posted')->when(DB::transactionLevel()>0,fn($q)=>$q->sharedLock())->select('p.*')->first();
    }
    public function guard(object $account,?string $kind=null):void
    {
        $debitEn=DB::table('accounting_sales_enrollments')->where('deal_id',$account->deal_id)->where('status','approved')->value('id');if($debitEn)abort_unless(app(AccountingDebitNotes::class)->writable($debitEn),503);app(AccountingProspectivePolicies::class)->guard($account);if(!$this->profile($account->id))return;if($joint=app(AccountingJointOpening::class)->link($account->id))app(AccountingJointOpening::class)->guard($joint->enrollment_id);
        abort_unless($this->enabled()&&$account->status==='active',503,'The reconciled historical commission authority is unavailable.');
        abort_if(in_array($kind,['offset','attribution','activate','historical_baseline','version'],true),422,'A reconciled commission policy needs a separately reviewed prospective amendment.');
    }
    private function account(int $id,object $actor):object
    {
        app(CommissionAccess::class)->account($id,$actor);
        $seed=DB::table('commission_accounts')->where('id',$id)->firstOrFail();
        DB::table('deals')->where('id',$seed->deal_id)->lockForUpdate()->firstOrFail();
        $account=DB::table('commission_accounts')->where('id',$id)->lockForUpdate()->firstOrFail();
        app(CommissionAccess::class)->account($id,$actor);return $account;
    }
    private function mappings(int $entity,array|object $input):array
    {
        $v=(array)$input;$out=[];
        foreach(['cost'=>['expense','debit',null],'payable'=>['liability','credit','employee'],'recovery'=>['asset','debit','employee'],'bank'=>['asset','debit',null]]as$key=>[$type,$normal,$control]){
            $a=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$v[$key.'_account_id'])->lockForUpdate()->first();
            abort_unless($a&&$a->posting&&$a->type===$type&&$a->normal_balance===$normal&&$a->control_ledger===$control,422,'Review distinct expense, employee payable/recovery and EGP settlement bank mappings.');$out[$key]=(array)$a;
        }
        abort_unless(count(array_unique(array_column($out,'id')))===4,422);return $out;
    }
    public function schedule(int $entity,array $line,string $boundary,object $actor):array
    {
        $this->permission($actor);abort_unless($this->enabled(),503);app(AccountingLedger::class)->entity($entity,$actor);
        $v=Validator::make($line['commission_opening']??[],['account_id'=>'required|integer','cost_account_id'=>'required|integer','payable_account_id'=>'required|integer','recovery_account_id'=>'required|integer','bank_account_id'=>'required|integer','cost_treatment'=>'required|in:expense'])->validate();
        abort_if(array_diff(array_keys($line['commission_opening']),array_keys($v)),422,'Unsupported commission reconciliation fields.');
        $a=$this->account($v['account_id'],$actor);$deal=DB::table('deals')->where('id',$a->deal_id)->firstOrFail();app(AccountingLedger::class)->exhibition((int)$deal->exhibition_id,$actor);
        abort_unless($a->currency==='EGP'&&$deal->currency==='EGP'&&$a->status==='active'&&in_array($a->recognition_mode,['new_cash','historical_baseline'],true),422,'Use an active EGP receipt-lot ledger. Legacy commissions without reviewed lots must use the existing baseline workflow first.');
        abort_if(DB::table('accounting_historical_commission_profiles')->where('commission_account_id',$a->id)->lockForUpdate()->first()
            ||DB::table('accounting_sales_commission_profiles')->where('commission_account_id',$a->id)->where('status','approved')->lockForUpdate()->first(),409,'This commission account already has a GL authority.');
        $entries=DB::table('commission_ledger_entries')->where('account_id',$a->id)->orderBy('id')->lockForUpdate()->get();
        abort_unless($entries->count()<=5000,422,'This history needs a separately reviewed large-ledger reconciliation.');
        $actions=DB::table('commission_actions')->where('account_id',$a->id)->orWhere('target_account_id',$a->id)->orderBy('id')->lockForUpdate()->get();
        abort_if($actions->contains('status','pending'),422,'Resolve pending commission commands before closing reconciliation.');
        $employees=[];
        foreach($entries as$e){
            abort_unless($e->currency==='EGP'&&$e->effective_date<=$boundary&&CommissionMath::cents($e->offset_paid_delta)===0&&CommissionMath::cents($e->offset_recovered_delta)===0,422,'Reconcile only pre-boundary EGP history without offsets.');
            $employees[(int)$e->salesperson_id]=true;
        }
        $ledger=app(CommissionLedger::class);$lots=$ledger->lots($a->id);abort_unless(count($lots)>0&&count($lots)<=1000,422,'An explicit existing receipt-lot baseline is required.');
        $balances=[];$basis=[];
        foreach($lots as$id=>$lot){$entry=$lot['entry'];$payment=DB::table('payments')->where('id',$entry->payment_id)->whereIn('payment_schedule_id',DB::table('payment_schedules')->where('deal_id',$a->deal_id)->select('id'))->lockForUpdate()->first();
            abort_unless($payment&&$payment->paid_date<=$boundary&&$lot['earned_delta']>=0&&$lot['approved_delta']>=0&&$lot['approved_delta']<=$lot['earned_delta']&&$lot['cash_recovered_delta']>=0&&$lot['cash_recovered_delta']<=$lot['cash_paid_delta'],422,'Existing lot balances and original receipt ownership must reconcile.');
            $employee=(int)$entry->salesperson_id;$balances[$employee]??=['payable_minor'=>0,'recovery_minor'=>0];$balances[$employee]['payable_minor']+=$lot['outstanding'];$balances[$employee]['recovery_minor']+=$lot['clawback'];
            $basis[]=['lot_id'=>(int)$id,'payment'=>(array)$payment,'version'=>(array)DB::table('commission_policy_versions')->where('id',$entry->version_id)->lockForUpdate()->firstOrFail(),'state'=>array_diff_key($lot,['entry'=>true])];
        }
        $maps=$this->mappings($entity,$v);$version=$ledger->version($a);
        $policy=app(AccountingGovernance::class)->effective('policy',$entity,$boundary);
        abort_unless($policy&&(json_decode($policy->rules,true)['commission_cost']??null)==='expense',422,'The opening policy must explicitly authorize expense treatment. Deferred-cost histories need their own closing schedule.');
        $identities=DB::table('users')->whereIn('id',array_keys($employees))->orderBy('id')->lockForUpdate()->get(['id','name','role','status']);
        abort_unless($identities->count()===count($employees),422,'Retain every original employee identity.');
        return ['account'=>(array)$a,'deal'=>array_intersect_key((array)$deal,array_flip(['id','name','client_id','exhibition_id','currency','amount','commission_percentage','salesperson_id'])),'version'=>(array)$version,
            'commission'=>(array)DB::table('commissions')->where('id',$a->commission_id)->lockForUpdate()->firstOrFail(),'entries'=>$entries->map(fn($e)=>(array)$e)->all(),
            'actions'=>$actions->map(fn($e)=>(array)$e)->all(),'lots'=>$basis,'employees'=>$identities->map(fn($u)=>(array)$u)->all(),'balances'=>$balances,'maps'=>$maps,'boundary'=>$boundary,'input'=>$v];
    }
    public function plans(int $entity,array $lines,string $date,object $actor):array
    {
        $plans=[];$covered=[];
        foreach($lines as$i=>$line)if(isset($line['commission_opening'])){$p=$this->schedule($entity,$line,$date,$actor);$p['anchor_line']=$i+1;abort_if(isset($plans[$p['account']['id']]),422,'One reconciliation schedule per commission account.');$plans[$p['account']['id']]=$p;}
        // A settled account has provenance, not a fabricated zero employee GL row.
        // Anchor that evidence to its original joint customer AR schedule only.
        foreach($lines as$i=>$line)if(isset($line['customer_opening']['zero_commission_opening'])){
            $customer=$line['customer_opening'];abort_unless(($customer['basis']??null)===AccountingJointOpening::BASIS,422,'Zero employee balances require the explicit joint customer basis.');app(AccountingJointOpening::class)->guard();
            $p=$this->schedule($entity,['commission_opening'=>$customer['zero_commission_opening']],$date,$actor);
            abort_unless((int)$p['account']['id']===(int)($customer['commission_account_id']??0)&&(int)$p['deal']['id']===(int)($line['deal_id']??0)&&(int)$p['deal']['client_id']===(int)($line['client_id']??0),422,'The zero schedule must belong to this original customer/deal/account.');
            abort_if(isset($plans[$p['account']['id']]),422,'One reconciliation schedule per commission account.');
            foreach($p['lots']as$lot)abort_unless($lot['state']['outstanding']===0&&$lot['state']['clawback']===0,422,'Every original employee lot must separately have zero payable and zero recoverable cash; netting is forbidden.');
            $p['zero_balance']=true;$p['anchor_line']=$i+1;$plans[$p['account']['id']]=$p;
        }
        if(!$plans){abort_if(collect($lines)->contains(fn($line)=>isset($line['commission_account_id'])),422,'Attach the existing commission reconciliation schedule.');return [];}
        // Never net different employees or net a recoverable lot against another payable lot.
        foreach($plans as&$p){$p['control_lines']=[];foreach($p['balances']as$employee=>$b)foreach(['payable','recovery']as$kind){$amount=$b[$kind.'_minor'];if(!$amount)continue;$matches=[];
            foreach($lines as$i=>$line)if((int)($line['commission_account_id']??0)===(int)$p['account']['id']&&(int)($line['employee_id']??0)===(int)$employee&&(int)$line['account_id']===(int)$p['maps'][$kind]['id']&&AccountingLedger::minor($line[$kind==='payable'?'credit':'debit'])===$amount&&AccountingLedger::minor($line[$kind==='payable'?'debit':'credit'])===0)$matches[]=$i+1;
            abort_unless(count($matches)===1&&!isset($covered[$matches[0]]),422,'Match separate exact payable and recoverable opening lines for every original employee/account.');$covered[$matches[0]]=true;$p['control_lines'][]=['line_number'=>$matches[0],'employee_id'=>(int)$employee];
        }if(!empty($p['zero_balance']))abort_unless(count($p['control_lines'])===0,422,'A settled employee schedule cannot create opening employee control entries.');else abort_unless(count($p['control_lines'])>0&&in_array($p['anchor_line'],array_column($p['control_lines'],'line_number'),true),422,'Attach the schedule to an exact positive original employee payable or recovery line.');}unset($p);
        foreach($lines as$i=>$line)if(isset($line['commission_account_id'])||DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$line['account_id'])->value('control_ledger')==='employee')abort_unless(isset($covered[$i+1]),422,'Every commission association must be an exact existing employee control line.');
        return array_values($plans);
    }
    public function independent(array $plans,object $actor):void
    {
        foreach($plans as$p)abort_if(in_array((int)$actor->id,array_map(fn($u)=>(int)$u['id'],$p['employees']),true),403,'Do not approve your own compensation opening.');
    }
    public function record(object $j,object $root,array $plans,object $lines):void
    {
        foreach($plans as$p){$id=DB::table('accounting_historical_commission_profiles')->insertGetId(['entity_id'=>$j->entity_id,'opening_id'=>$root->id,'commission_account_id'=>$p['account']['id'],'commission_version_id'=>$p['version']['id'],'exhibition_id'=>$p['deal']['exhibition_id'],
            'cost_account_id'=>$p['maps']['cost']['id'],'payable_account_id'=>$p['maps']['payable']['id'],'recovery_account_id'=>$p['maps']['recovery']['id'],'bank_account_id'=>$p['maps']['bank']['id'],'cost_treatment'=>'expense','starts_on'=>$p['boundary'],'snapshot'=>json_encode($p),'snapshot_sha256'=>$this->hash($p),'created_by'=>$root->created_by,'created_at'=>now()]);
            foreach($p['control_lines']as$c){$l=$lines[$c['line_number']-1];DB::table('accounting_historical_commission_entries')->insert(['entity_id'=>$j->entity_id,'profile_id'=>$id,'journal_id'=>$j->id,'journal_line_id'=>$l->id,'account_id'=>$l->account_id,'employee_id'=>$c['employee_id'],'debit_minor'=>$l->debit_minor,'credit_minor'=>$l->credit_minor,'created_at'=>now()]);}
        }
    }
    public function capture(object $account,int $entry):void
    {
        $p=$this->profile($account->id);if(!$p)return;$this->guard($account);$e=DB::table('commission_ledger_entries')->where('id',$entry)->where('account_id',$account->id)->firstOrFail();
        $snapshot=json_decode($p->snapshot,true);$versions=[...app(AccountingProspectivePolicies::class)->versions($account->id),(int)$p->commission_version_id,...array_map(fn($lot)=>(int)$lot['version']['id'],$snapshot['lots'])];
        if((int)$e->id<=max([0,...array_column($snapshot['entries'],'id')])){$original=collect($snapshot['entries'])->firstWhere('id',$e->id);abort_unless($original&&hash_equals($this->hash($original),$this->hash((array)$e)),409,'Original commission history changed.');return;}
        abort_unless(in_array((int)$e->version_id,$versions,true)&&$e->effective_date>=$p->starts_on&&CommissionMath::cents($e->offset_paid_delta)===0&&CommissionMath::cents($e->offset_recovered_delta)===0,422,'The reconciled policy, supported settlement type or financial cutover date changed.');
        if(DB::table('accounting_historical_commission_effects')->where('commission_entry_id',$entry)->first())return;
        $earned=CommissionMath::cents($e->earned_delta);$paid=CommissionMath::cents($e->cash_paid_delta);$recovered=CommissionMath::cents($e->cash_recovered_delta);$lines=[];
        $add=function(int $id,int $d,int $c)use(&$lines){if($d||$c)$lines[]=['account_id'=>$id,'debit'=>CommissionMath::money($d),'credit'=>CommissionMath::money($c)];};
        if($earned>0){$add($p->cost_account_id,$earned,0);$add($p->payable_account_id,0,$earned);}
        elseif($earned<0){$s=app(CommissionLedger::class)->lots($account->id)[$e->source_entry_id];$settled=$s['cash_paid_delta']-$s['cash_recovered_delta'];$before=max(0,$settled-($s['earned_delta']-$earned));$recover=$s['clawback']-$before;abort_unless($recover>=0&&$recover<=-$earned,409);$add($p->payable_account_id,-$earned-$recover,0);$add($p->recovery_account_id,$recover,0);$add($p->cost_account_id,0,-$earned);}
        elseif($paid>0){$add($p->payable_account_id,$paid,0);$add($p->bank_account_id,0,$paid);}
        elseif($recovered>0){$add($p->bank_account_id,$recovered,0);$add($p->recovery_account_id,0,$recovered);}
        if(!$lines)return;
        DB::table('accounting_historical_commission_effects')->insert(['entity_id'=>$p->entity_id,'profile_id'=>$p->id,'commission_entry_id'=>$entry,'employee_id'=>$e->salesperson_id,'effective_date'=>$e->effective_date,'entry_sha256'=>$this->hash((array)$e),'lines'=>json_encode($lines),'created_at'=>now()]);
    }
    private function scopedProfile(int $entity,int $id,object $actor):object
    {
        $seed=DB::table('accounting_historical_commission_profiles')->where('entity_id',$entity)->where('id',$id)->first();abort_unless($seed,404);$this->account($seed->commission_account_id,$actor);if($joint=app(AccountingJointOpening::class)->link($seed->commission_account_id))app(AccountingJointOpening::class)->guard($joint->enrollment_id);
        $p=DB::table('accounting_historical_commission_profiles')->where('entity_id',$entity)->where('id',$id)->lockForUpdate()->firstOrFail();app(AccountingLedger::class)->exhibition($p->exhibition_id,$actor);abort_unless((int)($this->profile($p->commission_account_id)?->id??0)===(int)$p->id,422,'Post the reviewed commission opening first.');return $p;
    }
    private function lock(int $entity,object $actor,string $action):object
    {
        app(AccountingLedger::class)->entity($entity,$actor,$action);$this->permission($actor,$action);$e=DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();
        if($actor->role!=='super_admin')abort_unless(DB::table('accounting_entity_memberships')->where('entity_id',$entity)->where('user_id',$actor->id)->lockForUpdate()->first(),404);return $e;
    }
    public function prepare(int $entity,array $input,object $actor):int
    {
        abort_if(array_diff(array_keys($input),['effect_id','command_key','period_id','policy_id','accounting_date','reason']),422);
        $v=Validator::make($input,['effect_id'=>'required|integer','command_key'=>'required|uuid','period_id'=>'required|integer','policy_id'=>'required|integer','accounting_date'=>'required|date_format:Y-m-d','reason'=>'required|string|min:12|max:2000'])->validate();
        return DB::transaction(function()use($entity,$v,$actor){$this->lock($entity,$actor,'prepare');$hash=$this->hash(['actor'=>$actor->id,'request'=>$v]);$prior=DB::table('accounting_historical_commission_bookings')->where('entity_id',$entity)->where('command_key',$v['command_key'])->lockForUpdate()->first();if($prior){abort_unless(hash_equals($prior->request_sha256,$hash),409);return $prior->id;}
            $effect=DB::table('accounting_historical_commission_effects')->where('entity_id',$entity)->where('id',$v['effect_id'])->lockForUpdate()->first();abort_unless($effect,404);$p=$this->scopedProfile($entity,$effect->profile_id,$actor);
            abort_if(DB::table('accounting_historical_commission_bookings')->where('effect_id',$effect->id)->where('status','<>','cancelled')->lockForUpdate()->first(),409,'This original effect already has an active or posted GL booking.');
            $payload=['command_key'=>$v['command_key'],'period_id'=>$v['period_id'],'policy_id'=>$v['policy_id'],'document_date'=>$effect->effective_date,'accounting_date'=>$v['accounting_date'],'exhibition_id'=>(int)$p->exhibition_id,'source_reference'=>'Commission continuity effect #'.$effect->id,'description'=>'Existing commission lot event: '.$v['reason'],'lines'=>json_decode($effect->lines,true)];$this->dates($entity,$p,$effect,$payload);
            $id=DB::table('accounting_historical_commission_bookings')->insertGetId(['entity_id'=>$entity,...$v,'request_sha256'=>$hash,'journal_payload'=>json_encode($payload),'payload_sha256'=>$this->hash($payload),'created_by'=>$actor->id,'created_at'=>now()]);
            $j=app(AccountingLedger::class)->draft($entity,$payload,$actor,null,null,null,$id);DB::table('accounting_historical_commission_bookings')->where('id',$id)->update(['journal_id'=>$j]);return $id;
        });
    }
    private function dates(int $entity,object $p,object $effect,array $payload):void
    {
        abort_unless($payload['accounting_date']>=$effect->effective_date&&$payload['accounting_date']>= $p->starts_on&&$payload['accounting_date']<=now('Africa/Cairo')->toDateString(),422,'Use a nonfuture posting date on or after the actual commission event and cutover.');
        $period=DB::table('accounting_periods')->where('entity_id',$entity)->where('id',$payload['period_id'])->lockForUpdate()->first();$policy=app(AccountingGovernance::class)->effective('policy',$entity,$payload['accounting_date']);
        abort_unless($period&&$period->status==='open'&&$payload['accounting_date']>=$period->starts_on&&$payload['accounting_date']<=$period->ends_on&&$policy&&(int)$policy->id===(int)$payload['policy_id']&&(json_decode($policy->rules,true)['commission_cost']??null)==='expense',422,'Use the matching open period and approved expense policy.');
    }
    public function authorizeDraft(int $entity,int $id,array $payload,object $actor):array
    {
        $this->permission($actor,'prepare');$b=DB::table('accounting_historical_commission_bookings')->where('entity_id',$entity)->where('id',$id)->lockForUpdate()->first();
        abort_unless($b&&$b->status==='prepared'&&$b->journal_id===null&&(int)$b->created_by===(int)$actor->id&&hash_equals($b->payload_sha256,$this->hash($payload)),422,'Commission GL draft must match its immutable existing event.');
        $effect=DB::table('accounting_historical_commission_effects')->where('id',$b->effect_id)->firstOrFail();$p=$this->scopedProfile($entity,$effect->profile_id,$actor);return [(int)$p->payable_account_id,(int)$p->recovery_account_id];
    }
    public function authorizeTransition(object $j,object $actor,string $action):void
    {
        $this->permission($actor,$action==='submit'?'prepare':$action);$b=DB::table('accounting_historical_commission_bookings')->where('entity_id',$j->entity_id)->where('journal_id',$j->id)->lockForUpdate()->first();abort_unless($b,404);
        $e=DB::table('accounting_historical_commission_effects')->where('id',$b->effect_id)->firstOrFail();$this->scopedProfile($j->entity_id,$e->profile_id,$actor);
        if($action==='approve')abort_if((int)$actor->id===(int)$e->employee_id,403,'Do not approve your own commission GL.');
    }
    public function beforePost(object $j,object $actor):void
    {
        $this->permission($actor,'post');$b=DB::table('accounting_historical_commission_bookings')->where('entity_id',$j->entity_id)->where('journal_id',$j->id)->lockForUpdate()->first();abort_unless($b&&$b->status==='prepared',409);
        $e=DB::table('accounting_historical_commission_effects')->where('id',$b->effect_id)->lockForUpdate()->firstOrFail();$p=$this->scopedProfile($j->entity_id,$e->profile_id,$actor);$a=DB::table('commission_accounts')->where('id',$p->commission_account_id)->firstOrFail();$this->guard($a);
        $this->mappings($j->entity_id,$p);abort_unless((int)app(CommissionLedger::class)->version($a)->id===app(AccountingProspectivePolicies::class)->authority($a,(int)$p->commission_version_id),409,'Original commission policy authority changed.');
        $source=DB::table('commission_ledger_entries')->where('id',$e->commission_entry_id)->firstOrFail();abort_unless(hash_equals($e->entry_sha256,$this->hash((array)$source))&&(int)$source->salesperson_id===(int)$e->employee_id,409);
        if($source->action_id)abort_unless(DB::table('commission_actions')->where('id',$source->action_id)->where('status','approved')->exists(),422,'The existing cash/approval command must be independently approved.');
        abort_if(DB::table('accounting_historical_commission_effects as prior')->where('profile_id',$p->id)->where('prior.id','<',$e->id)->whereNotExists(function($q){$q->selectRaw('1')->from('accounting_historical_commission_bookings as b')->join('accounting_outbox as o','o.journal_id','=','b.journal_id')->whereColumn('b.effect_id','prior.id')->where('b.status','posted');})->exists(),409,'Post earlier financial effects for this commission account first.');
        $payload=json_decode($b->journal_payload,true);$this->dates($j->entity_id,$p,$e,$payload);abort_unless($payload['lines']===json_decode($e->lines,true)&&(int)$j->approved_by!==(int)$e->employee_id,409);
        foreach(['period_id','policy_id','document_date','accounting_date','exhibition_id','source_reference','description','command_key']as$key)abort_unless((string)$j->$key===(string)$payload[$key],409);
        $lines=DB::table('accounting_journal_lines')->where('journal_id',$j->id)->orderBy('line_number')->lockForUpdate()->get();abort_unless(count($lines)===count($payload['lines']),409);
        foreach($lines as$i=>$line){$want=$payload['lines'][$i];abort_unless((int)$line->account_id===(int)$want['account_id']&&(int)$line->debit_minor===AccountingLedger::minor($want['debit'])&&(int)$line->credit_minor===AccountingLedger::minor($want['credit'])&&$line->cost_center_id===null&&$line->description===null,409);
            if(in_array((int)$line->account_id,[(int)$p->payable_account_id,(int)$p->recovery_account_id],true))DB::table('accounting_historical_commission_entries')->insert(['entity_id'=>$j->entity_id,'profile_id'=>$p->id,'booking_id'=>$b->id,'journal_id'=>$j->id,'journal_line_id'=>$line->id,'account_id'=>$line->account_id,'employee_id'=>$e->employee_id,'debit_minor'=>$line->debit_minor,'credit_minor'=>$line->credit_minor,'created_at'=>now()]);
        }DB::table('accounting_historical_commission_bookings')->where('id',$b->id)->update(['status'=>'posting']);
    }
    public function afterPost(object $j):void { DB::table('accounting_historical_commission_bookings')->where('journal_id',$j->id)->where('status','posting')->update(['status'=>'posted','posted_at'=>now()]); }
    public function cancel(int $entity,int $id,array $input,object $actor):void
    {
        abort_if(array_diff(array_keys($input),['reason']),422);$v=Validator::make($input,['reason'=>'required|string|min:12|max:2000'])->validate();DB::transaction(function()use($entity,$id,$v,$actor){$this->lock($entity,$actor,'approve');$b=DB::table('accounting_historical_commission_bookings')->where('entity_id',$entity)->where('id',$id)->lockForUpdate()->first();abort_unless($b,404);$e=DB::table('accounting_historical_commission_effects')->where('id',$b->effect_id)->firstOrFail();$this->scopedProfile($entity,$e->profile_id,$actor);abort_if((int)$actor->id===(int)$b->created_by||(int)$actor->id===(int)$e->employee_id,403);
            if($b->status==='cancelled'){abort_unless((int)$b->cancelled_by===(int)$actor->id&&$b->cancellation_reason===$v['reason'],409);return;}$j=DB::table('accounting_journals')->where('id',$b->journal_id)->lockForUpdate()->first();abort_unless($b->status==='prepared'&&$j&&in_array($j->status,['draft','submitted','approved'],true),422);
            DB::table('accounting_historical_commission_bookings')->where('id',$id)->update(['status'=>'cancelled','cancelled_by'=>$actor->id,'cancelled_at'=>now(),'cancellation_reason'=>$v['reason']]);DB::table('accounting_journals')->where('id',$j->id)->update(['status'=>'voided','updated_at'=>now()]);
        });
    }
    public function overview(int $entity,object $actor):array
    {
        app(AccountingLedger::class)->entity($entity,$actor);$this->permission($actor);$ids=app(CommissionAccess::class)->accounts($actor)->pluck('commission_accounts.id');
        $accounts=DB::table('commission_accounts as a')->join('deals as d','d.id','=','a.deal_id')->whereIn('a.id',$ids)->where('a.currency','EGP')->get(['a.id','a.deal_id','a.status','a.recognition_mode','d.name as deal','d.exhibition_id']);
        $profiles=Schema::hasTable('accounting_historical_commission_profiles')?DB::table('accounting_historical_commission_profiles')->where('entity_id',$entity)->whereIn('commission_account_id',$ids)->get():collect();
        $effects=Schema::hasTable('accounting_historical_commission_effects')?DB::table('accounting_historical_commission_effects')->whereIn('profile_id',$profiles->pluck('id'))->orderBy('id')->get():collect();
        $jointProfiles=Schema::hasTable('accounting_joint_opening_links')?DB::table('accounting_joint_opening_links')->where('entity_id',$entity)->pluck('commission_profile_id')->all():[];foreach($effects as$effect)$effect->write_enabled=$this->enabled()&&app(AccountingProspectivePolicies::class)->writable((int)$profiles->firstWhere('id',$effect->profile_id)->commission_account_id)&&(!in_array($effect->profile_id,$jointProfiles)||app(AccountingJointOpening::class)->writable((int)$profiles->firstWhere('id',$effect->profile_id)->commission_account_id));
        $bookings=Schema::hasTable('accounting_historical_commission_bookings')?DB::table('accounting_historical_commission_bookings as b')->leftJoin('accounting_journals as j','j.id','=','b.journal_id')->where('b.entity_id',$entity)->whereIn('b.effect_id',$effects->pluck('id'))->orderByDesc('b.id')->get(['b.*','j.status as journal_status']):collect();
        $employees=DB::table('commission_policy_versions')->whereIn('account_id',$ids)->join('users','users.id','=','commission_policy_versions.salesperson_id')->distinct()->get(['users.id','users.name']);
        return ['enabled'=>$this->enabled(),'accounts'=>$accounts,'employees'=>$employees,'profiles'=>$profiles,'effects'=>$effects,'bookings'=>$bookings];
    }
}
