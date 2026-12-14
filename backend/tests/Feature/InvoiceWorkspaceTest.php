<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CrmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\B2BFixture;
use Tests\TestCase;

class InvoiceWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_generated_references_skip_legacy_numbers_and_survive_edits(): void
    {
        $f = B2BFixture::create();
        $this->actingAs($f['user']);
        $fields = ['deal_id'=>DB::table('deals')->where('exhibition_id',$f['event'])->value('id'), 'due_date'=>'2027-01-01'];
        $first = [...$fields, 'request_key'=>(string)\Illuminate\Support\Str::uuid()];
        $legacy = $this->postJson('/api/records/invoices', $first)->assertCreated()->json('data');
        $this->postJson('/api/records/invoices', $first)->assertCreated()->assertJsonPath('data.id', $legacy['id']);
        $this->postJson('/api/records/invoices', [...$first,'notes'=>'Different intent'])->assertConflict();
        $this->assertDatabaseCount('invoices', 1);
        $occupied = sprintf('INV-%s-%06d',now()->format('Y'),$legacy['id']+1);
        DB::table('invoices')->where('id',$legacy['id'])->update(['name'=>$occupied]);
        $payload = [...$fields,'name'=>'MANUAL','attributes'=>['name'=>'FORGED']];
        $next = $this->postJson('/api/records/invoices',$payload)->assertCreated()->json('data');
        $this->assertSame(sprintf('INV-%s-%06d',now()->format('Y'),$next['id']+1),$next['name']);
        $this->putJson('/api/records/invoices/'.$next['id'],[...$fields,'name'=>'RENAMED','notes'=>'Updated'])
            ->assertOk()->assertJsonPath('data.name',$next['name']);
        $this->assertDatabaseHas('invoices',['id'=>$legacy['id'],'name'=>$occupied]);
        $this->assertDatabaseMissing('invoices',['name'=>'MANUAL']);
    }

    public function test_invoice_links_and_balances_use_the_existing_deal_and_reviewed_accounting_records(): void
    {
        $f = B2BFixture::create(); $owner = $f['user'];
        $deal = DB::table('deals')->where('exhibition_id', $f['event'])->orderBy('id')->first();
        $this->actingAs($owner);
        $schedule = (object) $this->postJson('/api/records/payment_schedules', ['name'=>'SYNTHETIC installment',
            'deal_id'=>$deal->id,'amount'=>'1000','due_date'=>'2027-01-01'])->assertCreated()->json('data');
        $invoice = $this->postJson('/api/records/invoices', ['deal_id'=>$deal->id,
            'due_date'=>'2027-01-01','amount'=>'1.00','currency'=>'USD','status'=>'paid'])->assertCreated()->json('data');
        $this->assertSame(sprintf('INV-%s-%06d', now()->format('Y'), $invoice['id']), $invoice['name']);
        $this->assertSame('1000.00', $invoice['amount']); $this->assertSame('EGP', $invoice['currency']);
        $this->assertSame('outstanding', $invoice['status']);
        $this->assertEquals($deal->client_id, $invoice['client_id']); $this->assertEquals($f['event'], $invoice['exhibition_id']);
        $payment = $this->postJson('/api/records/payments', ['name'=>'SYNTHETIC-RECEIPT','payment_schedule_id'=>$schedule->id,
            'amount'=>'200.50','paid_date'=>'2027-01-01','method'=>'cash'])->assertCreated()->json('data');
        $reviewer = User::factory()->create(['role'=>'super_admin','status'=>'active']);
        foreach ([['refund','50.25',['payment_id'=>$payment['id']]],['credit_note','100.00',['payment_schedule_id'=>$schedule->id]]] as [$kind,$amount,$extra]) {
            $this->actingAs($owner);
            $request = $this->postJson('/api/workspace/requests', ['kind'=>$kind,'deal_id'=>$deal->id,'amount'=>$amount,
                'reason'=>'Synthetic reviewed accounting adjustment',...$extra])->assertCreated()->json('data');
            $this->actingAs($reviewer)->postJson('/api/workspace/requests/'.$request['id'].'/review',
                ['decision'=>'approved','review_note'=>'Synthetic independent review'])->assertOk();
        }
        $this->actingAs($owner)->getJson('/api/records/invoices/'.$invoice['id'])->assertOk()
            ->assertJsonPath('data.paid_amount','150.25')->assertJsonPath('data.credit_amount','100.00')
            ->assertJsonPath('data.remaining_amount','749.75')->assertJsonPath('data.status','outstanding');
        // Legacy attributes must never replace the current financial projection.
        DB::table('invoices')->where('id',$invoice['id'])->update(['attributes'=>json_encode(['status'=>'paid','amount'=>'1.00','currency'=>'USD'])]);
        $this->getJson('/api/records/invoices?q='.$invoice['name'])->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.status','outstanding');
        $this->postJson('/api/records/payments', ['name'=>'SYNTHETIC-FINAL','payment_schedule_id'=>$schedule->id,
            'amount'=>'749.75','paid_date'=>'2027-01-01','method'=>'bank_transfer'])->assertCreated();
        $this->getJson('/api/records/invoices/'.$invoice['id'])->assertOk()->assertJsonPath('data.status','paid')->assertJsonPath('data.remaining_amount','0.00');
        $this->postJson('/api/records/invoices', ['name'=>$invoice['name'],'deal_id'=>$deal->id,'due_date'=>'2027-01-01'])->assertUnprocessable();
        $this->deleteJson('/api/records/invoices/'.$invoice['id'])->assertForbidden();
    }

    private function reader(array $f, bool $clientAccess): User
    {
        $user = User::factory()->create(['role'=>'support','status'=>'active','authorization_scoped'=>true,'record_scope'=>'all']);
        DB::table('exhibition_user')->insert(['user_id'=>$user->id,'exhibition_id'=>$f['event'],'granted_by'=>$f['user']->id]);
        foreach (['invoices.view','financial.fields.view','deals.view','exhibitions.view',...($clientAccess?['clients.view']:[])] as $permission) {
            DB::table('user_permission_overrides')->insert(['user_id'=>$user->id,'permission'=>$permission,'allowed'=>true,'granted_by'=>$f['user']->id]);
        }
        if (!$clientAccess) DB::table('user_permission_overrides')->insert(['user_id'=>$user->id,'permission'=>'clients.view','allowed'=>false,'granted_by'=>$f['user']->id]);
        return $user;
    }

    public function test_invoice_readers_cannot_create_or_read_another_event_and_derived_links_do_not_bypass_permissions(): void
    {
        $f = B2BFixture::create(); $crm=app(CrmService::class); $deal=DB::table('deals')->where('exhibition_id',$f['event'])->first();
        $invoice=$crm->save('invoices',['name'=>'SYNTHETIC scoped invoice','deal_id'=>$deal->id,'due_date'=>'2027-01-01'],$f['user']);
        $other=$crm->save('exhibitions',['name'=>'SYNTHETIC other event','start_date'=>'2027-02-01','end_date'=>'2027-02-02','location'=>'Synthetic','currency'=>'USD','status'=>'planning'],$f['user']);
        $otherDeal=DB::table('deals')->insertGetId(['name'=>'SYNTHETIC other deal','exhibition_id'=>$other['id'],'client_id'=>$deal->client_id,
            'type'=>'booth','salesperson_id'=>$f['user']->id,'amount'=>'1000','currency'=>'USD','status'=>'talking','commission_percentage'=>'0','created_by'=>$f['user']->id]);
        $otherInvoice=$crm->save('invoices',['name'=>'SYNTHETIC hidden invoice','deal_id'=>$otherDeal,'due_date'=>'2027-01-01'],$f['user']);
        $this->actingAs($this->reader($f,true))->getJson('/api/records/invoices')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$invoice['id']);
        $this->getJson('/api/records/invoices/'.$otherInvoice['id'])->assertNotFound();
        $this->postJson('/api/records/invoices',['name'=>'SYNTHETIC forbidden','deal_id'=>$deal->id,'due_date'=>'2027-01-01'])->assertForbidden();
        DB::table('invoices')->where('id',$invoice['id'])->update(['attributes'=>json_encode(['client_id'=>$deal->client_id,
            'client_id_label'=>'SYNTHETIC stale private client','exhibition_id'=>$other['id'],'exhibition_id_label'=>'SYNTHETIC stale event'])]);
        $this->actingAs($this->reader($f,false))->getJson('/api/records/invoices/'.$invoice['id'])->assertOk()
            ->assertJsonMissingPath('data.client_id')->assertJsonMissingPath('data.client_id_label');
        $this->actingAs(User::factory()->create(['role'=>'support','status'=>'active']))->getJson('/api/records/invoices')->assertForbidden();
    }
}
