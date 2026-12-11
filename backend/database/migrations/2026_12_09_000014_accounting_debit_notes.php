<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};

return new class extends Migration {
    private function journalBody(bool $add): string
    {
        $r=DB::selectOne("SELECT ACTION_STATEMENT AS body FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='accounting_journal_update'");
        if (!$r) throw new RuntimeException('The current accounting journal guard is required.');
        $from=$add?"'sales_invoice','sales_clearing'":"'sales_invoice','sales_debit_note','sales_clearing'";
        $to=$add?"'sales_invoice','sales_debit_note','sales_clearing'":"'sales_invoice','sales_clearing'";
        if (substr_count($r->body,$from)!==1) throw new RuntimeException('Unexpected journal guard; review before changing it.');
        return str_replace($from,$to,$r->body);
    }

    public function up(): void
    {
        DB::unprepared("CREATE TRIGGER debit_privilege_probe BEFORE DELETE ON accounting_entities FOR EACH ROW BEGIN END");
        DB::unprepared('DROP TRIGGER debit_privilege_probe');
        $body=$this->journalBody(true);
        Schema::create('accounting_sales_debit_notes',function(Blueprint $t){
            $t->id();$t->unsignedBigInteger('entity_id');$t->unsignedBigInteger('enrollment_id');$t->unsignedBigInteger('invoice_id');
            foreach(['enrollment_id'=>'accounting_sales_enrollments','invoice_id'=>'accounting_sales_invoices','period_id'=>'accounting_periods','policy_id'=>'accounting_policy_versions','tax_version_id'=>'accounting_tax_code_versions'] as $c=>$table){
                if(!in_array($c,['enrollment_id','invoice_id']))$t->unsignedBigInteger($c);
                $t->foreign(['entity_id',$c],'dn_'.$c)->references(['entity_id','id'])->on($table)->restrictOnDelete();
            }
            $t->unsignedBigInteger('journal_id')->nullable()->unique();$t->foreign(['entity_id','journal_id'],'dn_journal')->references(['entity_id','id'])->on('accounting_journals')->restrictOnDelete();
            foreach(['gross_minor','net_minor','vat_minor']as$c)$t->unsignedBigInteger($c);
            $t->string('debit_reference',191);$t->string('active_debit_reference',191)->storedAs("CASE WHEN status<>'voided' THEN debit_reference ELSE NULL END");$t->unique(['entity_id','active_debit_reference'],'dn_reference');
            $t->date('document_date');$t->date('accounting_date');$t->text('evidence_reference');$t->text('reason');
            $t->uuid('command_key');$t->char('request_sha256',64);$t->string('status',20)->default('draft');
            $t->foreignId('created_by')->constrained('users',indexName:'dn_creator')->restrictOnDelete();$t->foreignId('approved_by')->nullable()->constrained('users',indexName:'dn_reviewer')->restrictOnDelete();
            $t->timestamp('created_at');$t->timestamp('approved_at')->nullable();$t->unique(['entity_id','command_key'],'dn_command');$t->unique(['entity_id','id'],'dn_entity');
        });
        DB::unprepared("CREATE TRIGGER debit_insert BEFORE INSERT ON accounting_sales_debit_notes FOR EACH ROW BEGIN IF NEW.status<>'draft' OR NEW.journal_id IS NOT NULL OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.gross_minor=0 OR NEW.net_minor+NEW.vat_minor<>NEW.gross_minor OR NOT EXISTS (SELECT 1 FROM accounting_sales_invoices i WHERE i.id=NEW.invoice_id AND i.entity_id=NEW.entity_id AND i.enrollment_id=NEW.enrollment_id AND i.status='issued') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Supplementary debit must retain an original issued invoice'; END IF; END");
        $immutable=implode(' OR ',array_map(fn($c)=>"NOT (NEW.`$c`<=>OLD.`$c`)",['id','entity_id','enrollment_id','invoice_id','period_id','policy_id','tax_version_id','gross_minor','net_minor','vat_minor','document_date','accounting_date','debit_reference','evidence_reference','reason','command_key','request_sha256','created_by','created_at']));
        DB::unprepared("CREATE TRIGGER debit_update BEFORE UPDATE ON accounting_sales_debit_notes FOR EACH ROW BEGIN IF $immutable OR OLD.status='voided' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Supplementary debit evidence is immutable'; END IF; IF NEW.status='voided' THEN IF NOT (NEW.journal_id<=>OLD.journal_id) OR NOT (NEW.approved_by<=>OLD.approved_by) OR NOT (NEW.approved_at<=>OLD.approved_at) OR NOT EXISTS (SELECT 1 FROM accounting_source_amendments a WHERE a.entity_id=OLD.entity_id AND a.source_kind='debit_notes' AND a.source_id=OLD.id AND a.status='processing' AND a.approved_by IS NOT NULL AND a.approved_by<>a.created_by AND (a.journal_id IS NULL OR EXISTS (SELECT 1 FROM accounting_journals j WHERE j.id=a.journal_id AND j.status='voided'))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Debit void needs independently reviewed unposted source evidence'; END IF; ELSEIF OLD.status<>'draft' OR NEW.status<>'issued' OR NEW.approved_by=OLD.created_by OR NEW.approved_at IS NULL OR NOT EXISTS (SELECT 1 FROM accounting_entities e WHERE e.id=OLD.entity_id AND e.finance_owner_id=NEW.approved_by) OR NOT EXISTS (SELECT 1 FROM accounting_sales_events s JOIN accounting_journals j ON j.id=s.journal_id WHERE s.kind='debit_note' AND s.source_id=OLD.id AND s.entity_id=OLD.entity_id AND s.enrollment_id=OLD.enrollment_id AND j.id=NEW.journal_id AND j.entity_id=OLD.entity_id AND j.created_by=OLD.created_by AND j.source_type='sales_debit_note') THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Independent owner and bound journal required for supplementary debit'; END IF; END");
        DB::unprepared("CREATE TRIGGER debit_delete BEFORE DELETE ON accounting_sales_debit_notes FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Retain supplementary debit history'");
        DB::unprepared('DROP TRIGGER accounting_journal_update');
        DB::unprepared('CREATE TRIGGER accounting_journal_update BEFORE UPDATE ON accounting_journals FOR EACH ROW '.$body);
    }

    public function down(): void
    {
        if(DB::table('accounting_sales_debit_notes')->exists())throw new RuntimeException('Retain supplementary debit history; use a forward fix.');
        $body=$this->journalBody(false);
        DB::unprepared('DROP TRIGGER accounting_journal_update');DB::unprepared('CREATE TRIGGER accounting_journal_update BEFORE UPDATE ON accounting_journals FOR EACH ROW '.$body);
        Schema::drop('accounting_sales_debit_notes');
    }
};
