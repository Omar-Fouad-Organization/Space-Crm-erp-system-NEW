<?php
namespace Tests\Feature;
use App\Services\{AccountingLedger,AccountingReports,AccountingCloseReadiness};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\{SalesLedgerFixture,PayrollFixture};
use Tests\TestCase;
class AccountingReportsTest extends TestCase
{
 use RefreshDatabase;
 private function journal($f,string $date,array $lines,bool $post=true):int{$id=app(AccountingLedger::class)->draft($f->entity,['command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>$date,'accounting_date'=>$date,'exhibition_id'=>DB::table('deals')->find($f->deal)->exhibition_id,'source_reference'=>'Synthetic report journal','description'=>'Synthetic reviewed financial reporting evidence','lines'=>array_map(fn($l)=>['account_id'=>$f->accounts[$l[0]],'debit'=>$l[1],'credit'=>$l[2]],$lines)],$f->maker);if($post)$f->post($id);return $id;}
 public function test_dated_books_comparatives_contra_accounts_and_ledger_use_only_posted_accounting_dates():void
 {
  $f=new SalesLedgerFixture;$this->journal($f,'2026-12-08',[['1010','1000','0'],['3100','0','1000']]);$this->journal($f,'2026-12-09',[['1010','200','0'],['4100','0','200']]);$this->journal($f,'2026-12-09',[['5500','30','0'],['1010','0','30']]);$this->journal($f,'2026-12-09',[['4400','10','0'],['1010','0','10']]);$this->journal($f,'2026-12-10',[['1010','999','0'],['4100','0','999']],false);$s=app(AccountingReports::class);$v=['from'=>'2026-12-09','to'=>'2026-12-09','compare_from'=>'2026-12-08','compare_to'=>'2026-12-08'];$r=$s->statements($f->entity,$v,$f->maker);$this->assertSame(['income'=>'190.00','expense'=>'30.00','profit'=>'160.00'],$r['current']['income_statement']);$this->assertSame('1160.00',$r['current']['balance_sheet']['assets']);$this->assertSame('1000.00',$r['current']['balance_sheet']['posted_equity']);$this->assertSame('0.00',$r['current']['balance_sheet']['difference']);$this->assertTrue($r['current']['trial_balance']['balanced']);$this->assertSame('0.00',$r['comparison']['income_statement']['profit']);$l=$s->ledger($f->entity,[...$v,'account_id'=>$f->accounts['1010']],$f->maker);$this->assertSame('1000.00',$l['opening']);$this->assertSame(3,$l['total']);$this->assertCount(3,$l['data']);$this->actingAs($f->maker)->getJson('/api/accounting/'.$f->entity.'/statements?from=2026-12-10&to=2026-12-08')->assertUnprocessable();
 }
 public function test_csv_uses_the_same_private_books_and_neutralizes_formula_names():void
 {
  $f=new SalesLedgerFixture;$id=app(AccountingLedger::class)->configure($f->entity,'accounts',['code'=>'XEXP','name'=>'=1+2','type'=>'expense','normal_balance'=>'debit','posting'=>true],$f->maker);$f->accounts['XEXP']=$id;$this->journal($f,'2026-12-09',[['XEXP','1','0'],['1010','0','1']]);$r=$this->actingAs($f->maker)->get('/api/accounting/'.$f->entity.'/statements.csv?from=2026-12-09&to=2026-12-09');$r->assertOk();$this->assertStringContainsString("'=1+2",$r->streamedContent());
 }
 public function test_export_permission_is_enforced_separately_from_statement_visibility():void
 {
  $f=new SalesLedgerFixture;$actor=\App\Models\User::factory()->create(['role'=>'finance','status'=>'active','all_exhibitions'=>true,'record_scope'=>'all']);DB::table('user_permission_overrides')->insert(['user_id'=>$actor->id,'permission'=>'accounting.reports_export','allowed'=>false,'granted_by'=>$f->reviewer->id,'created_at'=>now(),'updated_at'=>now()]);$actor->increment('auth_version');$actor->refresh();app(AccountingLedger::class)->membership($f->entity,['user_id'=>$actor->id,'access'=>true,'reason'=>'Synthetic report reader without export authorization'],$f->reviewer);$this->actingAs($actor)->getJson('/api/accounting/'.$f->entity.'/statements?from=2026-01-01&to=2026-12-31')->assertOk();$this->getJson('/api/accounting/'.$f->entity.'/statements.csv?from=2026-01-01&to=2026-12-31')->assertForbidden();
 }
 public function test_closing_readiness_detects_unposted_work_without_claiming_a_certified_close():void
 {
  $f=new SalesLedgerFixture;$this->journal($f,'2026-12-09',[['1010','100','0'],['3100','0','100']],false);$old=DB::table('accounting_periods')->find($f->period)->status;$r=app(AccountingCloseReadiness::class)->report($f->entity,$f->period,$f->maker);$this->assertFalse($r['certified_close']);$this->assertSame(1,$r['posting_exceptions']);$this->assertSame($old,DB::table('accounting_periods')->find($f->period)->status);$this->assertNotEmpty($r['external_checks']);
 }
 public function test_complete_reports_do_not_leak_or_silently_omit_private_salary_journals():void
 {
  $f=new PayrollFixture;$f->source('run',['employee_id'=>$f->employee,'party_id'=>$f->party,'contract_id'=>$f->contract,'month'=>'2026-11','earnings'=>[],'deductions'=>[],'commission_actions'=>[]]);$actor=\App\Models\User::factory()->create(['role'=>'finance','status'=>'active','all_exhibitions'=>true,'record_scope'=>'all']);DB::table('user_permission_overrides')->insert(['user_id'=>$actor->id,'permission'=>'employees.salary.view','allowed'=>false,'granted_by'=>$f->reviewer->id,'created_at'=>now(),'updated_at'=>now()]);$actor->increment('auth_version');$actor->refresh();app(AccountingLedger::class)->membership($f->entity,['user_id'=>$actor->id,'access'=>true,'reason'=>'Synthetic finance member without salary disclosure'],$f->reviewer);$this->actingAs($actor)->getJson('/api/accounting/'.$f->entity.'/statements?from=2026-01-01&to=2026-12-31')->assertForbidden();$this->getJson('/api/accounting/'.$f->entity.'/general-ledger?from=2026-01-01&to=2026-12-31&account_id='.$f->accounts['W5100'])->assertForbidden();
 }
}
