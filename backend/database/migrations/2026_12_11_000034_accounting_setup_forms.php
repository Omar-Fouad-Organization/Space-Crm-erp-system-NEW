<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
 public function up():void {
  Schema::create('accounting_setup_forms',function(Blueprint $t){$t->id();$t->json('details');$t->string('status',12)->default('draft');$t->foreignId('created_by')->constrained('users')->restrictOnDelete();$t->timestamp('created_at');$t->timestamp('submitted_at')->nullable();$t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();$t->timestamp('approved_at')->nullable();$t->foreignId('entity_id')->nullable()->constrained('accounting_entities')->restrictOnDelete();});
  Schema::create('accounting_demo_exclusions',function(Blueprint $t){$t->string('resource',64);$t->unsignedBigInteger('record_id');$t->timestamp('recorded_at');$t->primary(['resource','record_id']);});
  DB::unprepared("CREATE TRIGGER accounting_setup_insert BEFORE INSERT ON accounting_setup_forms FOR EACH ROW BEGIN IF NEW.status<>'draft' OR NEW.submitted_at IS NOT NULL OR NEW.approved_by IS NOT NULL OR NEW.approved_at IS NOT NULL OR NEW.entity_id IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Create a setup draft before review'; END IF; END");
  DB::unprepared("CREATE TRIGGER accounting_setup_update BEFORE UPDATE ON accounting_setup_forms FOR EACH ROW BEGIN IF NOT(NEW.details<=>OLD.details) OR NEW.created_by<>OLD.created_by OR NEW.created_at<>OLD.created_at OR NOT((OLD.status='draft' AND NEW.status='submitted' AND NEW.submitted_at IS NOT NULL AND NEW.approved_by IS NULL AND NEW.approved_at IS NULL AND NEW.entity_id IS NULL) OR (OLD.status='submitted' AND NEW.status='approved' AND (NEW.submitted_at<=>OLD.submitted_at) AND NEW.approved_by IS NOT NULL AND NEW.approved_by<>OLD.created_by AND NEW.approved_at IS NOT NULL AND NEW.entity_id IS NOT NULL)) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Retain setup revisions and independent approval'; END IF; END");
  foreach(['accounting_setup_forms','accounting_demo_exclusions']as$t)DB::unprepared("CREATE TRIGGER {$t}_retain BEFORE DELETE ON $t FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Retain accounting setup evidence'");
  DB::unprepared("CREATE TRIGGER accounting_demo_immutable BEFORE UPDATE ON accounting_demo_exclusions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Retain demo exclusions'");
 }
 public function down():void {if(DB::table('accounting_setup_forms')->exists()||DB::table('accounting_demo_exclusions')->exists())throw new RuntimeException('Retain setup and demo evidence; forward fix only');Schema::drop('accounting_demo_exclusions');Schema::drop('accounting_setup_forms');}
};
