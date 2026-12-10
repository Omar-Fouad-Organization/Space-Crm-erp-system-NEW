<?php
namespace Tests\Feature;

use App\Services\{AccountingDebitNotes,AccountingSalesPosting,AccountingLedger,AccountingProspectivePolicies,CommissionLedger,CrmService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\{JointOpeningFixture,CustomerOpeningFixture};
use Tests\TestCase;

class AccountingDebitNotesTest extends TestCase
{
    use RefreshDatabase;
    private function fixture(): array
    {
        $f=new JointOpeningFixture;$a=$f->jointAdopt();
        config(['accounting.debit_notes_enabled'=>true,'accounting.post_invoice_prices_enabled'=>true,'accounting.prospective_policies_enabled'=>true]);
        return [$f,$a];
    }
    private function input($f,$a): array
    {
        return [...$f->common($a['enrollment']),'document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','invoice_id'=>$a['invoice'],'tax_version_id'=>$f->tax,'amount'=>'1140','debit_reference'=>'SYNTH-DEBIT-'.Str::uuid(),'evidence_reference'=>'Synthetic signed additional space consideration evidence'];
    }
    private function issue($f,$a): int
    {
        $s=app(AccountingSalesPosting::class);$id=$s->prepare($f->entity,'debit_notes',$this->input($f,$a),$f->maker);
        $f->post($s->approve($f->entity,'debit_notes',$id,$f->reviewer));return $id;
    }
    private function payment($f,string $amount='6840'): int
    {
        return app(CrmService::class)->save('payments',['name'=>'Synthetic supplementary receipt','payment_schedule_id'=>$f->schedule,'amount'=>$amount,'paid_date'=>'2026-12-09','method'=>'bank_transfer'],$f->maker)['id'];
    }
    public function test_debit_issue_and_post_are_separate_preserve_originals_and_create_exact_customer_tax_controls():void
    {
        [$f,$a]=$this->fixture();$old=DB::table('accounting_sales_invoices')->find($a['invoice']);$deal=DB::table('deals')->find($f->deal);$lot=DB::table('commission_ledger_entries')->where('kind','opening')->first();
        $s=app(AccountingSalesPosting::class);$v=$this->input($f,$a);$id=$s->prepare($f->entity,'debit_notes',$v,$f->maker);
        $this->assertSame($id,$s->prepare($f->entity,'debit_notes',$v,$f->maker));
        $j=$s->approve($f->entity,'debit_notes',$id,$f->reviewer);$this->assertSame(1026000,app(AccountingDebitNotes::class)->gross($f->deal));
        $this->assertSame($j,$s->approve($f->entity,'debit_notes',$id,$f->reviewer));$f->post($j);
        $this->assertSame(1140000,app(AccountingDebitNotes::class)->gross($f->deal));
        $r=DB::table('accounting_sales_debit_notes')->find($id);$this->assertSame(100000,$r->net_minor);$this->assertSame(14000,$r->vat_minor);
        $this->assertSame((array)$old,(array)DB::table('accounting_sales_invoices')->find($a['invoice']));$this->assertSame((array)$deal,(array)DB::table('deals')->find($f->deal));$this->assertSame((array)$lot,(array)DB::table('commission_ledger_entries')->find($lot->id));
        $view=$s->overview($f->entity,$f->deal,$f->maker);$this->assertSame(798000,$view['invoices'][0]->remaining_minor);$this->assertTrue(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['balanced']);
    }
    public function test_posted_debit_requires_separate_future_policy_before_cash_then_earns_only_the_new_pool():void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-09 12:00:00'));
        [$f,$a]=$this->fixture();$this->issue($f,$a);
        $this->actingAs($f->maker)->postJson('/api/records/payments',['name'=>'Synthetic blocked receipt','payment_schedule_id'=>$f->schedule,'amount'=>'6840','paid_date'=>'2026-12-09','method'=>'bank_transfer'])->assertConflict();
        $s=app(AccountingProspectivePolicies::class);$id=$s->preparePolicy($f->entity,$f->deal,['command_key'=>(string)Str::uuid(),'rate'=>'5','reason'=>'Synthetic additional consideration future pool reviewed independently'],$f->maker);
        $s->review($f->entity,$id,['decision'=>'approved','review_note'=>'Synthetic independent finance owner approves future budget only'],$f->reviewer);
        $v=app(CommissionLedger::class)->version(DB::table('commission_accounts')->find($f->commissionAccount));
        $this->assertSame('11400.00',$v->gross_contract);$this->assertSame('350.00',$v->allocation_pool);$this->assertSame('7980.00',$v->allocation_cash_basis);
        $p=$this->payment($f);$source=app(AccountingSalesPosting::class);$input=[...$f->common($a['enrollment']),'document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','payment_id'=>$p,'cleared_on'=>'2026-12-09','clearing_reference'=>'SYNTH-DEBIT-CLEARING','evidence_reference'=>'Synthetic independent actual supplementary source settlement'];$c=$source->prepare($f->entity,'clearings',$input,$f->maker);$f->post($source->approve($f->entity,'clearings',$c,$f->reviewer));
        $this->assertSame(45000,app(CommissionLedger::class)->balances($f->commissionAccount)['earned_delta']);
        $schedule=app(CrmService::class)->save('payment_schedules',['name'=>'Synthetic supplementary installment','deal_id'=>$f->deal,'amount'=>'1140','due_date'=>'2026-12-09'],$f->maker)['id'];
        $extra=app(CrmService::class)->save('payments',['name'=>'Synthetic collected supplementary consideration','payment_schedule_id'=>$schedule,'amount'=>'1140','paid_date'=>'2026-12-09','method'=>'bank_transfer'],$f->maker)['id'];
        $c=$source->prepare($f->entity,'clearings',[...$input,'command_key'=>(string)Str::uuid(),'payment_id'=>$extra,'clearing_reference'=>'SYNTH-DEBIT-EXTRA'],$f->maker);$f->post($source->approve($f->entity,'clearings',$c,$f->reviewer));
        $this->assertSame(50000,app(CommissionLedger::class)->balances($f->commissionAccount)['earned_delta']);
        $allocation=$source->prepare($f->entity,'allocations',[...$f->common($a['enrollment']),'document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','invoice_id'=>$a['invoice'],'clearing_id'=>$c,'amount'=>'1140'],$f->maker);$f->post($source->approve($f->entity,'allocations',$allocation,$f->reviewer));
        $this->assertTrue(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['balanced']);
    }
    public function test_unauthorized_self_cross_entity_and_invalid_amount_tax_dates_fail_closed():void
    {
        [$f,$a]=$this->fixture();$v=$this->input($f,$a);$s=app(AccountingSalesPosting::class);$id=$s->prepare($f->entity,'debit_notes',$v,$f->maker);
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/sales-sources/debit_notes/'.$id.'/approve')->assertUnprocessable();
        $this->getJson('/api/accounting/999999/sales-ledger/'.$f->deal)->assertNotFound();
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/sales-sources/debit_notes',[...$v,'command_key'=>(string)Str::uuid(),'amount'=>'-1'])->assertStatus(409);
        config(['accounting.debit_notes_enabled'=>false]);$this->actingAs($f->reviewer)->postJson('/api/accounting/'.$f->entity.'/sales-sources/debit_notes/'.$id.'/approve')->assertServiceUnavailable();
        $this->assertSame(1,DB::table('accounting_sales_debit_notes')->count());
    }
    public function test_independent_pending_void_and_replacement_retains_original_debit_and_posted_void_is_rejected():void
    {
        [$f,$a]=$this->fixture();$s=app(AccountingSalesPosting::class);$id=$s->prepare($f->entity,'debit_notes',$this->input($f,$a),$f->maker);$s->approve($f->entity,'debit_notes',$id,$f->reviewer);
        $m=app(\App\Services\AccountingSourceAmendments::class);$r=$m->request($f->entity,'debit_notes',$id,['command_key'=>(string)Str::uuid(),'reason'=>'Synthetic independently reviewed supplemental draft correction'],$f->maker);$m->approveAmendment($f->entity,$r,$f->reviewer);$this->assertSame('voided',DB::table('accounting_sales_debit_notes')->find($id)->status);$this->assertSame(1026000,app(AccountingDebitNotes::class)->gross($f->deal));
        $posted=$this->issue($f,$a);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/source-amendments/debit_notes/'.$posted,['command_key'=>(string)Str::uuid(),'reason'=>'Synthetic forbidden posted supplementary source void'])->assertUnprocessable();
    }
    public function test_disabled_dependency_preserves_history_and_freezes_source_and_commission_writers():void
    {
        [$f,$a]=$this->fixture();$id=$this->issue($f,$a);config(['accounting.debit_notes_enabled'=>false]);
        $s=app(AccountingSalesPosting::class)->overview($f->entity,$f->deal,$f->maker);$this->assertFalse($s['write_enabled']);$this->assertCount(1,$s['debit_notes']);
        $this->assertFalse(app(AccountingProspectivePolicies::class)->overview($f->entity,$f->deal,$f->maker)['enabled']);
        $this->assertFalse(app(\App\Services\CommissionStatement::class)->summary(DB::table('commission_accounts')->find($f->commissionAccount))['gl_write_enabled']);
        $this->actingAs($f->maker)->postJson('/api/records/payments',['name'=>'Synthetic disabled receipt','payment_schedule_id'=>$f->schedule,'amount'=>'1','paid_date'=>'2026-12-09','method'=>'bank_transfer'])->assertServiceUnavailable();
        $this->assertSame('issued',DB::table('accounting_sales_debit_notes')->find($id)->status);
    }
    public function test_evidence_mutation_deletion_and_populated_schema_rollback_are_rejected():void
    {
        [$f,$a]=$this->fixture();$id=$this->issue($f,$a);
        foreach(['update','delete']as$op){try{if($op==='update')DB::table('accounting_sales_debit_notes')->where('id',$id)->update(['gross_minor'=>1]);else DB::table('accounting_sales_debit_notes')->where('id',$id)->delete();$this->fail('History changed');}catch(\Illuminate\Database\QueryException $e){$this->assertStringContainsString('45000',$e->getMessage());}}
        try{(require database_path('migrations/2026_12_09_000014_accounting_debit_notes.php'))->down();$this->fail('Populated rollback allowed');}catch(\RuntimeException $e){$this->assertStringContainsString('Retain supplementary',$e->getMessage());}
    }
    public function test_invalid_fresh_debit_and_duplicate_reference_do_not_create_extra_sources():void
    {
        [$f,$a]=$this->fixture();$input=$this->input($f,$a);$url='/api/accounting/'.$f->entity.'/sales-sources/debit_notes';
        foreach([['amount'=>'0'],['amount'=>'-1'],['tax_version_id'=>999999],['document_date'=>'2026-12-01'],['accounting_date'=>'2099-12-09']]as$bad)
            $this->actingAs($f->maker)->postJson($url,[...$input,...$bad])->assertUnprocessable();
        $s=app(AccountingSalesPosting::class);$id=$s->prepare($f->entity,'debit_notes',$input,$f->maker);$f->post($s->approve($f->entity,'debit_notes',$id,$f->reviewer));
        $this->postJson($url,[...$input,'command_key'=>(string)Str::uuid()])->assertConflict();$this->assertSame(1,DB::table('accounting_sales_debit_notes')->count());
    }
    public function test_supplementary_consideration_cannot_leak_through_the_original_deal_projection():void
    {
        [$f,$a]=$this->fixture();$this->issue($f,$a);
        $reader=\App\Models\User::factory()->create(['role'=>'sales','status'=>'active']);
        DB::table('user_permission_overrides')->insert(['user_id'=>$reader->id,'permission'=>'financial.fields.view','allowed'=>false,'granted_by'=>$f->reviewer->id,'created_at'=>now(),'updated_at'=>now()]);
        $data=app(CrmService::class)->present('deals',DB::table('deals')->find($f->deal),$reader);
        foreach(['amount','remaining_amount','credit_amount','paid_amount','supplementary_amount']as$key)$this->assertArrayNotHasKey($key,$data);
        $this->actingAs($reader)->getJson('/api/accounting/'.$f->entity.'/sales-ledger/'.$f->deal)->assertForbidden();
    }
    public function test_uncleared_original_receipts_must_be_resolved_before_a_debit_can_reserve_the_stream():void
    {
        [$f,$a]=$this->fixture();$this->payment($f,'100');
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/sales-sources/debit_notes',$this->input($f,$a))->assertUnprocessable();
        $this->assertSame(0,DB::table('accounting_sales_debit_notes')->count());
    }
    public function test_linked_credit_can_reduce_posted_supplementary_consideration_without_refunding_cash_or_rewriting_originals():void
    {
        [$f,$a]=$this->fixture();$this->issue($f,$a);$s=app(AccountingSalesPosting::class);
        $old=DB::table('accounting_sales_invoices')->find($a['invoice']);$cash=DB::table('payments')->count();
        $input=[...$f->common($a['enrollment']),'invoice_id'=>$a['invoice'],'amount'=>'11400','document_date'=>'2026-12-09','accounting_date'=>'2026-12-09'];
        $id=$s->prepare($f->entity,'credit_notes',$input,$f->maker);$f->post($s->approve($f->entity,'credit_notes',$id,$f->reviewer));
        $r=DB::table('accounting_sales_credit_notes')->find($id);$this->assertSame(1000000,$r->net_minor);$this->assertSame(140000,$r->vat_minor);$this->assertSame(798000,$r->to_ar_minor);$this->assertSame(342000,$r->to_advance_minor);
        $this->assertSame((array)$old,(array)DB::table('accounting_sales_invoices')->find($a['invoice']));$this->assertSame($cash,DB::table('payments')->count());$this->assertSame(0,DB::table('accounting_sales_refunds')->count());
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/sales-sources/credit_notes',[...$input,'command_key'=>(string)Str::uuid(),'amount'=>'1'])->assertUnprocessable();
        $this->assertTrue(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['balanced']);
    }
}
