<?php
namespace App\Services;
use Illuminate\Support\Facades\{DB,Validator};
use Illuminate\Support\Carbon;

/** Read-only payroll controls and reviewed beneficiary evidence; never executes cash or commissions. */
class AccountingPayrollControls
{
 public function beneficiary(int $entity,array $v,object $actor,?int $own,array $base):array {
  $d=$v['data'];$rules=['employee_id'=>'required|integer','party_id'=>'required|integer','beneficiary_name'=>'required|string|min:3|max:160','bank_name'=>'required|string|min:3|max:160','iban'=>'required|string|max:34','bic'=>['nullable','string','regex:/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/D'],'effective_on'=>'required|date_format:Y-m-d','supersedes_id'=>'nullable|integer','beneficiary_status'=>'sometimes|in:active,suspended'];
  abort_if(array_diff(array_keys($d),array_keys($rules)),422);$d=Validator::make($d,$rules)->validate();
  // ISO 13616 checksum only. Bank ownership and issuer acceptance remain independent reviewed evidence.
  $iban=$d['iban'];abort_unless(preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/D',$iban),422,'Use an uppercase space-free IBAN.');
  $digits=substr($iban,4).substr($iban,0,4);$remainder=0;foreach(str_split($digits)as$c){$part=ctype_alpha($c)?(string)(ord($c)-55):$c;foreach(str_split($part)as$n)$remainder=($remainder*10+(int)$n)%97;}abort_unless($remainder===1,422,'Invalid IBAN checksum.');
  abort_unless($d['effective_on']>=$v['document_date'],422,'Bank instructions cannot rewrite an earlier effective date.');
  $prior=DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','payroll')->where('kind','bank_beneficiary')->where('party_id',$d['party_id'])->where('status','approved')->when($own,fn($q)=>$q->where('id','<>',$own))->orderByDesc('id')->lockForUpdate()->first();
  if($prior){$p=json_decode($prior->input,true);abort_unless((int)($d['supersedes_id']??0)===(int)$prior->id&&$d['effective_on']>=$p['effective_on']&&$v['document_date']>=$prior->document_date,409,'Use the latest reviewed beneficiary and a non-earlier effective date.');}else abort_if(!empty($d['supersedes_id']),422);
  return [...$base,'beneficiary'=>array_intersect_key($d,array_flip(['beneficiary_name','bank_name','iban','bic','effective_on']))+['beneficiary_status'=>$d['beneficiary_status']??'active'],'supersedes_id'=>$d['supersedes_id']??null,'basis'=>'Independently reviewed destination only; no bank API, execution or salary/commission journal.'];
 }
 public function report(int $entity,array $input,object $actor):array {
  abort_if(array_diff(array_keys($input),['month','execution_on']),422);$v=Validator::make($input,['month'=>'required|date_format:Y-m','execution_on'=>'required|date_format:Y-m-d'])->validate();
  app(AccountingOperations::class)->permission($actor,'payroll','view');app(AccountingLedger::class)->entity($entity,$actor);
  return DB::transaction(function()use($entity,$v,$actor){
   DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();
   $base=app(AccountingOperations::class)->scope(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','payroll')->whereIn('kind',['run','historical_run','historical_zero'])->whereIn('status',['approved','voided']),$actor);
   $priorMonth=Carbon::createFromFormat('!Y-m',$v['month'])->subMonth()->format('Y-m');
   $runs=(clone $base)->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(plan,'$.month')) IN (?,?)",[$v['month'],$priorMonth])->orderBy('id')->get();abort_if($runs->count()>2000,422,'Use a separately reviewed larger payroll report.');
   $states=[];foreach($runs as$r){app(AccountingLedger::class)->exhibition($r->exhibition_id,$actor);$states[$r->id]=app(AccountingPayrollAdjustments::class)->state($entity,$r);}
   $rows=[];$total=0;
   foreach($runs as$r){$p=json_decode($r->plan,true);if($p['month']!==$v['month'])continue;$s=$states[$r->id];$employee=app(AccountingPayroll::class)->employee((int)$p['employee_id'],$actor);
    $prior=$runs->first(fn($old)=>(int)json_decode($old->plan,true)['employee_id']===(int)$employee->id&&json_decode($old->plan,true)['month']===$priorMonth);$previous=$prior&&$states[$prior->id]['active']?$states[$prior->id]['net_minor']:null;
    $beneficiaries=app(AccountingOperations::class)->scope(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','payroll')->where('kind','bank_beneficiary')->where('party_id',$r->party_id)->where('exhibition_id',$r->exhibition_id)->where('status','approved'),$actor)->orderByDesc('id')->get();
    $beneficiary=$beneficiaries->first(fn($b)=>json_decode($b->input,true)['effective_on']<=$v['execution_on']);$bank=$beneficiary?json_decode($beneficiary->plan,true)['beneficiary']:null;
    $eligible=$bank&&($bank['beneficiary_status']??'active')==='active';$flags=[];if($bank&&!$eligible)$flags[]='beneficiary_suspended';if(!$s['active'])$flags[]='unposted_salary';if(!$bank)$flags[]='missing_reviewed_beneficiary';if($s['reserved_minor']>0)$flags[]='pending_salary_payment';if($s['available_minor']<0)$flags[]='negative_salary_capacity';if($previous===null)$flags[]='no_posted_comparison';elseif(($previous===0&&$s['net_minor']!==0)||($previous!==0&&abs($s['net_minor']-$previous)*100>=abs($previous)*20))$flags[]='net_variance_20_percent';
    $amount=$s['active']&&$s['reserved_minor']===0?max(0,$s['available_minor']):0;
    if($s['revision_accounting_date']>$v['execution_on']){$flags[]='revision_after_execution_date';$amount=0;}
    if($eligible)$total+=$amount;
    $rows[]=['run_id'=>$r->id,'reference'=>$r->reference,'employee_id'=>$employee->id,'employee'=>$employee->name,'month'=>$p['month'],'revision_id'=>$s['revision_id'],'revision_reference'=>$s['revision_reference'],'gross'=>CommissionMath::money($s['gross_minor']),'deductions'=>CommissionMath::money($s['deduction_minor']),'net'=>CommissionMath::money($s['net_minor']),'settled'=>CommissionMath::money($s['settled_minor']),'reserved'=>CommissionMath::money($s['reserved_minor']),'available'=>CommissionMath::money($s['available_minor']),'employer_contribution'=>isset($s['statutory'])?CommissionMath::money($s['statutory']['employer_contribution_minor']):null,'commission_already_settled'=>CommissionMath::money($p['commission_cash_minor']??0),'previous_net'=>$previous===null?null:CommissionMath::money($previous),'net_variance'=>$previous===null?null:CommissionMath::money($s['net_minor']-$previous),'beneficiary_id'=>$beneficiary?->id,'beneficiary'=>$bank,'instruction_amount'=>$eligible?CommissionMath::money($amount):'0.00','flags'=>$flags];
   }
   return ['month'=>$v['month'],'execution_on'=>$v['execution_on'],'comparison_month'=>$priorMonth,'currency'=>'EGP','rows'=>$rows,'instruction_total'=>CommissionMath::money($total),'snapshot_sha256'=>AccountingSalesPosting::fingerprint([$v,$rows]),'basis'=>'Current authorized employee salary state, including posted corrections/returns. Commission cash is shown separately and never included in bank instructions. This is a review worksheet, not an executed bank payment or historical as-of statement. Revalidate before any real payment.'];
  },3);
 }
 public function csv(int $entity,array $input,object $actor):string {
  app(AccountingOperations::class)->permission($actor,'payroll','pay');app(PermissionPolicy::class)->authorize('accounting.reports_export',$actor);$r=$this->report($entity,$input,$actor);
  $file=fopen('php://temp','w+');$safe=fn($v)=>preg_match('/^[\s]*[=+@-]/u',(string)$v)?"'".$v:$v;
  try{fputcsv($file,['Review only - not bank execution','Employee','Beneficiary','Bank','IBAN','BIC','Currency','Amount','Execution date','Salary revision','Snapshot SHA-256'],',','"','');foreach($r['rows']as$row)if($row['beneficiary']&&AccountingLedger::minor($row['instruction_amount'])>0){$b=$row['beneficiary'];fputcsv($file,array_map($safe,[$row['reference'],$row['employee'],$b['beneficiary_name'],$b['bank_name'],$b['iban'],$b['bic']??'','EGP',$row['instruction_amount'],$r['execution_on'],$row['revision_reference'],$r['snapshot_sha256']]),',','"','');}rewind($file);$csv=stream_get_contents($file);}finally{fclose($file);}app(AccountingOperations::class)->audit($entity,$actor,'payroll.instructions_exported',$entity,['snapshot_sha256'=>$r['snapshot_sha256'],'month'=>$r['month']]);return "\xEF\xBB\xBF".$csv;
 }
}
