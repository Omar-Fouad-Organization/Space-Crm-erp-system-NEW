<?php
namespace App\Services;

use Illuminate\Support\Facades\{DB,Schema};

/** One reviewed opening owns original customer sources and their existing employee receipt lots. */
class AccountingJointOpening
{
    public const BASIS='unperformed_unremitted_vat_reconciled_commission';
    public function basis(string $basis):bool{return in_array($basis,[self::BASIS,AccountingHistoricalPerformance::JOINT],true);}
    public function enabled():bool
    {
        return (bool)config('accounting.joint_opening_enabled')&&Schema::hasTable('accounting_joint_opening_links')
            &&app(AccountingCustomerOpening::class)->available()&&app(AccountingHistoricalCommissions::class)->enabled()
            &&app(AccountingSalesAdjustments::class)->adjustmentsEnabled();
    }
    public function link(int $account):?object
    {
        if(!Schema::hasTable('accounting_joint_opening_links'))return null;
        return DB::table('accounting_joint_opening_links as l')->join('accounting_opening_postings as o','o.id','=','l.opening_id')
            ->where('l.commission_account_id',$account)->where('o.status','posted')->when(DB::transactionLevel()>0,fn($q)=>$q->sharedLock())->select('l.*')->first();
    }
    public function enrollment(int $enrollment):?object
    {
        if(!Schema::hasTable('accounting_joint_opening_links'))return null;
        return DB::table('accounting_joint_opening_links')->where('enrollment_id',$enrollment)->when(DB::transactionLevel()>0,fn($q)=>$q->sharedLock())->first();
    }
    public function writable(int $account):bool { $link=$this->link($account);return !$link||($this->enabled()&&app(AccountingOpeningAdjustments::class)->writable($link->enrollment_id)); }
    public function guard(?int $enrollment=null):void { abort_unless($this->enabled(),503,'Joint customer/commission continuity dependencies are disabled.');if($enrollment)app(AccountingOpeningAdjustments::class)->guard($enrollment); }
    public function validatePlans(int $entity,array $customers,array $lines,string $boundary,object $actor):void
    {
        $joint=array_filter($customers,fn($c)=>$this->basis($c['evidence']['basis']));if(!$joint)return;$this->guard();
        app(AccountingHistoricalCommissions::class)->permission($actor,'view');
        $plans=app(AccountingHistoricalCommissions::class)->plans($entity,$lines,$boundary,$actor);
        foreach($joint as$c){$p=collect($plans)->first(fn($p)=>(int)$p['account']['id']===(int)$c['evidence']['commission_account_id']);
            abort_unless($p&&(int)$p['deal']['id']===(int)$c['deal']['id']&&(int)$p['deal']['client_id']===(int)$c['client']['id']&&(int)$p['deal']['exhibition_id']===(int)$c['deal']['exhibition_id'],422,'The same closing package must reconcile the original commission account for this exact customer/deal/event.');
            $expected=array_map(fn($r)=>(int)$r['receipt']['id'],$c['receipts']);$actual=[];
            $baseline=collect($p['actions'])->first(fn($a)=>$a['kind']==='historical_baseline'&&$a['status']==='approved');$payload=$baseline?json_decode($baseline['payload'],true):[];$baselineIds=array_map('intval',$payload['opening_adjustment_ids']??[]);
            foreach($c['adjustments']['history']??[]as$h){$w=$h['workflow'];if($h['kind']==='terms'||in_array((int)$w['id'],$baselineIds,true))continue;$proof=collect($p['entries'])->first(fn($e)=>(int)($e['workflow_request_id']??0)===(int)$w['id']&&($h['kind']==='credit_note'?$e['kind']==='credit_ceiling':$e['kind']==='reversal'&&(int)$e['payment_id']===(int)$w['payment_id']));abort_unless($proof,422,'Every prior correction must retain its original baseline membership or native commission effect.');}
            foreach($p['entries']as$entry)abort_unless(CommissionMath::cents($entry['sales_cash_delta'])===0&&CommissionMath::cents($entry['sales_credit_delta'])===0,422,'Existing source-recognized history needs a different reviewed opening basis.');
            foreach($p['lots']as$lot){$entry=collect($p['entries'])->firstWhere('id',$lot['lot_id']);$id=(int)$lot['payment']['id'];$actual[]=$id;
                $returned=(int)($c['adjustments']['receipt_states'][$id]['returned']??0);$pre=$entry?CommissionMath::cents($entry['precutover_refunds']):0;$basis=$entry?CommissionMath::cents($entry['receipt_cash_basis']):0;
                abort_unless($entry&&$pre<=$returned&&$basis===CommissionMath::cents($lot['payment']['amount'])-$pre&&($basis>0||$lot['state']['earned_delta']===0),422,'Original commission cash basis must reconcile exact receipt returns.');
                $rebased=0;foreach($c['adjustments']['history']??[]as$h)if($h['kind']==='chargeback'&&(int)$h['payment_id']===$id&&in_array((int)$h['workflow']['id'],$baselineIds,true))$rebased+=$h['gross_minor'];abort_unless($rebased===$pre,422,'Original rebased receipt returns must match explicit baseline approval membership.');
                $reversed=$basis?CommissionMath::proportion(CommissionMath::cents($entry['earned_delta']),$returned-$pre,$basis):0;abort_unless($lot['state']['earned_delta']===CommissionMath::cents($entry['earned_delta'])-$reversed,422,'Original commission reversals must reconcile their reviewed receipt lot.');
            }sort($expected);sort($actual);abort_unless($expected===$actual&&count(array_unique($actual))===count($actual),422,'Reconcile every original cleared receipt and its original commission lot exactly once.');
        }
    }
    public function record(object $j,object $root,array $customers):void
    {
        foreach($customers as$c)if($this->basis($c['evidence']['basis'])){$this->guard();
            $customer=DB::table('accounting_customer_opening_adoptions')->where('opening_id',$root->id)->where('deal_id',$c['deal']['id'])->firstOrFail();
            $commission=DB::table('accounting_historical_commission_profiles')->where('opening_id',$root->id)->where('commission_account_id',$c['evidence']['commission_account_id'])->firstOrFail();
            DB::table('accounting_joint_opening_links')->insert(['entity_id'=>$j->entity_id,'opening_id'=>$root->id,'enrollment_id'=>$customer->enrollment_id,'commission_profile_id'=>$commission->id,'commission_account_id'=>$commission->commission_account_id,'deal_id'=>$c['deal']['id'],'opening_cash_minor'=>$c['cash_minor'],...(isset($c['adjustments'])?['opening_refunds_minor'=>$c['adjustments']['returned_minor'],'opening_credits_minor'=>$c['adjustments']['credit_minor']]:[]),'customer_snapshot_sha256'=>$customer->snapshot_sha256,'commission_snapshot_sha256'=>$commission->snapshot_sha256,'created_at'=>now()]);
        }
    }
    public function cash(object $link):array
    {
        $rows=DB::table('commission_ledger_entries')->where('account_id',$link->commission_account_id)->when(DB::transactionLevel()>0,fn($q)=>$q->lockForUpdate())->get();
        $gross=(int)$link->opening_cash_minor;$refunds=(int)($link->opening_refunds_minor??0);$credits=(int)($link->opening_credits_minor??0);
        foreach($rows as$r){$cash=CommissionMath::cents($r->sales_cash_delta);$gross+=max(0,$cash);$refunds+=max(0,-$cash);$credits+=CommissionMath::cents($r->sales_credit_delta);}
        return ['gross'=>$gross,'refunds'=>$refunds,'credits'=>$credits,'net'=>$gross-$refunds];
    }
    public function sourcePosted(object $event,object $actor):void
    {
        $link=$this->enrollment($event->enrollment_id);if(!$link)return;$this->guard($event->enrollment_id);
        $a=DB::table('commission_accounts')->where('id',$link->commission_account_id)->lockForUpdate()->firstOrFail();app(AccountingHistoricalCommissions::class)->guard($a);
        $ledger=app(CommissionLedger::class);$v=$ledger->version($a);$p=app(AccountingHistoricalCommissions::class)->profile($a->id);abort_unless($p&&(int)$p->id===(int)$link->commission_profile_id&&app(AccountingProspectivePolicies::class)->authority($a,(int)$p->commission_version_id)===(int)$v->id,409,'Original joint commission authority changed.');
        if(app(AccountingProspectivePolicies::class)->sourcePosted($a,$event,$actor,'joint'))return;
        $key='joint:'.$event->kind.':'.$event->source_id;if(DB::table('commission_ledger_entries')->where('event_key',$key)->lockForUpdate()->first())return;
        $b=$ledger->balances($a->id);$cash=$this->cash($link);
        // Preserve the historical opening ceiling AND the approved prospective
        // remainder pool/basis. A current whole-contract rate must not reprice
        // grandfathered original entitlements when a later credit is issued.
        $opening=json_decode($p->snapshot,true);$originalPotential=array_sum(array_map(fn($e)=>CommissionMath::cents($e['potential_delta']),$opening['entries']));
        $creditCap=fn(int $credits)=>max(0,$originalPotential-CommissionMath::proportion(CommissionMath::cents($v->allocation_pool),max(0,$credits-(int)($link->opening_credits_minor??0)),max(1,CommissionMath::cents($v->allocation_cash_basis))));
        if($event->kind==='clearing'){
            $r=DB::table('accounting_sales_clearings')->find($event->source_id);$left=max(0,$b['potential_delta']-$b['earned_delta']);
            $earned=$cash['net']+$r->gross_minor===CommissionMath::cents($v->gross_contract)-$cash['credits']?$left:min($left,CommissionMath::proportion(CommissionMath::cents($v->allocation_pool),(int)$r->gross_minor,max(1,CommissionMath::cents($v->allocation_cash_basis))));
            $ledger->append($a,$v,'accrual',$key,$actor->id,'Joint opening: new commission earned only on posted actual clearing, original policy retained.',['payment_id'=>$r->payment_id,'earned_delta'=>$earned,'receipt_cash_basis'=>(int)$r->gross_minor,'sales_cash_delta'=>(int)$r->gross_minor,'effective_date'=>$r->cleared_on]);
        }elseif($event->kind==='credit_note'){
            $r=DB::table('accounting_sales_credit_notes')->find($event->source_id);$ceiling=$creditCap($cash['credits']+(int)$r->gross_minor);
            $ledger->append($a,$v,'credit_ceiling',$key,$actor->id,'Joint opening: issued credit adjusts potential, not original paid cash.',['potential_delta'=>min(0,max($ceiling,$b['earned_delta'])-$b['potential_delta']),'sales_credit_delta'=>(int)$r->gross_minor,'effective_date'=>$r->document_date]);
        }elseif(in_array($event->kind,['refund','chargeback'],true)){
            $r=DB::table($event->kind==='refund'?'accounting_sales_refunds':'accounting_sales_chargebacks')->find($event->source_id);
            $clearingId=$event->kind==='refund'?DB::table('accounting_refund_authorizations')->where('id',$r->authorization_id)->value('clearing_id'):$r->clearing_id;$clearing=DB::table('accounting_sales_clearings')->where('id',$clearingId)->firstOrFail();
            $lot=DB::table('commission_ledger_entries')->where('account_id',$a->id)->where('payment_id',$clearing->payment_id)->whereIn('kind',['opening','accrual'])->lockForUpdate()->firstOrFail();$state=$ledger->lots($a->id)[$lot->id];
            $original=json_decode(DB::table('accounting_customer_opening_adoptions')->where('enrollment_id',$link->enrollment_id)->value('snapshot'),true);$oldReturned=(int)($original['adjustments']['receipt_states'][$lot->payment_id]['returned']??0);
            $prior=$oldReturned-CommissionMath::cents($lot->precutover_refunds)+DB::table('commission_ledger_entries')->where('account_id',$a->id)->where('source_entry_id',$lot->id)->lockForUpdate()->get()->sum(fn($e)=>-CommissionMath::cents($e->sales_cash_delta));
            $basis=CommissionMath::cents($lot->receipt_cash_basis);abort_unless($basis>0&&$prior+$r->gross_minor<=$basis,409,'Cash return exceeds the original receipt commission basis.');
            $target=CommissionMath::proportion(CommissionMath::cents($lot->earned_delta),$prior+$r->gross_minor,$basis);$reversal=$target-(CommissionMath::cents($lot->earned_delta)-$state['earned_delta']);abort_unless($reversal>=0&&$reversal<=$state['earned_delta'],409);
            $ceiling=$creditCap($cash['credits']);
            $ledger->append($a,DB::table('commission_policy_versions')->where('id',$lot->version_id)->firstOrFail(),'reversal',$key,$actor->id,'Joint opening: posted return reverses the exact original employee/receipt lot once.',['source_entry_id'=>$lot->id,'payment_id'=>$lot->payment_id,'earned_delta'=>-$reversal,'potential_delta'=>min(0,max($ceiling,$b['earned_delta']-$reversal)-$b['potential_delta']),'approved_delta'=>-max(0,$state['approved_delta']-($state['earned_delta']-$reversal)),'sales_cash_delta'=>-(int)$r->gross_minor,'effective_date'=>$event->kind==='refund'?$r->executed_on:$r->reversed_on]);
        }
    }
}
