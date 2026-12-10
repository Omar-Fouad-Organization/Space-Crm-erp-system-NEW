<?php
namespace App\Services;

use App\Jobs\ScanAccountingEvidence;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB,Schema,Storage,Validator};
use Illuminate\Support\Str;

/** Private supporting files. Never changes an approved source, financial amount or GL entry. */
class AccountingEvidence
{
 public function enabled():bool{return (bool)config('accounting_scanning.enabled')&&Schema::hasTable('accounting_evidence');}
 public function choices(int $entity,object $actor):array {
  app(AccountingLedger::class)->entity($entity,$actor);app(PermissionPolicy::class)->authorize('accounting.evidence_view',$actor);
  $q=app(AccountingOperations::class)->scope(DB::table('accounting_operations')->where('entity_id',$entity),$actor);
  foreach(['purchases','budgets','payroll','recognition','lifecycle','expenses']as$domain){try{app(AccountingOperations::class)->permission($actor,$domain,'view');}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){if($e->getStatusCode()!==403)throw $e;$q->where('domain','<>',$domain);}}
  return ['enabled'=>$this->enabled(),'sources'=>$q->orderByDesc('id')->limit(200)->get(['id','reference','domain','kind','status']),'limit'=>200];
 }
 private function source(int $entity,int $id,object $actor,string $action='view'):object {
  app(AccountingLedger::class)->entity($entity,$actor);
  app(PermissionPolicy::class)->authorize('accounting.evidence_'.$action,$actor);
  $r=app(AccountingOperations::class)->document($entity,$id,$actor,false);
  app(AccountingOperations::class)->permission($actor,$r->domain,'view');
  if($action==='upload')app(AccountingOperations::class)->permission($actor,$r->domain,'prepare');
  if($action==='review')app(AccountingOperations::class)->permission($actor,$r->domain,'approve');
  return $r;
 }
 private function bytes(object $r):string {
  abort_unless(Storage::disk('local')->exists($r->path),409,'Private evidence is unavailable.');
  abort_unless((int)$r->size<=2097152&&Storage::disk('local')->size($r->path)===(int)$r->size,409,'Private evidence size integrity check failed.');
  $bytes=Storage::disk('local')->get($r->path);
  abort_unless(strlen($bytes)===(int)$r->size&&hash_equals($r->file_sha256,hash('sha256',$bytes)),409,'Private evidence integrity check failed.');
  return $bytes;
 }
 public function upload(int $entity,int $operation,array $input,object $actor):int {
  $this->source($entity,$operation,$actor,'upload');abort_unless($this->enabled(),503,'Financial evidence uploads are disabled.');
  app(AccountingEvidenceScanner::class)->assertConfigured();
  abort_if(array_diff(array_keys($input),['file','command_key','supersedes_id','label','reason']),422);
  $v=Validator::make($input,['file'=>'required|file|max:2048|mimetypes:application/pdf','command_key'=>'required|uuid','supersedes_id'=>'nullable|integer|min:1','label'=>'required|string|min:3|max:160','reason'=>'required|string|min:8|max:1500'])->validate();
  $file=$v['file'];abort_unless($file instanceof UploadedFile&&$file->isValid(),422);
  $bytes=file_get_contents($file->getRealPath());
  abort_unless(is_string($bytes)&&strlen($bytes)<=2097152&&str_starts_with($bytes,'%PDF-')&&preg_match('/%%EOF\s*$/D',$bytes),422,'Use a complete PDF no larger than 2 MiB.');
  $sha=hash('sha256',$bytes);$hash=AccountingSalesPosting::fingerprint(['operation'=>$operation,'actor'=>$actor->id,'sha256'=>$sha,'label'=>$v['label'],'reason'=>$v['reason'],'supersedes'=>$v['supersedes_id']??null]);
  $path=null;
  try{return DB::transaction(function()use($entity,$operation,$actor,$v,$bytes,$sha,$hash,&$path){
   DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();$this->source($entity,$operation,$actor,'upload');
   $old=DB::table('accounting_evidence')->where('entity_id',$entity)->where('command_key',$v['command_key'])->first();
   if($old){abort_unless(hash_equals($old->request_sha256,$hash),409,'Upload command already has different evidence.');return (int)$old->id;}
   if(!empty($v['supersedes_id'])){
    $parent=DB::table('accounting_evidence')->where('entity_id',$entity)->where('operation_id',$operation)->where('id',$v['supersedes_id'])->first();
    abort_unless($parent,404);abort_if(DB::table('accounting_evidence')->where('supersedes_id',$parent->id)->exists(),409,'Replace only the latest retained revision.');
   }
   $path='accounting-evidence/'.$entity.'/'.Str::uuid().'.pdf';Storage::disk('local')->put($path,$bytes);
   $id=DB::table('accounting_evidence')->insertGetId(['entity_id'=>$entity,'operation_id'=>$operation,'supersedes_id'=>$v['supersedes_id']??null,'command_key'=>$v['command_key'],'request_sha256'=>$hash,'file_sha256'=>$sha,'size'=>strlen($bytes),'path'=>$path,'label'=>$v['label'],'reason'=>$v['reason'],'created_by'=>$actor->id,'created_at'=>now()]);
   app(AccountingOperations::class)->audit($entity,$actor,'evidence.quarantined',$id,['operation_id'=>$operation,'sha256'=>$sha]);
   DB::afterCommit(fn()=>ScanAccountingEvidence::dispatch($id));return $id;
  },3);}catch(\Throwable $e){if($path&&!DB::table('accounting_evidence')->where('path',$path)->exists())Storage::disk('local')->delete($path);throw $e;}
 }
 public function scan(int $id):string {
  abort_unless($this->enabled(),503,'Financial evidence scanning is disabled.');
  return DB::transaction(function()use($id){
   $r=DB::table('accounting_evidence')->where('id',$id)->lockForUpdate()->first();abort_unless($r,404);
   $old=DB::table('accounting_evidence_scans')->where('evidence_id',$id)->orderByDesc('id')->first();
   if($old&&in_array($old->status,['clean','infected','tampered'],true))return $old->status;
   try{$bytes=$this->bytes($r);}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){if($e->getStatusCode()!==409)throw $e;$result=['status'=>'tampered','reference'=>null];}
   if(!isset($result))$result=app(AccountingEvidenceScanner::class)->scan($bytes);
   abort_unless(in_array($result['status'],['clean','infected','unavailable','tampered'],true),503);
   DB::table('accounting_evidence_scans')->insert(['evidence_id'=>$id,'status'=>$result['status'],'file_sha256'=>$r->file_sha256,'engine'=>$result['reference'],'created_at'=>now()]);
   return $result['status'];
  },3);
 }
 public function retry(int $entity,int $id,object $actor):void {
  $r=DB::table('accounting_evidence')->where('entity_id',$entity)->where('id',$id)->first();abort_unless($r,404);$this->source($entity,$r->operation_id,$actor,'upload');abort_unless($this->enabled(),503);
  ScanAccountingEvidence::dispatch($id);
 }
 public function review(int $entity,int $id,array $input,object $actor):void {
  abort_if(array_diff(array_keys($input),['decision','note']),422);
  $v=Validator::make($input,['decision'=>'required|in:approved,changes_requested','note'=>'required|string|min:8|max:1500'])->validate();
  DB::transaction(function()use($entity,$id,$v,$actor){
   DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();
   $r=DB::table('accounting_evidence')->where('entity_id',$entity)->where('id',$id)->lockForUpdate()->first();abort_unless($r,404);
   $source=$this->source($entity,$r->operation_id,$actor,'review');
   abort_unless($actor->status==='active'&&(int)$actor->id!==(int)$r->created_by&&app(AccountingApprovalAuthority::class)->canReview($source,$actor),403,'Independent authorized financial evidence reviewer required.');
   $old=DB::table('accounting_evidence_reviews')->where('evidence_id',$id)->first();
   if($old){abort_unless($old->decision===$v['decision']&&$old->note===$v['note']&&(int)$old->reviewed_by===(int)$actor->id,409);return;}
   abort_if(DB::table('accounting_evidence')->where('supersedes_id',$id)->exists(),409,'Review the current retained revision.');
   $scan=DB::table('accounting_evidence_scans')->where('evidence_id',$id)->orderByDesc('id')->first();
   abort_unless($scan&&$scan->status==='clean'&&hash_equals($r->file_sha256,$scan->file_sha256),422,'Only verified clean evidence can be reviewed.');$this->bytes($r);
   DB::table('accounting_evidence_reviews')->insert(['evidence_id'=>$id,'scan_id'=>$scan->id,'decision'=>$v['decision'],'note'=>$v['note'],'reviewed_by'=>$actor->id,'created_at'=>now()]);
   app(AccountingOperations::class)->audit($entity,$actor,'evidence.'.$v['decision'],$id,['operation_id'=>$source->id,'sha256'=>$r->file_sha256]);
  },3);
 }
 public function download(int $entity,int $id,object $actor):array {
  $r=DB::table('accounting_evidence')->where('entity_id',$entity)->where('id',$id)->first();abort_unless($r,404);$this->source($entity,$r->operation_id,$actor);
  $scan=DB::table('accounting_evidence_scans')->where('evidence_id',$id)->orderByDesc('id')->first();abort_unless($scan&&$scan->status==='clean',423,'Evidence remains quarantined.');
  $bytes=$this->bytes($r);app(AccountingOperations::class)->audit($entity,$actor,'evidence.downloaded',$id,['sha256'=>$r->file_sha256]);return ['bytes'=>$bytes,'filename'=>'financial-evidence-'.$id.'.pdf'];
 }
 public function overview(int $entity,int $operation,object $actor):array {
  $this->source($entity,$operation,$actor);$rows=Schema::hasTable('accounting_evidence')?DB::table('accounting_evidence')->where('entity_id',$entity)->where('operation_id',$operation)->orderByDesc('id')->limit(100)->get():collect();
  return ['enabled'=>$this->enabled(),'records'=>$rows->map(function($r){$scan=DB::table('accounting_evidence_scans')->where('evidence_id',$r->id)->orderByDesc('id')->first();$review=DB::table('accounting_evidence_reviews')->where('evidence_id',$r->id)->first();return ['id'=>$r->id,'label'=>$r->label,'reason'=>$r->reason,'size'=>$r->size,'sha256'=>$r->file_sha256,'supersedes_id'=>$r->supersedes_id,'created_at'=>$r->created_at,'scan'=>$scan?->status??'quarantined','review'=>$review?->decision,'review_note'=>$review?->note,'current'=>!DB::table('accounting_evidence')->where('supersedes_id',$r->id)->exists()];}),'limit'=>100];
 }
}
