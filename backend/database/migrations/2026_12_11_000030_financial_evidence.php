<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
 public function up():void {
  Schema::create('accounting_evidence',function(Blueprint $t){
   $t->id();$t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();
   $t->foreignId('operation_id')->constrained('accounting_operations')->restrictOnDelete();
   $t->foreignId('supersedes_id')->nullable()->unique()->constrained('accounting_evidence')->restrictOnDelete();
   $t->uuid('command_key');$t->char('request_sha256',64);$t->char('file_sha256',64);$t->unsignedInteger('size');
   $t->string('path')->unique();$t->string('label',160);$t->text('reason');
   $t->foreignId('created_by')->constrained('users')->restrictOnDelete();$t->timestamp('created_at');
   $t->unique(['entity_id','command_key']);$t->index(['entity_id','operation_id']);
  });
  Schema::create('accounting_evidence_scans',function(Blueprint $t){
   $t->id();$t->foreignId('evidence_id')->constrained('accounting_evidence')->restrictOnDelete();
   $t->string('status',20);$t->char('file_sha256',64);$t->string('engine',40)->nullable();$t->timestamp('created_at');
  });
  Schema::create('accounting_evidence_reviews',function(Blueprint $t){
   $t->id();$t->foreignId('evidence_id')->unique()->constrained('accounting_evidence')->restrictOnDelete();
   $t->foreignId('scan_id')->constrained('accounting_evidence_scans')->restrictOnDelete();
   $t->string('decision',20);$t->text('note');$t->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();$t->timestamp('created_at');
  });
  foreach(['accounting_evidence','accounting_evidence_scans','accounting_evidence_reviews']as$table)
   foreach(['UPDATE','DELETE']as$event)DB::unprepared("CREATE TRIGGER {$table}_".strtolower($event)." BEFORE $event ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Financial evidence history is immutable'");
  DB::unprepared("CREATE TRIGGER accounting_evidence_scan_insert BEFORE INSERT ON accounting_evidence_scans FOR EACH ROW BEGIN IF NEW.status NOT IN ('clean','infected','unavailable','tampered') OR NOT EXISTS(SELECT 1 FROM accounting_evidence e WHERE e.id=NEW.evidence_id AND e.file_sha256=NEW.file_sha256) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Scan must retain original evidence identity'; END IF; END");
  DB::unprepared("CREATE TRIGGER accounting_evidence_review_insert BEFORE INSERT ON accounting_evidence_reviews FOR EACH ROW BEGIN IF NEW.decision NOT IN ('approved','changes_requested') OR NOT EXISTS(SELECT 1 FROM accounting_evidence e JOIN accounting_evidence_scans s ON s.evidence_id=e.id JOIN accounting_operations o ON o.id=e.operation_id WHERE e.id=NEW.evidence_id AND s.id=NEW.scan_id AND s.status='clean' AND s.file_sha256=e.file_sha256 AND e.created_by<>NEW.reviewed_by AND o.created_by<>NEW.reviewed_by) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Review requires independent original clean evidence'; END IF; END");
 }
 public function down():void {
  if(DB::table('accounting_evidence')->exists())throw new RuntimeException('Retain financial evidence and reviews; forward fix only');
  foreach(['accounting_evidence_reviews','accounting_evidence_scans','accounting_evidence']as$t)Schema::drop($t);
 }
};
