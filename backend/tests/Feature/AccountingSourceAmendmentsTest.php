<?php
namespace Tests\Feature;
use App\Services\{AccountingLedger,AccountingSalesPosting,AccountingSourceAmendments};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SalesLedgerFixture;
use Tests\TestCase;
class AccountingSourceAmendmentsTest extends TestCase {
    use RefreshDatabase;
    public function test_pending_allocation_reservation_is_released_and_replacement_requires_new_reviews(): void
    {
        $f=new SalesLedgerFixture;config(['accounting.sales_adjustments_enabled'=>true,'accounting.source_amendments_enabled'=>true]);
        $s=app(AccountingSalesPosting::class);$a=app(AccountingSourceAmendments::class);$en=$f->enroll();[$invoice]=$f->invoice($en);[$clearing]=$f->clearing($en);
        $id=$s->prepare($f->entity,'allocations',$f->common($en)+['invoice_id'=>$invoice,'clearing_id'=>$clearing,'amount'=>'5130'],$f->maker);
        $journal=$s->approve($f->entity,'allocations',$id,$f->reviewer);
        $change=$a->request($f->entity,'allocations',$id,['command_key'=>(string)Str::uuid(),'reason'=>'Synthetic correction of incorrectly reserved allocation','replacement'=>['amount'=>'1000']],$f->maker);
        $replacement=$a->approveAmendment($f->entity,$change,$f->reviewer);
        $this->assertSame($replacement,$a->approveAmendment($f->entity,$change,$f->reviewer));
        $this->assertSame('voided',DB::table('accounting_sales_allocations')->find($id)->status);$this->assertSame('voided',DB::table('accounting_journals')->find($journal)->status);
        $this->assertSame('draft',DB::table('accounting_sales_allocations')->find($replacement)->status);
        $this->assertSame(2,DB::table('accounting_outbox')->count());
        $this->assertSame(513000,$s->overview($f->entity,$f->deal,$f->maker)['clearings'][0]->available_minor);
        $next=$s->approve($f->entity,'allocations',$replacement,$f->reviewer);$f->post($next);
        $this->assertSame(413000,$s->overview($f->entity,$f->deal,$f->maker)['clearings'][0]->remaining_minor);
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$journal.'/submit')->assertStatus(409);
        try{DB::table('accounting_sales_allocations')->where('id',$id)->update(['gross_minor'=>1]);$this->fail('Voided source overwritten');}catch(\Illuminate\Database\QueryException $e){$this->assertStringContainsString('immutable',$e->getMessage());}
    }
    public function test_posted_sources_and_stale_review_states_cannot_be_voided(): void
    {
        $f=new SalesLedgerFixture;config(['accounting.sales_adjustments_enabled'=>true,'accounting.source_amendments_enabled'=>true]);
        $s=app(AccountingSalesPosting::class);$a=app(AccountingSourceAmendments::class);$en=$f->enroll();[$invoice]=$f->invoice($en);[$clearing]=$f->clearing($en);
        $root='/api/accounting/'.$f->entity.'/source-amendments/';
        $this->actingAs($f->maker)->postJson($root.'invoices/'.$invoice,['command_key'=>(string)Str::uuid(),'reason'=>'Synthetic forbidden posted source deletion'])->assertUnprocessable();
        $id=$s->prepare($f->entity,'allocations',$f->common($en)+['invoice_id'=>$invoice,'clearing_id'=>$clearing,'amount'=>'1000'],$f->maker);$j=$s->approve($f->entity,'allocations',$id,$f->reviewer);
        $change=$a->request($f->entity,'allocations',$id,['command_key'=>(string)Str::uuid(),'reason'=>'Synthetic stale journal state correction'],$f->maker);
        app(AccountingLedger::class)->transition($f->entity,$j,'submit',$f->maker);
        $this->actingAs($f->reviewer)->postJson($root.$change.'/approve')->assertStatus(409);
        $this->assertSame('approved',DB::table('accounting_sales_allocations')->find($id)->status);$this->assertSame('draft',DB::table('accounting_source_amendments')->find($change)->status);
    }
    public function test_invalid_replacement_rolls_back_void_and_reservations_atomically():void{
        $f=new SalesLedgerFixture;config(['accounting.sales_adjustments_enabled'=>true,'accounting.source_amendments_enabled'=>true]);$s=app(AccountingSalesPosting::class);$a=app(AccountingSourceAmendments::class);$en=$f->enroll();[$invoice]=$f->invoice($en);[$clearing]=$f->clearing($en);
        $id=$s->prepare($f->entity,'allocations',$f->common($en)+['invoice_id'=>$invoice,'clearing_id'=>$clearing,'amount'=>'5130'],$f->maker);$j=$s->approve($f->entity,'allocations',$id,$f->reviewer);
        $change=$a->request($f->entity,'allocations',$id,['command_key'=>(string)Str::uuid(),'reason'=>'Synthetic invalid replacement must retain its original reservation','replacement'=>['amount'=>'6000']],$f->maker);
        $this->actingAs($f->reviewer)->postJson('/api/accounting/'.$f->entity.'/source-amendments/'.$change.'/approve')->assertUnprocessable();
        $this->assertSame('draft',DB::table('accounting_source_amendments')->find($change)->status);$this->assertSame('draft',DB::table('accounting_journals')->find($j)->status);$this->assertSame('approved',DB::table('accounting_sales_allocations')->find($id)->status);$this->assertSame(0,$s->overview($f->entity,$f->deal,$f->maker)['clearings'][0]->available_minor);
    }
    public function test_pending_invoice_replacement_retains_original_number_and_frees_only_its_unposted_authority():void{
        $f=new SalesLedgerFixture;config(['accounting.sales_adjustments_enabled'=>true,'accounting.source_amendments_enabled'=>true]);$s=app(AccountingSalesPosting::class);$a=app(AccountingSourceAmendments::class);$en=$f->enroll();$before=DB::table('invoices')->get()->toJson();
        $id=$s->prepare($f->entity,'invoices',$f->common($en)+['crm_invoice_id'=>$f->invoiceRef,'tax_version_id'=>$f->tax],$f->maker);$oldJournal=$s->approve($f->entity,'invoices',$id,$f->reviewer);$number=DB::table('accounting_sales_invoices')->find($id)->number;
        $change=$a->request($f->entity,'invoices',$id,['command_key'=>(string)Str::uuid(),'reason'=>'Synthetic wrong unposted invoice evidence correction','replacement'=>[]],$f->maker);$next=$a->approveAmendment($f->entity,$change,$f->reviewer);$f->post($s->approve($f->entity,'invoices',$next,$f->reviewer));
        $this->assertSame($number,DB::table('accounting_sales_invoices')->find($id)->number);$this->assertSame('voided',DB::table('accounting_journals')->find($oldJournal)->status);$this->assertSame(1,DB::table('accounting_outbox')->count());$this->assertSame($before,DB::table('invoices')->get()->toJson());
    }
}
