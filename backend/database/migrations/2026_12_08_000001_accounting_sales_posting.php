<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = ['accounting_customer_entries', 'accounting_sales_events', 'accounting_sales_allocations',
        'accounting_sales_clearings', 'accounting_sales_invoices', 'accounting_sales_enrollments'];

    public function up(): void
    {
        $logging = DB::selectOne('SELECT @@log_bin AS enabled, @@log_bin_trust_function_creators AS trusted');
        if ($logging->enabled && !$logging->trusted) {
            $grants = implode(' ', array_map(fn ($r) => implode(' ', (array) $r), DB::select('SHOW GRANTS')));
            if (!preg_match('/(ALL PRIVILEGES ON \*\.\*|\bSUPER\b)/i', $grants)) { throw new RuntimeException('Reviewed trigger privileges are required before sales DDL.'); }
        }
        Schema::create('accounting_sales_enrollments', function (Blueprint $t) {
            $t->id(); $t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();
            $t->unsignedBigInteger('deal_id'); $t->unsignedBigInteger('client_id'); $t->unsignedBigInteger('exhibition_id');
            $t->date('starts_on'); $t->char('contract_sha256', 64); $t->json('contract_snapshot');
            foreach (['receivable', 'liability', 'bank', 'tax'] as $account) {
                $t->unsignedBigInteger($account.'_account_id');
                $t->foreign(['entity_id', $account.'_account_id'], 'sales_enroll_'.$account.'_fk')->references(['entity_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
            }
            $t->string('tax_point')->default('invoice'); $t->string('opening_reference');
            $this->workflow($t);
            $t->index('deal_id'); $t->unique(['entity_id', 'id'], 'sales_enrollment_entity');
        });
        DB::statement("ALTER TABLE accounting_sales_enrollments ADD approved_deal_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status='approved' THEN deal_id ELSE NULL END) STORED, ADD UNIQUE KEY sales_deal_authority (approved_deal_id)");
        Schema::create('accounting_sales_invoices', function (Blueprint $t) {
            $this->source($t);
            $t->unsignedBigInteger('crm_invoice_id'); $t->string('number', 100)->unique(); $t->date('due_date');
            $t->unsignedBigInteger('tax_version_id');
            $t->foreign(['entity_id', 'tax_version_id'], 'sales_invoice_tax_fk')->references(['entity_id', 'id'])->on('accounting_tax_code_versions')->restrictOnDelete();
            $t->unsignedBigInteger('net_minor'); $t->unsignedBigInteger('vat_minor'); $t->unsignedBigInteger('gross_minor');
            $t->json('billing_snapshot'); $this->workflow($t);
        });
        DB::statement("ALTER TABLE accounting_sales_invoices ADD issued_enrollment_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status='issued' THEN enrollment_id ELSE NULL END) STORED, ADD UNIQUE KEY sales_contract_invoice (issued_enrollment_id), ADD issued_crm_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status='issued' THEN crm_invoice_id ELSE NULL END) STORED, ADD UNIQUE KEY sales_invoice_source (issued_crm_id)");
        Schema::create('accounting_sales_clearings', function (Blueprint $t) {
            $this->source($t); $t->unsignedBigInteger('payment_id'); $t->unsignedBigInteger('gross_minor');
            $t->date('cleared_on'); $t->string('clearing_reference', 191); $t->text('evidence_reference'); $t->json('receipt_snapshot');
            $this->workflow($t); $t->unique(['entity_id', 'clearing_reference'], 'sales_clearing_reference');
        });
        DB::statement("ALTER TABLE accounting_sales_clearings ADD confirmed_payment_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status='confirmed' THEN payment_id ELSE NULL END) STORED, ADD UNIQUE KEY sales_cleared_payment (confirmed_payment_id)");
        Schema::create('accounting_sales_allocations', function (Blueprint $t) {
            $this->source($t); $t->unsignedBigInteger('invoice_id'); $t->unsignedBigInteger('clearing_id'); $t->unsignedBigInteger('gross_minor');
            $t->foreign(['entity_id', 'invoice_id'], 'sales_alloc_invoice_fk')->references(['entity_id', 'id'])->on('accounting_sales_invoices')->restrictOnDelete();
            $t->foreign(['entity_id', 'clearing_id'], 'sales_alloc_clearing_fk')->references(['entity_id', 'id'])->on('accounting_sales_clearings')->restrictOnDelete();
            $this->workflow($t);
        });
        Schema::create('accounting_sales_events', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('entity_id'); $t->unsignedBigInteger('enrollment_id');
            $t->foreign(['entity_id', 'enrollment_id'], 'sales_event_enroll_fk')->references(['entity_id', 'id'])->on('accounting_sales_enrollments')->restrictOnDelete();
            $t->string('kind', 30); $t->unsignedBigInteger('source_id'); $t->json('journal_payload'); $t->char('payload_sha256', 64);
            $t->unsignedBigInteger('journal_id')->nullable()->unique();
            $t->foreign(['entity_id', 'journal_id'], 'sales_event_journal_fk')->references(['entity_id', 'id'])->on('accounting_journals')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete(); $t->timestamp('created_at');
            $t->unique(['kind', 'source_id'], 'sales_event_source'); $t->unique(['entity_id', 'id'], 'sales_event_entity');
        });
        Schema::create('accounting_customer_entries', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('entity_id'); $t->unsignedBigInteger('event_id');
            $t->foreign(['entity_id', 'event_id'], 'customer_event_fk')->references(['entity_id', 'id'])->on('accounting_sales_events')->restrictOnDelete();
            $t->unsignedBigInteger('journal_id'); $t->unsignedBigInteger('journal_line_id')->unique();
            $t->foreign(['entity_id', 'journal_id'], 'customer_journal_fk')->references(['entity_id', 'id'])->on('accounting_journals')->restrictOnDelete();
            $t->foreign('journal_line_id')->references('id')->on('accounting_journal_lines')->restrictOnDelete();
            $t->unsignedBigInteger('account_id'); $t->foreign(['entity_id', 'account_id'], 'customer_account_fk')->references(['entity_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
            $t->unsignedBigInteger('client_id'); $t->unsignedBigInteger('exhibition_id');
            $t->unsignedBigInteger('debit_minor'); $t->unsignedBigInteger('credit_minor'); $t->timestamp('created_at');
        });
        foreach (['accounting_customer_entries', 'accounting_sales_events'] as $table) {
            DB::unprepared('CREATE TRIGGER '.$table.'_delete BEFORE DELETE ON '.$table." FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Sales posting history is immutable'");
            if ($table === 'accounting_customer_entries') {
                DB::unprepared('CREATE TRIGGER '.$table.'_update BEFORE UPDATE ON '.$table." FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Customer entries are immutable'");
            } else {
                DB::unprepared("CREATE TRIGGER sales_event_bind BEFORE UPDATE ON accounting_sales_events FOR EACH ROW BEGIN IF OLD.journal_id IS NOT NULL OR NEW.journal_id IS NULL OR NEW.entity_id<>OLD.entity_id OR NEW.enrollment_id<>OLD.enrollment_id OR NEW.kind<>OLD.kind OR NEW.source_id<>OLD.source_id OR NEW.journal_payload<>OLD.journal_payload OR NEW.payload_sha256<>OLD.payload_sha256 OR NEW.created_by<>OLD.created_by OR NEW.created_at<>OLD.created_at THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='A sales event may only bind its journal once'; END IF; END");
            }
        }
        foreach (['accounting_sales_enrollments' => 'approved', 'accounting_sales_invoices' => 'issued', 'accounting_sales_clearings' => 'confirmed', 'accounting_sales_allocations' => 'approved'] as $table => $final) {
            foreach (['UPDATE', 'DELETE'] as $op) {
                DB::unprepared('CREATE TRIGGER '.$table.'_'.strtolower($op).' BEFORE '.$op.' ON '.$table." FOR EACH ROW BEGIN IF OLD.status='$final' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Approved sales sources are immutable'; END IF; END");
            }
        }
        $this->journalTrigger(true);
    }

    private function workflow(Blueprint $t): void
    {
        $t->uuid('command_key'); $t->char('request_sha256', 64); $t->string('status')->default('draft');
        $t->foreignId('created_by')->constrained('users')->restrictOnDelete(); $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
        $t->timestamp('approved_at')->nullable(); $t->text('reason'); $t->timestamp('created_at');
        $t->unique(['entity_id', 'command_key']);
    }

    private function source(Blueprint $t): void
    {
        $t->id(); $t->unsignedBigInteger('entity_id'); $t->unsignedBigInteger('enrollment_id');
        $t->foreign(['entity_id', 'enrollment_id'])->references(['entity_id', 'id'])->on('accounting_sales_enrollments')->restrictOnDelete();
        $t->unsignedBigInteger('period_id'); $t->unsignedBigInteger('policy_id'); $t->date('document_date'); $t->date('accounting_date');
        $t->foreign(['entity_id', 'period_id'])->references(['entity_id', 'id'])->on('accounting_periods')->restrictOnDelete();
        $t->foreign(['entity_id', 'policy_id'])->references(['entity_id', 'id'])->on('accounting_policy_versions')->restrictOnDelete();
        $t->unique(['entity_id', 'id']);
    }

    private function journalTrigger(bool $sales): void
    {
        // Filled with the preserved foundation guards plus the narrow subledger exception.
        $controlGuard = $sales ? "NOT (a.control_ledger='customer' AND NEW.source_type IN ('sales_invoice','sales_clearing','sales_allocation') AND EXISTS (SELECT 1 FROM accounting_sales_events e JOIN accounting_customer_entries c ON c.event_id=e.id WHERE e.journal_id=NEW.id AND e.entity_id=NEW.entity_id AND c.journal_id=NEW.id AND c.journal_line_id=l.id AND c.account_id=l.account_id AND c.debit_minor=l.debit_minor AND c.credit_minor=l.credit_minor))" : '1=1';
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
        foreach ($this->tables as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) { throw new RuntimeException('Retain sales history; use a compatible roll-forward.'); }
        }
        $this->journalTrigger(false);
        foreach ($this->tables as $table) { Schema::dropIfExists($table); }
    }
};
