<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
 private const OLD="JSON_UNQUOTE(JSON_EXTRACT(c.snapshot,'$.evidence.basis'))='unperformed_unremitted_vat_reconciled_commission'";
 private const NEW="JSON_UNQUOTE(JSON_EXTRACT(c.snapshot,'$.evidence.basis')) IN ('unperformed_unremitted_vat_reconciled_commission','reviewed_earned_remitted_reconciled_commission')";
 private const ACTIVE="EXISTS(SELECT 1 FROM accounting_recognition_claims r JOIN accounting_operations s ON s.id=r.operation_id WHERE r.enrollment_id=NEW.enrollment_id AND r.status='active' AND s.status='approved')";
 private const BASE="COALESCE((SELECT CAST(JSON_UNQUOTE(JSON_EXTRACT(h.snapshot,'$.historical_performance.recognized_minor')) AS DECIMAL(38,0)) FROM accounting_customer_opening_adoptions h WHERE h.enrollment_id=NEW.enrollment_id AND h.entity_id=NEW.entity_id),0)";
 private const SUM="COALESCE((SELECT SUM(CASE WHEN s.kind='revenue' THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(s.plan,'$.gross_minor')) AS DECIMAL(38,0)) WHEN s.kind='revenue_reversal' AND EXISTS(SELECT 1 FROM accounting_outbox o WHERE o.journal_id=s.journal_id) THEN -CAST(JSON_UNQUOTE(JSON_EXTRACT(s.plan,'$.gross_minor')) AS DECIMAL(38,0)) ELSE 0 END) FROM accounting_operations s WHERE s.entity_id=NEW.entity_id AND s.domain='recognition' AND s.status='approved' AND CAST(JSON_UNQUOTE(JSON_EXTRACT(s.plan,'$.enrollment_id')) AS UNSIGNED)=NEW.enrollment_id),0)";
 private function changes(bool $up):void {
  $newActive='('.self::ACTIVE.' OR '.self::BASE.'>0)';$newSum='('.self::BASE.'+'.self::SUM.')';$work=[];
  foreach(['joint_opening_insert'=>['accounting_joint_opening_links','INSERT'],'joint_opening_post_guard'=>['accounting_journals','UPDATE'],'recognition_credit_insert'=>['accounting_sales_credit_notes','INSERT'],'recognition_credit_update'=>['accounting_sales_credit_notes','UPDATE']]as$name=>[$table,$event]){
   $r=DB::selectOne('SELECT ACTION_STATEMENT body FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?',[$name]);if(!$r)throw new RuntimeException('Historical performance trigger unavailable; no DDL applied');$body=$r->body;
   $pairs=str_starts_with($name,'joint_')?[[self::OLD,self::NEW]]:[[self::ACTIVE,$newActive],[self::SUM,$newSum]];
   foreach($pairs as[$old,$new]){$from=$up?$old:$new;$to=$up?$new:$old;if(substr_count($body,$from)!==1)throw new RuntimeException('Unexpected historical performance guard; no DDL applied');$body=str_replace($from,$to,$body);}
   $work[$name]=['table'=>$table,'event'=>$event,'old'=>$r->body,'new'=>$body];
  }
  DB::unprepared('CREATE TRIGGER historical_performance_probe BEFORE DELETE ON accounting_entities FOR EACH ROW BEGIN END');DB::unprepared('DROP TRIGGER historical_performance_probe');$changed=[];
  try{foreach($work as$name=>$w){$changed[$name]=$w;DB::unprepared('DROP TRIGGER '.$name);DB::unprepared('CREATE TRIGGER '.$name.' BEFORE '.$w['event'].' ON '.$w['table'].' FOR EACH ROW '.$w['new']);}}
  catch(\Throwable $e){foreach($changed as$name=>$w){DB::unprepared('DROP TRIGGER IF EXISTS '.$name);DB::unprepared('CREATE TRIGGER '.$name.' BEFORE '.$w['event'].' ON '.$w['table'].' FOR EACH ROW '.$w['old']);}throw $e;}
 }
 public function up():void{$this->changes(true);}
 public function down():void{if(DB::table('accounting_customer_opening_adoptions')->whereRaw("JSON_CONTAINS_PATH(snapshot,'one','$.historical_performance')=1")->exists())throw new RuntimeException('Retain earned/remitted historical sources; forward fix only');$this->changes(false);}
};
