<?php
namespace App\Services;
use Illuminate\Support\Facades\{DB,Validator};

/** Complete immutable budget versions; allocations never manufacture actual transactions. */
class AccountingBudgets
{
    private function o():AccountingOperations{return app(AccountingOperations::class);}
    public function enabled():bool{return $this->o()->enabled()&&config('accounting.budgets_enabled');}
    public function latest(int $entity,int $expo,string $code):?object
    {
        return DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','budgets')->where('kind','budget')->where('exhibition_id',$expo)->where('status','approved')->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(`input`,'$.code')) = ?",[$code])->orderByDesc('id')->when(DB::transactionLevel()>0,fn($q)=>$q->lockForUpdate())->first();
    }
    public function plan(int $entity,string $kind,array $v,object $actor,?int $own=null):array
    {
        abort_unless($this->enabled(),503,'Budget version writes are disabled.');abort_unless($kind==='budget',422);$input=$v['data'];
        abort_if(array_diff(array_keys($input),['code','name','total','event_month','supersedes_id','lines','assumptions']),422);
        $d=Validator::make($input,['code'=>'required|string|regex:/^[A-Z0-9_-]{2,30}$/D','name'=>'required|string|min:3|max:150','total'=>'required|string','event_month'=>'required|date_format:Y-m','supersedes_id'=>'nullable|integer','lines'=>'present|array|max:100','lines.*'=>'array:code,category,month,amount,remaining_estimate','lines.*.code'=>'required|string|regex:/^[A-Z0-9_-]{1,30}$/D','lines.*.category'=>'required|string|min:3|max:100','lines.*.month'=>'required|date_format:Y-m','lines.*.amount'=>'required|string','lines.*.remaining_estimate'=>'sometimes|required|string','assumptions'=>'required|string|min:8|max:2000'])->validate();
        $total=AccountingLedger::minor($d['total']);abort_unless($total>0,422);$event=DB::table('exhibitions')->where('id',$v['exhibition_id'])->first();abort_unless($event&&substr($event->end_date,0,7)===$d['event_month'],422,'Use the approved event end month, not relative forecast labels.');
        $months=[];$end=\Carbon\CarbonImmutable::createFromFormat('!Y-m',$d['event_month'],'Africa/Cairo');for($i=2;$i>=0;$i--)$months[]=$end->subMonths($i)->format('Y-m');
        $latest=$this->latest($entity,$v['exhibition_id'],$d['code']);if($latest&&(int)$latest->id!==$own){abort_unless((int)($d['supersedes_id']??0)===(int)$latest->id,409,'Revise the latest approved complete budget version.');$this->o()->document($entity,$latest->id,$actor);}
        elseif(!$latest)abort_if(!empty($d['supersedes_id']),422,'A predecessor is not present in this entity/event/code.');
        $allocated=0;$keys=[];$lines=[];foreach($d['lines']as$l){abort_unless(in_array($l['month'],$months,true)&&!in_array($l['code'],$keys,true),422,'Use unique line codes and explicit months in the approved three-month window.');$amount=AccountingLedger::minor($l['amount']);abort_unless($amount>=0,422);$estimate=isset($l['remaining_estimate'])?AccountingLedger::minor($l['remaining_estimate']):0;abort_unless($estimate>=0,422,'Remaining forecast cannot be negative.');$keys[]=$l['code'];$allocated+=$amount;$lines[]=['code'=>$l['code'],'category'=>$l['category'],'month'=>$l['month'],'amount_minor'=>$amount,...(isset($l['remaining_estimate'])?['remaining_estimate_minor'=>$estimate]:[])];}
        abort_unless($allocated<=$total,422,'Allocations exceed the one shared envelope.');
        return ['lines'=>[],'items'=>[],'budget_code'=>$d['code'],'name'=>$d['name'],'version'=>$latest?(json_decode($latest->plan,true)['version']+1):1,'total_minor'=>$total,'allocated_minor'=>$allocated,'unallocated_minor'=>$total-$allocated,'months'=>$months,'allocations'=>$lines,'assumptions'=>$d['assumptions']];
    }
    public function approved(object $r,object $actor):void{}
    public function purchaseLink(int $entity,int $expo,array $input,object $actor):?array
    {
        if(empty($input['budget_id']))return null;
        $this->o()->permission($actor,'budgets','view');abort_unless($this->enabled(),503,'The linked budget dependency is disabled.');$budget=$this->o()->document($entity,(int)$input['budget_id'],$actor);abort_unless($budget->domain==='budgets'&&$budget->kind==='budget'&&(int)$budget->exhibition_id===$expo,422);$p=json_decode($budget->plan,true);$latest=$this->latest($entity,$expo,$p['budget_code']);abort_unless($latest&&(int)$latest->id===(int)$budget->id,409,'Select a line in the current approved budget.');$line=collect($p['allocations'])->firstWhere('code',$input['budget_line_code']??'');abort_unless($line,422,'Select an original approved budget line code.');return ['budget_key'=>$p['budget_code'].':'.$line['code'],'budget_code'=>$p['budget_code'],'budget_id'=>$budget->id,'budget_line_code'=>$line['code'],'budget_month'=>$line['month']];
    }
    public function report(int $entity,int $id,object $actor):array
    {
        $this->o()->permission($actor,'budgets','view');app(AccountingLedger::class)->entity($entity,$actor);$budget=$this->o()->document($entity,$id,$actor);abort_unless($budget->domain==='budgets'&&$budget->kind==='budget',404);$p=json_decode($budget->plan,true);
        $query=$this->o()->scope(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','purchases')->where('exhibition_id',$budget->exhibition_id)->where('status','approved'),$actor);$sources=$query->get()->keyBy('id');$posted=DB::table('accounting_outbox')->whereIn('journal_id',$sources->pluck('journal_id')->filter())->pluck('journal_id')->flip();$actual=[];$commit=[];$unassigned=0;$invoiced=[];$cancelled=[];
        foreach($sources as$r){$plan=json_decode($r->plan,true);$d=json_decode($r->input,true);$key=$plan['budget_key']??null;if(!$key||!str_starts_with($key,$p['budget_code'].':')){if(!$key&&in_array($r->kind,['invoice','direct_expense','credit','deposit_retention'],true)&&$r->journal_id&&isset($posted[$r->journal_id]))$unassigned+=(($plan['recoverable']??false)?($plan['net_minor']??0):($plan['gross_minor']??0))*($r->kind==='credit'?-1:1);continue;}
            if(in_array($r->kind,['invoice','direct_expense','credit','deposit_retention'],true)&&$r->journal_id&&isset($posted[$r->journal_id])){$cost=($plan['recoverable']??false)?($plan['net_minor']??0):($plan['gross_minor']??0);$actual[$key]=($actual[$key]??0)+($r->kind==='credit'?-$cost:$cost);}
            if($r->kind==='invoice'&&$r->journal_id&&isset($posted[$r->journal_id])){$accept=$sources[$d['acceptance_id']]??null;if($accept){$orderId=json_decode($accept->input,true)['order_id'];foreach($plan['items']as$i)$invoiced[$orderId][$i['key']]=($invoiced[$orderId][$i['key']]??0)+$i['quantity_milli'];}}
            if($r->kind==='order_cancel')foreach($plan['items']as$i)$cancelled[$d['order_id']][$i['key']]=($cancelled[$d['order_id']][$i['key']]??0)+$i['quantity_milli'];
        }
        foreach($sources as$r)if($r->kind==='order'){$plan=json_decode($r->plan,true);$key=$plan['budget_key']??null;if(!$key||!str_starts_with($key,$p['budget_code'].':'))continue;foreach($plan['items']as$i){$left=$i['quantity_milli']-($invoiced[$r->id][$i['key']]??0)-($cancelled[$r->id][$i['key']]??0);$commit[$key]=($commit[$key]??0)+CommissionMath::proportion($i['unit_net_minor'],max(0,$left),1000);}}
        $rows=[];$seen=[];foreach($p['allocations']as$l){$key=$p['budget_code'].':'.$l['code'];$a=$actual[$key]??0;$c=$commit[$key]??0;$estimate=$l['remaining_estimate_minor']??0;$rows[]=[...$l,'actual_minor'=>$a,'commitment_minor'=>$c,'remaining_estimate_minor'=>$estimate,'estimate_at_completion_minor'=>$a+$c+$estimate,'variance_minor'=>$l['amount_minor']-$a-$c-$estimate];$seen[]=$key;}
        foreach(array_unique([...array_keys($actual),...array_keys($commit)])as$key)if(!in_array($key,$seen,true))$rows[]=['code'=>explode(':',$key,2)[1],'category'=>'Retired or unallocated line','month'=>null,'amount_minor'=>0,'remaining_estimate_minor'=>0,'actual_minor'=>$actual[$key]??0,'commitment_minor'=>$commit[$key]??0,'estimate_at_completion_minor'=>($actual[$key]??0)+($commit[$key]??0),'variance_minor'=>-($actual[$key]??0)-($commit[$key]??0)];
        return ['budget_id'=>$id,'plan'=>$p,'rows'=>$rows,'unassigned_actual_minor'=>$unassigned,'actual_minor'=>array_sum($actual),'commitment_minor'=>array_sum($commit),'basis'=>'Management budget and forecast within authorized source scope. Actual posted costs, remaining ordered quantities and separately reviewed additional estimates are distinct; no forecast or envelope creates a journal.','currency'=>'EGP'];
    }
}
