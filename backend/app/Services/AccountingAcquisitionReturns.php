<?php
namespace App\Services;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Validator};

/** An acquired asset/stock return and its original supplier credit post as one reviewed unit. */
class AccountingAcquisitionReturns
{
 private ?array $postingPair=null;
 private function operations():AccountingOperations{return app(AccountingOperations::class);}
 public function options(int $entity,object $actor):array {
  foreach(['lifecycle','purchases']as$domain)$this->operations()->permission($actor,$domain,'view');app(AccountingLedger::class)->entity($entity,$actor);
  $rows=$this->operations()->scope(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','lifecycle')->where('kind','acquisition_return')->where('status','approved'),$actor)->orderByDesc('id')->limit(200)->get();
  return ['limit'=>200,'returns'=>$rows->map(function($r){$p=json_decode($r->plan,true);$credit=DB::table('accounting_operations')->where('entity_id',$r->entity_id)->where('domain','purchases')->where('kind','credit')->where('status','approved')->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(`input`,'$.acquisition_return_id')) AS UNSIGNED)=?",[$r->id])->first();return ['id'=>$r->id,'reference'=>$r->reference,'invoice_id'=>$p['purchase_invoice_id'],'gross'=>CommissionMath::money($p['vendor_gross_minor']),'supplier_credit_reference'=>$p['supplier_credit_reference'],'credit_id'=>$credit?->id];})];
 }
 public function plan(int $entity,array $v,object $actor,?int $own):array {
  $rules=['root_id'=>'required|integer','quantity_milli'=>'nullable|integer|min:1','supplier_credit_gross'=>'required|string','supplier_credit_reference'=>'required|string|min:3|max:100','gain_account_id'=>'required|integer','loss_account_id'=>'required|integer'];
  abort_if(array_diff(array_keys($v['data']),array_keys($rules)),422);$d=Validator::make($v['data'],$rules)->validate();$o=$this->operations();$o->permission($actor,'purchases','view');
  $root=$o->document($entity,$d['root_id'],$actor);abort_unless($root->domain==='lifecycle'&&in_array($root->kind,['asset_register','stock_receipt'],true)&&$root->exhibition_id===$v['exhibition_id']&&$root->accounting_date<=$v['accounting_date']&&$root->document_date<=$v['document_date'],422,'Return the original matching posted acquisition.');$b=json_decode($root->plan,true);
  $invoice=$o->document($entity,$b['purchase_invoice_id'],$actor);abort_unless($invoice->domain==='purchases'&&$invoice->kind==='invoice',422);$ip=json_decode($invoice->plan,true);
  $line=DB::table('accounting_journal_lines as l')->join('accounting_accounts as a','a.id','=','l.account_id')->where('l.id',$b['original_line_id'])->where('l.journal_id',$invoice->journal_id)->first(['l.account_id','l.cost_center_id','l.debit_minor','a.control_ledger']);abort_unless($line&&$line->control_ledger===null,422,'Use an original noncontrol acquisition cost line.');
  $children=DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','lifecycle')->where('status','approved')->when($own,fn($q)=>$q->where('id','<>',$own))->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(plan,'$.root_id')) AS UNSIGNED)=?",[$root->id])->orderBy('id')->lockForUpdate()->get();
  foreach($children as$c){abort_unless(!$c->journal_id||$o->posted($c),409,'Post or independently void earlier acquisition movements.');abort_unless($c->accounting_date<=$v['accounting_date']&&$c->document_date<=$v['document_date'],422,'Acquisition movements must be chronological.');abort_if(isset(json_decode($c->plan,true)['closed_root_id']),409,'This acquisition is already closed.');}
  $credits=DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','purchases')->where('kind','credit')->where('status','approved')->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(`input`,'$.invoice_id')) AS UNSIGNED)=?",[$invoice->id])->orderBy('id')->lockForUpdate()->get();$credited=0;
  foreach($credits as$c){$input=json_decode($c->input,true);if($own&&(int)($input['acquisition_return_id']??0)===$own)continue;abort_unless($o->posted($c),409,'Finish earlier supplier credit postings first.');$credited+=json_decode($c->plan,true)['gross_minor'];}
  foreach(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','lifecycle')->where('kind','acquisition_return')->where('status','approved')->when($own,fn($q)=>$q->where('id','<>',$own))->lockForUpdate()->get()as$prior){$p=json_decode($prior->plan,true);if((int)$p['purchase_invoice_id']!==(int)$invoice->id)continue;abort_unless($credits->contains(fn($c)=>(int)(json_decode($c->input,true)['acquisition_return_id']??0)===(int)$prior->id&&$o->posted($c)),409,'Finish the earlier acquisition return/credit pair first.');}
  $gross=AccountingLedger::minor($d['supplier_credit_gross']);abort_unless($gross>0&&$credited+$gross<=$ip['gross_minor'],422,'Use the actual credit within the original supplier invoice capacity.');
  $net=CommissionMath::proportion($ip['net_minor'],$credited+$gross,$ip['gross_minor'])-CommissionMath::proportion($ip['net_minor'],$credited,$ip['gross_minor']);$basis=$ip['recoverable']?$net:$gross;
  $o->account($entity,$d['gain_account_id'],'income');$o->account($entity,$d['loss_account_id'],'expense');
  $p=['lines'=>[],'items'=>[],'root_id'=>$root->id,'purchase_invoice_id'=>$invoice->id,'original_cost_account_id'=>(int)$line->account_id,'original_cost_center_id'=>$line->cost_center_id,'supplier_credit_reference'=>$d['supplier_credit_reference'],'vendor_gross_minor'=>$gross,'credit_basis_minor'=>$basis,'credited_before_minor'=>$credited,'root_plan_sha256'=>$root->plan_sha256];if($root->party_id)$p['party_id']=$root->party_id;
  $center=$b['cost_center_id'];$transfers=$children->where('kind','asset_transfer');if($transfers->isNotEmpty())$center=json_decode($transfers->last()->plan,true)['cost_center_id'];$depreciated=0;
  if($root->kind==='asset_register'){
   abort_if(!empty($d['quantity_milli']),422,'An asset return closes the complete original asset.');$cost=$b['cost_minor'];$depreciated=(int)$children->where('kind','depreciation')->sum(fn($c)=>json_decode($c->plan,true)['gross_minor']);
   $days=max(0,min($b['useful_days'],(int)CarbonImmutable::parse($b['available_on'])->diffInDays(CarbonImmutable::parse($v['document_date']))+1));$due=CommissionMath::proportion($b['cost_minor']-$b['residual_minor'],$days,$b['useful_days']);abort_unless($depreciated===$due,422,'Post depreciation through the actual return date first.');$p['closed_root_id']=$root->id;
  }else{
   abort_unless(!empty($d['quantity_milli']),422,'Evidence the actual returned inventory quantity.');$movements=$children->whereIn('kind',['stock_issue','stock_writeoff','acquisition_return']);$issued=(int)$movements->sum(fn($c)=>json_decode($c->plan,true)['quantity_milli']);$used=(int)$movements->sum(fn($c)=>json_decode($c->plan,true)['gross_minor']);abort_unless($issued+$d['quantity_milli']<=$b['quantity_milli'],422,'Return only physically remaining original inventory.');$cost=CommissionMath::proportion($b['cost_minor'],$issued+$d['quantity_milli'],$b['quantity_milli'])-$used;$p['quantity_milli']=$d['quantity_milli'];
  }
  $availableCost=(int)$line->debit_minor;
  foreach($credits as$c)foreach(json_decode($c->plan,true)['cost_reversals']??[]as$reversal)if((int)$reversal['account_id']===(int)$line->account_id&&($reversal['cost_center_id']??null)===$line->cost_center_id&&(!$own||(int)(json_decode($c->input,true)['acquisition_return_id']??0)!==$own))$availableCost-=$reversal['minor'];abort_unless($basis<=$availableCost,422,'Credit cost exceeds the original retained cost ownership.');
  $add=function($account,$dr,$cr,$costCenter=null)use(&$p){if($dr||$cr)$p['lines'][]=['account_id'=>$account,'debit'=>CommissionMath::money($dr),'credit'=>CommissionMath::money($cr),...($costCenter?['cost_center_id'=>$costCenter]:[])];};
  $add((int)$line->account_id,$basis,0,$line->cost_center_id);if($depreciated)$add($b['depreciation_account_id'],$depreciated,0,$center);$add($b['asset_account_id'],0,$cost,$center);$carrying=$cost-$depreciated;if($basis>$carrying)$add($d['gain_account_id'],0,$basis-$carrying,$center);elseif($basis<$carrying)$add($d['loss_account_id'],$carrying-$basis,0,$center);
  return [...$p,'gross_minor'=>$cost,'physical_cost_minor'=>$cost,'depreciated_minor'=>$depreciated,'gain_minor'=>max(0,$basis-$carrying),'loss_minor'=>max(0,$carrying-$basis),'basis'=>'Original physical cost and tax treatment retained. Supplier credit and acquisition return must be independently reviewed and jointly posted on the same accounting date. No cash refund is executed.'];
 }
 public function credit(int $entity,int $invoice,int $returnId,string $gross,object $actor,?int $own):array {
  $r=$this->operations()->document($entity,$returnId,$actor,false);abort_unless($r->domain==='lifecycle'&&$r->kind==='acquisition_return'&&$r->status==='approved',422,'Use an independently reviewed original acquisition return.');$p=json_decode($r->plan,true);abort_unless((int)$p['purchase_invoice_id']===$invoice&&$p['vendor_gross_minor']===AccountingLedger::minor($gross),422,'Supplier credit must match the reviewed acquisition return.');
  abort_if(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','purchases')->where('kind','credit')->where('status','approved')->when($own,fn($q)=>$q->where('id','<>',$own))->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(`input`,'$.acquisition_return_id')) AS UNSIGNED)=?",[$returnId])->exists(),409,'This return already owns a reviewed supplier credit.');return ['id'=>$r->id,'plan'=>$p,'source'=>$r];
 }
 public function guard(object $source,string $action):void {
  if($action!=='post')return;$returnId=$source->domain==='lifecycle'&&$source->kind==='acquisition_return'?(int)$source->id:(int)(json_decode($source->input,true)['acquisition_return_id']??0);if(!$returnId)return;
  abort_unless($this->postingPair&&$this->postingPair['return']===$returnId&&in_array((int)$source->id,array_values($this->postingPair),true),409,'Post this acquisition return and supplier credit through their reviewed pair action.');
 }
 public function post(int $entity,int $id,object $actor):array {
  foreach(['lifecycle','purchases']as$domain)$this->operations()->permission($actor,$domain,'post');app(AccountingLedger::class)->entity($entity,$actor,'post');
  return DB::transaction(function()use($entity,$id,$actor){DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();$r=$this->operations()->document($entity,$id,$actor,false);abort_unless($r->domain==='lifecycle'&&$r->kind==='acquisition_return'&&$r->status==='approved',422);
   $rows=$this->operations()->scope(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','purchases')->where('kind','credit')->where('status','approved'),$actor)->whereRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(`input`,'$.acquisition_return_id')) AS UNSIGNED)=?",[$id])->lockForUpdate()->get();abort_unless($rows->count()===1,422,'Review the matching supplier credit before posting this pair.');$credit=$rows->first();
   abort_unless($r->accounting_date===$credit->accounting_date&&(int)$r->period_id===(int)$credit->period_id&&(int)$r->policy_id===(int)$credit->policy_id&&$r->exhibition_id===$credit->exhibition_id,422,'A return/credit pair must share accounting date, period, policy and exhibition.');
   $rp=$r->journal_id?$this->operations()->posted($r):true;$cp=$this->operations()->posted($credit);if($rp&&$cp)return ['return_id'=>$id,'credit_id'=>$credit->id,'posted'=>true];abort_if($rp&&$r->journal_id||$cp,409,'Reconcile a partially posted legacy pair before proceeding.');
   $this->postingPair=['return'=>$id,'credit'=>(int)$credit->id];try{foreach([$r,$credit]as$source)if($source->journal_id){abort_unless(DB::table('accounting_journals')->where('id',$source->journal_id)->value('status')==='approved',422,'Independently approve both journals before joint posting.');app(AccountingLedger::class)->transition($entity,$source->journal_id,'post',$actor);}}finally{$this->postingPair=null;}
   $this->operations()->audit($entity,$actor,'acquisition_return.jointly_posted',$id,['credit_id'=>$credit->id]);return ['return_id'=>$id,'credit_id'=>$credit->id,'posted'=>true];
  },3);
 }
}
