<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = ['accounting_employee_entries', 'accounting_commission_posts', 'accounting_commission_effects', 'accounting_sales_commission_profiles',
        'accounting_sales_refunds', 'accounting_refund_authorizations', 'accounting_credit_releases', 'accounting_sales_credit_notes'];

    public function up(): void
    {
        $logging = DB::selectOne('SELECT @@log_bin AS enabled, @@log_bin_trust_function_creators AS trusted');
        if ($logging->enabled && !$logging->trusted) {
            $grants = implode(' ', array_map(fn ($r) => implode(' ', (array) $r), DB::select('SHOW GRANTS')));
            if (!preg_match('/(ALL PRIVILEGES ON \*\.\*|\bSUPER\b)/i', $grants)) { throw new RuntimeException('Reviewed trigger privileges are required before adjustment DDL.'); }
        }
        Schema::table('commission_ledger_entries', function (Blueprint $t) { $t->decimal('sales_cash_delta', 18, 2)->default(0); $t->decimal('sales_credit_delta', 18, 2)->default(0); });
        Schema::create('accounting_sales_credit_notes', function (Blueprint $t) {
            $this->source($t); $t->unsignedBigInteger('invoice_id'); $t->unsignedBigInteger('gross_minor'); $t->unsignedBigInteger('net_minor');
            $t->unsignedBigInteger('vat_minor'); $t->unsignedBigInteger('to_ar_minor'); $t->unsignedBigInteger('to_advance_minor'); $t->json('release_snapshot');
            $t->foreign(['entity_id', 'invoice_id'], 'credit_original_invoice')->references(['entity_id', 'id'])->on('accounting_sales_invoices')->restrictOnDelete();
        });
        Schema::create('accounting_credit_releases', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('entity_id'); $t->unsignedBigInteger('credit_note_id'); $t->unsignedBigInteger('allocation_id');
            $t->unsignedBigInteger('clearing_id'); $t->unsignedBigInteger('gross_minor');
            $t->foreign(['entity_id', 'credit_note_id'], 'release_credit')->references(['entity_id', 'id'])->on('accounting_sales_credit_notes')->restrictOnDelete();
            $t->foreign(['entity_id', 'allocation_id'], 'release_allocation')->references(['entity_id', 'id'])->on('accounting_sales_allocations')->restrictOnDelete();
            $t->foreign(['entity_id', 'clearing_id'], 'release_clearing')->references(['entity_id', 'id'])->on('accounting_sales_clearings')->restrictOnDelete();
            $t->unique(['credit_note_id', 'allocation_id']);
        });
        Schema::create('accounting_refund_authorizations', function (Blueprint $t) {
            $this->source($t); $t->unsignedBigInteger('clearing_id'); $t->unsignedBigInteger('gross_minor'); $t->unsignedBigInteger('refund_account_id');
            $t->foreign(['entity_id', 'clearing_id'], 'refund_authority_clearing')->references(['entity_id', 'id'])->on('accounting_sales_clearings')->restrictOnDelete();
            $t->foreign(['entity_id', 'refund_account_id'], 'refund_liability_account')->references(['entity_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
        });
        Schema::create('accounting_sales_refunds', function (Blueprint $t) {
            $this->source($t); $t->unsignedBigInteger('authorization_id'); $t->unsignedBigInteger('gross_minor');
            $t->date('executed_on'); $t->string('execution_reference', 191); $t->text('evidence_reference');
            $t->foreign(['entity_id', 'authorization_id'], 'executed_refund_authority')->references(['entity_id', 'id'])->on('accounting_refund_authorizations')->restrictOnDelete();
            $t->unique(['entity_id', 'execution_reference'], 'executed_refund_reference');
        });
        Schema::create('accounting_sales_commission_profiles', function (Blueprint $t) {
            $this->source($t, false);
            foreach (['cost', 'payable', 'recovery'] as $a) {
                $t->unsignedBigInteger($a.'_account_id'); $t->foreign(['entity_id', $a.'_account_id'], 'commission_profile_'.$a)->references(['entity_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
            }
            $t->string('cost_treatment', 30); $t->foreignId('commission_account_id')->nullable()->constrained('commission_accounts', indexName: 'source_commission_account_fk')->restrictOnDelete();
            $t->foreignId('commission_version_id')->nullable()->constrained('commission_policy_versions', indexName: 'source_commission_version_fk')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE accounting_sales_commission_profiles ADD active_enrollment_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status='approved' THEN enrollment_id ELSE NULL END) STORED, ADD UNIQUE KEY commission_profile_authority (active_enrollment_id)");
        Schema::create('accounting_commission_effects', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('entity_id'); $t->unsignedBigInteger('enrollment_id');
            $t->foreign(['entity_id', 'enrollment_id'], 'commission_effect_enrollment')->references(['entity_id', 'id'])->on('accounting_sales_enrollments')->restrictOnDelete();
            $t->foreignId('commission_entry_id')->unique()->constrained('commission_ledger_entries')->restrictOnDelete();
            $t->json('lines'); $t->date('effective_date'); $t->timestamp('created_at'); $t->unique(['entity_id', 'id']);
        });
        Schema::create('accounting_commission_posts', function (Blueprint $t) {
            $this->source($t); $t->unsignedBigInteger('effect_id');
            $t->foreign(['entity_id', 'effect_id'], 'commission_post_effect')->references(['entity_id', 'id'])->on('accounting_commission_effects')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE accounting_commission_posts ADD posted_effect_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status='approved' THEN effect_id ELSE NULL END) STORED, ADD UNIQUE KEY commission_effect_booking (posted_effect_id)");
        Schema::create('accounting_employee_entries', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('entity_id'); $t->unsignedBigInteger('event_id'); $t->unsignedBigInteger('journal_id');
            $t->unsignedBigInteger('journal_line_id')->unique(); $t->unsignedBigInteger('account_id'); $t->unsignedBigInteger('employee_id');
            $t->foreign(['entity_id', 'event_id'], 'employee_source_event')->references(['entity_id', 'id'])->on('accounting_sales_events')->restrictOnDelete();
            $t->foreign(['entity_id', 'journal_id'], 'employee_source_journal')->references(['entity_id', 'id'])->on('accounting_journals')->restrictOnDelete();
            $t->foreign('journal_line_id')->references('id')->on('accounting_journal_lines')->restrictOnDelete();
            $t->foreign(['entity_id', 'account_id'], 'employee_source_account')->references(['entity_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
            $t->unsignedBigInteger('debit_minor'); $t->unsignedBigInteger('credit_minor'); $t->timestamp('created_at');
        });
        foreach (['accounting_credit_releases', 'accounting_commission_effects', 'accounting_employee_entries'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $op) { DB::unprepared('CREATE TRIGGER '.$table.'_'.strtolower($op).' BEFORE '.$op.' ON '.$table." FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Adjustment evidence is immutable'"); }
        }
        foreach (['accounting_sales_credit_notes' => 'issued', 'accounting_refund_authorizations' => 'approved', 'accounting_sales_refunds' => 'confirmed',
            'accounting_sales_commission_profiles' => 'approved', 'accounting_commission_posts' => 'approved'] as $table => $final) {
            foreach (['UPDATE', 'DELETE'] as $op) { DB::unprepared('CREATE TRIGGER '.$table.'_'.strtolower($op).' BEFORE '.$op.' ON '.$table." FOR EACH ROW BEGIN IF OLD.status='$final' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Reviewed adjustments are immutable'; END IF; END"); }
        }
        $this->journalTrigger(true);
    }

    private function source(Blueprint $t, bool $dates = true): void
    {
        $prefix = 'sa_'.substr(hash('sha256', $t->getTable()), 0, 12);
        $t->id(); $t->unsignedBigInteger('entity_id'); $t->unsignedBigInteger('enrollment_id');
        $t->foreign(['entity_id', 'enrollment_id'], $prefix.'_en')->references(['entity_id', 'id'])->on('accounting_sales_enrollments')->restrictOnDelete();
        if ($dates) {
            $t->unsignedBigInteger('journal_id')->nullable(); $t->foreign(['entity_id', 'journal_id'], $prefix.'_journal')->references(['entity_id', 'id'])->on('accounting_journals')->restrictOnDelete();
            $t->unsignedBigInteger('period_id'); $t->unsignedBigInteger('policy_id'); $t->date('document_date'); $t->date('accounting_date');
            $t->foreign(['entity_id', 'period_id'], $prefix.'_period')->references(['entity_id', 'id'])->on('accounting_periods')->restrictOnDelete();
            $t->foreign(['entity_id', 'policy_id'], $prefix.'_policy')->references(['entity_id', 'id'])->on('accounting_policy_versions')->restrictOnDelete();
        }
        $t->uuid('command_key'); $t->char('request_sha256', 64); $t->string('status')->default('draft');
        $t->foreignId('created_by')->constrained('users', indexName: $prefix.'_creator')->restrictOnDelete(); $t->foreignId('approved_by')->nullable()->constrained('users', indexName: $prefix.'_approver')->restrictOnDelete();
        $t->timestamp('approved_at')->nullable(); $t->text('reason'); $t->timestamp('created_at');
        $t->unique(['entity_id', 'command_key'], $prefix.'_command'); $t->unique(['entity_id', 'id']);
    }

    private function journalTrigger(bool $extended): void
    {
        $controlGuard = $extended ? "NOT ((a.control_ledger='customer' AND NEW.source_type IN ('sales_invoice','sales_clearing','sales_allocation','sales_credit_note','sales_refund_authorization','sales_refund') AND EXISTS (SELECT 1 FROM accounting_sales_events e JOIN accounting_customer_entries c ON c.event_id=e.id WHERE e.journal_id=NEW.id AND e.entity_id=NEW.entity_id AND c.journal_id=NEW.id AND c.journal_line_id=l.id AND c.account_id=l.account_id AND c.debit_minor=l.debit_minor AND c.credit_minor=l.credit_minor)) OR (a.control_ledger='employee' AND NEW.source_type='sales_commission_post' AND EXISTS (SELECT 1 FROM accounting_sales_events e JOIN accounting_employee_entries c ON c.event_id=e.id WHERE e.journal_id=NEW.id AND e.entity_id=NEW.entity_id AND c.journal_id=NEW.id AND c.journal_line_id=l.id AND c.account_id=l.account_id AND c.debit_minor=l.debit_minor AND c.credit_minor=l.credit_minor)))" : "NOT (a.control_ledger='customer' AND NEW.source_type IN ('sales_invoice','sales_clearing','sales_allocation') AND EXISTS (SELECT 1 FROM accounting_sales_events e JOIN accounting_customer_entries c ON c.event_id=e.id WHERE e.journal_id=NEW.id AND e.entity_id=NEW.entity_id AND c.journal_id=NEW.id AND c.journal_line_id=l.id AND c.account_id=l.account_id AND c.debit_minor=l.debit_minor AND c.credit_minor=l.credit_minor))";
        DB::unprepared('DROP TRIGGER IF EXISTS accounting_journal_update');
        DB::unprepared("CREATE TRIGGER accounting_journal_update BEFORE UPDATE ON accounting_journals FOR EACH ROW BEGIN
            IF OLD.status = 'posted' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal is immutable'; END IF;
            IF NEW.status = 'posted' THEN
                IF OLD.status <> 'approved' OR NEW.approved_by IS NULL OR NEW.approved_by = NEW.created_by OR NEW.posted_by IS NULL
                    OR NEW.snapshot_sha256 IS NULL OR NEW.currency <> 'EGP'
                    OR NOT EXISTS (SELECT 1 FROM accounting_periods p WHERE p.id=NEW.period_id AND p.entity_id=NEW.entity_id AND p.status='open' AND NEW.accounting_date BETWEEN p.starts_on AND p.ends_on)
                    OR NOT EXISTS (SELECT 1 FROM accounting_policy_versions p WHERE p.id=NEW.policy_id AND p.entity_id=NEW.entity_id AND p.status='approved' AND NEW.accounting_date >= p.effective_from AND (p.effective_to IS NULL OR NEW.accounting_date <= p.effective_to))
                    OR (SELECT COUNT(*) FROM accounting_journal_lines l WHERE l.journal_id=NEW.id) < 2
                    OR (SELECT COALESCE(SUM(l.debit_minor),0)-COALESCE(SUM(l.credit_minor),0) FROM accounting_journal_lines l WHERE l.journal_id=NEW.id) <> 0
                    OR EXISTS (SELECT 1 FROM accounting_journal_lines l JOIN accounting_accounts a ON a.id=l.account_id WHERE l.journal_id=NEW.id AND (a.posting=0 OR (a.control_ledger IS NOT NULL AND $controlGuard)))
                THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid accounting posting'; END IF;
            END IF; END");
    }

    public function down(): void
    {
        foreach ($this->tables as $t) { if (Schema::hasTable($t) && DB::table($t)->exists()) { throw new RuntimeException('Retain financial adjustment history; roll forward.'); } }
        if (DB::table('commission_ledger_entries')->where('sales_cash_delta', '<>', 0)->orWhere('sales_credit_delta', '<>', 0)->exists()) { throw new RuntimeException('Retain cleared commission authority.'); }
        $this->journalTrigger(false);
        foreach ($this->tables as $t) { Schema::dropIfExists($t); }
        Schema::table('commission_ledger_entries', function (Blueprint $t) { $t->dropColumn(['sales_cash_delta', 'sales_credit_delta']); });
    }
};
