<?php
namespace App\Services;
use App\Models\User;
use Illuminate\Support\Facades\{DB,Schema,Validator};
/** Organization setup only: never enables posting or imports demo balances. */
class AccountingSetup {
 public const FIELDS=['company_name','tax_number','preparer_id','finance_owner_id','start_date','fiscal_year_start','fiscal_year_end','framework','tax_registered','tax_rules','recognition','commission_rules','commission_cost','bank_accounts','workflows'];
 private function access(object $actor,string $permission='accounting.configure'):void {
  abort_unless($actor->status==='active'&&config('authorization.enabled')&&app(AccountingLedger::class)->ready(),403);
  foreach(['accounting.view','financial.fields.view',$permission]as$p)app(PermissionPolicy::class)->authorize($p,$actor);
  abort_unless($actor->role==='super_admin'||($actor->all_exhibitions&&app(PermissionPolicy::class)->allows('accounting.organization',$actor)),403);
 }
 private function latest(bool $lock=false):?object{$q=DB::table('accounting_setup_forms')->orderByDesc('id');return ($lock?$q->lockForUpdate():$q)->first();}
 private function serialize(?object $row):?array {if(!$row)return null;$row->details=json_decode($row->details,true,flags:JSON_THROW_ON_ERROR);return (array)$row;}
 public function overview(object $actor):array {$this->access($actor,app(PermissionPolicy::class)->allows('accounting.configure',$actor)?'accounting.configure':'accounting.policy_approve');$record=$this->latest();return ['record'=>$this->serialize($record),'defaults'=>['opening_balances'=>'zero','chart'=>'proposed','currency'=>'EGP','timezone'=>'Africa/Cairo','demo_import'=>false],'posting_locked'=>!config('accounting.posting_enabled')||!$record||$record->status!=='approved','staff'=>User::where('status','active')->orderBy('name')->get(['id','name']),'excluded_records'=>DB::table('accounting_demo_exclusions')->count()];}
 private function validated(array $details,bool $complete):array {
  abort_if(array_diff(array_keys($details),self::FIELDS),422,'Unsupported setup fields');$r=[];
  foreach(self::FIELDS as$f)$r[$f]=($complete?'required':'nullable').'|string|max:4000';
  foreach(['preparer_id','finance_owner_id']as$f)$r[$f]=($complete?'required':'nullable').'|integer|exists:users,id';
  foreach(['start_date','fiscal_year_start','fiscal_year_end']as$f)$r[$f]=($complete?'required':'nullable').'|date_format:Y-m-d';
  $r['tax_number']='nullable|string|max:100';$r['tax_registered']=($complete?'required':'nullable').'|in:yes,no';$r['commission_cost']=($complete?'required':'nullable').'|in:expense,deferred_cost';
  if($complete){$r['fiscal_year_end'].='|after_or_equal:fiscal_year_start';$r['start_date'].='|after_or_equal:fiscal_year_start|before_or_equal:fiscal_year_end';$r['company_name']='required|string|min:2|max:255';foreach(['framework','tax_rules','recognition','commission_rules','bank_accounts','workflows']as$f)$r[$f]='required|string|min:3|max:4000';$r['finance_owner_id'].='|different:preparer_id';if(($details['tax_registered']??null)==='yes')$r['tax_number']='required|string|max:100';}
  $v=Validator::make($details,$r)->validate();if($complete)foreach($v as$x)abort_if(is_string($x)&&in_array(strtolower(trim($x)),['not sure','unknown','tbd','pending'],true),422,'Resolve pending details before submission');
  if($complete){foreach(['preparer_id'=>'accounting.prepare','finance_owner_id'=>'accounting.policy_approve']as$f=>$permission){$u=User::find($v[$f]);abort_unless($u&&$u->status==='active'&&app(PermissionPolicy::class)->allows($permission,$u),422,'Choose active authorized finance staff');}}
  return $v;
 }
 public function save(array $input,object $actor):array {
  $this->access($actor);abort_if(array_diff(array_keys($input),['expected_id','details']),422);$v=Validator::make($input,['expected_id'=>'nullable|integer|min:1','details'=>'required|array'])->validate();$details=$this->validated($v['details'],false);
  return DB::transaction(function()use($v,$details,$actor){DB::table('users')->orderBy('id')->lockForUpdate()->first();abort_if(config('accounting.posting_enabled'),409,'Freeze posting before revising startup configuration');$prior=$this->latest(true);abort_unless((int)($v['expected_id']??0)===(int)($prior->id??0),409,'Setup changed; reload before saving');if($prior?->entity_id)abort_if(DB::table('accounting_journals')->where('entity_id',$prior->entity_id)->where('status','posted')->exists(),409,'Use the financial policy amendment workflow for active books');$id=DB::table('accounting_setup_forms')->insertGetId(['details'=>json_encode($details,JSON_THROW_ON_ERROR),'status'=>'draft','created_by'=>$actor->id,'created_at'=>now()]);return $this->serialize(DB::table('accounting_setup_forms')->find($id));});
 }
 public function submit(int $id,object $actor):void {$this->access($actor);DB::transaction(function()use($id,$actor){$r=$this->latest(true);abort_unless($r&&(int)$r->id===$id&&$r->status==='draft',409,'Submit the latest draft');abort_unless((int)$r->created_by===(int)$actor->id,403);$this->validated(json_decode($r->details,true),true);DB::table('accounting_setup_forms')->where('id',$id)->update(['status'=>'submitted','submitted_at'=>now()]);});}
 public function approve(int $id,int $entity,object $actor):void {
  $this->access($actor,'accounting.policy_approve');DB::transaction(function()use($id,$entity,$actor){$e=DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->first();abort_unless($e,404);app(AccountingLedger::class)->entity($entity,$actor,'policy_approve');$r=$this->latest(true);abort_unless($r&&(int)$r->id===$id&&$r->status==='submitted',409,'Approve the latest submitted revision');$v=$this->validated(json_decode($r->details,true),true);abort_unless((int)$actor->id!==(int)$r->created_by&&(int)$actor->id===(int)$v['finance_owner_id'],403,'The independent designated finance owner must approve');abort_unless($e->name===$v['company_name']&&(int)$e->finance_owner_id===(int)$actor->id,422,'Choose the legal entity matching this company and finance owner');abort_if(DB::table('accounting_journals')->where('entity_id',$entity)->where('status','posted')->exists(),409,'Existing posted books require the financial amendment workflow');
   $accounts=DB::table('accounting_accounts')->where('entity_id',$entity)->get()->keyBy('code');foreach(config('accounting_chart.accounts')as[$code,$name,$ar,$type,$normal,$posting,$control]){$account=$accounts->get($code);abort_unless($account&&$account->type===$type&&$account->normal_balance===$normal&&(bool)$account->posting===$posting&&$account->control_ledger===$control,422,'Install the proposed chart for the selected entity before approval');}
   DB::table('accounting_entities')->where('id',$entity)->update(['cutover_date'=>$v['start_date'],'cutover_approved_at'=>now(),'updated_at'=>now()]);
   DB::table('accounting_setup_forms')->where('id',$id)->update(['status'=>'approved','approved_by'=>$actor->id,'approved_at'=>now(),'entity_id'=>$entity]);});
 }
 public function guardPosting(int $entity):void {
  if(!config('accounting.setup_required'))return;
  abort_unless(Schema::hasTable('accounting_setup_forms'),503,'Accounting setup schema is required');$r=$this->latest(true);abort_unless($r&&$r->status==='approved'&&(int)$r->entity_id===$entity,503,'Complete and independently approve accounting setup before posting');$v=$this->validated(json_decode($r->details,true),true);$e=DB::table('accounting_entities')->find($entity);abort_unless($e&&$e->name===$v['company_name']&&(int)$e->finance_owner_id===(int)$v['finance_owner_id']&&$e->cutover_date===$v['start_date'],503,'Approved setup must match the entity and cutover');
 }
 public function guardDemo(string $resource,int $id):void {if(Schema::hasTable('accounting_demo_exclusions'))abort_if(DB::table('accounting_demo_exclusions')->where('resource',$resource)->where('record_id',$id)->exists(),422,'This preserved demo record is excluded from accounting');}
}
