<?php
namespace App\Services;
use App\Models\User;
use Brick\Math\{BigDecimal,RoundingMode};
use Illuminate\Support\Facades\{DB,Schema,Validator};

/** Foreign bank units are a subledger; every GL amount remains EGP. No market-rate fetching. */
class AccountingFx {
 public function enabled():bool{return config('accounting.fx_enabled')&&app(AccountingLedger::class)->ready()&&Schema::hasTable('accounting_fx_documents');}
 private function journalSnapshot(object $j):array{return ['header'=>(array)$j,'lines'=>DB::table('accounting_journal_lines')->where('journal_id',$j->id)->orderBy('line_number')->lockForUpdate()->get()->map(fn($r)=>(array)$r)->all()];}
 private function hash(array $v):string{return AccountingSalesPosting::fingerprint($v);}
 private function lock(int $entity,object $actor,string $action):object{
    app(AccountingLedger::class)->entity($entity,$actor,$action);abort_unless($this->enabled(),503,'Treasury FX writes are disabled.');
    app(PermissionPolicy::class)->authorize('financial.fields.view',$actor);
    app(PermissionPolicy::class)->authorize('accounting.fx_view',$actor);
    if(in_array($action,['prepare','approve'],true))app(PermissionPolicy::class)->authorize('accounting.fx_'.$action,$actor);
    $e=DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();
    if($actor->role!=='super_admin')abort_unless(DB::table('accounting_entity_memberships')->where('entity_id',$entity)->where('user_id',$actor->id)->lockForUpdate()->first(),404);
    return $e;
 }
 private function scope($q,object $actor){
    if($actor->role!=='super_admin'&&($actor->record_scope??'own')!=='all'&&!app(PermissionPolicy::class)->allows('accounting.view_all',$actor))$q->whereIn('created_by',app(PermissionPolicy::class)->owners($actor));return $q;
 }
 private function profiles(int $entity,object $actor){
    $q=$this->scope(DB::table('accounting_fx_profiles')->where('entity_id',$entity),$actor);
    if($actor->role!=='super_admin'){
        if(!$actor->all_exhibitions)$q->whereIn('exhibition_id',DB::table('exhibition_user')->where('user_id',$actor->id)->select('exhibition_id'));
        elseif(!app(PermissionPolicy::class)->allows('accounting.organization',$actor))$q->whereNotNull('exhibition_id');
    }return $q;
 }
 private function profile(int $entity,int $id,object $actor):object{$p=$this->profiles($entity,$actor)->where('id',$id)->lockForUpdate()->first();abort_unless($p,404);return $p;}
 private function validate(array $input,array $rules):array{abort_if(array_diff(array_keys($input),array_keys($rules)),422,'Unsupported FX fields.');return Validator::make($input,$rules)->validate();}
 private function mappings(int $entity,object $p,bool $approved=false):void{
    $ids=[];foreach(['foreign_bank','base_bank','realized','unrealized']as$key){$a=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$p->{$key.'_account_id'})->lockForUpdate()->first();
        $bank=str_ends_with($key,'bank');abort_unless($a&&$a->posting&&$a->type===($bank?'asset':'income')&&$a->normal_balance===($bank?'debit':'credit')&&$a->control_ledger===($approved&&$key==='foreign_bank'?'fx':null),422,'Review distinct foreign bank, EGP bank and named net realized/unrealized FX accounts.');$ids[]=$a->id;
    }abort_unless(count(array_unique($ids))===4,422,'Treasury mappings must be distinct.');
 }
 public function prepareProfile(int $entity,array $input,object $actor):int{
    $v=$this->validate($input,['command_key'=>'required|uuid','currency'=>'required|in:USD,EUR,GBP,AED,SAR','starts_on'=>'required|date_format:Y-m-d','exhibition_id'=>'nullable|integer|exists:exhibitions,id',
        'foreign_bank_account_id'=>'required|integer','base_bank_account_id'=>'required|integer','realized_account_id'=>'required|integer','unrealized_account_id'=>'required|integer','reason'=>'required|string|min:12|max:2000']);
    return DB::transaction(function()use($entity,$v,$actor){$e=$this->lock($entity,$actor,'configure');app(AccountingLedger::class)->exhibition($v['exhibition_id']??null,$actor);
        $hash=$this->hash(['actor'=>$actor->id,'request'=>$v]);$old=DB::table('accounting_fx_profiles')->where('entity_id',$entity)->where('command_key',$v['command_key'])->lockForUpdate()->first();if($old){abort_unless(hash_equals($old->request_sha256,$hash),409);return $old->id;}
        // Preparation may precede the first opening; this does not authorize monetary posting.
        $preparing=config('accounting.historical_opening_enabled')&&!$e->cutover_date&&!$e->cutover_approved_at&&!DB::table('accounting_journals')->where('entity_id',$entity)->where('status','posted')->exists();
        abort_unless($preparing||($e->cutover_date&&$e->cutover_approved_at&&$v['starts_on']>=$e->cutover_date),503,'An approved entity cutover or isolated first-opening preparation is required.');$this->mappings($entity,(object)$v);
        return DB::table('accounting_fx_profiles')->insertGetId(['entity_id'=>$entity,...$v,'policy_basis'=>'weighted_average_net_pnl','request_sha256'=>$hash,'created_by'=>$actor->id,'created_at'=>now()]);
    });
 }
 public function approveProfile(int $entity,int $id,object $actor):void{
    DB::transaction(function()use($entity,$id,$actor){$e=$this->lock($entity,$actor,'policy_approve');$p=$this->profile($entity,$id,$actor);
        abort_unless((int)$e->finance_owner_id===(int)$actor->id&&(int)$p->created_by!==(int)$actor->id,403,'Independent designated finance owner approval is required.');if($p->status==='approved')return;
        $this->mappings($entity,$p);abort_if(DB::table('accounting_journal_lines')->where('account_id',$p->foreign_bank_account_id)->lockForUpdate()->first(),422,'An already used bank requires a separately reconciled historical opening, never automatic adoption.');
        abort_if(DB::table('accounting_fx_profiles')->where('foreign_bank_account_id',$p->foreign_bank_account_id)->where('status','approved')->lockForUpdate()->first(),409);
        DB::table('accounting_accounts')->where('id',$p->foreign_bank_account_id)->update(['control_ledger'=>'fx']);DB::table('accounting_fx_profiles')->where('id',$id)->update(['status'=>'approved','approved_by'=>$actor->id,'approved_at'=>now()]);
    });
 }
 public function state(int $profile):array{
    $rows=DB::table('accounting_fx_entries')->where('profile_id',$profile)->when(DB::transactionLevel()>0,fn($q)=>$q->lockForUpdate())->get();
    return ['foreign_minor'=>(int)$rows->sum('foreign_delta'),'cost_minor'=>(int)$rows->sum('cost_delta'),'carrying_minor'=>(int)$rows->sum('carrying_delta'),'last_date'=>$rows->max('accounting_date')];
 }
 public static function convert(int $foreign,string $rate):int{
    abort_unless(preg_match('/^\d{1,12}(\.\d{1,8})?$/D',$rate)&&BigDecimal::of($rate)->isGreaterThan(0),422,'Use a positive evidenced EGP-per-unit rate with at most eight decimals.');
    $amount=BigDecimal::of($foreign)->multipliedBy($rate)->toScale(0,RoundingMode::HALF_UP);abort_unless($amount->isLessThanOrEqualTo('999999999999999'),422,'Converted amount exceeds the supported range.');return $amount->toInt();
 }
 private function dates(int $entity,object $p,object $d):void{
    abort_unless($d->document_date>= $p->starts_on && $d->document_date<=now('Africa/Cairo')->toDateString() && $d->accounting_date>=$d->document_date && $d->accounting_date<=now('Africa/Cairo')->toDateString() && $d->rate_date<=$d->document_date,422,'Use actual nonfuture dates and an evidenced rate available on the transaction date.');
    if($d->kind==='revaluation')abort_unless($d->rate_date===$d->accounting_date&&$d->document_date===$d->accounting_date,422,'Revaluation uses the evidenced rate at the valuation date.');
    $period=DB::table('accounting_periods')->where('entity_id',$entity)->where('id',$d->period_id)->lockForUpdate()->first();$policy=app(AccountingGovernance::class)->effective('policy',$entity,$d->accounting_date);
    abort_unless($period&&$period->status==='open'&&$d->accounting_date>=$period->starts_on&&$d->accounting_date<=$period->ends_on&&$policy&&(int)$policy->id===(int)$d->policy_id,422,'Use an open period and the effective approved policy.');
    abort_unless((json_decode($policy->rules,true)['fx_treasury']??null)===$p->policy_basis,422,'The approved policy must explicitly authorize weighted-average treasury and named net FX presentation.');
 }
 private function calculation(object $p,string $kind,int $units,string $rate,array $state):array{
    $lines=[];$add=function(int $account,int $signed)use(&$lines){if($signed)$lines[]=['account_id'=>$account,'debit'=>CommissionMath::money(max(0,$signed)),'credit'=>CommissionMath::money(max(0,-$signed))];};
    abort_unless($units>0,422,'Choose positive foreign units.');$egp=self::convert($units,$rate);abort_unless($egp>0,422,'Converted transaction must be at least one EGP minor unit.');
    if($kind==='purchase'){abort_unless($state['foreign_minor']+$units<=999999999999999 && $state['cost_minor']+$egp<=999999999999999 && $state['carrying_minor']+$egp<=999999999999999,422,'FX position exceeds the supported exact range.');$delta=['foreign_delta'=>$units,'cost_delta'=>$egp,'carrying_delta'=>$egp];$add($p->foreign_bank_account_id,$egp);$add($p->base_bank_account_id,-$egp);}
    elseif($kind==='revaluation'){
        abort_unless($units===$state['foreign_minor']&&$units>0,422,'Revalue the entire current foreign-bank balance.');$change=$egp-$state['carrying_minor'];abort_unless($change!==0,422,'The evidenced rate produces no accounting difference.');
        $delta=['foreign_delta'=>0,'cost_delta'=>0,'carrying_delta'=>$change];$add($p->foreign_bank_account_id,$change);$add($p->unrealized_account_id,-$change);
    }else{
        abort_unless($units<=$state['foreign_minor'],422,'Settlement exceeds available foreign units.');$cost=CommissionMath::proportion($state['cost_minor'],$units,$state['foreign_minor']);$carry=CommissionMath::proportion($state['carrying_minor'],$units,$state['foreign_minor']);
        $delta=['foreign_delta'=>-$units,'cost_delta'=>-$cost,'carrying_delta'=>-$carry];$add($p->base_bank_account_id,$egp);$add($p->foreign_bank_account_id,-$carry);$add($p->unrealized_account_id,$carry-$cost);$add($p->realized_account_id,-($egp-$cost));
    }return ['deltas'=>$delta,'lines'=>$lines];
 }
 private function noPending(int $profile):void{
    foreach(DB::table('accounting_fx_documents')->where('profile_id',$profile)->where('status','approved')->lockForUpdate()->get()as$d){abort_unless($d->journal_id&&DB::table('accounting_outbox')->where('journal_id',$d->journal_id)->lockForUpdate()->first(),409,'Post or independently void the prior approved FX document first.');}
 }
 public function prepare(int $entity,array $input,object $actor):int{
    $v=$this->validate($input,['command_key'=>'required|uuid','profile_id'=>'required|integer','kind'=>'required|in:purchase,settlement,revaluation','foreign_amount'=>'nullable|string','rate'=>'required|string','rate_date'=>'required|date_format:Y-m-d','document_date'=>'required|date_format:Y-m-d','accounting_date'=>'required|date_format:Y-m-d','period_id'=>'required|integer','policy_id'=>'required|integer','statement_reference'=>'required|string|min:8|max:191','evidence_reference'=>'required|string|min:12|max:4000','reason'=>'required|string|min:12|max:2000','supersedes_document_id'=>'nullable|integer']);
    return DB::transaction(function()use($entity,$v,$actor){$this->lock($entity,$actor,'prepare');$p=$this->profile($entity,$v['profile_id'],$actor);abort_unless($p->status==='approved',422);$hash=$this->hash(['actor'=>$actor->id,'request'=>$v]);$old=DB::table('accounting_fx_documents')->where('entity_id',$entity)->where('command_key',$v['command_key'])->lockForUpdate()->first();if($old){abort_unless(hash_equals($old->request_sha256,$hash),409);return $old->id;}
        $this->dates($entity,$p,(object)$v);$this->noPending($p->id);$state=$this->state($p->id);abort_if($state['last_date']&&$v['accounting_date']<$state['last_date'],422,'A later posted FX position cannot be restated by backdating.');
        if($v['kind']==='revaluation'){abort_if(isset($v['foreign_amount']),422,'Revaluation always uses the whole balance.');$units=$state['foreign_minor'];}else{abort_unless(isset($v['foreign_amount']),422);$units=AccountingLedger::minor($v['foreign_amount']);}
        if(isset($v['supersedes_document_id'])){abort_unless(DB::table('accounting_fx_documents')->where('entity_id',$entity)->where('profile_id',$p->id)->where('id',$v['supersedes_document_id'])->where('status','voided')->lockForUpdate()->first(),422,'A linked replacement requires a voided original in this profile.');}
        $calc=$this->calculation($p,$v['kind'],$units,$v['rate'],$state);$data=$v;unset($data['foreign_amount']);$id=DB::table('accounting_fx_documents')->insertGetId(['entity_id'=>$entity,...$data,'foreign_minor'=>$units,'before_state'=>json_encode($state),'deltas'=>json_encode($calc['deltas']),'request_sha256'=>$hash,'created_by'=>$actor->id,'created_at'=>now()]);
        $payload=$this->payload(DB::table('accounting_fx_documents')->find($id),$p,$calc['lines']);DB::table('accounting_fx_documents')->where('id',$id)->update(['journal_payload'=>json_encode($payload),'payload_sha256'=>$this->hash($payload)]);return $id;
    });
 }
 private function payload(object $d,object $p,array $lines):array{return ['command_key'=>$d->command_key,'period_id'=>(int)$d->period_id,'policy_id'=>(int)$d->policy_id,'document_date'=>$d->document_date,'accounting_date'=>$d->accounting_date,'exhibition_id'=>$p->exhibition_id===null?null:(int)$p->exhibition_id,'source_reference'=>'Treasury FX '.$d->kind.' #'.$d->id,'description'=>'Evidenced '.$p->currency.' treasury '.$d->kind.': '.$d->reason,'lines'=>$lines];}
 private function document(int $entity,int $id,object $actor):array{$d=$this->scope(DB::table('accounting_fx_documents')->where('entity_id',$entity),$actor)->where('id',$id)->lockForUpdate()->first();abort_unless($d,404);return [$d,$this->profile($entity,$d->profile_id,$actor)];}
 public function approve(int $entity,int $id,object $actor):int{
    return DB::transaction(function()use($entity,$id,$actor){$this->lock($entity,$actor,'approve');[$d,$p]=$this->document($entity,$id,$actor);abort_if((int)$d->created_by===(int)$actor->id,422,'Independent FX evidence review is required.');if($d->status==='approved')return $d->journal_id;
        abort_unless($d->status==='draft',409);$this->dates($entity,$p,$d);$this->noPending($p->id);$state=$this->state($p->id);abort_unless($this->hash($state)===$this->hash(json_decode($d->before_state,true)),409,'FX position changed; prepare a new valued snapshot.');
        $calc=$this->calculation($p,$d->kind,$d->foreign_minor,$d->rate,$state);$payload=$this->payload($d,$p,$calc['lines']);abort_unless(hash_equals($d->payload_sha256,$this->hash($payload))&&$this->hash($calc['deltas'])===$this->hash(json_decode($d->deltas,true)),409);
        DB::table('accounting_fx_documents')->where('id',$id)->update(['status'=>'approved','approved_by'=>$actor->id,'approved_at'=>now()]);
        $journal=app(AccountingLedger::class)->draft($entity,$payload,User::findOrFail($d->created_by),null,$id);DB::table('accounting_fx_documents')->where('id',$id)->update(['journal_id'=>$journal]);return $journal;
    });
 }
 public function beforePost(object $journal,object $actor):void{
    abort_unless($this->enabled(),503);$d=DB::table('accounting_fx_documents')->where('entity_id',$journal->entity_id)->where('journal_id',$journal->id)->lockForUpdate()->first();abort_unless($d,422);
    [$d,$p]=$this->document($journal->entity_id,$d->id,$actor);abort_unless($d->status==='approved'&&$p->status==='approved',422);$this->mappings($journal->entity_id,$p,true);$this->dates($journal->entity_id,$p,$d);
    $state=$this->state($p->id);abort_unless($this->hash($state)===$this->hash(json_decode($d->before_state,true)),409,'The reviewed FX opening position changed.');$calc=$this->calculation($p,$d->kind,$d->foreign_minor,$d->rate,$state);$payload=$this->payload($d,$p,$calc['lines']);abort_unless(hash_equals($d->payload_sha256,$this->hash($payload)),409);
    foreach(['period_id','policy_id','document_date','accounting_date','exhibition_id','source_reference','description']as$key)abort_unless((string)$journal->$key===(string)$payload[$key],409,'FX journal header differs from the immutable evidence.');
    $lines=DB::table('accounting_journal_lines')->where('journal_id',$journal->id)->orderBy('line_number')->lockForUpdate()->get();abort_unless(count($lines)===count($calc['lines']),409);
    foreach($lines as$i=>$line){$expected=$calc['lines'][$i];abort_unless((int)$line->account_id===$expected['account_id']&&(int)$line->debit_minor===AccountingLedger::minor($expected['debit'])&&(int)$line->credit_minor===AccountingLedger::minor($expected['credit']),409);if((int)$line->account_id===(int)$p->foreign_bank_account_id)DB::table('accounting_fx_control_entries')->insert(['entity_id'=>$journal->entity_id,'journal_id'=>$journal->id,'document_id'=>$d->id,'journal_line_id'=>$line->id,'account_id'=>$line->account_id,'debit_minor'=>$line->debit_minor,'credit_minor'=>$line->credit_minor,'created_at'=>now()]);}
    DB::table('accounting_fx_entries')->insert(['entity_id'=>$journal->entity_id,'profile_id'=>$p->id,'document_id'=>$d->id,'journal_id'=>$journal->id,...$calc['deltas'],'accounting_date'=>$d->accounting_date,'created_at'=>now()]);
 }
 public function openingPlan(int $entity,array $line,string $date,object $actor):array{
    app(AccountingLedger::class)->entity($entity,$actor);
    app(PermissionPolicy::class)->authorize('accounting.fx_view',$actor);app(PermissionPolicy::class)->authorize('financial.fields.view',$actor);
    $p=$this->profile($entity,(int)($line['fx_profile_id']??0),$actor);abort_unless($p->status==='approved'&&(int)$p->foreign_bank_account_id===(int)$line['account_id']&&$p->starts_on<=$date,422,'Opening must match an approved in-scope FX bank profile and start date.');
    $this->mappings($entity,$p,true);app(AccountingLedger::class)->exhibition($p->exhibition_id,$actor);
    abort_if(DB::table('accounting_fx_documents')->where('profile_id',$p->id)->where('status','<>','voided')->lockForUpdate()->first()||DB::table('accounting_fx_entries')->where('profile_id',$p->id)->lockForUpdate()->first(),409,'The FX profile already has source history; never replay its opening.');
    $units=AccountingLedger::minor((string)($line['foreign_amount']??''));$cost=AccountingLedger::minor((string)($line['historical_cost']??''));$carry=AccountingLedger::minor($line['debit']);
    abort_unless($units>0&&$cost>0&&$carry>0&&AccountingLedger::minor($line['credit'])===0&&self::convert($units,(string)($line['carrying_rate']??''))===$carry,422,'Opening units, historical EGP cost and evidenced carrying rate must reconcile exactly to the bank debit.');
    abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/D',(string)($line['rate_date']??''))&&$line['rate_date']===$date,422,'Use the evidenced rate at the opening boundary.');
    return ['profile'=>(array)$p,'foreign_delta'=>$units,'cost_delta'=>$cost,'carrying_delta'=>$carry,'rate'=>$line['carrying_rate'],'rate_date'=>$line['rate_date']];
 }
 public function recordOpening(object $journal,array $plan,int $lineId,int $creator,int $reviewer):void{
    abort_unless(DB::transactionLevel()>0&&$journal->source_type==='historical_opening',422);$p=(object)$plan['profile'];$payload=['opening_journal'=>$journal->id,'profile'=>$p->id,'plan'=>$plan];
    $d=DB::table('accounting_fx_documents')->insertGetId(['entity_id'=>$journal->entity_id,'profile_id'=>$p->id,'kind'=>'opening','foreign_minor'=>$plan['foreign_delta'],'rate'=>$plan['rate'],'rate_date'=>$plan['rate_date'],'document_date'=>$journal->document_date,'accounting_date'=>$journal->accounting_date,'period_id'=>$journal->period_id,'policy_id'=>$journal->policy_id,'statement_reference'=>'OPENING-'.$journal->id.'-FX-'.$p->id,'evidence_reference'=>$journal->source_reference,'journal_id'=>$journal->id,'before_state'=>json_encode(['foreign_minor'=>0,'cost_minor'=>0,'carrying_minor'=>0,'last_date'=>null]),'deltas'=>json_encode(array_intersect_key($plan,array_flip(['foreign_delta','cost_delta','carrying_delta']))),'journal_payload'=>json_encode($payload),'payload_sha256'=>$this->hash($payload),'command_key'=>(string)\Illuminate\Support\Str::uuid(),'request_sha256'=>$this->hash($payload),'status'=>'approved','reason'=>'Historical opening; not a replayed purchase','created_by'=>$creator,'approved_by'=>$reviewer,'created_at'=>now(),'approved_at'=>now()]);
    DB::table('accounting_fx_entries')->insert(['entity_id'=>$journal->entity_id,'profile_id'=>$p->id,'document_id'=>$d,'journal_id'=>$journal->id,...array_intersect_key($plan,array_flip(['foreign_delta','cost_delta','carrying_delta'])),'accounting_date'=>$journal->accounting_date,'created_at'=>now()]);
    DB::table('accounting_fx_control_entries')->insert(['entity_id'=>$journal->entity_id,'journal_id'=>$journal->id,'document_id'=>$d,'journal_line_id'=>$lineId,'account_id'=>$p->foreign_bank_account_id,'debit_minor'=>$plan['carrying_delta'],'credit_minor'=>0,'created_at'=>now()]);
 }
 public function requestVoid(int $entity,int $id,array $input,object $actor):int{
    $v=$this->validate($input,['command_key'=>'required|uuid','reason'=>'required|string|min:12|max:2000']);return DB::transaction(function()use($entity,$id,$v,$actor){$this->lock($entity,$actor,'prepare');[$d]=$this->document($entity,$id,$actor);$j=$d->journal_id?DB::table('accounting_journals')->where('id',$d->journal_id)->lockForUpdate()->first():null;$hash=$this->hash(['actor'=>$actor->id,'document'=>$id,'request'=>$v]);$old=DB::table('accounting_fx_voids')->where('entity_id',$entity)->where('command_key',$v['command_key'])->lockForUpdate()->first();if($old){abort_unless(hash_equals($old->request_sha256,$hash),409);return $old->id;}abort_unless($j&&in_array($j->status,['draft','submitted','approved'],true),422,'Only approved unposted FX sources require this void review.');
    return DB::table('accounting_fx_voids')->insertGetId(['entity_id'=>$entity,'document_id'=>$id,...$v,'request_sha256'=>$hash,'document_sha256'=>$this->hash((array)$d),'journal_sha256'=>$this->hash($this->journalSnapshot($j)),'created_by'=>$actor->id,'created_at'=>now()]);});
 }
 public function approveVoid(int $entity,int $id,object $actor):void{
    DB::transaction(function()use($entity,$id,$actor){$this->lock($entity,$actor,'approve');$v=$this->scope(DB::table('accounting_fx_voids')->where('entity_id',$entity),$actor)->where('id',$id)->lockForUpdate()->first();abort_unless($v,404);abort_if((int)$v->created_by===(int)$actor->id,422);[$d]=$this->document($entity,$v->document_id,$actor);if($v->status==='approved')return;abort_if((int)$d->created_by===(int)$actor->id,422);$j=DB::table('accounting_journals')->where('id',$d->journal_id)->lockForUpdate()->first();abort_unless($j&&in_array($j->status,['draft','submitted','approved'],true)&&hash_equals($v->document_sha256,$this->hash((array)$d))&&hash_equals($v->journal_sha256,$this->hash($this->journalSnapshot($j))),409,'FX source/review changed; request a new void.');DB::table('accounting_fx_voids')->where('id',$id)->update(['status'=>'processing','approved_by'=>$actor->id]);DB::table('accounting_journals')->where('id',$j->id)->update(['status'=>'voided','updated_at'=>now()]);DB::table('accounting_fx_documents')->where('id',$d->id)->update(['status'=>'voided']);DB::table('accounting_fx_voids')->where('id',$id)->update(['status'=>'approved','approved_at'=>now()]);});
 }
 public function overview(int $entity,object $actor):array{
    app(AccountingLedger::class)->entity($entity,$actor);app(PermissionPolicy::class)->authorize('accounting.fx_view',$actor);app(PermissionPolicy::class)->authorize('financial.fields.view',$actor);if(!Schema::hasTable('accounting_fx_profiles'))return ['enabled'=>false];$profiles=$this->profiles($entity,$actor)->orderByDesc('id')->get();foreach($profiles as$p)$p->position=$this->state($p->id);
    $docs=$this->scope(DB::table('accounting_fx_documents')->where('entity_id',$entity)->whereIn('profile_id',$profiles->pluck('id')),$actor)->orderByDesc('id')->get();foreach($docs as$d)$d->journal_status=$d->journal_id?DB::table('accounting_journals')->where('id',$d->journal_id)->value('status'):null;
    return ['enabled'=>$this->enabled(),'profiles'=>$profiles,'documents'=>$docs,'voids'=>$this->scope(DB::table('accounting_fx_voids')->where('entity_id',$entity)->whereIn('document_id',$docs->pluck('id')),$actor)->orderByDesc('id')->get()];
 }
}
