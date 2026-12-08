<?php
namespace App\Services;
use Illuminate\Support\Facades\{DB,Schema,Validator};
use Illuminate\Support\Str;

/** Original approved corrections are closing facts, never new cash or fiscal issuance. */
class AccountingOpeningAdjustments extends AccountingSalesPosting
{
 public const SUPPORTED=['credit_note','refund','receipt_reversal','payment_terms'];
 public function available():bool{return (bool)config('accounting.historical_adjustments_enabled')&&app(AccountingCustomerOpening::class)->available()&&app(AccountingChargebacks::class)->available()&&Schema::hasTable('accounting_customer_opening_adjustments');}
 public function has(int $en):bool{return Schema::hasTable('accounting_customer_opening_adjustments')&&DB::table('accounting_customer_opening_adjustments')->where('enrollment_id',$en)->when(DB::transactionLevel()>0,fn($q)=>$q->sharedLock())->first(['id'])!==null;}
 public function writable(int $en):bool{return !$this->has($en)||$this->available();}
 public function guard(int $en):void{abort_unless($this->writable($en),503,'Historical adjustment continuity dependencies are disabled.');}
 public function lookup(int $entity,int $deal,object $actor):array{
    app(AccountingLedger::class)->entity($entity,$actor);app(AccountingCustomerOpening::class)->permission($actor,'view');$this->deal($deal,$actor);$rows=DB::table('workflow_requests')->where('deal_id',$deal)->get();
    return ['enabled'=>$this->available(),'unsupported_count'=>$rows->where('status','approved')->whereNotIn('kind',self::SUPPORTED)->count(),'pending_count'=>$rows->where('status','pending')->count(),'data'=>$rows->where('status','approved')->whereIn('kind',self::SUPPORTED)->map(fn($r)=>array_intersect_key((array)$r,array_flip(['id','kind','amount','payment_id','payment_schedule_id','reviewed_at'])))->values()];
 }
 public function plan(array $evidence,object $deal,array $receipts,array $terms,string $boundary,object $actor,string $invoiceDate):array{
    abort_unless($this->available(),503,'Historical adjustment opening preparation is disabled.');
    $v=Validator::make(['items'=>$evidence],['items'=>'required|array|min:1|max:100','items.*'=>'array:workflow_id,occurred_on,reference,evidence_reference','items.*.workflow_id'=>'required|integer|distinct','items.*.occurred_on'=>'required|date_format:Y-m-d','items.*.reference'=>'required|string|min:8|max:191','items.*.evidence_reference'=>'required|string|min:12|max:4000'])->validate()['items'];
    $rows=DB::table('workflow_requests')->where('deal_id',$deal->id)->orderBy('id')->lockForUpdate()->get();abort_if($rows->contains('status','pending'),422,'Resolve pending original financial requests before cutover.');$approved=$rows->where('status','approved');
    abort_if($approved->contains(fn($r)=>!in_array($r->kind,self::SUPPORTED,true)),422,'Original pricing, rate or employee recovery changes require a different reviewed exception basis.');
    $expected=$approved->pluck('id')->map(fn($id)=>(int)$id)->all();$actual=array_map(fn($r)=>(int)$r['workflow_id'],$v);sort($expected);sort($actual);abort_unless($expected===$actual,422,'Reconcile every approved original financial adjustment exactly once.');
    $lastTerms=[];foreach($approved->where('kind','payment_terms')->sortBy(fn($w)=>[$w->reviewed_at,$w->id])as$w)$lastTerms[$w->payment_schedule_id]=$w;foreach($lastTerms as$w){$payload=json_decode($w->payload,true);$due=DB::table('payment_schedules')->where('id',$w->payment_schedule_id)->where('deal_id',$deal->id)->lockForUpdate()->value('due_date');abort_unless($due&&$due===($payload['due_date']??null),422,'The latest approved original installment terms must match the retained schedule.');}
    $events=[];$state=[];$refs=[];$history=[];$credit=$creditNet=$creditVat=$returned=0;$ar=$terms['gross'];$advance=0;
    foreach($receipts as$i=>$r){$id=(int)$r['receipt']['id'];$state[$id]=['allocated'=>$r['allocated_minor'],'returned'=>0,'released'=>0,'return_ids'=>[]];$events[]=['date'=>$r['evidence']['cleared_on'],'order'=>-1,'receipt'=>$id,'index'=>$i];}
    foreach($v as$input){$w=$approved->firstWhere('id',$input['workflow_id']);abort_unless($w&&$w->reviewed_by&&(int)$w->reviewed_by!==(int)$w->requested_by&&$w->reviewed_at&&$w->created_at<=$w->reviewed_at&&substr($w->reviewed_at,0,10)<$boundary&&$input['occurred_on']<$boundary,422,'Use original independently approved pre-cutover requests and actual pre-cutover financial dates.');
        abort_if(DB::table('accounting_customer_opening_adjustments')->where('workflow_request_id',$w->id)->lockForUpdate()->exists(),409,'This original adjustment already has an opening owner.');
        $ref=mb_strtolower(trim($input['reference']),'UTF-8');abort_if(isset($refs[$ref]),422,'Duplicate original financial reference.');$refs[$ref]=true;
        if($w->payment_schedule_id)abort_unless(DB::table('payment_schedules')->where('id',$w->payment_schedule_id)->where('deal_id',$deal->id)->lockForUpdate()->exists(),422,'Original installment belongs to another contract.');
        if($w->kind!=='payment_terms')abort_unless($input['occurred_on']>=$invoiceDate,422);
        $events[]=['date'=>$input['occurred_on'],'order'=>(int)$w->id,'workflow'=>$w,'evidence'=>$input];
    }
    usort($events,fn($a,$b)=>[$a['date'],$a['order']]<=>[$b['date'],$b['order']]);$seen=[];
    foreach($events as$event){if(isset($event['receipt'])){$id=$event['receipt'];$r=$receipts[$event['index']];abort_unless($r['allocated_minor']<=$ar,422,'Original clearing allocations exceed the invoice after prior corrections.');$ar-=$r['allocated_minor'];$advance+=$r['gross_minor']-$r['allocated_minor'];$seen[$id]=true;continue;}
        $w=$event['workflow'];$item=['workflow'=>(array)$w,'evidence'=>$event['evidence']];$amount=CommissionMath::cents($w->amount??0);
        if($w->kind==='payment_terms'){$payload=json_decode($w->payload,true);abort_unless(isset($payload['due_date'])&&$w->payment_schedule_id,422,'Retain the original approved due-date payload.');$item['kind']='terms';}
        elseif($w->kind==='credit_note'){abort_unless($amount>0&&$amount<=$ar&&$credit+$amount<=$terms['gross'],422,'Original unpaid credit must reconcile to original invoice AR.');$net=CommissionMath::proportion($terms['net'],$credit+$amount,$terms['gross'])-$creditNet;$vat=$amount-$net;$credit+=$amount;$creditNet+=$net;$creditVat+=$vat;$ar-=$amount;$item+=['kind'=>'credit_note','gross_minor'=>$amount,'net_minor'=>$net,'vat_minor'=>$vat];}
        else{$id=(int)$w->payment_id;abort_unless(isset($seen[$id])&&isset($state[$id]),422,'Original cash return must follow its explicitly cleared receipt.');$r=collect($receipts)->first(fn($r)=>(int)$r['receipt']['id']===$id);$s=&$state[$id];abort_unless($amount>0&&$s['returned']+$amount<=$r['gross_minor']&&($w->kind!=='receipt_reversal'||$amount===$r['gross_minor']-$s['returned']),422,'Original return exceeds or fails to reverse the remaining original receipt.');$toAdvance=min($amount,max(0,$r['gross_minor']-$s['allocated']+$s['released']-$s['returned']));$toAr=$amount-$toAdvance;abort_unless($toAr<=$s['allocated']-$s['released'],422,'Original cash return cannot be traced to original allocation.');$ar+=$toAr;$advance-=$toAdvance;$s['returned']+=$amount;$s['released']+=$toAr;$s['return_ids'][]=(int)$w->id;$returned+=$amount;$item+=['kind'=>'chargeback','payment_id'=>$id,'gross_minor'=>$amount,'to_ar_minor'=>$toAr,'to_advance_minor'=>$toAdvance];unset($s);}
        $history[]=$item;
    }
    return ['history'=>$history,'receipt_states'=>$state,'ar_minor'=>$ar,'advance_minor'=>$advance,'credit_minor'=>$credit,'credit_net_minor'=>$creditNet,'credit_vat_minor'=>$creditVat,'returned_minor'=>$returned];
 }
 public function record(object $j,object $root,int $en,int $invoice,array $plan,array $clearings,array $allocations):void{
    $h=$plan['adjustments']??null;if(!$h)return;abort_unless($this->available(),503);
    foreach($h['history']as$item){$w=$item['workflow'];$e=$item['evidence'];$kind=$item['kind'];$id=null;$common=['entity_id'=>$j->entity_id,'enrollment_id'=>$en,'journal_id'=>$j->id,'period_id'=>$j->period_id,'policy_id'=>$j->policy_id,'document_date'=>$e['occurred_on'],'accounting_date'=>$plan['boundary'],'command_key'=>(string)Str::uuid(),'request_sha256'=>self::fingerprint($item),'created_by'=>$root->created_by,'approved_by'=>$j->approved_by,'approved_at'=>now(),'created_at'=>now(),'reason'=>'Original approved '.$w['kind'].' #'.$w['id'].'; closing fact, no new cash or provider event: '.$e['evidence_reference']];
        if($kind==='credit_note')$id=DB::table('accounting_sales_credit_notes')->insertGetId([...$common,'status'=>'issued','invoice_id'=>$invoice,'gross_minor'=>$item['gross_minor'],'net_minor'=>$item['net_minor'],'vat_minor'=>$item['vat_minor'],'to_ar_minor'=>$item['gross_minor'],'to_advance_minor'=>0,'release_snapshot'=>'[]']);
        elseif($kind==='chargeback'){$clear=$clearings[$item['payment_id']];$release=$item['to_ar_minor']?[['allocation_id'=>$allocations[$item['payment_id']],'invoice_id'=>$invoice,'clearing_id'=>$clear,'gross_minor'=>$item['to_ar_minor']]]:[];$id=DB::table('accounting_sales_chargebacks')->insertGetId([...$common,'status'=>'confirmed','clearing_id'=>$clear,'gross_minor'=>$item['gross_minor'],'fee_minor'=>0,'fee_account_id'=>null,'to_ar_minor'=>$item['to_ar_minor'],'to_advance_minor'=>$item['to_advance_minor'],'reversed_on'=>$e['occurred_on'],'reversal_reference'=>$e['reference'],'evidence_reference'=>$e['evidence_reference'],'release_snapshot'=>json_encode($release)]);foreach($release as$r)DB::table('accounting_chargeback_releases')->insert(['entity_id'=>$j->entity_id,'chargeback_id'=>$id,...$r]);}
        if($id)DB::table('accounting_customer_opening_sources')->insert(['entity_id'=>$j->entity_id,'opening_id'=>$root->id,'enrollment_id'=>$en,'kind'=>$kind,'source_id'=>$id,'created_at'=>now()]);
        DB::table('accounting_customer_opening_adjustments')->insert(['entity_id'=>$j->entity_id,'opening_id'=>$root->id,'enrollment_id'=>$en,'workflow_request_id'=>$w['id'],'native_kind'=>$w['kind'],'kind'=>$kind,'source_id'=>$id,'reference'=>$e['reference'],'occurred_on'=>$e['occurred_on'],'snapshot'=>json_encode($item),'snapshot_sha256'=>self::fingerprint($item),'created_at'=>now()]);
    }
 }
 public function scheduleCredits(array $enrollments):array{
    if(!Schema::hasTable('accounting_customer_opening_adjustments'))return [];$out=[];$rows=DB::table('accounting_customer_opening_adjustments as a')->join('workflow_requests as w','w.id','=','a.workflow_request_id')->join('accounting_opening_postings as p','p.id','=','a.opening_id')->join('accounting_outbox as o','o.journal_id','=','p.journal_id')->whereIn('a.enrollment_id',$enrollments)->where('a.kind','credit_note')->get(['a.enrollment_id','w.payment_schedule_id','w.amount']);foreach($rows as$r)$out[$r->enrollment_id][$r->payment_schedule_id]=($out[$r->enrollment_id][$r->payment_schedule_id]??0)+CommissionMath::cents($r->amount);return $out;
 }
 public static function distributeCredits(iterable $schedules,int $total,array $original=[]):array{
    $out=$original;$remaining=$total-array_sum($original);foreach($schedules as$s){$part=min($remaining,max(0,CommissionMath::cents($s->amount)-($out[$s->id]??0)));$out[$s->id]=($out[$s->id]??0)+$part;$remaining-=$part;}return $out;
 }
}
