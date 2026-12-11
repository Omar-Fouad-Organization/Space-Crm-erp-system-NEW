<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
    public function up(): void {
$logging=DB::selectOne('SELECT @@log_bin AS enabled, @@log_bin_trust_function_creators AS trusted');if($logging->enabled&&!$logging->trusted){$grants=implode(' ',array_map(fn($r)=>implode(' ',(array)$r),DB::select('SHOW GRANTS')));if(!preg_match('/(ALL PRIVILEGES ON \*\.\*|\bSUPER\b)/i',$grants))throw new RuntimeException('Reviewed trigger privileges required before FX DDL.');}

        Schema::create('accounting_sales_chargebacks',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('entity_id');$t->unsignedBigInteger('enrollment_id');$t->unsignedBigInteger('clearing_id');
            foreach(['enrollment_id'=>'accounting_sales_enrollments','clearing_id'=>'accounting_sales_clearings','period_id'=>'accounting_periods','policy_id'=>'accounting_policy_versions']as$column=>$parent){if(!in_array($column,['enrollment_id','clearing_id']))$t->unsignedBigInteger($column);$t->foreign(['entity_id',$column],'chargeback_'.$column)->references(['entity_id','id'])->on($parent)->restrictOnDelete();}
            $t->unsignedBigInteger('journal_id')->nullable();$t->foreign(['entity_id','journal_id'],'chargeback_journal')->references(['entity_id','id'])->on('accounting_journals')->restrictOnDelete();
            $t->date('document_date');$t->date('accounting_date');$t->date('reversed_on');$t->string('reversal_reference',191);$t->text('evidence_reference');
            foreach(['gross_minor','fee_minor','to_ar_minor','to_advance_minor']as$c)$t->unsignedBigInteger($c);
            $t->unsignedBigInteger('fee_account_id')->nullable();$t->foreign(['entity_id','fee_account_id'],'chargeback_fee')->references(['entity_id','id'])->on('accounting_accounts')->restrictOnDelete();
            $t->json('release_snapshot');$t->uuid('command_key');$t->char('request_sha256',64);$t->string('status')->default('draft');$t->text('reason');
            $t->foreignId('created_by')->constrained('users')->restrictOnDelete();$t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();$t->timestamp('created_at');$t->timestamp('approved_at')->nullable();
            $t->unique(['entity_id','command_key'],'chargeback_command');$t->unique(['entity_id','id'],'chargeback_entity');
        });
        DB::statement("ALTER TABLE accounting_sales_chargebacks ADD active_reference VARCHAR(191) GENERATED ALWAYS AS (CASE WHEN status<>'voided' THEN reversal_reference ELSE NULL END) STORED, ADD UNIQUE KEY chargeback_reference (entity_id,active_reference)");
        Schema::create('accounting_chargeback_releases',function(Blueprint $t){$t->id();$t->unsignedBigInteger('entity_id');$t->unsignedBigInteger('chargeback_id');$t->unsignedBigInteger('allocation_id');$t->unsignedBigInteger('invoice_id');$t->unsignedBigInteger('clearing_id');$t->unsignedBigInteger('gross_minor');foreach(['chargeback_id'=>'accounting_sales_chargebacks','allocation_id'=>'accounting_sales_allocations','invoice_id'=>'accounting_sales_invoices','clearing_id'=>'accounting_sales_clearings']as$c=>$p)$t->foreign(['entity_id',$c],'cb_release_'.$c)->references(['entity_id','id'])->on($p)->restrictOnDelete();$t->unique(['chargeback_id','allocation_id'],'chargeback_release_once');});
        foreach(['UPDATE','DELETE']as$op)DB::unprepared('CREATE TRIGGER chargeback_release_'.strtolower($op).' BEFORE '.$op." ON accounting_chargeback_releases FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Original chargeback allocations are immutable'");
        $this->guard('chargebacks','accounting_sales_chargebacks',true);$this->journalTrigger(true);
    }
    private function guard(string $kind,string $table,bool $extended): void
    {
        $final = match($kind) { 'invoices','credit_notes'=>'issued','clearings','refunds','chargebacks'=>'confirmed',default=>'approved' };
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

    private function journalTrigger(bool $extended): void
    {
        $controlGuard = "NOT ((a.control_ledger='customer' AND NEW.source_type IN ('sales_invoice','sales_clearing','sales_allocation','sales_credit_note','sales_refund_authorization','sales_refund') AND EXISTS (SELECT 1 FROM accounting_sales_events e JOIN accounting_customer_entries c ON c.event_id=e.id WHERE e.journal_id=NEW.id AND e.entity_id=NEW.entity_id AND c.journal_id=NEW.id AND c.journal_line_id=l.id AND c.account_id=l.account_id AND c.debit_minor=l.debit_minor AND c.credit_minor=l.credit_minor)) OR (a.control_ledger='employee' AND NEW.source_type='sales_commission_post' AND EXISTS (SELECT 1 FROM accounting_sales_events e JOIN accounting_employee_entries c ON c.event_id=e.id WHERE e.journal_id=NEW.id AND e.entity_id=NEW.entity_id AND c.journal_id=NEW.id AND c.journal_line_id=l.id AND c.account_id=l.account_id AND c.debit_minor=l.debit_minor AND c.credit_minor=l.credit_minor)))";
        if ($extended) { $controlGuard = str_replace("'sales_refund'", "'sales_refund','sales_chargeback'", $controlGuard); }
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


    public function down(): void {if(DB::table('accounting_sales_chargebacks')->exists())throw new RuntimeException('Retain chargeback history; roll forward.');$this->journalTrigger(false);Schema::drop('accounting_chargeback_releases');Schema::drop('accounting_sales_chargebacks');}
};
