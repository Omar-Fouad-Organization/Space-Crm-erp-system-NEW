<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
 public function up():void{
$logging=DB::selectOne('SELECT @@log_bin AS enabled, @@log_bin_trust_function_creators AS trusted');if($logging->enabled&&!$logging->trusted){$grants=implode(' ',array_map(fn($r)=>implode(' ',(array)$r),DB::select('SHOW GRANTS')));if(!preg_match('/(ALL PRIVILEGES ON \*\.\*|\bSUPER\b)/i',$grants))throw new RuntimeException('Reviewed trigger privileges required before FX DDL.');}

    Schema::create('accounting_cutover_reviews',function(Blueprint $t){$t->id();$t->foreignId('entity_id')->constrained('accounting_entities')->restrictOnDelete();$t->date('cutover_date');$t->string('mode',30);$t->string('statement_reference',191);$t->char('statement_sha256',64);$t->json('opening_lines');$t->json('source_refs');$t->char('source_sha256',64);$t->json('report');$t->char('payload_sha256',64);$t->uuid('command_key');$t->char('request_sha256',64);$t->string('status')->default('draft');$t->text('reason');$t->foreignId('created_by')->constrained('users')->restrictOnDelete();$t->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();$t->timestamp('created_at');$t->timestamp('reviewed_at')->nullable();$t->unique(['entity_id','command_key'],'cutover_review_command');$t->unique(['entity_id','payload_sha256'],'cutover_payload_once');});
    foreach(['UPDATE','DELETE']as$op)DB::unprepared('CREATE TRIGGER cutover_review_'.strtolower($op).' BEFORE '.$op." ON accounting_cutover_reviews FOR EACH ROW BEGIN IF OLD.status='reviewed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Reviewed cutover evidence is immutable'; END IF; END");
 }
 public function down():void{if(DB::table('accounting_cutover_reviews')->exists())throw new RuntimeException('Retain reviewed cutover evidence.');Schema::drop('accounting_cutover_reviews');}
};
