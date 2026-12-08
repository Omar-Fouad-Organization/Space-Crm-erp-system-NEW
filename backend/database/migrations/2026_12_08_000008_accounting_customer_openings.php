<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
 public function up():void{
    $logging=DB::selectOne('SELECT @@log_bin AS enabled, @@log_bin_trust_function_creators AS trusted');if($logging->enabled&&!$logging->trusted){$grants=implode(' ',array_map(fn($r)=>implode(' ',(array)$r),DB::select('SHOW GRANTS')));if(!preg_match('/(ALL PRIVILEGES ON \*\.\*|\bSUPER\b)/i',$grants))throw new RuntimeException('Reviewed trigger privileges required before customer-opening DDL.');}
    Schema::create('accounting_customer_opening_adoptions',function(Blueprint $t){$t->id();$t->unsignedBigInteger('entity_id');$t->foreignId('opening_id')->constrained('accounting_opening_postings')->restrictOnDelete();$t->unsignedBigInteger('enrollment_id')->unique();$t->foreign(['entity_id','enrollment_id'],'coa_enrollment')->references(['entity_id','id'])->on('accounting_sales_enrollments')->restrictOnDelete();$t->unsignedBigInteger('deal_id')->unique();$t->foreign('deal_id')->references('id')->on('deals')->restrictOnDelete();$t->json('snapshot');$t->char('snapshot_sha256',64);$t->timestamp('created_at');});
    Schema::create('accounting_customer_opening_sources',function(Blueprint $t){$t->id();$t->unsignedBigInteger('entity_id');$t->foreignId('opening_id')->constrained('accounting_opening_postings')->restrictOnDelete();$t->unsignedBigInteger('enrollment_id');$t->foreign(['entity_id','enrollment_id'],'cos_enrollment')->references(['entity_id','id'])->on('accounting_sales_enrollments')->restrictOnDelete();$t->string('kind',20);$t->unsignedBigInteger('source_id');$t->unique(['kind','source_id'],'customer_original_source_once');$t->timestamp('created_at');});
    Schema::create('accounting_customer_opening_entries',function(Blueprint $t){$t->id();$t->unsignedBigInteger('entity_id');$t->foreignId('opening_id')->constrained('accounting_opening_postings')->restrictOnDelete();$t->unsignedBigInteger('enrollment_id');$t->unsignedBigInteger('journal_id');$t->unsignedBigInteger('journal_line_id')->unique();$t->foreign('journal_line_id')->references('id')->on('accounting_journal_lines')->restrictOnDelete();$t->unsignedBigInteger('account_id');foreach(['enrollment_id'=>'accounting_sales_enrollments','journal_id'=>'accounting_journals','account_id'=>'accounting_accounts']as$c=>$table)$t->foreign(['entity_id',$c],'coe_'.$c)->references(['entity_id','id'])->on($table)->restrictOnDelete();$t->unsignedBigInteger('client_id');$t->unsignedBigInteger('exhibition_id');$t->unsignedBigInteger('debit_minor');$t->unsignedBigInteger('credit_minor');$t->timestamp('created_at');});
    foreach(['accounting_customer_opening_adoptions','accounting_customer_opening_sources','accounting_customer_opening_entries']as$table)foreach(['UPDATE','DELETE']as$operation)DB::unprepared('CREATE TRIGGER '.$table.'_'.strtolower($operation).' BEFORE '.$operation.' ON '.$table." FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Historical customer source provenance is immutable'");
    $this->originalSourceGuards(true);$this->journalTrigger(true);
 }
 private function originalSourceGuards(bool $install):void{
    foreach(['invoice'=>'accounting_sales_invoices','clearing'=>'accounting_sales_clearings','allocation'=>'accounting_sales_allocations']as$kind=>$table){
        $name='customer_original_'.$kind.'_guard';
        if($install)DB::unprepared("CREATE TRIGGER $name BEFORE UPDATE ON $table FOR EACH ROW BEGIN IF EXISTS (SELECT 1 FROM accounting_customer_opening_sources s WHERE s.entity_id=OLD.entity_id AND s.kind='$kind' AND s.source_id=OLD.id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Historical customer sources are immutable'; END IF; END");
        else DB::unprepared('DROP TRIGGER IF EXISTS '.$name);
    }
 }
    private function journalTrigger(bool $extended): void
    {
        $controlGuard = "NOT ((a.control_ledger='customer' AND NEW.source_type IN ('sales_invoice','sales_clearing','sales_allocation','sales_credit_note','sales_refund_authorization','sales_refund') AND EXISTS (SELECT 1 FROM accounting_sales_events e JOIN accounting_customer_entries c ON c.event_id=e.id WHERE e.journal_id=NEW.id AND e.entity_id=NEW.entity_id AND c.journal_id=NEW.id AND c.journal_line_id=l.id AND c.account_id=l.account_id AND c.debit_minor=l.debit_minor AND c.credit_minor=l.credit_minor)) OR (a.control_ledger='employee' AND NEW.source_type='sales_commission_post' AND EXISTS (SELECT 1 FROM accounting_sales_events e JOIN accounting_employee_entries c ON c.event_id=e.id WHERE e.journal_id=NEW.id AND e.entity_id=NEW.entity_id AND c.journal_id=NEW.id AND c.journal_line_id=l.id AND c.account_id=l.account_id AND c.debit_minor=l.debit_minor AND c.credit_minor=l.credit_minor)))";
        $controlGuard = str_replace("'sales_refund'", "'sales_refund','sales_chargeback'", $controlGuard);
        if($extended)$controlGuard='('.$controlGuard." AND NOT (a.control_ledger='customer' AND NEW.source_type='historical_opening' AND EXISTS (SELECT 1 FROM accounting_customer_opening_entries c JOIN accounting_opening_postings o ON o.id=c.opening_id JOIN accounting_customer_opening_adoptions d ON d.opening_id=o.id AND d.enrollment_id=c.enrollment_id JOIN accounting_sales_enrollments e ON e.id=d.enrollment_id WHERE o.entity_id=NEW.entity_id AND o.journal_id=NEW.id AND o.status='posting' AND e.status='approved' AND e.entity_id=NEW.entity_id AND e.client_id=c.client_id AND e.exhibition_id=c.exhibition_id AND c.entity_id=NEW.entity_id AND c.journal_id=NEW.id AND c.journal_line_id=l.id AND c.account_id=l.account_id AND c.account_id IN (e.receivable_account_id,e.liability_account_id) AND c.debit_minor=l.debit_minor AND c.credit_minor=l.credit_minor)))";
        if ($extended) { $controlGuard = '(' . $controlGuard . " AND NOT (a.control_ledger='fx' AND NEW.source_type IN ('treasury_fx','historical_opening') AND EXISTS (SELECT 1 FROM accounting_fx_control_entries f JOIN accounting_fx_documents d ON d.id=f.document_id JOIN accounting_fx_profiles p ON p.id=d.profile_id JOIN accounting_fx_entries x ON x.document_id=d.id WHERE ((NEW.source_type='treasury_fx' AND d.kind<>'opening') OR (NEW.source_type='historical_opening' AND d.kind='opening' AND EXISTS (SELECT 1 FROM accounting_opening_postings o WHERE o.journal_id=NEW.id AND o.entity_id=NEW.entity_id AND o.status='posting'))) AND d.journal_id=NEW.id AND d.status='approved' AND p.status='approved' AND x.journal_id=NEW.id AND x.carrying_delta=CAST(l.debit_minor AS SIGNED)-CAST(l.credit_minor AS SIGNED) AND p.foreign_bank_account_id=l.account_id AND f.journal_id=NEW.id AND f.entity_id=NEW.entity_id AND f.journal_line_id=l.id AND f.account_id=l.account_id AND f.debit_minor=l.debit_minor AND f.credit_minor=l.credit_minor)))"; }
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





 public function down():void{
    foreach(['accounting_customer_opening_adoptions','accounting_customer_opening_sources','accounting_customer_opening_entries']as$t)if(DB::table($t)->exists())throw new RuntimeException('Retain adopted customer history; use a forward fix.');
    $this->originalSourceGuards(false);
    $previous=require __DIR__.'/2026_12_08_000007_accounting_historical_openings.php';(new ReflectionMethod($previous,'journalTrigger'))->invoke($previous,true);
    foreach(['accounting_customer_opening_entries','accounting_customer_opening_sources','accounting_customer_opening_adoptions']as$t)Schema::drop($t);
 }
};
