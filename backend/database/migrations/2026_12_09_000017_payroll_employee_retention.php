<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up():void
    {
        DB::unprepared("CREATE TRIGGER payroll_employee_retention BEFORE DELETE ON employees FOR EACH ROW BEGIN IF EXISTS(SELECT 1 FROM accounting_operations s WHERE s.domain='payroll' AND CAST(JSON_UNQUOTE(JSON_EXTRACT(s.`input`,'$.employee_id')) AS UNSIGNED)=OLD.id) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Retain the original employee identity referenced by payroll evidence'; END IF; END");
    }
    public function down():void
    {
        if(DB::table('accounting_operations')->where('domain','payroll')->exists())throw new RuntimeException('Retain payroll employee identity protection; use a forward fix.');DB::unprepared('DROP TRIGGER payroll_employee_retention');
    }
};
