<?php
namespace App\Services;

use Illuminate\Support\Facades\{DB,Schema,Validator};
use Illuminate\Support\Str;

/** Adopt evidenced original sources once; subsequent transactions use the existing EGP sales writer. */
class AccountingCustomerOpening extends AccountingSalesPosting
{
    public function available():bool
    {
        return (bool)config('accounting.customer_opening_enabled')&&$this->enabled()&&Schema::hasTable('accounting_customer_opening_adoptions');
    }
    public function permission(object $actor,string $action):void
    {
        app(PermissionPolicy::class)->authorize('financial.fields.view',$actor);
        app(PermissionPolicy::class)->authorize('accounting.customer_cutover_view',$actor);
        if($action!=='view')app(PermissionPolicy::class)->authorize('accounting.customer_cutover_'.$action,$actor);
        if($action!=='view')abort_unless($this->available(),503,'Historical customer opening writes are disabled.');
    }
    public function adoption(int $enrollment):?object
    {
        return Schema::hasTable('accounting_customer_opening_adoptions')?DB::table('accounting_customer_opening_adoptions')->where('enrollment_id',$enrollment)->when(DB::transactionLevel()>0,fn($q)=>$q->lockForUpdate())->first():null;
    }
    public function guard(object $en):void
    {
        abort_unless(app(AccountingDebitNotes::class)->writable($en->id)&&app(AccountingProspectivePolicies::class)->enrollmentWritable($en->id)&&app(AccountingPostInvoicePrices::class)->writable($en->id),503,'Financial amendment continuity is disabled.');app(AccountingHistoricalPerformance::class)->guard($en->id);app(AccountingOpeningAdjustments::class)->guard($en->id);if(app(AccountingJointOpening::class)->enrollment($en->id))app(AccountingJointOpening::class)->guard();if($this->adoption($en->id))abort_unless($this->available(),503,'Historical customer sources are frozen while their continuity dependency is disabled.');
    }
    public function journal(string $kind,int $source):?int
    {
        if(!Schema::hasTable('accounting_customer_opening_sources'))return null;
        return DB::table('accounting_customer_opening_sources as s')->join('accounting_opening_postings as o','o.id','=','s.opening_id')
            ->where('s.kind',$kind)->where('s.source_id',$source)->value('o.journal_id');
    }
    public function events(array $enrollments):array
    {
        if(!Schema::hasTable('accounting_customer_opening_sources'))return [];
        return DB::table('accounting_customer_opening_sources as s')->join('accounting_opening_postings as o','o.id','=','s.opening_id')->join('accounting_journals as j','j.id','=','o.journal_id')
            ->whereIn('s.enrollment_id',$enrollments)->get(['s.kind','s.source_id','s.enrollment_id','o.journal_id','j.status as journal_status',DB::raw('1 as historical_opening')])->all();
    }
    public function schedule(int $entity,array $line,string $boundary,object $actor):array
    {
        $this->permission($actor,'view');app(AccountingLedger::class)->entity($entity,$actor);
        abort_unless($this->available(),503,'Historical customer opening preparation is disabled.');
        $v=Validator::make($line['customer_opening']??[],[
            'basis'=>'required|in:unperformed_unremitted_vat_no_commission,unperformed_unremitted_vat_reconciled_commission,reviewed_earned_remitted_no_commission,reviewed_earned_remitted_reconciled_commission','closing_performance'=>'sometimes|required|array','deal_id'=>'sometimes|required|integer','client_id'=>'sometimes|required|integer','receivable_account_id'=>'sometimes|required|integer','commission_account_id'=>'sometimes|required|integer','zero_commission_opening'=>'sometimes|required|array','prior_adjustments'=>'sometimes|required|array|min:1|max:100','crm_invoice_id'=>'required|integer','invoice_number'=>'required|string|min:3|max:100','invoice_date'=>'required|date_format:Y-m-d',
            'tax_version_id'=>'required|integer','liability_account_id'=>'required|integer','bank_account_id'=>'required|integer','tax_account_id'=>'required|integer',
            'receipts'=>'present|array|max:100','receipts.*'=>'array:payment_id,cleared_on,clearing_reference,evidence_reference,allocated_amount',
            'receipts.*.payment_id'=>'required|integer','receipts.*.cleared_on'=>'required|date_format:Y-m-d','receipts.*.clearing_reference'=>'required|string|min:8|max:191',
            'receipts.*.evidence_reference'=>'required|string|min:12|max:4000','receipts.*.allocated_amount'=>'required|string',
        ])->validate();
        abort_if(array_diff(array_keys($line['customer_opening']),array_keys($v)),422,'Unsupported historical schedule fields.');
        if(isset($v['deal_id'])||isset($v['client_id'])||isset($v['receivable_account_id']))abort_unless(app(AccountingHistoricalPerformance::class)->applies($v['basis']),422,'Nested closing identities require the explicit earned/remitted basis.');
        $d=$this->deal((int)($v['deal_id']??$line['deal_id']??0),$actor);app(PermissionPolicy::class)->authorize('clients.view',$actor);
        $client=app(RecordAccess::class)->query('clients',$actor)->where('id',$d->client_id)->lockForUpdate()->first();abort_unless($client,404);
        abort_unless((int)($v['client_id']??$line['client_id']??0)===(int)$d->client_id&&$d->status==='closed_won'&&$d->currency==='EGP',422,'Map an existing in-scope won EGP deal and its original client.');
        abort_unless($v['invoice_date']<$boundary,422,'The original invoice must precede the cutover.');
        // A nonzero history needs its explicit original account in the SAME reviewed opening.
        if(app(AccountingJointOpening::class)->basis($v['basis'])){app(AccountingJointOpening::class)->guard();app(AccountingHistoricalCommissions::class)->permission($actor,'view');
            abort_unless(isset($v['commission_account_id'])&&DB::table('commission_accounts')->where('id',$v['commission_account_id'])->where('deal_id',$d->id)->lockForUpdate()->first(),422,'Map this contract’s original commission account and attach its complete employee schedule.');
        }else{abort_if(isset($v['commission_account_id'])||isset($v['zero_commission_opening']),422,'Commission linkage requires the explicit joint closing basis.');
            abort_unless(CommissionMath::cents((string)$d->commission_percentage)===0,422,'Nonzero commission contracts require separately reconciled historical commission lots before adoption.');
            abort_if(DB::table('commissions')->where('deal_id',$d->id)->lockForUpdate()->first()||DB::table('commission_accounts')->where('deal_id',$d->id)->lockForUpdate()->first(),422,'Existing commission history requires its own reviewed continuity path.');
        }
        abort_if(DB::table('accounting_sales_enrollments')->where('deal_id',$d->id)->lockForUpdate()->first(),409,'A source enrollment already exists; never import this contract again.');
        if(!isset($v['prior_adjustments']))abort_if(DB::table('workflow_requests')->where('deal_id',$d->id)->whereIn('status',['pending','approved'])->lockForUpdate()->first(),422,'Historical financial adjustments require a reconciled exception schedule.');
        $maps=['receivable_account_id'=>(int)($v['receivable_account_id']??$line['account_id']),...array_intersect_key($v,array_flip(['liability_account_id','bank_account_id','tax_account_id']))];
        foreach(['receivable'=>['asset','customer','debit'],'liability'=>['liability','customer','credit'],'bank'=>['asset',null,'debit'],'tax'=>['liability',null,'credit']]as$k=>[$type,$control,$normal]){
            $a=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$maps[$k.'_account_id'])->lockForUpdate()->first();abort_unless($a&&$a->posting&&$a->type===$type&&$a->control_ledger===$control&&$a->normal_balance===$normal,422,'Review the original customer control, EGP bank and tax mappings.');
        }
        abort_unless(count(array_unique($maps))===4,422);
        $invoice=app(RecordAccess::class)->query('invoices',$actor)->where('deal_id',$d->id)->where('id',$v['crm_invoice_id'])->lockForUpdate()->first();abort_unless($invoice,404);
        abort_if(DB::table('accounting_sales_invoices')->where('number',$v['invoice_number'])->orWhere(fn($q)=>$q->where('crm_invoice_id',$invoice->id)->where('status','issued'))->lockForUpdate()->first(),409,'The original invoice number or identity is already represented.');
        $tax=DB::table('accounting_tax_code_versions')->where('entity_id',$entity)->where('id',$v['tax_version_id'])->lockForUpdate()->first();
        abort_unless($tax&&(int)(app(AccountingGovernance::class)->effective('tax',$entity,$v['invoice_date'],$tax->code)?->id??0)===(int)$tax->id&&\Brick\Math\BigDecimal::of($tax->rate)->isEqualTo($d->tax_percentage),422,'Use the approved tax version at the original invoice date, matching the original contract.');
        $schedules=DB::table('payment_schedules')->where('deal_id',$d->id)->orderBy('id')->lockForUpdate()->get();$payments=DB::table('payments')->whereIn('payment_schedule_id',$schedules->pluck('id'))->orderBy('id')->lockForUpdate()->get();
        $ids=array_column($v['receipts'],'payment_id');$expected=$payments->pluck('id')->map(fn($id)=>(int)$id)->all();$actual=array_map('intval',$ids);sort($actual);sort($expected);
        abort_unless(count(array_unique($ids))===count($ids)&&$actual===$expected,422,'Every existing receipt must be explicitly reconciled once. Pending/omitted receipts cannot silently become cleared cash.');
        $cash=$allocated=0;$receipts=[];$refs=[];
        foreach($v['receipts']as$r){$p=app(RecordAccess::class)->query('payments',$actor)->where('id',$r['payment_id'])->lockForUpdate()->first();abort_unless($p,404);
            abort_unless($p->paid_date<$boundary&&$r['cleared_on']>=$p->paid_date&&$r['cleared_on']<$boundary&&$r['cleared_on']>=$v['invoice_date'],422,'Reconcile actual pre-cutover receipt and clearing dates after the original invoice.');
            abort_if(DB::table('accounting_sales_clearings')->where('payment_id',$p->id)->where('status','confirmed')->lockForUpdate()->first()||DB::table('accounting_sales_clearings')->where('entity_id',$entity)->where('clearing_reference',$r['clearing_reference'])->lockForUpdate()->first(),409,'Receipt or clearing reference is already represented.');
            abort_if(isset($refs[strtolower($r['clearing_reference'])]),422,'Duplicate historical clearing reference.');$refs[strtolower($r['clearing_reference'])]=true;
            $amount=AccountingLedger::minor((string)$p->amount);$a=AccountingLedger::minor($r['allocated_amount']);abort_unless($amount>0&&$a<=$amount,422,'Historical allocation cannot exceed its evidenced receipt.');$cash+=$amount;$allocated+=$a;$receipts[]=['receipt'=>(array)$p,'evidence'=>$r,'gross_minor'=>$amount,'allocated_minor'=>$a];
        }
        $terms=CommissionMath::terms($d);$adjustments=isset($v['prior_adjustments'])?app(AccountingOpeningAdjustments::class)->plan($v['prior_adjustments'],$d,$receipts,$terms,$boundary,$actor,$v['invoice_date']):null;$ar=$adjustments['ar_minor']??($terms['gross']-$allocated);$zero=$ar===0&&app(AccountingHistoricalPerformance::class)->applies($v['basis']);if($zero){$carrier=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$line['account_id'])->first();abort_unless($carrier&&$carrier->control_ledger===null&&in_array($carrier->type,['asset','equity'],true)&&isset($v['deal_id'],$v['client_id'],$v['receivable_account_id'])&&empty($line['client_id'])&&empty($line['deal_id']),422,'Attach a zero customer schedule to an actual noncontrol bank/equity closing row with explicit nested original identities.');}abort_unless((app(AccountingHistoricalPerformance::class)->applies($v['basis'])||$cash<=$terms['gross'])&&($zero||$ar>0&&(int)($line['deal_id']??0)===(int)$d->id&&(int)($line['client_id']??0)===(int)$d->client_id&&(int)$line['account_id']===$maps['receivable_account_id']&&AccountingLedger::minor($line['debit'])===$ar&&AccountingLedger::minor($line['credit'])===0),422,'Reconcile exact original AR, or use the explicit zero-customer schedule without a fabricated zero journal row.');
        $performance=app(AccountingHistoricalPerformance::class)->plan($entity,$v,$terms['net']-($adjustments['credit_net_minor']??0),$terms['vat']-($adjustments['credit_vat_minor']??0),$boundary);
        return [...($performance?['historical_performance'=>$performance,'tax_minor'=>$terms['vat']-($adjustments['credit_vat_minor']??0)-$performance['remitted_minor']]:[]),'deal'=>$this->contract($d),'client'=>array_intersect_key((array)$client,array_flip(['id','name','address'])),'invoice'=>(array)$invoice,'terms'=>$terms,'tax'=>(array)$tax,'maps'=>$maps,'evidence'=>$v,'receipts'=>$receipts,'cash_minor'=>$cash,'allocated_minor'=>$allocated,'ar_minor'=>$ar,'liability_minor'=>$terms['net']-($adjustments['credit_net_minor']??0)-($performance['recognized_minor']??0)+($adjustments['advance_minor']??($cash-$allocated)),...($adjustments?['adjustments'=>$adjustments,...(!$performance?['tax_minor'=>$terms['vat']-$adjustments['credit_vat_minor']]:[])]:[]),'boundary'=>$boundary];
    }
    public function plans(int $entity,array $lines,string $boundary,object $actor):array
    {
        $plans=[];$seen=[];$adjustmentRefs=[];$expectedTax=[];$customerRows=[];
        foreach($lines as$i=>$line)if(isset($line['customer_opening'])){
            $p=$this->schedule($entity,$line,$boundary,$actor);$deal=$p['deal']['id'];abort_if(isset($seen[$deal]),422,'One opening schedule per original deal.');$seen[$deal]=true;$p['ar_line']=$p['ar_minor']===0?null:$i+1;$plans[]=$p;$a=$p['maps']['tax_account_id'];$expectedTax[$a]=($expectedTax[$a]??0)+($p['tax_minor']??$p['terms']['vat']);
        }
        if(!$plans)return [];
        foreach($plans as&$p){$matches=[];foreach($lines as$i=>$line)if((int)($line['deal_id']??0)===(int)$p['deal']['id']&&(int)($line['client_id']??0)===(int)$p['client']['id']&&(int)$line['account_id']===(int)$p['maps']['liability_account_id']&&AccountingLedger::minor($line['debit'])===0&&AccountingLedger::minor($line['credit'])===$p['liability_minor'])$matches[]=$i+1;
            abort_unless(count($matches)===($p['liability_minor']===0?0:1),422,'Match exactly one nonzero deferred/advance row; omit a zero closing liability.');$p['liability_line']=$matches[0]??null;$customerRows[]=$p['ar_line'];$customerRows[]=$p['liability_line'];
        }unset($p);
        foreach($lines as$i=>$line){$control=DB::table('accounting_accounts')->where('entity_id',$entity)->where('id',$line['account_id'])->value('control_ledger');if($control==='customer')abort_unless(in_array($i+1,$customerRows,true),422,'Every customer control line requires an authoritative opening schedule.');}
        foreach($expectedTax as$account=>$amount){$sum=0;foreach($lines as$line)if((int)$line['account_id']===(int)$account)$sum+=AccountingLedger::minor($line['credit'])-AccountingLedger::minor($line['debit']);abort_unless($sum===$amount,422,'Reconcile the full unremitted original invoice VAT to the closing tax balance. Previously remitted tax/recognized revenue need a different reviewed basis.');}
        app(AccountingHistoricalPerformance::class)->closing($plans,$lines);foreach($plans as$p)foreach($p['adjustments']['history']??[]as$h){$ref=mb_strtolower(trim($h['evidence']['reference']),'UTF-8');abort_if(isset($adjustmentRefs[$ref])||DB::table('accounting_customer_opening_adjustments')->where('entity_id',$entity)->where('reference',$h['evidence']['reference'])->lockForUpdate()->first(),422,'Original financial references must be unique within this entity.');$adjustmentRefs[$ref]=true;}app(AccountingJointOpening::class)->validatePlans($entity,$plans,$lines,$boundary,$actor);return $plans;
    }
    public function record(object $j,object $root,array $plans,object $lines,int $reviewer):void
    {
        abort_unless(DB::transactionLevel()>0&&$j->source_type==='historical_opening',422);
        foreach($plans as$p){$common=['entity_id'=>$j->entity_id,'created_by'=>$root->created_by,'approved_by'=>$reviewer,'approved_at'=>now(),'created_at'=>now(),'reason'=>'Original evidenced historical sources; no replayed cash, invoice tax or commission','status'=>'approved'];
            $en=DB::table('accounting_sales_enrollments')->insertGetId([...$common,...$p['maps'],'deal_id'=>$p['deal']['id'],'client_id'=>$p['client']['id'],'exhibition_id'=>$p['deal']['exhibition_id'],'starts_on'=>$p['boundary'],'contract_sha256'=>$this->digest($p['deal']),'contract_snapshot'=>json_encode($p['deal']),'opening_reference'=>'Reviewed customer opening #'.$root->id,'command_key'=>(string)Str::uuid(),'request_sha256'=>$this->digest($p)]);
            DB::table('accounting_customer_opening_adoptions')->insert(['entity_id'=>$j->entity_id,'opening_id'=>$root->id,'enrollment_id'=>$en,'deal_id'=>$p['deal']['id'],'snapshot'=>json_encode($p),'snapshot_sha256'=>$this->digest($p),'created_at'=>now()]);
            $base=[...$common,'enrollment_id'=>$en,'period_id'=>$j->period_id,'policy_id'=>$j->policy_id,'accounting_date'=>$p['boundary']];
            $invoice=DB::table('accounting_sales_invoices')->insertGetId([...$base,'status'=>'issued','document_date'=>$p['evidence']['invoice_date'],'crm_invoice_id'=>$p['invoice']['id'],'number'=>$p['evidence']['invoice_number'],'due_date'=>$p['invoice']['due_date'],'tax_version_id'=>$p['tax']['id'],'net_minor'=>$p['terms']['net'],'vat_minor'=>$p['terms']['vat'],'gross_minor'=>$p['terms']['gross'],'billing_snapshot'=>json_encode(['client'=>$p['client'],'contract'=>$p['deal'],'tax_code'=>$p['tax'],'tax_point'=>'historical_invoice','fiscal_submission'=>'historical_reference_only','opening_id'=>$root->id]),'command_key'=>(string)Str::uuid(),'request_sha256'=>$this->digest($p)]);
            $this->provenance($j->entity_id,$root->id,$en,'invoice',$invoice);
            $clearings=[];$allocations=[];foreach($p['receipts']as$r){$clear=DB::table('accounting_sales_clearings')->insertGetId([...$base,'status'=>'confirmed','document_date'=>$r['evidence']['cleared_on'],'payment_id'=>$r['receipt']['id'],'gross_minor'=>$r['gross_minor'],'cleared_on'=>$r['evidence']['cleared_on'],'clearing_reference'=>$r['evidence']['clearing_reference'],'evidence_reference'=>$r['evidence']['evidence_reference'],'receipt_snapshot'=>json_encode($r['receipt']),'command_key'=>(string)Str::uuid(),'request_sha256'=>$this->digest($r)]);$this->provenance($j->entity_id,$root->id,$en,'clearing',$clear);$clearings[$r['receipt']['id']]=$clear;
                if($r['allocated_minor']){$allocation=DB::table('accounting_sales_allocations')->insertGetId([...$base,'document_date'=>$p['boundary'],'invoice_id'=>$invoice,'clearing_id'=>$clear,'gross_minor'=>$r['allocated_minor'],'command_key'=>(string)Str::uuid(),'request_sha256'=>$this->digest($r)]);$this->provenance($j->entity_id,$root->id,$en,'allocation',$allocation);$allocations[$r['receipt']['id']]=$allocation;}
            }
            app(AccountingOpeningAdjustments::class)->record($j,$root,$en,$invoice,$p,$clearings,$allocations);
            foreach(array_filter([$p['ar_line'],$p['liability_line']])as$number){$line=$lines[$number-1];DB::table('accounting_customer_opening_entries')->insert(['entity_id'=>$j->entity_id,'opening_id'=>$root->id,'enrollment_id'=>$en,'journal_id'=>$j->id,'journal_line_id'=>$line->id,'account_id'=>$line->account_id,'client_id'=>$p['client']['id'],'exhibition_id'=>$p['deal']['exhibition_id'],'debit_minor'=>$line->debit_minor,'credit_minor'=>$line->credit_minor,'created_at'=>now()]);}
        }
    }
    private function provenance(int $entity,int $root,int $en,string $kind,int $source):void
    {
        DB::table('accounting_customer_opening_sources')->insert(['entity_id'=>$entity,'opening_id'=>$root,'enrollment_id'=>$en,'kind'=>$kind,'source_id'=>$source,'created_at'=>now()]);
    }
}
