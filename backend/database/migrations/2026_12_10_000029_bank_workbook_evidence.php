<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
 public function up():void{Schema::create('accounting_bank_imports',function(Blueprint $t){$t->foreignId('statement_id')->primary()->constrained('accounting_bank_statements')->restrictOnDelete();$t->string('source_format',10);$t->char('source_sha256',64);$t->longText('encrypted_source');$t->foreignId('created_by')->constrained('users')->restrictOnDelete();$t->timestamp('created_at');});DB::unprepared("CREATE TRIGGER bank_import_insert BEFORE INSERT ON accounting_bank_imports FOR EACH ROW BEGIN IF NEW.source_format<>'xlsx' OR NOT EXISTS(SELECT 1 FROM accounting_bank_statements s WHERE s.id=NEW.statement_id AND s.status='draft' AND s.created_by=NEW.created_by) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Retain original workbook only against its draft bank source'; END IF; END");foreach(['UPDATE','DELETE']as$event)DB::unprepared('CREATE TRIGGER bank_import_'.strtolower($event)." BEFORE $event ON accounting_bank_imports FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Retain original encrypted bank workbook'");}
 public function down():void{if(DB::table('accounting_bank_imports')->exists())throw new RuntimeException('Retain original bank workbooks; forward fix only');Schema::drop('accounting_bank_imports');}
};
