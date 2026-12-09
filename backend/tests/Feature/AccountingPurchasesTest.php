<?php
namespace Tests\Feature;
use App\Services\{AccountingOperations,AccountingPurchases,AccountingLedger};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PurchasingFixture;
use Tests\TestCase;

class AccountingPurchasesTest extends TestCase
{
    use RefreshDatabase;
    public function test_advance_100k_invoice_150k_allocation_leaves_50k_then_payment_does_not_expense_twice():void
    {
        $f=new PurchasingFixture;$order=$f->order();$advance=$f->source('advance',['party_id'=>$f->supplier,'amount'=>'100000','execution_reference'=>'SYNTH-ADVANCE-100K']);$invoice=$f->purchaseInvoice($order);$f->source('allocation',['invoice_id'=>$invoice,'advance_id'=>$advance,'amount'=>'100000']);
        $this->assertSame(5000000,app(AccountingPurchases::class)->invoiceAvailable($f->entity,DB::table('accounting_operations')->find($invoice)));$f->source('payment',['invoice_id'=>$invoice,'amount'=>'50000','execution_reference'=>'SYNTH-BALANCE-50K']);$tb=app(AccountingLedger::class)->trialBalance($f->entity,$f->maker);$balances=collect($tb['data'])->pluck('balance','code');$this->assertSame('150000.00',$balances['P5900']);$this->assertSame('0.00',$balances['210S']);$this->assertSame('0.00',$balances['130S']);$this->assertTrue($tb['balanced']);
        $gl=DB::table('accounting_operation_entries')->selectRaw('SUM(CAST(debit_minor AS SIGNED)-CAST(credit_minor AS SIGNED)) AS n')->first()->n;$this->assertSame(0,(int)$gl);
    }
    public function test_partial_acceptance_invoice_matching_duplicate_identity_and_oversettlement_are_rejected():void
    {
        $f=new PurchasingFixture;$order=$f->order();$invoice=$f->purchaseInvoice($order,'1');$header=$f->header(['order_id'=>$order,'items'=>[['key'=>'HALL','quantity'=>'3']]]);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/operations/purchases/acceptance',$header)->assertUnprocessable();
        $a=$f->source('acceptance',['order_id'=>$order,'items'=>[['key'=>'HALL','quantity'=>'1']]]);$bad=$f->header(['acceptance_id'=>$a,'items'=>[['key'=>'HALL','quantity'=>'1']],'supplier_invoice_number'=>'SYNTH-SUPPLIER-INVOICE','tax_version_id'=>$f->purchaseTax,'recoverable'=>false]);$this->postJson('/api/accounting/'.$f->entity.'/operations/purchases/invoice',$bad)->assertConflict();
        $this->postJson('/api/accounting/'.$f->entity.'/operations/purchases/payment',$f->header(['invoice_id'=>$invoice,'amount'=>'50001','execution_reference'=>'SYNTH-OVERPAYMENT']))->assertUnprocessable();$this->assertSame(5000000,app(AccountingPurchases::class)->invoiceAvailable($f->entity,DB::table('accounting_operations')->find($invoice)));
    }
    public function test_paid_credit_creates_supplier_advance_then_actual_refund_is_separate_and_uses_original_tax():void
    {
        $f=new PurchasingFixture;$invoice=$f->purchaseInvoice($f->order());$f->source('payment',['invoice_id'=>$invoice,'amount'=>'150000','execution_reference'=>'SYNTH-PAID-INVOICE']);$credit=$f->source('credit',['invoice_id'=>$invoice,'amount'=>'50000']);$r=DB::table('accounting_operations')->find($credit);$this->assertSame(5000000,json_decode($r->plan,true)['to_advance_minor']);$this->assertSame(0,DB::table('accounting_operations')->where('kind','refund')->count());$f->source('refund',['advance_id'=>$credit,'amount'=>'50000','execution_reference'=>'SYNTH-SUPPLIER-REFUND']);$this->assertSame(0,app(AccountingPurchases::class)->advanceAvailable($f->entity,$r));$this->assertTrue(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['balanced']);
    }
    public function test_refundable_deposit_and_retention_are_not_rental_expense_or_refund_revenue():void
    {
        $f=new PurchasingFixture;$id=$f->source('deposit',['party_id'=>$f->supplier,'amount'=>'10000','deposit_account_id'=>$f->accounts['130D'],'execution_reference'=>'SYNTH-HALL-DEPOSIT']);$f->source('deposit_refund',['deposit_id'=>$id,'amount'=>'9000','execution_reference'=>'SYNTH-RETURNED-DEPOSIT']);$f->source('deposit_retention',['deposit_id'=>$id,'amount'=>'1000','expense_account_id'=>$f->accounts['P5900']]);$b=collect(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['data'])->pluck('balance','code');$this->assertSame('0.00',$b['130D']);$this->assertSame('1000.00',$b['P5900']);$this->assertSame('-1000.00',$b['1010']);
    }
    public function test_rejected_and_unposted_voided_evidence_remain_and_numbers_cannot_be_reused():void
    {
        $f=new PurchasingFixture;$input=$f->header(['party_id'=>$f->supplier,'amount'=>'1000','execution_reference'=>'SYNTH-UNPOSTED-ADVANCE']);$s=app(AccountingOperations::class);$id=$s->prepare($f->entity,'purchases','advance',$input,$f->maker);$s->review($f->entity,$id,['decision'=>'approved','review_note'=>'Synthetic owner approval before actual posting'],$f->reviewer);$void=$f->source('void',['source_id'=>$id]);$this->assertSame('voided',DB::table('accounting_operations')->find($id)->status);$this->assertSame('voided',DB::table('accounting_journals')->find(DB::table('accounting_operations')->find($id)->journal_id)->status);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/operations/purchases/advance',[...$input,'command_key'=>(string)Str::uuid()])->assertConflict();
    }
    public function test_authorization_independence_scope_gates_and_immutable_sources():void
    {
        $f=new PurchasingFixture;$id=$f->prepareSource('request',['estimate'=>'1000','description'=>'Synthetic request scope test','budget_reference'=>'SYNTH-BUDGET']);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/operations/'.$id.'/review',['decision'=>'approved','review_note'=>'Synthetic forbidden self approval'])->assertForbidden();
        $reader=\App\Models\User::factory()->create(['role'=>'sales','status'=>'active']);$this->actingAs($reader)->getJson('/api/accounting/'.$f->entity.'/operations/purchases')->assertForbidden();config(['accounting.operations_enabled'=>false]);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/operations/purchases/request',$f->header(['estimate'=>'1000','description'=>'Synthetic disabled source','budget_reference'=>'SYNTH-BUDGET']))->assertServiceUnavailable();
        try{DB::table('accounting_operations')->where('id',$id)->update(['reason'=>'tampered']);$this->fail('Source changed');}catch(\Illuminate\Database\QueryException $e){$this->assertStringContainsString('45000',$e->getMessage());}
    }
    public function test_draft_void_and_linked_replacement_retain_internal_numbers_and_allow_one_actual_execution():void
    {
        $f=new PurchasingFixture;$s=app(AccountingOperations::class);$input=$f->header(['party_id'=>$f->supplier,'amount'=>'1000','execution_reference'=>'SYNTH-RETAINED-EXECUTION']);$id=$s->prepare($f->entity,'purchases','advance',$input,$f->maker);$f->source('void',['source_id'=>$id]);$this->assertSame('voided',DB::table('accounting_operations')->find($id)->status);
        $replacement=[...$input,'command_key'=>(string)Str::uuid(),'reference'=>'SYNTH-REPLACEMENT-'.Str::uuid(),'replaces_id'=>$id];$new=$s->prepare($f->entity,'purchases','advance',$replacement,$f->maker);$f->approveSource($new);$this->assertSame($id,DB::table('accounting_operations')->find($new)->replaces_id);$this->assertSame(1,DB::table('accounting_operations')->where('kind','advance')->where('status','approved')->count());
    }
    public function test_discrepancy_requires_its_own_review_and_exact_original_item_association():void
    {
        $f=new PurchasingFixture;$a=$f->source('acceptance',['order_id'=>$f->order(),'items'=>[['key'=>'HALL','quantity'=>'1']]]);$d=$f->source('discrepancy',['acceptance_id'=>$a,'unit_prices'=>['HALL'=>'55000']]);$id=$f->source('invoice',['acceptance_id'=>$a,'items'=>[['key'=>'HALL','quantity'=>'1']],'supplier_invoice_number'=>'SYNTH-DISCREPANCY','tax_version_id'=>$f->purchaseTax,'recoverable'=>false,'discrepancy_id'=>$d]);$this->assertSame(5500000,json_decode(DB::table('accounting_operations')->find($id)->plan,true)['gross_minor']);
        $this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/operations/purchases/discrepancy',$f->header(['acceptance_id'=>$a,'unit_prices'=>['UNKNOWN'=>'55000']]))->assertUnprocessable();
    }
    public function test_direct_expense_uses_reviewed_recoverability_and_does_not_create_supplier_payable():void
    {
        $f=new PurchasingFixture;$g=app(\App\Services\AccountingGovernance::class);$tax=$g->taxDraft($f->entity,['code'=>'SYNTH_RECOVERABLE','name'=>'Synthetic input tax','treatment'=>'standard','rate'=>'14','input_recoverable'=>true,'effective_from'=>'2026-01-01','change_reason'=>'Synthetic configured test input recoverability, not statutory advice'],$f->maker);$g->approve($f->entity,$tax,'tax',$f->reviewer);
        $f->source('direct_expense',['party_id'=>$f->supplier,'supplier_invoice_number'=>'SYNTH-DIRECT','net'=>'1000','tax_version_id'=>$tax,'recoverable'=>true,'expense_account_id'=>$f->accounts['P5900'],'execution_reference'=>'SYNTH-DIRECT-ACTUAL']);$b=collect(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['data'])->pluck('balance','code');$this->assertSame('1000.00',$b['P5900']);$this->assertSame('140.00',$b['120V']);$this->assertSame('-1140.00',$b['1010']);$this->assertFalse($b->has('210S'));
    }
    public function test_partial_credit_rounding_never_reverses_more_than_each_original_cost_line():void
    {
        $f=new PurchasingFixture;$other=app(AccountingLedger::class)->configure($f->entity,'accounts',['code'=>'P5901','name'=>'Synthetic second cost','type'=>'expense','normal_balance'=>'debit','posting'=>true],$f->maker);$request=$f->source('request',['estimate'=>'0.03','description'=>'Synthetic rounding boundary','budget_reference'=>'SYNTH-ROUNDING']);$quote=$f->source('quotation',['request_id'=>$request,'party_id'=>$f->supplier,'net'=>'0.03']);$order=$f->source('order',['quotation_id'=>$quote,'items'=>[['key'=>'A','description'=>'Synthetic item A','quantity'=>'1','unit_net'=>'0.01','classification'=>'expense','account_id'=>$f->accounts['P5900']],['key'=>'B','description'=>'Synthetic item B','quantity'=>'1','unit_net'=>'0.02','classification'=>'expense','account_id'=>$other]]]);$a=$f->source('acceptance',['order_id'=>$order,'items'=>[['key'=>'A','quantity'=>'1'],['key'=>'B','quantity'=>'1']]]);$invoice=$f->source('invoice',['acceptance_id'=>$a,'items'=>[['key'=>'A','quantity'=>'1'],['key'=>'B','quantity'=>'1']],'supplier_invoice_number'=>'SYNTH-CENT-ROUNDING','tax_version_id'=>$f->purchaseTax,'recoverable'=>false]);for($n=0;$n<3;$n++)$f->source('credit',['invoice_id'=>$invoice,'amount'=>'0.01']);$b=collect(app(AccountingLedger::class)->trialBalance($f->entity,$f->maker)['data'])->pluck('balance','code');$this->assertSame('0.00',$b['P5900']);$this->assertSame('0.00',$b['P5901']);$this->assertSame('0.00',$b['210S']);
    }
    public function test_posted_supplier_control_report_is_readable_when_disabled_and_manual_bypass_is_rejected():void
    {
        $f=new PurchasingFixture;$invoice=$f->purchaseInvoice($f->order());$s=app(AccountingOperations::class);$view=$s->overview($f->entity,'purchases',$f->maker);$balance=collect($view['supplier_balances'])->firstWhere('code','210S');$this->assertSame('-150000.00',$balance->balance);$this->assertGreaterThan(0,$view['total']);$this->assertNotEmpty($s->sourceView($f->entity,$invoice,$f->maker)['details']);
        $r=DB::table('accounting_operations')->find($invoice);$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/journals/'.$r->journal_id.'/reversal',['command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','reason'=>'Synthetic forbidden manual supplier reversal'])->assertUnprocessable();config(['accounting.operations_enabled'=>false]);$this->assertFalse($s->overview($f->entity,'purchases',$f->maker)['enabled']);$this->assertSame('-150000.00',collect($s->overview($f->entity,'purchases',$f->maker)['supplier_balances'])->firstWhere('code','210S')->balance);
    }
    public function test_supplier_can_be_explicitly_shared_with_another_exhibition_without_duplicating_identity():void
    {
        $f=new PurchasingFixture;$expo=app(\App\Services\CrmService::class)->save('exhibitions',['name'=>'Synthetic second purchasing event','start_date'=>'2027-02-01','end_date'=>'2027-02-03','location'=>'Synthetic venue','currency'=>'EGP','status'=>'planning'],$f->maker)['id'];$s=app(AccountingOperations::class);$id=$s->prepare($f->entity,'purchases','supplier_scope',[...$f->header(['party_id'=>$f->supplier]),'exhibition_id'=>$expo],$f->maker);$f->approveSource($id);$this->assertSame(1,DB::table('accounting_operating_parties')->count());$this->assertSame(2,DB::table('accounting_party_exhibitions')->where('party_id',$f->supplier)->count());
    }
    public function test_approved_lookup_contract_and_revoked_preparer_are_enforced_for_nonposting_documents():void
    {
        $f=new PurchasingFixture;$s=app(AccountingOperations::class);$request=$f->source('request',['estimate'=>'1000','description'=>'Synthetic approved lookup contract','budget_reference'=>'SYNTH-LOOKUP']);
        $lookup=collect($s->overview($f->entity,'purchases',$f->maker)['lookups'])->firstWhere('id',$request);$this->assertSame('approved',$lookup->status);$this->assertSame('request',$lookup->kind);
        $id=$f->prepareSource('request',['estimate'=>'2000','description'=>'Synthetic revoked preparer source','budget_reference'=>'SYNTH-REVOKED']);
        $f->maker->forceFill(['role'=>'finance','auth_version'=>$f->maker->auth_version+1])->save();$f->maker->refresh();$this->assertSame('finance',$f->maker->role);
        app(AccountingLedger::class)->membership($f->entity,['user_id'=>$f->maker->id,'access'=>false,'reason'=>'Synthetic revoked preparer before source approval'],$f->reviewer);
        $this->actingAs($f->reviewer)->postJson('/api/accounting/'.$f->entity.'/operations/'.$id.'/review',['decision'=>'approved','review_note'=>'Synthetic independent review must recheck original maker'])->assertNotFound();
        $this->assertSame('draft',DB::table('accounting_operations')->find($id)->status);$this->assertNull(DB::table('accounting_operations')->find($id)->journal_id);
    }
    public function test_payment_permission_denial_is_enforced_even_with_general_preparation_and_posting_permissions():void
    {
        $f=new PurchasingFixture;$user=\App\Models\User::factory()->create(['role'=>'finance','status'=>'active','all_exhibitions'=>true,'record_scope'=>'all']);app(AccountingLedger::class)->membership($f->entity,['user_id'=>$user->id,'access'=>true,'reason'=>'Synthetic explicit finance entity membership'],$f->maker);DB::table('user_permission_overrides')->insert(['user_id'=>$user->id,'permission'=>'accounting.purchases_pay','allowed'=>false,'granted_by'=>$f->reviewer->id,'created_at'=>now(),'updated_at'=>now()]);
        $user->increment('auth_version');$user->refresh();
        $this->actingAs($user)->postJson('/api/accounting/'.$f->entity.'/operations/purchases/advance',$f->header(['party_id'=>$f->supplier,'amount'=>'1000','execution_reference'=>'SYNTH-FORBIDDEN-PAYMENT']))->assertForbidden();$this->assertSame(0,DB::table('accounting_operations')->where('kind','advance')->count());
    }
}
