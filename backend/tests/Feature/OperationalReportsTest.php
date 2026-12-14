<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccountingSalesPosting;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\{AdjustedCustomerOpeningFixture, JointOpeningFixture, SalesLedgerFixture};
use Tests\TestCase;

class OperationalReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_bootstrap_requires_an_explicit_administrator_and_leaves_existing_accounts_alone(): void
    {
        $environment = $_ENV;
        $server = $_SERVER;
        try {
            $_ENV['CRM_ADMIN_PASSWORD'] = $_SERVER['CRM_ADMIN_PASSWORD'] = Str::random(32);
            foreach (['', 'invalid'] as $email) {
                $_ENV['CRM_ADMIN_EMAIL'] = $_SERVER['CRM_ADMIN_EMAIL'] = $email;
                try {
                    (new DatabaseSeeder)->run();
                    $this->fail('Seeding without an administrator email must be refused.');
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('CRM_ADMIN_EMAIL', $e->getMessage());
                }
                $this->assertDatabaseCount('users', 0);
            }
            $_ENV['CRM_ADMIN_EMAIL'] = $_SERVER['CRM_ADMIN_EMAIL'] = 'explicit@example.test';
            (new DatabaseSeeder)->run();
            $_ENV['CRM_ADMIN_EMAIL'] = $_SERVER['CRM_ADMIN_EMAIL'] = 'different@example.test';
            (new DatabaseSeeder)->run();
            $this->assertDatabaseHas('users', ['email' => 'explicit@example.test', 'role' => 'super_admin']);
            $this->assertDatabaseCount('users', 1);
            $this->assertDatabaseCount('settings', 1);
        } finally {
            $_ENV = $environment;
            $_SERVER = $server;
        }
    }

    public function test_settings_work_without_installing_sample_data(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        $this->actingAs($admin)->getJson('/api/metadata')->assertOk()
            ->assertJsonPath('settings.currency', 'EGP');
        $this->assertDatabaseCount('settings', 0);
        foreach (['USD', 'EUR'] as $currency) {
            $this->putJson('/api/settings', ['company_name' => 'Independent organization', 'currency' => $currency])
                ->assertOk()->assertJsonPath('data.currency', $currency);
            $this->getJson('/api/metadata')->assertJsonPath('settings.currency', $currency);
        }
        $this->assertDatabaseCount('settings', 1);
        $this->assertDatabaseCount('deals', 0);
        $this->assertDatabaseCount('clients', 0);
    }

    public function test_unposted_and_posted_cash_returns_reconcile_across_reports_without_bank_fees(): void
    {
        $this->travelTo(now()->parse('2026-12-10 12:00:00'));
        $f = new SalesLedgerFixture;
        config(['accounting.sales_adjustments_enabled' => true, 'accounting.chargebacks_enabled' => true]);
        $service = app(AccountingSalesPosting::class);
        $enrollment = $f->enroll();
        $f->invoice($enrollment);
        [$clearing] = $f->clearing($enrollment, $f->payment('10260'));
        $auth = $service->prepare($f->entity, 'refund_authorizations', $f->common($enrollment) + [
            'clearing_id' => $clearing, 'amount' => '2280', 'refund_account_id' => $f->accounts['2310'],
        ], $f->maker);
        $f->post($service->approve($f->entity, 'refund_authorizations', $auth, $f->reviewer));
        $refund = $service->prepare($f->entity, 'refunds', $f->common($enrollment) + [
            'authorization_id' => $auth, 'amount' => '2280', 'executed_on' => '2026-12-08',
            'execution_reference' => 'SYNTH-REFUND-1', 'evidence_reference' => 'Synthetic bank execution evidence',
        ], $f->maker);
        $journal = $service->approve($f->entity, 'refunds', $refund, $f->reviewer);
        $this->actingAs($f->maker)->getJson('/api/workspace/cash-movements')->assertOk()->assertJsonCount(1, 'data');
        $f->post($journal);
        $reversal = $service->prepare($f->entity, 'chargebacks', $f->common($enrollment) + [
            'clearing_id' => $clearing, 'amount' => '1140', 'fee_amount' => '50', 'fee_account_id' => $f->accounts['5310'],
            'reversed_on' => '2026-12-08', 'reversal_reference' => 'SYNTH-REVERSAL-1', 'evidence_reference' => 'Synthetic provider reversal evidence',
        ], $f->maker);
        $f->post($service->approve($f->entity, 'chargebacks', $reversal, $f->reviewer));
        $this->getJson('/api/workspace/cash-movements')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonFragment(['amount' => '-2280.00'])->assertJsonFragment(['amount' => '-1140.00']);
        $this->getJson('/api/workspace/finance?days=3&currency=EGP')->assertOk()
            ->assertJsonPath('metrics.payments_collected', '6840.00')->assertJsonPath('metrics.payments_pending', '3420.00');
        $this->getJson('/api/workspace/finance?days=2&currency=EGP')->assertOk()
            ->assertJsonPath('metrics.payments_collected', '0.00');
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('totals.0.received', '6840.00');
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_historical_workflow_and_its_accounting_import_count_only_once(): void
    {
        $f = new AdjustedCustomerOpeningFixture;
        $f->adopt();
        $this->travelTo(now()->parse('2026-12-10 12:00:00'));
        $this->actingAs($f->maker)->getJson('/api/workspace/cash-movements')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['amount' => '-1140.00', 'paid_date' => '2026-12-04']);
        $this->getJson('/api/workspace/finance?days=10&currency=EGP')->assertOk()
            ->assertJsonPath('metrics.payments_collected', '2280.00');
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('totals.0.received', '2280.00');
    }

    public function test_posted_supplementary_debits_increase_obligations_without_rewriting_contracts(): void
    {
        $f = new JointOpeningFixture;
        $opening = $f->jointAdopt();
        config(['accounting.debit_notes_enabled' => true, 'accounting.post_invoice_prices_enabled' => true, 'accounting.prospective_policies_enabled' => true]);
        $service = app(AccountingSalesPosting::class);
        $debit = $service->prepare($f->entity, 'debit_notes', [
            ...$f->common($opening['enrollment']), 'document_date' => '2026-12-09', 'accounting_date' => '2026-12-09',
            'invoice_id' => $opening['invoice'], 'tax_version_id' => $f->tax, 'amount' => '1140',
            'debit_reference' => 'SYNTH-DEBIT-'.Str::uuid(), 'evidence_reference' => 'Synthetic signed additional consideration evidence',
        ], $f->maker);
        $journal = $service->approve($f->entity, 'debit_notes', $debit, $f->reviewer);
        $this->actingAs($f->maker)->getJson('/api/workspace/finance?currency=EGP')->assertOk()
            ->assertJsonPath('metrics.payments_pending', '6840.00');
        $f->post($journal);
        $this->getJson('/api/workspace/finance?currency=EGP')->assertOk()
            ->assertJsonPath('metrics.payments_pending', '7980.00')->assertJsonPath('metrics.collection_rate', 30);
        $this->getJson('/api/workspace/collections')->assertOk()->assertJsonPath('data.0.deal_outstanding', '7980.00');
        $this->getJson('/api/workspace/profitability')->assertOk()->assertJsonPath('data.0.sales', '11400.00');
        $this->assertDatabaseHas('deals', ['id' => $f->deal, 'amount' => '10260.00']);
    }
}
