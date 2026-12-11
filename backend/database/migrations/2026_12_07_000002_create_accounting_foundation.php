<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = ['accounting_outbox', 'accounting_audit_events', 'accounting_journal_lines', 'accounting_journals',
        'accounting_tax_codes', 'accounting_cost_centers', 'accounting_accounts', 'accounting_periods',
        'accounting_policy_versions', 'accounting_entity_memberships', 'accounting_entities'];

    public function up(): void
    {
        Schema::create('accounting_entities', function (Blueprint $t) {
            $t->id(); $t->string('code', 30)->unique(); $t->string('name');
            $t->string('functional_currency', 3)->default('EGP'); $t->string('timezone')->default('Africa/Cairo');
            $t->foreignId('finance_owner_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->date('cutover_date')->nullable(); $t->timestamp('cutover_approved_at')->nullable();
            $t->timestamps();
        });
        Schema::create('accounting_entity_memberships', function (Blueprint $t) {
            $t->id(); $t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->foreignId('granted_by')->constrained('users')->restrictOnDelete(); $t->timestamp('created_at');
            $t->unique(['entity_id', 'user_id'], 'accounting_membership_unique');
        });
        Schema::create('accounting_policy_versions', function (Blueprint $t) {
            $t->id(); $t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();
            $t->unsignedInteger('version'); $t->string('framework'); $t->string('status')->default('draft');
            $t->date('effective_from'); $t->date('effective_to')->nullable(); $t->json('rules');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('approved_at')->nullable(); $t->timestamp('created_at');
            $t->unique(['entity_id', 'version'], 'accounting_policy_version_unique');
            $t->unique(['entity_id', 'id'], 'accounting_policy_entity_id');
        });
        Schema::create('accounting_periods', function (Blueprint $t) {
            $t->id(); $t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();
            $t->string('name'); $t->date('starts_on'); $t->date('ends_on'); $t->string('status')->default('open');
            $t->timestamp('created_at'); $t->unique(['entity_id', 'starts_on'], 'accounting_period_start_unique');
            $t->unique(['entity_id', 'id'], 'accounting_period_entity_id');
        });
        Schema::create('accounting_accounts', function (Blueprint $t) {
            $t->id(); $t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();
            $t->string('code', 30); $t->string('name'); $t->string('name_ar')->nullable();
            $t->string('type', 30); $t->string('normal_balance', 6); $t->boolean('posting')->default(true);
            $t->unsignedBigInteger('parent_id')->nullable(); $t->string('control_ledger', 30)->nullable();
            $t->string('statement_mapping', 100)->nullable(); $t->timestamp('created_at');
            $t->unique(['entity_id', 'code'], 'accounting_account_code_unique');
            $t->unique(['entity_id', 'id'], 'accounting_account_entity_id');
            $t->foreign(['entity_id', 'parent_id'], 'accounting_parent_entity_fk')->references(['entity_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
        });
        foreach (['accounting_cost_centers', 'accounting_tax_codes'] as $table) {
            Schema::create($table, function (Blueprint $t) use ($table) {
                $t->id(); $t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();
                $t->string('code', 30); $t->string('name'); $t->timestamp('created_at');
                if ($table === 'accounting_cost_centers') {
                    $t->foreignId('exhibition_id')->nullable()->constrained()->restrictOnDelete();
                } else {
                    $t->string('treatment', 30); $t->decimal('rate', 12, 8); $t->date('effective_from');
                    $t->date('effective_to')->nullable(); $t->string('status')->default('draft');
                    $t->boolean('input_recoverable')->default(false);
                }
                $t->unique(['entity_id', 'code'], $table.'_code'); $t->unique(['entity_id', 'id'], $table.'_entity');
            });
        }
        Schema::create('accounting_journals', function (Blueprint $t) {
            $t->id(); $t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();
            $t->unsignedBigInteger('period_id'); $t->unsignedBigInteger('policy_id');
            $t->uuid('command_key'); $t->char('request_sha256', 64); $t->string('number', 80)->unique();
            $t->string('status')->default('draft'); $t->string('currency', 3)->default('EGP');
            $t->date('document_date'); $t->date('accounting_date');
            $t->foreignId('exhibition_id')->nullable()->constrained()->restrictOnDelete();
            $t->string('source_type', 50)->default('manual_journal'); $t->string('source_reference', 191);
            $t->text('description'); $t->char('snapshot_sha256', 64)->nullable();
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('submitted_at')->nullable(); $t->timestamp('approved_at')->nullable(); $t->timestamp('posted_at')->nullable();
            $t->unsignedBigInteger('reverses_id')->nullable()->unique(); $t->timestamps();
            $t->unique(['entity_id', 'command_key'], 'accounting_command_unique');
            $t->unique(['entity_id', 'id'], 'accounting_journal_entity_id');
            $t->foreign(['entity_id', 'period_id'], 'accounting_journal_period_fk')->references(['entity_id', 'id'])->on('accounting_periods')->restrictOnDelete();
            $t->foreign(['entity_id', 'policy_id'], 'accounting_journal_policy_fk')->references(['entity_id', 'id'])->on('accounting_policy_versions')->restrictOnDelete();
            $t->foreign(['entity_id', 'reverses_id'], 'accounting_journal_reversal_fk')->references(['entity_id', 'id'])->on('accounting_journals')->restrictOnDelete();
        });
        Schema::create('accounting_journal_lines', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('entity_id'); $t->unsignedBigInteger('journal_id');
            $t->unsignedInteger('line_number'); $t->unsignedBigInteger('account_id');
            $t->unsignedBigInteger('debit_minor')->default(0); $t->unsignedBigInteger('credit_minor')->default(0);
            $t->unsignedBigInteger('cost_center_id')->nullable(); $t->string('description', 500)->nullable();
            $t->unique(['journal_id', 'line_number'], 'accounting_line_number_unique');
            $t->foreign(['entity_id', 'journal_id'], 'accounting_line_journal_fk')->references(['entity_id', 'id'])->on('accounting_journals')->restrictOnDelete();
            $t->foreign(['entity_id', 'account_id'], 'accounting_line_account_fk')->references(['entity_id', 'id'])->on('accounting_accounts')->restrictOnDelete();
            $t->foreign(['entity_id', 'cost_center_id'], 'accounting_line_center_fk')->references(['entity_id', 'id'])->on('accounting_cost_centers')->restrictOnDelete();
        });
        Schema::create('accounting_audit_events', function (Blueprint $t) {
            $t->id(); $t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('action'); $t->unsignedBigInteger('record_id'); $t->json('payload'); $t->timestamp('created_at');
        });
        Schema::create('accounting_outbox', function (Blueprint $t) {
            $t->id(); $t->foreignId('journal_id')->unique()->constrained('accounting_journals')->restrictOnDelete();
            $t->string('event_key', 191)->unique(); $t->string('kind'); $t->json('payload'); $t->timestamp('created_at');
        });
        DB::statement('ALTER TABLE accounting_journal_lines ADD CONSTRAINT accounting_one_side CHECK ((debit_minor > 0 AND credit_minor = 0) OR (credit_minor > 0 AND debit_minor = 0))');
        DB::statement('ALTER TABLE accounting_periods ADD CONSTRAINT accounting_period_dates CHECK (ends_on >= starts_on)');
        DB::unprepared("CREATE TRIGGER accounting_journal_insert BEFORE INSERT ON accounting_journals FOR EACH ROW BEGIN IF NEW.status <> 'draft' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Journals must originate as drafts'; END IF; END");
        DB::unprepared("CREATE TRIGGER accounting_journal_update BEFORE UPDATE ON accounting_journals FOR EACH ROW BEGIN
            IF OLD.status = 'posted' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Posted journal is immutable'; END IF;
            IF NEW.status = 'posted' THEN
                IF OLD.status <> 'approved' OR NEW.approved_by IS NULL OR NEW.approved_by = NEW.created_by OR NEW.posted_by IS NULL
                    OR NEW.snapshot_sha256 IS NULL OR NEW.currency <> 'EGP'
                    OR NOT EXISTS (SELECT 1 FROM accounting_periods p WHERE p.id=NEW.period_id AND p.entity_id=NEW.entity_id AND p.status='open' AND NEW.accounting_date BETWEEN p.starts_on AND p.ends_on)
                    OR NOT EXISTS (SELECT 1 FROM accounting_policy_versions p WHERE p.id=NEW.policy_id AND p.entity_id=NEW.entity_id AND p.status='approved' AND NEW.accounting_date >= p.effective_from AND (p.effective_to IS NULL OR NEW.accounting_date <= p.effective_to))
                    OR (SELECT COUNT(*) FROM accounting_journal_lines l WHERE l.journal_id=NEW.id) < 2
                    OR (SELECT COALESCE(SUM(l.debit_minor),0)-COALESCE(SUM(l.credit_minor),0) FROM accounting_journal_lines l WHERE l.journal_id=NEW.id) <> 0
                    OR EXISTS (SELECT 1 FROM accounting_journal_lines l JOIN accounting_accounts a ON a.id=l.account_id WHERE l.journal_id=NEW.id AND (a.posting=0 OR a.control_ledger IS NOT NULL))
                THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid accounting posting'; END IF;
            END IF; END");
        DB::unprepared("CREATE TRIGGER accounting_journal_delete BEFORE DELETE ON accounting_journals FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Journal numbers and source history must be retained'");
        foreach (['INSERT', 'UPDATE', 'DELETE'] as $op) {
            $reference = $op === 'INSERT' ? 'NEW' : 'OLD';
            $extra = $op === 'UPDATE' ? " OR (SELECT status FROM accounting_journals WHERE id=NEW.journal_id) <> 'draft'" : '';
            DB::unprepared('CREATE TRIGGER accounting_line_'.strtolower($op).' BEFORE '.$op.' ON accounting_journal_lines FOR EACH ROW BEGIN IF (SELECT status FROM accounting_journals WHERE id='.$reference.".journal_id) <> 'draft'".$extra." THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Submitted accounting lines are immutable'; END IF; END");
        }
        foreach (['accounting_audit_events', 'accounting_outbox'] as $table) {
            foreach (['UPDATE', 'DELETE'] as $op) {
                DB::unprepared('CREATE TRIGGER '.$table.'_'.strtolower($op).' BEFORE '.$op.' ON '.$table." FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Accounting event history is immutable'");
            }
        }
        foreach (['UPDATE', 'DELETE'] as $op) {
            DB::unprepared('CREATE TRIGGER accounting_policy_'.strtolower($op).' BEFORE '.$op." ON accounting_policy_versions FOR EACH ROW BEGIN IF OLD.status='approved' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Approved accounting policies are immutable'; END IF; END");
        }
        DB::unprepared("CREATE TRIGGER accounting_account_update BEFORE UPDATE ON accounting_accounts FOR EACH ROW BEGIN IF EXISTS (SELECT 1 FROM accounting_journal_lines l JOIN accounting_journals j ON j.id=l.journal_id WHERE l.account_id=OLD.id AND j.status<>'draft') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Referenced accounting account is immutable; use versioned mappings'; END IF; END");
    }

    public function down(): void
    {
        foreach ($this->tables as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Preserve accounting records; use a compatible roll-forward, never drop populated accounting tables.');
            }
        }
        foreach ($this->tables as $table) {
            Schema::dropIfExists($table);
        }
    }
};
