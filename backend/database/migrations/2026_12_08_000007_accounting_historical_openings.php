<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
 public function up():void{
    $logging=DB::selectOne('SELECT @@log_bin AS enabled, @@log_bin_trust_function_creators AS trusted');if($logging->enabled&&!$logging->trusted){$grants=implode(' ',array_map(fn($r)=>implode(' ',(array)$r),DB::select('SHOW GRANTS')));if(!preg_match('/(ALL PRIVILEGES ON \*\.\*|\bSUPER\b)/i',$grants))throw new RuntimeException('Reviewed trigger privileges required before opening DDL.');}
    Schema::create('accounting_opening_postings',function(Blueprint $t){
        $t->id();$t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();$t->foreignId('review_id')->constrained('accounting_cutover_reviews')->restrictOnDelete();
        foreach(['period_id'=>'accounting_periods','policy_id'=>'accounting_policy_versions','journal_id'=>'accounting_journals']as$c=>$table){$t->unsignedBigInteger($c)->nullable();$t->foreign(['entity_id',$c],'opening_'.$c)->references(['entity_id','id'])->on($table)->restrictOnDelete();}
        $t->uuid('command_key');$t->char('request_sha256',64);$t->char('review_sha256',64);$t->json('plan');$t->json('journal_payload');$t->char('payload_sha256',64);$t->string('status')->default('prepared');$t->string('scope_acknowledgment',40);
        foreach(['backup','restore']as$type){$t->text($type.'_reference');$t->char($type.'_sha256',64);}
        $t->foreignId('created_by')->constrained('users')->restrictOnDelete();$t->timestamp('created_at');$t->timestamp('posted_at')->nullable();$t->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();$t->timestamp('cancelled_at')->nullable();$t->text('cancellation_reason')->nullable();
        $t->unique(['entity_id','command_key'],'opening_command');$t->unique('journal_id','opening_journal');
    });
    DB::statement("ALTER TABLE accounting_opening_postings ADD posted_entity BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status='posted' THEN entity_id ELSE NULL END) STORED, ADD UNIQUE KEY opening_entity_once (posted_entity), ADD live_review BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status<>'cancelled' THEN review_id ELSE NULL END) STORED, ADD UNIQUE KEY opening_review_once (live_review)");
    // Preserve per-profile and per-document uniqueness while permitting several banks in one opening journal.
    Schema::table('accounting_fx_entries',function(Blueprint $t){$t->unique(['profile_id','journal_id'],'fx_profile_journal_once');});
    Schema::table('accounting_fx_entries',function(Blueprint $t){$t->dropUnique('accounting_fx_entries_journal_id_unique');});
    $columns=DB::select('SHOW COLUMNS FROM accounting_opening_postings');$same=implode(' AND ',array_map(fn($c)=>'(NEW.'.$c->Field.' <=> OLD.'.$c->Field.')',array_filter($columns,fn($c)=>!in_array($c->Field,['status','journal_id','posted_at','cancelled_by','cancelled_at','cancellation_reason'])&&!str_contains($c->Extra,'GENERATED'))));
    DB::unprepared("CREATE TRIGGER opening_update BEFORE UPDATE ON accounting_opening_postings FOR EACH ROW BEGIN
        IF NOT ($same) OR OLD.status IN ('posted','cancelled') OR NOT ((OLD.status='prepared' AND NEW.status='prepared' AND OLD.journal_id IS NULL AND NEW.journal_id IS NOT NULL AND NEW.posted_at IS NULL AND NEW.cancelled_by IS NULL AND NEW.cancelled_at IS NULL AND NEW.cancellation_reason IS NULL) OR (OLD.status='prepared' AND NEW.status='posting' AND (NEW.journal_id <=> OLD.journal_id) AND NEW.posted_at IS NULL AND NEW.cancelled_by IS NULL AND NEW.cancelled_at IS NULL AND NEW.cancellation_reason IS NULL) OR (OLD.status='posting' AND NEW.status='posted' AND (NEW.journal_id <=> OLD.journal_id) AND NEW.posted_at IS NOT NULL AND NEW.cancelled_by IS NULL AND NEW.cancelled_at IS NULL AND NEW.cancellation_reason IS NULL AND EXISTS (SELECT 1 FROM accounting_journals j WHERE j.id=NEW.journal_id AND j.status='posted')) OR (OLD.status='prepared' AND NEW.status='cancelled' AND (NEW.journal_id <=> OLD.journal_id) AND NEW.posted_at IS NULL AND NEW.cancelled_by IS NOT NULL AND NEW.cancelled_by<>NEW.created_by AND NEW.cancelled_at IS NOT NULL AND NEW.cancellation_reason IS NOT NULL AND EXISTS (SELECT 1 FROM accounting_entities e WHERE e.id=NEW.entity_id AND e.finance_owner_id=NEW.cancelled_by))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Opening evidence and completed history are immutable'; END IF; END");
    DB::unprepared("CREATE TRIGGER opening_delete BEFORE DELETE ON accounting_opening_postings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Retain opening history'");
    $this->journalTrigger(true);
    DB::unprepared("CREATE TRIGGER opening_journal_guard BEFORE UPDATE ON accounting_journals FOR EACH ROW BEGIN IF NEW.status='posted' AND NEW.source_type='historical_opening' AND NOT EXISTS (SELECT 1 FROM accounting_opening_postings o JOIN accounting_entities e ON e.id=o.entity_id WHERE o.journal_id=NEW.id AND o.entity_id=NEW.entity_id AND o.status='posting' AND e.finance_owner_id=NEW.approved_by AND e.cutover_date=NEW.accounting_date AND e.cutover_approved_at IS NOT NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Opening requires the reviewed source authority'; END IF; END");
    $this->voidGuard(true);
 }
 private function voidGuard(bool $opening):void{
    $extra=$opening?" OR EXISTS (SELECT 1 FROM accounting_opening_postings o WHERE o.journal_id=OLD.id AND o.entity_id=OLD.entity_id AND o.status='cancelled' AND o.cancelled_by<>o.created_by)":"";
    DB::unprepared('DROP TRIGGER IF EXISTS pending_source_journal_guard');DB::unprepared("CREATE TRIGGER pending_source_journal_guard BEFORE UPDATE ON accounting_journals FOR EACH ROW BEGIN IF OLD.status='voided' OR (NEW.status='voided' AND (OLD.status NOT IN ('draft','submitted','approved') OR NOT (EXISTS (SELECT 1 FROM accounting_source_amendments a WHERE a.journal_id=OLD.id AND a.entity_id=OLD.entity_id AND a.status='processing' AND a.approved_by IS NOT NULL AND a.approved_by<>a.created_by) OR EXISTS (SELECT 1 FROM accounting_fx_voids v JOIN accounting_fx_documents d ON d.id=v.document_id WHERE d.journal_id=OLD.id AND d.entity_id=OLD.entity_id AND v.status='processing' AND v.approved_by IS NOT NULL AND v.approved_by<>v.created_by) $extra))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Only independently reviewed unposted sources may be voided'; END IF; END");
 }
    private function journalTrigger(bool $extended): void
    {
        $controlGuard = "NOT ((a.control_ledger='customer' AND NEW.source_type IN ('sales_invoice','sales_clearing','sales_allocation','sales_credit_note','sales_refund_authorization','sales_refund') AND EXISTS (SELECT 1 FROM accounting_sales_events e JOIN accounting_customer_entries c ON c.event_id=e.id WHERE e.journal_id=NEW.id AND e.entity_id=NEW.entity_id AND c.journal_id=NEW.id AND c.journal_line_id=l.id AND c.account_id=l.account_id AND c.debit_minor=l.debit_minor AND c.credit_minor=l.credit_minor)) OR (a.control_ledger='employee' AND NEW.source_type='sales_commission_post' AND EXISTS (SELECT 1 FROM accounting_sales_events e JOIN accounting_employee_entries c ON c.event_id=e.id WHERE e.journal_id=NEW.id AND e.entity_id=NEW.entity_id AND c.journal_id=NEW.id AND c.journal_line_id=l.id AND c.account_id=l.account_id AND c.debit_minor=l.debit_minor AND c.credit_minor=l.credit_minor)))";
        $controlGuard = str_replace("'sales_refund'", "'sales_refund','sales_chargeback'", $controlGuard);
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
    if(DB::table('accounting_opening_postings')->exists())throw new RuntimeException('Retain opening evidence and postings; use a forward fix.');
    DB::unprepared('DROP TRIGGER IF EXISTS opening_journal_guard');$this->journalTrigger(false);$this->voidGuard(false);
    // Restore the previous FX-aware guard, not its pre-FX version.
    $previous=require __DIR__.'/2026_12_08_000005_accounting_treasury_fx.php';$method=new ReflectionMethod($previous,'journalTrigger');$method->invoke($previous,true);
    Schema::table('accounting_fx_entries',function(Blueprint $t){$t->unique('journal_id');$t->dropUnique('fx_profile_journal_once');});Schema::drop('accounting_opening_postings');
 }
};
