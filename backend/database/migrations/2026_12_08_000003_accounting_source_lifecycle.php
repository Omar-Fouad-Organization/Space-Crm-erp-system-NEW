<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};

return new class extends Migration {
    private array $sources = ['invoices'=>'accounting_sales_invoices','clearings'=>'accounting_sales_clearings','allocations'=>'accounting_sales_allocations',
        'credit_notes'=>'accounting_sales_credit_notes','refund_authorizations'=>'accounting_refund_authorizations','refunds'=>'accounting_sales_refunds','commission_posts'=>'accounting_commission_posts'];
    public function up(): void
    {
        $logging = DB::selectOne('SELECT @@log_bin AS enabled, @@log_bin_trust_function_creators AS trusted');
        if ($logging->enabled && !$logging->trusted) {
            $grants = implode(' ', array_map(fn ($r) => implode(' ', (array) $r), DB::select('SHOW GRANTS')));
            if (!preg_match('/(ALL PRIVILEGES ON \*\.\*|\bSUPER\b)/i', $grants)) { throw new RuntimeException('Reviewed trigger privileges required before source lifecycle DDL.'); }
        }
        Schema::create('accounting_source_amendments', function (Blueprint $t) {
            $t->id(); $t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete(); $t->unsignedBigInteger('enrollment_id');
            $t->foreign(['entity_id','enrollment_id'],'amendment_enrollment')->references(['entity_id','id'])->on('accounting_sales_enrollments')->restrictOnDelete();
            $t->string('source_kind',30); $t->unsignedBigInteger('source_id'); $t->unsignedBigInteger('journal_id')->nullable();
            $t->foreign(['entity_id','journal_id'],'amendment_journal')->references(['entity_id','id'])->on('accounting_journals')->restrictOnDelete();
            $t->char('source_sha256',64); $t->char('journal_sha256',64)->nullable(); $t->json('original_snapshot'); $t->json('replacement_input')->nullable();
            $t->uuid('command_key'); $t->char('request_sha256',64); $t->string('status')->default('draft'); $t->text('reason');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete(); $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('created_at'); $t->timestamp('approved_at')->nullable(); $t->unsignedBigInteger('replacement_source_id')->nullable();
            $t->unique(['entity_id','command_key'],'amendment_command');
        });
        DB::statement("ALTER TABLE accounting_source_amendments ADD active_source_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status='approved' THEN source_id ELSE NULL END) STORED, ADD UNIQUE KEY amendment_source_once (source_kind,active_source_id)");
        DB::unprepared("CREATE TRIGGER source_amendment_update BEFORE UPDATE ON accounting_source_amendments FOR EACH ROW BEGIN IF OLD.status='approved' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Reviewed source amendment is immutable'; END IF; END");
        DB::unprepared("CREATE TRIGGER source_amendment_delete BEFORE DELETE ON accounting_source_amendments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Source amendment history is retained'");
        foreach ($this->sources as $kind=>$table) { $this->guard($kind,$table,true); }
        DB::unprepared("CREATE TRIGGER pending_source_journal_guard BEFORE UPDATE ON accounting_journals FOR EACH ROW BEGIN
            IF OLD.status='voided' OR (NEW.status='voided' AND (OLD.status NOT IN ('draft','submitted','approved') OR NOT EXISTS (SELECT 1 FROM accounting_source_amendments a WHERE a.journal_id=OLD.id AND a.entity_id=OLD.entity_id AND a.status='processing' AND a.approved_by IS NOT NULL AND a.approved_by<>a.created_by))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Only an independently reviewed unposted source may be voided'; END IF; END");
        DB::statement('ALTER TABLE accounting_sales_clearings DROP INDEX sales_clearing_reference, ADD active_clearing_reference VARCHAR(191) GENERATED ALWAYS AS (CASE WHEN status<>\'voided\' THEN clearing_reference ELSE NULL END) STORED, ADD UNIQUE KEY sales_clearing_reference (entity_id,active_clearing_reference)');
        DB::statement('ALTER TABLE accounting_sales_refunds DROP INDEX executed_refund_reference, ADD active_execution_reference VARCHAR(191) GENERATED ALWAYS AS (CASE WHEN status<>\'voided\' THEN execution_reference ELSE NULL END) STORED, ADD UNIQUE KEY executed_refund_reference (entity_id,active_execution_reference)');
    }
    private function guard(string $kind,string $table,bool $extended): void
    {
        $final = match($kind) { 'invoices','credit_notes'=>'issued','clearings','refunds'=>'confirmed',default=>'approved' };
        $columns = DB::select('SHOW COLUMNS FROM `'.$table.'`');
        $same = implode(' AND ',array_map(fn($c)=>'(NEW.`'.$c->Field.'` <=> OLD.`'.$c->Field.'`)',array_filter($columns,fn($c)=>$c->Field!=='status' && !str_contains($c->Extra,'STORED GENERATED') && !str_contains($c->Extra,'VIRTUAL GENERATED'))));
        foreach(['update','delete'] as $op){DB::unprepared('DROP TRIGGER IF EXISTS '.$table.'_'.$op);}
        if($extended){
            DB::unprepared("CREATE TRIGGER {$table}_update BEFORE UPDATE ON $table FOR EACH ROW BEGIN
                IF OLD.status='voided' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Voided source history is immutable'; END IF;
                IF NEW.status='voided' THEN
                    IF NOT ($same) OR NOT EXISTS (SELECT 1 FROM accounting_source_amendments a WHERE a.entity_id=OLD.entity_id AND a.source_kind='$kind' AND a.source_id=OLD.id AND a.status='processing' AND a.approved_by IS NOT NULL AND a.approved_by<>a.created_by AND (a.journal_id IS NULL OR EXISTS (SELECT 1 FROM accounting_journals j WHERE j.id=a.journal_id AND j.status='voided'))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='A source void needs immutable independently reviewed evidence'; END IF;
                ELSEIF OLD.status='$final' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Approved source is immutable'; END IF; END");
        }else{DB::unprepared("CREATE TRIGGER {$table}_update BEFORE UPDATE ON $table FOR EACH ROW BEGIN IF OLD.status='$final' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Approved source is immutable'; END IF; END");}
        DB::unprepared("CREATE TRIGGER {$table}_delete BEFORE DELETE ON $table FOR EACH ROW BEGIN IF OLD.status IN ('$final','voided') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Approved source history is immutable'; END IF; END");
    }
    public function down(): void
    {
        if(DB::table('accounting_source_amendments')->exists()){throw new RuntimeException('Retain source amendment history; roll forward.');}
        DB::unprepared('DROP TRIGGER IF EXISTS pending_source_journal_guard');
        foreach($this->sources as $kind=>$table){$this->guard($kind,$table,false);}
        DB::statement('ALTER TABLE accounting_sales_clearings DROP INDEX sales_clearing_reference, DROP COLUMN active_clearing_reference, ADD UNIQUE KEY sales_clearing_reference (entity_id,clearing_reference)');
        DB::statement('ALTER TABLE accounting_sales_refunds DROP INDEX executed_refund_reference, DROP COLUMN active_execution_reference, ADD UNIQUE KEY executed_refund_reference (entity_id,execution_reference)');
        Schema::drop('accounting_source_amendments');
    }
};
