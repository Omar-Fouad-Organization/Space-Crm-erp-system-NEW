<?php
namespace App\Services;
use Illuminate\Support\Facades\{DB,Schema,Validator};

/** Repeatable opening previews. Review never imports, activates, seeds or changes a cutover date. */
class AccountingCutoverReview {
 public function enabled():bool{return config('accounting.cutover_review_enabled')&&app(AccountingLedger::class)->ready()&&Schema::hasTable('accounting_cutover_reviews');}
 private function hash(array $v):string{return AccountingSalesPosting::fingerprint($v);}
 private function scope($q,object $actor){if(!app(AccountingHistoricalCommissions::class)->canView($actor))$q->whereRaw("JSON_CONTAINS_PATH(opening_lines, 'one', '$[*].commission_opening', '$[*].customer_opening.zero_commission_opening') = 0");if(!app(PermissionPolicy::class)->allows('accounting.customer_cutover_view',$actor))$q->whereRaw("JSON_CONTAINS_PATH(opening_lines, 'one', '$[*].customer_opening') = 0");if(!app(PermissionPolicy::class)->allows('accounting.fx_view',$actor))$q->whereRaw("JSON_CONTAINS_PATH(opening_lines, 'one', '$[*].fx_profile_id') = 0");if($actor->role!=='super_admin'&&($actor->record_scope??'own')!=='all'&&!app(PermissionPolicy::class)->allows('accounting.view_all',$actor))$q->whereIn('created_by',app(PermissionPolicy::class)->owners($actor));return $q;}
 private function access(int $entity,object $actor,string $action):object{
    app(PermissionPolicy::class)->authorize('financial.fields.view',$actor);app(PermissionPolicy::class)->authorize('accounting.cutover_view',$actor);
    if($action!=='view')app(PermissionPolicy::class)->authorize($action==='configure'?'accounting.cutover_prepare':'accounting.cutover_review',$actor);
    $e=app(AccountingLedger::class)->entity($entity,$actor,$action);abort_unless($actor->role==='super_admin'||($actor->all_exhibitions&&app(PermissionPolicy::class)->allows('accounting.organization',$actor)),403,'Entity-wide cutover evidence requires organization accounting authority.');return $e;
 }
 private function lock(int $entity,object $actor,string $action):object{
    $this->access($entity,$actor,$action);$e=DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();
    if($actor->role!=='super_admin')abort_unless(DB::table('accounting_entity_memberships')->where('entity_id',$entity)->where('user_id',$actor->id)->lockForUpdate()->first(),404);return $e;
 }
 private function sources(int $entity,array $lines,object $actor,string $boundary):array{
    $refs=[];
    $dealIds=array_values(array_unique(array_filter(array_column($lines,'deal_id'))));$commissionIds=array_values(array_unique(array_filter(array_map(fn($line)=>$line['commission_account_id']??$line['commission_opening']['account_id']??null,$lines))));if($commissionIds)$dealIds=array_values(array_unique([...$dealIds,...DB::table('commission_accounts')->whereIn('id',$commissionIds)->pluck('deal_id')->all()]));sort($dealIds);
    foreach($dealIds as$id){app(PermissionPolicy::class)->authorize('deals.view',$actor);abort_unless(app(RecordAccess::class)->query('deals',$actor)->where('id',$id)->lockForUpdate()->first(),404);}
    foreach($lines as$line){foreach(['client_id'=>'clients','deal_id'=>'deals','employee_id'=>'users','payment_id'=>'payments']as$field=>$resource){if(empty($line[$field])||($field==='employee_id'&&isset($line['commission_account_id'])))continue;
        app(PermissionPolicy::class)->authorize($resource.'.view',$actor);$row=app(RecordAccess::class)->query($resource,$actor)->where('id',$line[$field])->lockForUpdate()->first();abort_unless($row,404);
        $safe=array_intersect_key((array)$row,array_flip(match($resource){'clients'=>['id','name','status','type'],'deals'=>['id','client_id','exhibition_id','amount','currency','status','commission_percentage','salesperson_id'],'users'=>['id','name','role','status'],default=>['id','payment_schedule_id','amount','paid_date','method']}));$refs[$resource.':'.$row->id]=['resource'=>$resource,'id'=>(int)$row->id,'sha256'=>$this->hash($safe)];
        if($resource==='deals'){
            $schedules=DB::table('payment_schedules')->where('deal_id',$row->id)->orderBy('id')->lockForUpdate()->get();$payments=DB::table('payments')->whereIn('payment_schedule_id',$schedules->pluck('id'))->orderBy('id')->lockForUpdate()->get();$adjustments=DB::table('workflow_requests')->where('deal_id',$row->id)->orderBy('id')->lockForUpdate()->get();
            $refs['deal_financial:'.$row->id]=['resource'=>'deal_financial','id'=>(int)$row->id,'sha256'=>$this->hash(['schedules'=>$schedules->map(fn($r)=>(array)$r)->all(),'payments'=>$payments->map(fn($r)=>(array)$r)->all(),'adjustments'=>$adjustments->map(fn($r)=>(array)$r)->all()])];
        }
    }if(!empty($line['fx_profile_id'])){$plan=app(AccountingFx::class)->openingPlan($entity,$line,(string)($line['rate_date']??''),$actor);$refs['fx:'.$line['fx_profile_id']]=['resource'=>'fx_profile','id'=>(int)$line['fx_profile_id'],'sha256'=>$this->hash($plan)];}}if(collect($lines)->contains(fn($l)=>app(AccountingJointOpening::class)->basis($l['customer_opening']['basis']??'')||isset($l['customer_opening']['prior_adjustments'])))app(AccountingCustomerOpening::class)->plans($entity,$lines,$boundary,$actor);foreach($lines as$line)if(isset($line['customer_opening'])){$plan=app(AccountingCustomerOpening::class)->schedule($entity,$line,$boundary,$actor);$refs['customer:'.$plan['deal']['id']]=['resource'=>'customer_opening','id'=>(int)$plan['deal']['id'],'sha256'=>$this->hash($plan)];}foreach(app(AccountingHistoricalCommissions::class)->plans($entity,$lines,$boundary,$actor)as$plan)$refs['commission:'.$plan['account']['id']]=['resource'=>'commission_opening','id'=>(int)$plan['account']['id'],'sha256'=>$this->hash($plan)];ksort($refs);return array_values($refs);
 }
 private function report(int $entity,array $v):array{
    $debit=$credit=0;$out=[];$seen=[];$controls=[];
    foreach($v['lines']as$i=>$line){$errors=[];
        try{$d=AccountingLedger::minor($line['debit']);$c=AccountingLedger::minor($line['credit']);}catch(\Illuminate\Validation\ValidationException $e){$d=$c=0;$errors[]='Opening money requires unsigned decimal strings with at most two fractional digits.';}
        $debit+=$d;$credit+=$c;
        if(!(($d>0&&$c===0)||($c>0&&$d===0)))$errors[]='Each opening line needs one positive debit or credit.';
        if(isset($seen[$line['source_key']]))$errors[]='Duplicate source record key.';$seen[$line['source_key']]=true;
        $a=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$line['account_id'])->lockForUpdate()->first();
        if(!$a||!$a->posting)$errors[]='Account is unavailable or nonposting.';
        if($a?->control_ledger==='customer'){
            if(empty($line['client_id'])||empty($line['deal_id']))$errors[]='Customer opening needs the existing client and deal identities.';
            else{$deal=DB::table('deals')->where('id',$line['deal_id'])->first();if(!$deal||(int)$deal->client_id!==(int)$line['client_id']||$deal->currency!=='EGP')$errors[]='Customer/deal mapping must match and retain EGP sales.';}
        }elseif($a?->control_ledger==='employee'){
            if(empty($line['employee_id']))$errors[]='Employee opening needs the existing staff identity.';
            if(!isset($line['commission_account_id']))$errors[]='Reconcile employee/commission opening lots and payout continuity before import.';
        }elseif(in_array($a?->control_ledger,['supplier','asset'],true)){$errors[]='This control requires an authoritative supplier/asset master and detailed opening schedule before import.';}
        elseif($a?->control_ledger==='fx'&&empty($line['fx_profile_id'])){$errors[]='FX opening requires an approved profile, foreign units, historical cost and evidenced carrying rate.';}
        if(!empty($line['payment_id'])){
            $payment=DB::table('payments')->where('id',$line['payment_id'])->first();$dealId=$payment?DB::table('payment_schedules')->where('id',$payment->payment_schedule_id)->value('deal_id'):null;
            if(!$payment||empty($line['deal_id'])||(int)$dealId!==(int)$line['deal_id'])$errors[]='Payment identity must belong to the mapped deal.';
            if($payment&&$payment->paid_date>=$v['cutover_date'])$errors[]='This receipt is on or after the proposed cutover boundary and cannot be included as prior history.';
        }
        $controls[$line['account_id']]=($controls[$line['account_id']]??0)+$d-$c;
        $out[]=['row'=>$i+1,'source_key'=>$line['source_key'],'account_id'=>$line['account_id'],'debit_minor'=>$d,'credit_minor'=>$c,'status'=>$errors?'blocked':'validated','errors'=>$errors];
    }
    $blockers=[];if($debit!==$credit)$blockers[]='Opening trial balance does not balance in EGP.';
    if($v['mode']!=='openings_only')$blockers[]='Transactional historical replay is unsupported; never combine openings with represented history.';
    if(collect($out)->contains(fn($r)=>$r['status']==='blocked'))$blockers[]='Resolve blocked per-record mappings before cutover rehearsal.';
    if(DB::table('accounting_journals')->where('entity_id',$entity)->where('status','posted')->exists())$blockers[]='Entity already has posted books; reconcile existing postings before any opening import.';
    $readiness=['Verified paired backups and isolated restore','Approved authoritative closing TB and subledger schedules','Exact cutover boundary and ownership of every historical source','A tested forward writer for imported customer/employee/FX balances','Independent opening journal approval and final before/after reconciliation'];
    return ['debit_minor'=>(string)$debit,'credit_minor'=>(string)$credit,'balanced'=>$debit===$credit,'rows'=>$out,'account_balances_minor'=>array_map(fn($v)=>(string)$v,$controls),'blockers'=>$blockers,'release_prerequisites'=>$readiness,'posting_supported'=>false,'business_records_changed'=>false];
 }
 private function currentSources(int $entity,array $lines,object $actor,string $boundary):array{
    try{return $this->sources($entity,$lines,$actor,$boundary);}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){if($e->getStatusCode()===422)abort(409,'Original source eligibility changed; prepare and independently review fresh closing evidence.');throw $e;}
 }
 public function prepare(int $entity,array $input,object $actor):int{
    $this->access($entity,$actor,'configure');abort_unless($this->enabled(),503,'Cutover review is disabled.');abort_if(array_diff(array_keys($input),['command_key','cutover_date','mode','statement_reference','statement_sha256','reason','lines']),422);
    $v=Validator::make($input,['command_key'=>'required|uuid','cutover_date'=>'required|date_format:Y-m-d','mode'=>'required|in:openings_only,transaction_history','statement_reference'=>'required|string|min:12|max:4000','statement_sha256'=>'required|regex:/^[a-f0-9]{64}$/D','reason'=>'required|string|min:12|max:2000','lines'=>'required|array|min:2|max:200',
        'lines.*'=>'array:source_key,account_id,debit,credit,client_id,deal_id,employee_id,payment_id,fx_profile_id,foreign_amount,historical_cost,carrying_rate,rate_date,customer_opening,commission_account_id,commission_opening','lines.*.source_key'=>'required|string|min:3|max:191','lines.*.account_id'=>'required|integer','lines.*.debit'=>'required|string','lines.*.credit'=>'required|string','lines.*.client_id'=>'nullable|integer','lines.*.deal_id'=>'nullable|integer','lines.*.employee_id'=>'nullable|integer','lines.*.payment_id'=>'nullable|integer','lines.*.fx_profile_id'=>'nullable|integer','lines.*.foreign_amount'=>'nullable|string','lines.*.historical_cost'=>'nullable|string','lines.*.carrying_rate'=>'nullable|string','lines.*.rate_date'=>'nullable|date_format:Y-m-d','lines.*.customer_opening'=>'sometimes|array','lines.*.commission_account_id'=>'nullable|integer','lines.*.commission_opening'=>'sometimes|array'])->validate();
    return DB::transaction(function()use($entity,$v,$actor){$this->lock($entity,$actor,'configure');$hash=$this->hash(['actor'=>$actor->id,'request'=>$v]);$prior=DB::table('accounting_cutover_reviews')->where('entity_id',$entity)->where('command_key',$v['command_key'])->lockForUpdate()->first();if($prior){abort_unless(hash_equals($prior->request_sha256,$hash),409);return $prior->id;}
        if(collect($v['lines'])->contains(fn($line)=>isset($line['commission_opening'])||isset($line['customer_opening']['zero_commission_opening'])))app(AccountingHistoricalCommissions::class)->permission($actor,'prepare');$sources=$this->sources($entity,$v['lines'],$actor,$v['cutover_date']);$payload=$this->hash(['date'=>$v['cutover_date'],'mode'=>$v['mode'],'reference'=>$v['statement_reference'],'statement'=>$v['statement_sha256'],'lines'=>$v['lines'],'sources'=>$sources]);
        $duplicate=DB::table('accounting_cutover_reviews')->where('entity_id',$entity)->where('payload_sha256',$payload)->lockForUpdate()->first();if($duplicate){abort_unless((int)$duplicate->created_by===(int)$actor->id,409,'The same evidence is already staged by another preparer.');return $duplicate->id;}
        $report=$this->report($entity,$v);return DB::table('accounting_cutover_reviews')->insertGetId(['entity_id'=>$entity,'cutover_date'=>$v['cutover_date'],'mode'=>$v['mode'],'statement_reference'=>$v['statement_reference'],'statement_sha256'=>$v['statement_sha256'],'opening_lines'=>json_encode($v['lines']),'source_refs'=>json_encode($sources),'source_sha256'=>$this->hash($sources),'report'=>json_encode($report),'payload_sha256'=>$payload,'command_key'=>$v['command_key'],'request_sha256'=>$hash,'reason'=>$v['reason'],'created_by'=>$actor->id,'created_at'=>now()]);
    });
 }
 public function review(int $entity,int $id,object $actor):void{
    abort_unless($this->enabled(),503);DB::transaction(function()use($entity,$id,$actor){$e=$this->lock($entity,$actor,'policy_approve');$r=$this->scope(DB::table('accounting_cutover_reviews')->where('entity_id',$entity),$actor)->where('id',$id)->lockForUpdate()->first();abort_unless($r,404);abort_unless((int)$e->finance_owner_id===(int)$actor->id&&(int)$r->created_by!==(int)$actor->id,403,'The independent designated finance owner reviews cutover evidence.');if($r->status==='reviewed')return;
        $lines=json_decode($r->opening_lines,true);if(collect($lines)->contains(fn($line)=>isset($line['customer_opening'])))app(AccountingCustomerOpening::class)->permission($actor,'approve');$commissionPlans=app(AccountingHistoricalCommissions::class)->plans($entity,$lines,$r->cutover_date,$actor);if($commissionPlans){app(AccountingHistoricalCommissions::class)->permission($actor,'approve');app(AccountingHistoricalCommissions::class)->independent($commissionPlans,$actor);}$current=$this->currentSources($entity,$lines,$actor,$r->cutover_date);abort_unless(hash_equals($r->source_sha256,$this->hash($current)),409,'Historical sources changed; stage a fresh opening review.');
        $report=$this->report($entity,['lines'=>$lines,'mode'=>$r->mode,'cutover_date'=>$r->cutover_date]);abort_unless($this->hash($report)===$this->hash(json_decode($r->report,true)),409,'Reconciliation changed; stage fresh evidence.');abort_unless(!$report['blockers'],422,'Resolve the displayed opening reconciliation blockers.');
        DB::table('accounting_cutover_reviews')->where('id',$id)->update(['status'=>'reviewed','reviewed_by'=>$actor->id,'reviewed_at'=>now()]);
    });
 }
 public function verified(int $entity,int $id,object $actor):object{
    $this->lock($entity,$actor,'view');$r=$this->scope(DB::table('accounting_cutover_reviews')->where('entity_id',$entity),$actor)->where('id',$id)->lockForUpdate()->first();abort_unless($r,404);
    abort_unless($r->status==='reviewed',422,'Independently review the closing package first.');$lines=json_decode($r->opening_lines,true);$sources=$this->currentSources($entity,$lines,$actor,$r->cutover_date);
    abort_unless(hash_equals($r->source_sha256,$this->hash($sources)),409,'Opening sources changed; prepare new evidence.');
    $report=$this->report($entity,['lines'=>$lines,'mode'=>$r->mode,'cutover_date'=>$r->cutover_date]);abort_unless(!$report['blockers']&&$this->hash($report)===$this->hash(json_decode($r->report,true)),409,'Opening reconciliation changed; prepare new evidence.');return $r;
 }
 public function overview(int $entity,object $actor):array{$this->access($entity,$actor,'view');return ['enabled'=>$this->enabled(),'joint_opening_enabled'=>app(AccountingJointOpening::class)->enabled(),'historical_amendments_enabled'=>app(AccountingOpeningAmendments::class)->available(),'historical_adjustments_enabled'=>app(AccountingOpeningAdjustments::class)->available(),'historical_performance_enabled'=>app(AccountingHistoricalPerformance::class)->enabled(),'customer_opening_enabled'=>app(AccountingCustomerOpening::class)->available(),'posting_supported'=>app(AccountingOpeningPosting::class)->enabled(),'openings'=>app(AccountingOpeningPosting::class)->history($entity,$actor),'fx_profiles'=>app(PermissionPolicy::class)->allows('accounting.fx_view',$actor)?app(AccountingFx::class)->overview($entity,$actor)['profiles']??[]:[],'reviews'=>Schema::hasTable('accounting_cutover_reviews')?$this->scope(DB::table('accounting_cutover_reviews')->where('entity_id',$entity),$actor)->orderByDesc('id')->get():[]];}
}
