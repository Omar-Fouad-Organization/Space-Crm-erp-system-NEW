<?php
namespace App\Services;
use Illuminate\Support\Facades\{DB,Validator};

/** Reviewed closing facts, never replayed prior revenue or tax cash. */
class AccountingHistoricalPerformance
{
 public const SOLO='reviewed_earned_remitted_no_commission';
 public const JOINT='reviewed_earned_remitted_reconciled_commission';
 public function applies(string $basis):bool{return in_array($basis,[self::SOLO,self::JOINT],true);}
 public function enabled():bool{return (bool)config('accounting.historical_performance_enabled');}
 public function plan(int $entity,array $evidence,int $net,int $vat,string $boundary):?array {
  if(!$this->applies($evidence['basis'])){abort_if(isset($evidence['closing_performance']),422,'Select the explicit earned/remitted closing basis.');return null;}
  abort_unless($this->enabled(),503,'Historical performance continuity is disabled.');
  $v=Validator::make($evidence,['closing_performance'=>'required|array:recognized_net,earned_equity_account_id,performance_on,performance_reference,tax_remittances','closing_performance.recognized_net'=>'required|string','closing_performance.earned_equity_account_id'=>'required|integer','closing_performance.performance_on'=>'required|date_format:Y-m-d|before:'.$boundary,'closing_performance.performance_reference'=>'required|string|min:12|max:1000','closing_performance.tax_remittances'=>'present|array|max:100','closing_performance.tax_remittances.*'=>'array:amount,paid_on,reference','closing_performance.tax_remittances.*.amount'=>'required|string','closing_performance.tax_remittances.*.paid_on'=>'required|date_format:Y-m-d|before:'.$boundary,'closing_performance.tax_remittances.*.reference'=>'required|string|min:8|max:191'])->validate()['closing_performance'];
  $earned=AccountingLedger::minor($v['recognized_net']);abort_unless($earned>=0&&$earned<=$net&&$v['performance_on']>=$evidence['invoice_date'],422,'Prior performance must fit evidenced original net consideration.');
  $a=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$v['earned_equity_account_id'])->sharedLock()->first();abort_unless($a&&$a->posting&&$a->type==='equity'&&$a->normal_balance==='credit'&&$a->control_ledger===null,422,'Map prior earnings to reviewed noncontrol retained equity, never current income.');
  $paid=0;$refs=[];foreach($v['tax_remittances']as$r){$n=AccountingLedger::minor($r['amount']);$key=mb_strtoupper(trim($r['reference']));abort_unless($n>0&&$r['paid_on']>=$evidence['invoice_date']&&!isset($refs[$key]),422,'Use unique actual pre-cutover tax remittance references.');$refs[$key]=true;$paid+=$n;}
  abort_unless($paid<=$vat,422,'Remitted tax cannot exceed the original remaining invoice tax.');
  return ['recognized_minor'=>$earned,'remitted_minor'=>$paid,'equity_account_id'=>(int)$a->id,'evidence'=>$v,'basis'=>'Prior earned net and actual tax remittances are closing facts. No current income, tax payment, commission or cash is replayed.'];
 }
 public function closing(array $plans,array $lines):void {
  $expected=[];$refs=[];foreach($plans as$p)if(isset($p['historical_performance'])){$h=$p['historical_performance'];$expected[$h['equity_account_id']]=($expected[$h['equity_account_id']]??0)+$h['recognized_minor'];foreach($h['evidence']['tax_remittances']as$r){$key=mb_strtoupper(trim($r['reference']));abort_if(isset($refs[$key]),422,'A tax remittance reference cannot belong to two customer schedules.');$refs[$key]=true;}}
  foreach($expected as$id=>$amount){$actual=0;foreach($lines as$l)if((int)$l['account_id']===$id)$actual+=AccountingLedger::minor($l['credit'])-AccountingLedger::minor($l['debit']);abort_unless($actual===$amount,422,'Retained earnings must reconcile exactly to the reviewed prior performance schedule.');}
 }
 public function baseline(int $enrollment):int {
  $r=app(AccountingCustomerOpening::class)->adoption($enrollment);if(!$r)return 0;$p=json_decode($r->snapshot,true);abort_unless(hash_equals($r->snapshot_sha256,AccountingSalesPosting::fingerprint($p)),409,'Historical closing evidence changed.');return (int)($p['historical_performance']['recognized_minor']??0);
 }
 public function guard(int $enrollment):void {if($this->baseline($enrollment)>0||($r=app(AccountingCustomerOpening::class)->adoption($enrollment))&&isset(json_decode($r->snapshot,true)['historical_performance']))abort_unless($this->enabled(),503,'Historical earned/remitted continuity is disabled.');}
}
