<?php
namespace App\Services;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\{DB,Validator};

/** Reviewed presentation versions classify posted balances, never change their GL ownership. */
class AccountingPresentation
{
 public function plan(int $entity,array $v,object $actor,?int $own):array {
  abort_unless($v['exhibition_id']===null,422,'A complete entity presentation cannot belong to only one exhibition.');
  $rules=['effective_on'=>'required|date_format:Y-m-d','supersedes_id'=>'nullable|integer','mappings'=>'required|array|min:1|max:2000','mappings.*'=>'array:account_id,classification','mappings.*.account_id'=>'required|integer|distinct','mappings.*.classification'=>'required|in:current_asset,noncurrent_asset,current_liability,noncurrent_liability','disclosures'=>'present|array|max:30','disclosures.*'=>'array:title,title_ar,text,text_ar','disclosures.*.title'=>'required|string|min:3|max:160','disclosures.*.title_ar'=>'required|string|min:3|max:160','disclosures.*.text'=>'required|string|min:8|max:3000','disclosures.*.text_ar'=>'required|string|min:8|max:3000'];
  abort_if(array_diff(array_keys($v['data']),['effective_on','supersedes_id','mappings','disclosures']),422);$d=Validator::make($v['data'],$rules)->validate();
  abort_unless($d['effective_on']>=$v['document_date'],422,'Presentation versions cannot reinterpret an earlier effective date.');
  $accounts=DB::table('accounting_accounts')->where('entity_id',$entity)->where('posting',true)->whereIn('type',['asset','liability'])->orderBy('id')->get()->keyBy('id');
  $mapped=[];foreach($d['mappings']as$m){$a=$accounts[$m['account_id']]??null;abort_unless($a&&str_ends_with($m['classification'],$a->type),422,'Classification must match a posting account in this entity.');$mapped[(int)$m['account_id']]=$m['classification'];}
  abort_unless(count($mapped)===$accounts->count(),422,'Classify every posting asset and liability account explicitly.');ksort($mapped,SORT_NUMERIC);
  $prior=DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','lifecycle')->where('kind','statement_policy')->where('status','approved')->when($own,fn($q)=>$q->where('id','<>',$own))->orderByDesc('id')->lockForUpdate()->first();
  if($prior)abort_unless((int)($d['supersedes_id']??0)===(int)$prior->id&&$d['effective_on']>json_decode($prior->plan,true)['effective_on'],409,'Supersede the latest complete approved presentation prospectively.');else abort_if(!empty($d['supersedes_id']),422);
  return ['lines'=>[],'items'=>[],'effective_on'=>$d['effective_on'],'supersedes_id'=>$d['supersedes_id']??null,'mappings'=>$mapped,'disclosures'=>$d['disclosures'],'basis'=>'Finance-owner-reviewed management presentation and disclosures. Original balances, control ownership, income recognition and taxes remain unchanged; no statutory certification.'];
 }
 public function present(int $entity,string $to,array $books):array {
  $sources=DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','lifecycle')->where('kind','statement_policy')->where('status','approved')->orderByDesc('id')->get();
  $source=$sources->first(fn($s)=>json_decode($s->plan,true)['effective_on']<=$to);
  if(!$source)return ['status'=>'unconfigured','version_id'=>null,'unmapped'=>[],'totals'=>[],'accounts'=>[],'disclosures'=>[]];
  $p=json_decode($source->plan,true);$totals=array_fill_keys(['current_asset','noncurrent_asset','current_liability','noncurrent_liability'],'0.00');$missing=[];$rows=[];
  foreach($books['accounts']as$a){if(!in_array($a['type'],['asset','liability'],true))continue;$class=$p['mappings'][$a['id']]??null;if(!$class||!str_ends_with($class,$a['type'])){$missing[]=$a['id'];continue;}$value=BigDecimal::of($a['closing']);if($a['type']==='liability')$value=$value->negated();$totals[$class]=(string)BigDecimal::of($totals[$class])->plus($value)->toScale(2);$rows[]=['account_id'=>$a['id'],'code'=>$a['code'],'name'=>$a['name'],'classification'=>$class,'amount'=>(string)$value->toScale(2)];}
  return ['status'=>$missing?'incomplete':'reviewed','version_id'=>$source->id,'reference'=>$source->reference,'effective_on'=>$p['effective_on'],'plan_sha256'=>$source->plan_sha256,'unmapped'=>$missing,'totals'=>$totals,'accounts'=>$rows,'disclosures'=>$p['disclosures'],'basis'=>$p['basis']];
 }
 public function versions(int $entity,object $actor):array {
  app(AccountingReports::class)->access($entity,$actor);
  return ['enabled'=>app(AccountingLifecycle::class)->enabled(),'versions'=>app(AccountingOperations::class)->scope(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','lifecycle')->where('kind','statement_policy'),$actor)->orderByDesc('id')->limit(100)->get(['id','reference','status','created_by','approved_by','input','plan','plan_sha256']),'limit'=>100];
 }
}
