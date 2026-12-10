<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
 public function up():void{Schema::create('accounting_issued_documents',function(Blueprint $t){$t->id();$t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();$t->unsignedBigInteger('sequence');$t->string('number',60)->unique();$t->string('source_kind',20);$t->unsignedBigInteger('source_id');$t->string('language',2);$t->json('snapshot');$t->char('snapshot_sha256',64);$t->char('file_sha256',64);$t->string('path',255)->unique();$t->foreignId('created_by')->constrained('users')->restrictOnDelete();$t->timestamp('created_at');$t->unique(['entity_id','sequence']);$t->unique(['entity_id','source_kind','source_id','language'],'financial_doc_once');});foreach(['UPDATE','DELETE']as$event)DB::unprepared('CREATE TRIGGER financial_doc_'.strtolower($event)." BEFORE $event ON accounting_issued_documents FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Issued financial documents are immutable'");}
 public function down():void{if(DB::table('accounting_issued_documents')->exists())throw new RuntimeException('Retain issued document numbers and snapshots; forward fix only');Schema::drop('accounting_issued_documents');}
};
