<?php
namespace Tests\Feature;
use App\Services\{AccountingSalesPosting,AccountingOpeningPosting,AccountingCutoverReview,AccountingLedger,WorkflowService,CrmService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CustomerOpeningFixture;
use Tests\TestCase;

class AccountingCustomerOpeningTest extends TestCase
{
 use RefreshDatabase;
 private function source(CustomerOpeningFixture $f,int $en,string $kind,array $input):int{
    $s=app(AccountingSalesPosting::class);$id=$s->prepare($f->entity,$kind,[...$f->common($en),...$input],$f->maker);$j=$s->approve($f->entity,$kind,$id,$f->reviewer);$f->post($j);return $id;
 }
 private function balances(CustomerOpeningFixture $f):array{return collect(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['data'])->pluck('balance','code')->all();}
 public function test_original_sources_are_adopted_once_and_future_collection_credit_refund_and_chargeback_use_the_same_customer_controls():void{
    $f=new CustomerOpeningFixture;$before=[];foreach(['clients','deals','invoices','payments','payment_schedules','commissions','commission_accounts','commission_ledger_entries']as$t)$before[$t]=DB::table($t)->orderBy('id')->get()->toJson();$a=$f->adopt();
    foreach($before as$t=>$hash)$this->assertSame($hash,DB::table($t)->orderBy('id')->get()->toJson(),$t);
    $this->assertSame(0,DB::table('accounting_sales_events')->count());$this->assertSame(3,DB::table('accounting_customer_opening_sources')->count());$this->assertSame(2,DB::table('accounting_customer_opening_entries')->count());
    $tb=$this->balances($f);$this->assertSame('6840.00',$tb['1100']);$this->assertSame('3420.00',$tb['1010']);$this->assertSame('-9000.00',$tb['2300']);$this->assertSame('-1260.00',$tb['2500']);
    $s=app(AccountingSalesPosting::class);$read=$s->overview($f->entity,$f->deal,$f->maker);$this->assertSame(684000,$read['invoices'][0]->remaining_minor);$this->assertSame(0,$read['clearings'][0]->remaining_minor);$this->assertSame($a['journal'],$s->approve($f->entity,'invoices',$a['invoice'],$f->reviewer));
    $newPayment=$f->payment('6840');$clearing=$this->source($f,$a['enrollment'],'clearings',['payment_id'=>$newPayment,'cleared_on'=>'2026-12-08','clearing_reference'=>'SYNTH-FORWARD-COLLECTION','evidence_reference'=>'Synthetic actual post-cutover bank receipt evidence']);
    $this->source($f,$a['enrollment'],'allocations',['invoice_id'=>$a['invoice'],'clearing_id'=>$clearing,'amount'=>'6840']);$tb=$this->balances($f);$this->assertSame('0.00',$tb['1100']);$this->assertSame('10260.00',$tb['1010']);$this->assertSame('-1260.00',$tb['2500']);
    $this->source($f,$a['enrollment'],'credit_notes',['invoice_id'=>$a['invoice'],'amount'=>'2280']);$auth=$this->source($f,$a['enrollment'],'refund_authorizations',['clearing_id'=>$clearing,'amount'=>'2280','refund_account_id'=>$f->accounts['2310']]);
    $this->source($f,$a['enrollment'],'refunds',['authorization_id'=>$auth,'amount'=>'2280','executed_on'=>'2026-12-08','execution_reference'=>'SYNTH-FORWARD-REFUND','evidence_reference'=>'Synthetic verified actual refund bank execution']);
    $this->source($f,$a['enrollment'],'chargebacks',['clearing_id'=>$a['clearing'],'amount'=>'342','fee_amount'=>'0','reversed_on'=>'2026-12-08','reversal_reference'=>'SYNTH-ORIGINAL-RETURN','evidence_reference'=>'Synthetic verified bank return against original imported receipt']);
    $tb=$this->balances($f);$this->assertSame('342.00',$tb['1100']);$this->assertSame('7638.00',$tb['1010']);$this->assertSame('-7000.00',$tb['2300']);$this->assertSame('-980.00',$tb['2500']);$this->assertSame('0.00',$tb['2310']);
    $this->assertSame(763800,app(WorkflowService::class)->received($f->deal));$this->assertSame(228000,app(WorkflowService::class)->credit($f->deal));$this->assertSame(0,DB::table('commission_ledger_entries')->count());
    foreach(['1100','2300','2310']as$code){$account=$f->accounts[$code];$opening=DB::table('accounting_customer_opening_entries')->where('account_id',$account)->selectRaw('COALESCE(SUM(CAST(debit_minor AS SIGNED)-CAST(credit_minor AS SIGNED)),0) AS balance')->first()->balance;$forward=DB::table('accounting_customer_entries')->where('account_id',$account)->selectRaw('COALESCE(SUM(CAST(debit_minor AS SIGNED)-CAST(credit_minor AS SIGNED)),0) AS balance')->first()->balance;$gl=DB::table('accounting_journal_lines as l')->join('accounting_journals as j','j.id','=','l.journal_id')->where('j.status','posted')->where('l.account_id',$account)->selectRaw('COALESCE(SUM(CAST(l.debit_minor AS SIGNED)-CAST(l.credit_minor AS SIGNED)),0) AS balance')->first()->balance;$this->assertSame((int)$gl,(int)$opening+(int)$forward,$code.' customer opening plus forward entries must equal GL');}
    \App\Services\FinancialSnapshot::prime([$f->deal]);DB::enableQueryLog();DB::flushQueryLog();\App\Services\FinancialSnapshot::readProjection(function()use($f){$this->assertSame(763800,app(WorkflowService::class)->received($f->deal));$this->assertSame(228000,app(WorkflowService::class)->credit($f->deal));});$this->assertSame(0,count(DB::getQueryLog()));DB::disableQueryLog();
    $this->assertSame($before['payments'],DB::table('payments')->where('id',$f->historicalPayment)->get()->toJson());
 }
 public function test_imported_unallocated_cash_can_be_allocated_later_without_reposting_bank_or_tax():void{
    $f=new CustomerOpeningFixture('1140');$a=$f->adopt();$tb=$this->balances($f);$this->assertSame('9120.00',$tb['1100']);$this->assertSame('-11280.00',$tb['2300']);
    $this->source($f,$a['enrollment'],'allocations',['invoice_id'=>$a['invoice'],'clearing_id'=>$a['clearing'],'amount'=>'2280']);$tb=$this->balances($f);$this->assertSame('6840.00',$tb['1100']);$this->assertSame('-9000.00',$tb['2300']);$this->assertSame('3420.00',$tb['1010']);$this->assertSame('-1260.00',$tb['2500']);
 }
 public function test_changed_native_receipts_and_disabled_dependency_leave_no_partial_adoption():void{
    $f=new CustomerOpeningFixture;$root=$f->prepareOpening();$j=DB::table('accounting_opening_postings')->find($root)->journal_id;$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
    config(['accounting.customer_opening_enabled'=>false]);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertStatus(503);config(['accounting.customer_opening_enabled'=>true]);
    app(CrmService::class)->save('payments',['name'=>'Synthetic late discovered original receipt','payment_schedule_id'=>$f->schedule,'amount'=>'100','paid_date'=>'2026-12-04','method'=>'cash'],$f->maker);
    $this->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertConflict();$this->assertNull(DB::table('accounting_entities')->find($f->entity)->cutover_date);$this->assertSame(0,DB::table('accounting_sales_enrollments')->count());$this->assertSame(0,DB::table('accounting_customer_opening_sources')->count());$this->assertSame(0,DB::table('accounting_outbox')->count());
 }
 public function test_original_sources_cannot_be_cleared_invoiced_voided_or_backdated_again_and_flag_off_freezes_new_writes():void{
    $f=new CustomerOpeningFixture;$a=$f->adopt();$s=app(AccountingSalesPosting::class);
    $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/sales-sources/clearings',[...$f->common($a['enrollment']),'payment_id'=>$f->historicalPayment,'cleared_on'=>'2026-12-08','clearing_reference'=>'SYNTH-DUPLICATE-ORIGINAL','evidence_reference'=>'Synthetic attempted original cash replay'])->assertUnprocessable();
    $this->postJson('/api/accounting/'.$f->entity.'/source-amendments/invoices/'.$a['invoice'],['command_key'=>(string)Str::uuid(),'reason'=>'Synthetic forbidden historical issued invoice void'])->assertUnprocessable();
    $this->postJson('/api/records/payments',['name'=>'Synthetic invalid earlier cash','payment_schedule_id'=>$f->schedule,'amount'=>'1','paid_date'=>'2026-12-01','method'=>'cash'])->assertUnprocessable();
    config(['accounting.customer_opening_enabled'=>false]);$this->getJson('/api/accounting/'.$f->entity.'/sales-ledger/'.$f->deal)->assertOk();$this->postJson('/api/accounting/'.$f->entity.'/sales-sources/allocations',[...$f->common($a['enrollment']),'invoice_id'=>$a['invoice'],'clearing_id'=>$a['clearing'],'amount'=>'1'])->assertStatus(503);
    $this->assertSame(1,DB::table('accounting_sales_invoices')->count());$this->assertSame(1,DB::table('accounting_sales_clearings')->count());
 }
 public function test_missing_receipts_and_unreconciled_closing_tax_or_deferred_balances_are_rejected():void{
    $f=new CustomerOpeningFixture;$v=$f->reviewInput;$v['lines'][0]['customer_opening']['receipts']=[];$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/cutover-reviews',$v)->assertUnprocessable();
    $v=$f->reviewInput;$v['lines'][1]['credit']='8999';$v['lines'][2]['credit']='1261';$s=app(AccountingCutoverReview::class);$review=$s->prepare($f->entity,$v,$f->maker);$s->review($f->entity,$review,$f->reviewer);$this->postJson('/api/accounting/'.$f->entity.'/opening-postings',[...$f->openingInput,'review_id'=>$review])->assertUnprocessable();$this->assertSame(0,DB::table('accounting_journals')->count());
 }
 public function test_final_write_failure_rolls_back_every_adopted_source_then_retry_posts_once():void{
    $f=new CustomerOpeningFixture;$root=$f->prepareOpening();$j=DB::table('accounting_opening_postings')->find($root)->journal_id;$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
    $armed=true;DB::listen(function($query)use(&$armed){if($armed&&str_starts_with($query->sql,'insert into `accounting_outbox`')){$armed=false;throw new \RuntimeException('Synthetic customer opening commit failure');}});
    try{$l->transition($f->entity,$j,'post',$f->maker);$this->fail('Failure injection was not reached');}catch(\RuntimeException $e){$this->assertStringContainsString('Synthetic customer opening',$e->getMessage());}finally{$armed=false;}
    foreach(['accounting_customer_opening_adoptions','accounting_customer_opening_sources','accounting_customer_opening_entries','accounting_sales_enrollments','accounting_sales_invoices','accounting_sales_clearings','accounting_sales_allocations','accounting_outbox']as$t)$this->assertSame(0,DB::table($t)->count(),$t);
    $this->assertNull(DB::table('accounting_entities')->find($f->entity)->cutover_date);$l->transition($f->entity,$j,'post',$f->maker);$l->transition($f->entity,$j,'post',$f->maker);$this->assertSame(1,DB::table('accounting_customer_opening_adoptions')->count());$this->assertSame(3,DB::table('accounting_customer_opening_sources')->count());$this->assertSame(1,DB::table('accounting_outbox')->count());
 }
 public function test_action_record_entity_and_history_permissions_and_original_source_immutability():void{
    $f=new CustomerOpeningFixture;$root=$f->prepareOpening();$j=DB::table('accounting_opening_postings')->find($root)->journal_id;$l=app(AccountingLedger::class);$l->transition($f->entity,$j,'submit',$f->maker);$l->transition($f->entity,$j,'approve',$f->reviewer);
    $u=\App\Models\User::factory()->create(['role'=>'finance','status'=>'active','record_scope'=>'all','all_exhibitions'=>true,'authorization_scoped'=>true]);$l->membership($f->entity,['user_id'=>$u->id,'access'=>true,'reason'=>'Synthetic historical customer permission verification'],$f->maker);
    DB::table('user_permission_overrides')->insert(['user_id'=>$u->id,'permission'=>'accounting.customer_cutover_post','allowed'=>false,'granted_by'=>$f->maker->id,'created_at'=>now(),'updated_at'=>now()]);$u->forceFill(['auth_version'=>$u->auth_version+1])->save();$this->actingAs($u->fresh())->postJson('/api/accounting/'.$f->entity.'/journals/'.$j.'/post')->assertForbidden();$this->assertSame(0,DB::table('accounting_customer_opening_adoptions')->count());
    DB::table('user_permission_overrides')->insert(['user_id'=>$u->id,'permission'=>'accounting.customer_cutover_view','allowed'=>false,'granted_by'=>$f->maker->id,'created_at'=>now(),'updated_at'=>now()]);$u->forceFill(['auth_version'=>$u->auth_version+1])->save();$this->actingAs($u->fresh())->getJson('/api/accounting/'.$f->entity.'/cutover-reviews')->assertOk()->assertJsonCount(0,'reviews')->assertJsonCount(0,'openings');
    $l->transition($f->entity,$j,'post',$f->maker);$en=DB::table('accounting_sales_enrollments')->first();$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/sales-sources/invoices',[...$f->common($en->id),'crm_invoice_id'=>$f->invoiceRef,'tax_version_id'=>$f->tax])->assertUnprocessable();
    config(['accounting.customer_opening_enabled'=>false]);$this->getJson('/api/accounting/'.$f->entity.'/sales-ledger/'.$f->deal)->assertOk()->assertJsonPath('write_enabled',false)->assertJsonPath('source_amendments_enabled',false);config(['accounting.customer_opening_enabled'=>true]);
    try{DB::table('accounting_customer_opening_adoptions')->where('enrollment_id',$en->id)->update(['snapshot_sha256'=>str_repeat('0',64)]);$this->fail('Provenance rewritten');}catch(\Illuminate\Database\QueryException $e){$this->assertStringContainsString('immutable',$e->getMessage());}
    $this->actingAs($u->fresh())->getJson('/api/accounting/999999/cutover-reviews')->assertNotFound();
 }
 public function test_nonzero_commission_and_wrong_cutover_scope_are_rejected():void{
    $f=new CustomerOpeningFixture;$this->actingAs($f->maker);DB::table('deals')->where('id',$f->deal)->update(['commission_percentage'=>'5']);$this->postJson('/api/accounting/'.$f->entity.'/cutover-reviews',$f->reviewInput)->assertUnprocessable();DB::table('deals')->where('id',$f->deal)->update(['commission_percentage'=>'0']);
    $root=$f->prepareOpening();$this->postJson('/api/accounting/'.$f->entity.'/opening-postings',[...$f->openingInput,'command_key'=>(string)Str::uuid(),'scope_acknowledgment'=>'treasury_and_noncontrol_only'])->assertUnprocessable();
    app(AccountingOpeningPosting::class)->cancel($f->entity,$root,['reason'=>'Synthetic cancelled customer opening evidence correction'],$f->reviewer);$this->assertSame(0,DB::table('accounting_customer_opening_adoptions')->count());$this->assertNull(DB::table('accounting_entities')->find($f->entity)->cutover_date);
 }
 public function test_legacy_null_journal_amendment_proof_cannot_void_a_posted_original_source():void{
    $f=new CustomerOpeningFixture;$a=$f->adopt();
    foreach(['invoices'=>'issued','clearings'=>'confirmed','allocations'=>'approved']as$kind=>$status){$table='accounting_sales_'.$kind;$row=DB::table($table)->where('enrollment_id',$a['enrollment'])->first();
        DB::table('accounting_source_amendments')->insert(['entity_id'=>$f->entity,'enrollment_id'=>$a['enrollment'],'source_kind'=>$kind,'source_id'=>$row->id,'journal_id'=>null,'source_sha256'=>hash('sha256','synthetic legacy proof'),'original_snapshot'=>json_encode((array)$row),'command_key'=>(string)Str::uuid(),'request_sha256'=>hash('sha256','synthetic legacy command'),'status'=>'processing','reason'=>'Synthetic legacy pending-source amendment with no journal binding','created_by'=>$f->maker->id,'approved_by'=>$f->reviewer->id,'created_at'=>now()]);
        try{DB::table($table)->where('id',$row->id)->update(['status'=>'voided']);$this->fail('Legacy null-journal proof voided an original source from a posted opening');}catch(\Illuminate\Database\QueryException $e){$this->assertStringContainsString('Historical customer sources are immutable',$e->getMessage());}
        $this->assertSame($status,DB::table($table)->find($row->id)->status);
    }$this->assertSame('posted',DB::table('accounting_journals')->find($a['journal'])->status);
 }
}
