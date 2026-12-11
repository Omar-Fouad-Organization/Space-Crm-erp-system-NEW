<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
    private function guard(bool $enable):void
    {
        $body=DB::selectOne("SELECT ACTION_STATEMENT AS body FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='operation_update'")?->body;
        $from=$enable?"OLD.kind='supplier'":"OLD.kind IN ('supplier','employee_setup')";$to=$enable?"OLD.kind IN ('supplier','employee_setup')":"OLD.kind='supplier'";if(!$body||substr_count($body,$from)!==1)throw new RuntimeException('Unexpected operating guard; inspect actual schema.');
        DB::unprepared('DROP TRIGGER operation_update');DB::unprepared('CREATE TRIGGER operation_update BEFORE UPDATE ON accounting_operations FOR EACH ROW '.str_replace($from,$to,$body));
    }
    public function up():void
    {
        $body=DB::selectOne("SELECT ACTION_STATEMENT AS body FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='operation_update'")?->body;if(!$body||substr_count($body,"OLD.kind='supplier'")!==1)throw new RuntimeException('Unexpected operating guard; no payroll DDL applied.');DB::unprepared('CREATE TRIGGER payroll_privilege_probe BEFORE DELETE ON accounting_entities FOR EACH ROW BEGIN END');DB::unprepared('DROP TRIGGER payroll_privilege_probe');
        Schema::create('accounting_payroll_months',function(Blueprint $t){$t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();$t->foreignId('employee_id')->constrained('employees')->restrictOnDelete();$t->string('month',7);$t->foreignId('operation_id')->unique()->constrained('accounting_operations')->restrictOnDelete();$t->primary(['entity_id','employee_id','month'],'payroll_month_once');});
        Schema::create('accounting_payroll_commissions',function(Blueprint $t){$t->uuid('action_id')->primary();$t->foreign('action_id')->references('id')->on('commission_actions')->restrictOnDelete();$t->foreignId('operation_id')->constrained('accounting_operations')->restrictOnDelete();});
        Schema::create('accounting_payroll_cash_references',function(Blueprint $t){$t->char('reference_key',64)->primary();$t->uuid('action_id')->nullable()->unique();$t->foreign('action_id')->references('id')->on('commission_actions')->restrictOnDelete();$t->foreignId('operation_id')->nullable()->unique()->constrained('accounting_operations')->restrictOnDelete();});
        DB::unprepared("CREATE TRIGGER payroll_cash_insert BEFORE INSERT ON accounting_payroll_cash_references FOR EACH ROW BEGIN IF NOT ((NEW.action_id IS NOT NULL AND NEW.operation_id IS NULL AND EXISTS(SELECT 1 FROM commission_actions a WHERE a.id=NEW.action_id AND a.reference_key=NEW.reference_key AND a.kind IN ('payout','recovery') AND a.currency='EGP')) OR (NEW.action_id IS NULL AND NEW.operation_id IS NOT NULL AND EXISTS(SELECT 1 FROM accounting_operations s WHERE s.id=NEW.operation_id AND s.domain='payroll' AND s.kind='salary_payment' AND s.status='draft'))) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bind cash reference to its original salary or native commission command'; END IF; END");
        DB::unprepared("CREATE TRIGGER payroll_month_insert BEFORE INSERT ON accounting_payroll_months FOR EACH ROW BEGIN IF NOT EXISTS(SELECT 1 FROM accounting_operations s WHERE s.id=NEW.operation_id AND s.entity_id=NEW.entity_id AND s.domain='payroll' AND s.kind='run' AND s.status='approved' AND CAST(JSON_UNQUOTE(JSON_EXTRACT(s.plan,'$.employee_id')) AS UNSIGNED)=NEW.employee_id AND JSON_UNQUOTE(JSON_EXTRACT(s.plan,'$.month'))=NEW.month) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Month claim must match its approved payroll source'; END IF; END");
        DB::unprepared("CREATE TRIGGER payroll_commission_insert BEFORE INSERT ON accounting_payroll_commissions FOR EACH ROW BEGIN IF NOT EXISTS(SELECT 1 FROM accounting_operations s JOIN commission_actions a ON a.id=NEW.action_id WHERE s.id=NEW.operation_id AND s.domain='payroll' AND s.kind='run' AND s.status='approved' AND a.status='approved' AND a.kind IN ('payout','recovery') AND JSON_CONTAINS(s.plan,JSON_OBJECT('action_id',NEW.action_id),'$.commission_actions')) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Commission claim must match existing approved payroll evidence'; END IF; END");
        foreach(['accounting_payroll_months','accounting_payroll_commissions','accounting_payroll_cash_references']as$table)foreach(['UPDATE','DELETE']as$event)DB::unprepared("CREATE TRIGGER {$table}_".strtolower($event)." BEFORE $event ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Retain approved payroll and commission evidence'");$this->guard(true);
    }
    public function down():void
    {
        if(DB::table('accounting_operations')->where('domain','payroll')->exists()||DB::table('accounting_payroll_cash_references')->exists())throw new RuntimeException('Retain payroll and cash-reference evidence; use a forward fix.');$this->guard(false);Schema::drop('accounting_payroll_cash_references');Schema::drop('accounting_payroll_commissions');Schema::drop('accounting_payroll_months');
    }
};
