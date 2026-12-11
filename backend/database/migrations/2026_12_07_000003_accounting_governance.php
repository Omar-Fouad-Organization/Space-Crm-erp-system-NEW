<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $logging = DB::selectOne('SELECT @@log_bin AS enabled, @@log_bin_trust_function_creators AS trusted');
        if ($logging->enabled && !$logging->trusted) {
            $grants = implode(' ', array_map(fn ($row) => implode(' ', (array) $row), DB::select('SHOW GRANTS')));
            if (!preg_match('/(ALL PRIVILEGES ON \*\.\*|\bSUPER\b)/i', $grants)) {
                throw new RuntimeException('Accounting triggers require reviewed host privileges before schema changes; no governance DDL has run.');
            }
        }
        Schema::table('accounting_policy_versions', function (Blueprint $t) {
            $t->unsignedBigInteger('supersedes_id')->nullable(); $t->text('change_reason')->nullable();
            $t->foreign(['entity_id', 'supersedes_id'], 'accounting_policy_predecessor_fk')->references(['entity_id', 'id'])->on('accounting_policy_versions')->restrictOnDelete();
        });
        Schema::table('accounting_journals', function (Blueprint $t) {
            $t->unsignedBigInteger('corrects_id')->nullable()->unique();
            $t->foreign(['entity_id', 'corrects_id'], 'accounting_journal_correction_fk')->references(['entity_id', 'id'])->on('accounting_journals')->restrictOnDelete();
            $t->foreignId('rejected_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('rejected_at')->nullable(); $t->text('rejection_reason')->nullable();
        });
        Schema::create('accounting_tax_code_versions', function (Blueprint $t) {
            $t->id(); $t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();
            $t->string('code', 30); $t->unsignedInteger('version'); $t->string('name');
            $t->string('treatment', 30); $t->decimal('rate', 12, 8); $t->boolean('input_recoverable');
            $t->date('effective_from'); $t->date('effective_to')->nullable(); $t->string('status')->default('draft');
            $t->unsignedBigInteger('supersedes_id')->nullable(); $t->text('change_reason');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('approved_at')->nullable(); $t->timestamp('created_at');
            $t->unique(['entity_id', 'id'], 'accounting_tax_version_entity');
            $t->unique(['entity_id', 'code', 'version'], 'accounting_tax_version_code');
            $t->foreign(['entity_id', 'supersedes_id'], 'accounting_tax_predecessor_fk')->references(['entity_id', 'id'])->on('accounting_tax_code_versions')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE accounting_tax_code_versions ADD CONSTRAINT accounting_tax_rate CHECK (rate >= 0 AND rate <= 100 AND (effective_to IS NULL OR effective_to >= effective_from))');
        Schema::create('accounting_sales_snapshots', function (Blueprint $t) {
            $t->id(); $t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();
            // Source identifiers are historical evidence, not a new ownership/deletion rule for CRM.
            $t->unsignedBigInteger('deal_id'); $t->char('source_sha256', 64); $t->json('payload');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete(); $t->timestamp('created_at');
            $t->unique(['entity_id', 'deal_id', 'source_sha256'], 'accounting_sales_snapshot_replay');
        });
        foreach (['UPDATE', 'DELETE'] as $op) {
            DB::unprepared('CREATE TRIGGER accounting_sales_snapshot_'.strtolower($op).' BEFORE '.$op." ON accounting_sales_snapshots FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Sales source snapshots are immutable'");
        }
        foreach (['UPDATE', 'DELETE'] as $op) {
            DB::unprepared('CREATE TRIGGER accounting_tax_version_'.strtolower($op).' BEFORE '.$op." ON accounting_tax_code_versions FOR EACH ROW BEGIN IF OLD.status='approved' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Approved tax versions are immutable'; END IF; END");
        }
        DB::unprepared("CREATE TRIGGER accounting_current_policy_post BEFORE UPDATE ON accounting_journals FOR EACH ROW BEGIN
            IF NEW.status='posted' AND EXISTS (SELECT 1 FROM accounting_policy_versions p WHERE p.supersedes_id=NEW.policy_id AND p.status='approved' AND p.effective_from<=NEW.accounting_date)
            THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='A superseded accounting policy cannot govern this date'; END IF;
            IF OLD.status='rejected' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Rejected history is immutable; prepare a linked correction'; END IF;
        END");
    }

    public function down(): void
    {
        if (DB::table('accounting_sales_snapshots')->exists() || DB::table('accounting_tax_code_versions')->exists() || DB::table('accounting_policy_versions')->whereNotNull('supersedes_id')->exists()
            || DB::table('accounting_journals')->whereNotNull('corrects_id')->orWhereNotNull('rejected_at')->exists()) {
            throw new RuntimeException('Preserve accounting governance history; use a compatible roll-forward.');
        }
        DB::unprepared('DROP TRIGGER IF EXISTS accounting_current_policy_post');
        Schema::dropIfExists('accounting_tax_code_versions');
        Schema::dropIfExists('accounting_sales_snapshots');
        Schema::table('accounting_journals', function (Blueprint $t) {
            $t->dropForeign('accounting_journal_correction_fk'); $t->dropForeign(['rejected_by']);
            $t->dropUnique(['corrects_id']); $t->dropColumn(['corrects_id', 'rejected_by', 'rejected_at', 'rejection_reason']);
        });
        Schema::table('accounting_policy_versions', function (Blueprint $t) {
            $t->dropForeign('accounting_policy_predecessor_fk'); $t->dropColumn(['supersedes_id', 'change_reason']);
        });
    }
};
