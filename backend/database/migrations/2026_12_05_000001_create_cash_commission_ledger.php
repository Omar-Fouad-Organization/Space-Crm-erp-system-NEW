<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commission_accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('deal_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('commission_id')->unique()->constrained()->restrictOnDelete();
            $t->foreignId('original_salesperson_id')->constrained('users')->restrictOnDelete();
            $t->string('currency', 3);
            $t->string('recognition_mode', 32);
            $t->string('status', 16)->default('inactive');
            $t->unsignedInteger('current_version')->default(1);
            $t->unsignedBigInteger('cutover_payment_id')->default(0);
            $t->unsignedBigInteger('cutover_adjustment_id')->default(0);
            $t->char('legacy_snapshot_sha256', 64)->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at');
            $t->unique(['id', 'deal_id'], 'commission_account_deal_identity');
        });
        Schema::create('commission_policy_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('commission_accounts')->restrictOnDelete();
            $t->unsignedInteger('version');
            $t->foreignId('salesperson_id')->constrained('users')->restrictOnDelete();
            $t->decimal('rate', 5, 2);
            $t->string('basis_rule', 40);
            foreach (['commissionable_basis', 'gross_contract', 'vat', 'approved_ceiling', 'allocation_pool', 'allocation_cash_basis'] as $field) {
                $t->decimal($field, 18, 2);
            }
            $t->foreignId('workflow_request_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $t->text('reason');
            $t->timestamp('effective_at');
            $t->timestamp('created_at');
            $t->unique(['account_id', 'version']);
            $t->unique(['account_id', 'id'], 'commission_version_account_identity');
            $t->unique(['id', 'salesperson_id'], 'commission_version_employee_identity');
        });
        Schema::create('commission_actions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('deal_id')->constrained()->restrictOnDelete();
            $t->foreignId('account_id')->nullable()->constrained('commission_accounts')->restrictOnDelete();
            $t->foreignId('target_account_id')->nullable()->constrained('commission_accounts')->restrictOnDelete();
            $t->foreignId('salesperson_id')->constrained('users')->restrictOnDelete();
            $t->string('kind', 32);
            $t->decimal('amount', 18, 2)->nullable();
            $t->string('currency', 3);
            $t->json('payload');
            $t->text('reason');
            $t->uuid('idempotency_key')->unique();
            $t->char('request_sha256', 64);
            $t->char('reference_key', 64)->nullable()->unique();
            $t->string('status', 16)->default('pending');
            $t->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->text('review_note')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('created_at');
            $t->index(['account_id', 'status']);
        });
        Schema::create('commission_ledger_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('account_id')->constrained('commission_accounts')->restrictOnDelete();
            $t->foreignId('deal_id')->constrained()->restrictOnDelete();
            $t->foreignId('version_id')->constrained('commission_policy_versions')->restrictOnDelete();
            $t->foreignId('salesperson_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('payment_id')->nullable()->constrained('payments')->restrictOnDelete();
            $t->foreignId('workflow_request_id')->nullable()->constrained()->restrictOnDelete();
            $t->foreignId('source_entry_id')->nullable()->constrained('commission_ledger_entries')->restrictOnDelete();
            $t->foreignUuid('action_id')->nullable()->constrained('commission_actions')->restrictOnDelete();
            $t->string('kind', 32);
            $t->string('currency', 3);
            foreach (['potential_delta', 'earned_delta', 'approved_delta', 'cash_paid_delta', 'offset_paid_delta', 'cash_recovered_delta', 'offset_recovered_delta'] as $field) {
                $t->decimal($field, 18, 2)->default(0);
            }
            $t->decimal('receipt_cash_basis', 18, 2)->nullable();
            $t->decimal('precutover_refunds', 18, 2)->default(0);
            $t->string('event_key', 191)->unique();
            $t->text('reason');
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->date('effective_date');
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamp('created_at');
            $t->index(['salesperson_id', 'currency', 'effective_date'], 'commission_employee_statement');
            $t->index(['account_id', 'source_entry_id'], 'commission_source_lot');
            $t->foreign(['account_id', 'deal_id'], 'commission_entry_account_deal')->references(['id', 'deal_id'])->on('commission_accounts')->restrictOnDelete();
            $t->foreign(['account_id', 'version_id'], 'commission_entry_account_version')->references(['account_id', 'id'])->on('commission_policy_versions')->restrictOnDelete();
            $t->foreign(['version_id', 'salesperson_id'], 'commission_entry_version_employee')->references(['id', 'salesperson_id'])->on('commission_policy_versions')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE commission_ledger_entries ADD CONSTRAINT commission_cash_nonnegative CHECK (cash_paid_delta >= 0 AND offset_paid_delta >= 0 AND cash_recovered_delta >= 0 AND offset_recovered_delta >= 0)');
        foreach (['commission_ledger_entries', 'commission_policy_versions'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                DB::unprepared('CREATE TRIGGER '.$table.'_immutable_'.strtolower($operation).' BEFORE '.$operation.' ON '.$table." FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Commission history is immutable; append a reviewed correction'");
            }
        }
    }

    public function down(): void
    {
        foreach (['commission_ledger_entries', 'commission_actions', 'commission_policy_versions', 'commission_accounts'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Preserve populated commission history; disable policy and use a reviewed roll-forward.');
            }
        }
        foreach (['commission_ledger_entries', 'commission_policy_versions'] as $table) {
            foreach (['update', 'delete'] as $operation) {
                DB::unprepared('DROP TRIGGER IF EXISTS '.$table.'_immutable_'.$operation);
            }
        }
        Schema::dropIfExists('commission_ledger_entries');
        Schema::dropIfExists('commission_actions');
        Schema::dropIfExists('commission_policy_versions');
        Schema::dropIfExists('commission_accounts');
    }
};
