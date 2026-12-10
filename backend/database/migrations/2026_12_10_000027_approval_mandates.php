<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema};
return new class extends Migration {
 private function guard(bool $up):void {
  $from="NOT EXISTS(SELECT 1 FROM accounting_entities e WHERE e.id=OLD.entity_id AND e.finance_owner_id=NEW.approved_by)";
  $to="($from AND NOT EXISTS(SELECT 1 FROM accounting_approval_uses u WHERE u.operation_id=OLD.id AND u.entity_id=OLD.entity_id AND u.approver_id=NEW.approved_by))";
  $body=DB::selectOne("SELECT ACTION_STATEMENT AS b FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='operation_update'")?->b;
  $needle=$up?$from:$to;if(!$body||substr_count($body,$needle)!==1)throw new RuntimeException('Unexpected independent source-review guard');
  DB::unprepared('DROP TRIGGER operation_update');DB::unprepared('CREATE TRIGGER operation_update BEFORE UPDATE ON accounting_operations FOR EACH ROW '.str_replace($needle,$up?$to:$from,$body));
 }
 public function up():void {
  Schema::create('accounting_approval_uses',function(Blueprint $t){$t->unsignedBigInteger('entity_id');$t->unsignedBigInteger('operation_id')->primary();$t->unsignedBigInteger('mandate_id');foreach(['operation_id','mandate_id']as$k)$t->foreign(['entity_id',$k],'au_'.$k)->references(['entity_id','id'])->on('accounting_operations')->restrictOnDelete();$t->foreignId('approver_id')->constrained('users')->restrictOnDelete();$t->unsignedBigInteger('amount_minor');$t->timestamp('created_at');});
  DB::unprepared(<<<'SQL'
CREATE TRIGGER approval_use_insert BEFORE INSERT ON accounting_approval_uses FOR EACH ROW
BEGIN
 DECLARE exposure DECIMAL(38,0) DEFAULT 0;
 SELECT GREATEST(
  COALESCE((SELECT MAX(ABS(CAST(JSON_UNQUOTE(JSON_EXTRACT(s.plan,CONCAT('$.',k.n))) AS DECIMAL(38,0))))
   FROM JSON_TABLE(JSON_KEYS(s.plan),'$[*]' COLUMNS(n VARCHAR(100) PATH '$')) k
   WHERE k.n REGEXP '_minor$' AND JSON_TYPE(JSON_EXTRACT(s.plan,CONCAT('$.',k.n))) IN ('INTEGER','DOUBLE')),0),
  COALESCE((SELECT SUM(CAST(l.debit AS DECIMAL(20,2))*100)
   FROM JSON_TABLE(s.plan,'$.lines[*]' COLUMNS(debit VARCHAR(40) PATH '$.debit')) l),0)
 ) INTO exposure FROM accounting_operations s WHERE s.id=NEW.operation_id;
 IF NEW.amount_minor<>exposure OR NOT EXISTS(
  SELECT 1 FROM accounting_operations s JOIN accounting_operations m ON m.id=NEW.mandate_id JOIN users a ON a.id=NEW.approver_id
  WHERE s.id=NEW.operation_id AND s.entity_id=NEW.entity_id AND s.status='draft' AND s.created_by<>NEW.approver_id
   AND m.entity_id=NEW.entity_id AND m.domain='lifecycle' AND m.kind='approval_mandate' AND m.status='approved'
   AND m.approved_at<=s.created_at AND a.status='active'
   AND JSON_EXTRACT(m.plan,'$.approver_user_id')=NEW.approver_id
   AND JSON_UNQUOTE(JSON_EXTRACT(m.plan,'$.approval_domain'))=s.domain
   AND (JSON_UNQUOTE(JSON_EXTRACT(m.plan,'$.approval_kind'))='*' OR JSON_UNQUOTE(JSON_EXTRACT(m.plan,'$.approval_kind'))=s.kind)
   AND (m.exhibition_id IS NULL OR m.exhibition_id=s.exhibition_id)
   AND JSON_EXTRACT(m.plan,'$.enabled')=TRUE
   AND CAST(JSON_UNQUOTE(JSON_EXTRACT(m.plan,'$.ceiling_minor')) AS UNSIGNED)>=NEW.amount_minor
   AND JSON_UNQUOTE(JSON_EXTRACT(m.plan,'$.effective_on'))<=s.accounting_date
   AND JSON_UNQUOTE(JSON_EXTRACT(m.plan,'$.expires_on'))>=s.accounting_date
   AND NOT(s.domain='lifecycle' AND s.kind='approval_mandate')
 ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bind a valid independent prospective approval mandate'; END IF;
END
SQL);
  foreach(['UPDATE','DELETE']as$event)DB::unprepared('CREATE TRIGGER approval_use_'.strtolower($event)." BEFORE $event ON accounting_approval_uses FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Retain approval authority evidence'");$this->guard(true);
 }
 public function down():void {if(DB::table('accounting_approval_uses')->exists()||DB::table('accounting_operations')->where('domain','lifecycle')->where('kind','approval_mandate')->exists())throw new RuntimeException('Retain approval authority history; forward fix only');$this->guard(false);Schema::drop('accounting_approval_uses');}
};
