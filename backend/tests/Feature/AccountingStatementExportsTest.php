<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\AccountingStatementExports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SalesLedgerFixture;
use Tests\TestCase;
class AccountingStatementExportsTest extends TestCase {
 use RefreshDatabase;
 public function test_pdf_fetch_transport_preserves_authentication_and_normal_attachment_downloads():void {
  $f=new SalesLedgerFixture;$f->invoice($f->enroll());$url='/api/accounting/'.$f->entity.'/statement-exports/pdf?from=2026-12-08&to=2026-12-10';
  $this->withHeader('X-SPACE-Download','fetch')->get($url)->assertUnauthorized();
  $this->actingAs($f->maker);$fetch=$this->get($url)->assertOk()->assertHeaderMissing('Content-Disposition')->assertHeader('X-Content-Type-Options','nosniff')->assertHeader('Cache-Control','no-store, private');
  $this->assertStringStartsWith('%PDF-',$fetch->getContent());
  $this->flushHeaders();$normal=$this->get($url)->assertOk();$this->assertStringContainsString('attachment;',$normal->headers->get('Content-Disposition'));
  $this->withHeader('X-SPACE-Download','fetch')->get($url.'&language=invalid')->assertUnprocessable();
  $actor=User::factory()->create(['role'=>'sales','status'=>'active']);$this->actingAs($actor)->get($url)->assertForbidden();
 }
 public function test_private_statement_downloads_contain_typed_numbers_and_correct_complete_posted_books():void {$f=new SalesLedgerFixture;$f->invoice($f->enroll());$before=DB::table('accounting_journal_lines')->orderBy('id')->get()->toJson();$q='?from=2026-12-08&to=2026-12-10';$this->actingAs($f->maker);$response=$this->get('/api/accounting/'.$f->entity.'/statements.xlsx'.$q)->assertOk()->assertHeader('Cache-Control','no-store, private');$file=tempnam(sys_get_temp_dir(),'synthetic-statement-');file_put_contents($file,$response->getContent());$z=new \ZipArchive;$this->assertTrue($z->open($file)===true);$xml=$z->getFromName('xl/worksheets/sheet1.xml');$this->assertStringContainsString('t="n"><v>10260.00</v>',$xml);$this->assertStringNotContainsString('<f>',$xml);$this->assertStringContainsString('freeze',str_replace('frozen','freeze',$xml));$z->close();unlink($file);$dir=storage_path('test-artifacts/financial-statements');if(!is_dir($dir))mkdir($dir,0700,true);file_put_contents($dir.'/management-en.xlsx',$response->getContent());foreach(['en','ar']as$lang){$pdf=$this->get('/api/accounting/'.$f->entity.'/statements.pdf'.$q.'&language='.$lang)->assertOk()->assertHeader('Content-Type','application/pdf');$this->assertStringStartsWith('%PDF-',$pdf->getContent());file_put_contents($dir.'/management-'.$lang.'.pdf',$pdf->getContent());}$this->assertSame($before,DB::table('accounting_journal_lines')->orderBy('id')->get()->toJson());}
 public function test_statement_exports_enforce_report_permissions_and_reject_invalid_language():void {$f=new SalesLedgerFixture;$this->actingAs($f->maker)->getJson('/api/accounting/'.$f->entity.'/statements.pdf?from=2026-12-08&to=2026-12-10&language=invalid')->assertUnprocessable();$user=User::factory()->create(['role'=>'sales','status'=>'active']);$this->actingAs($user)->getJson('/api/accounting/'.$f->entity.'/statements.xlsx?from=2026-12-08&to=2026-12-10')->assertForbidden();}
}
