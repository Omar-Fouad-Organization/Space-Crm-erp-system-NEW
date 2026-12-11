<?php
namespace Tests\Feature;
use App\Services\{AccountingOperations,AccountingBudgets};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PurchasingFixture;
use Tests\TestCase;
class AccountingBudgetsTest extends TestCase
{
    use RefreshDatabase;
    private function data():array{return ['code'=>'SYNTH_ENVELOPE','name'=>'Synthetic shared allowance','total'=>'2000000','event_month'=>'2027-01','assumptions'=>'Synthetic owner-reviewed forecast assumptions, not actual obligations','lines'=>[['code'=>'HALL','category'=>'Synthetic hall costs','month'=>'2026-12','amount'=>'200000'],['code'=>'TRAVEL','category'=>'Synthetic buyer travel','month'=>'2026-11','amount'=>'200000'],['code'=>'SYSTEMS','category'=>'Synthetic systems','month'=>'2027-01','amount'=>'200000']]];}
    private function budget($f,array $data):int{config(['accounting.budgets_enabled'=>true]);$s=app(AccountingOperations::class);$id=$s->prepare($f->entity,'budgets','budget',$f->header($data),$f->maker);$s->review($f->entity,$id,['decision'=>'approved','review_note'=>'Synthetic independent complete shared-envelope and actual calendar review'],$f->reviewer);return $id;}
    public function test_two_million_shared_envelope_allocating_six_hundred_thousand_preserves_one_point_four_million_without_posting():void
    {
        $f=new PurchasingFixture;$before=DB::table('accounting_journals')->count();$id=$this->budget($f,$this->data());$report=app(AccountingBudgets::class)->report($f->entity,$id,$f->maker);$this->assertSame(200000000,$report['plan']['total_minor']);$this->assertSame(60000000,$report['plan']['allocated_minor']);$this->assertSame(140000000,$report['plan']['unallocated_minor']);$this->assertSame(['2026-11','2026-12','2027-01'],$report['plan']['months']);$this->assertSame($before,DB::table('accounting_journals')->count());$this->assertSame(0,DB::table('accounting_outbox')->count());
    }
    public function test_posted_partial_invoice_is_actual_and_only_remaining_order_quantity_is_commitment():void
    {
        $f=new PurchasingFixture;$data=$this->data();$data['lines'][0]['remaining_estimate']='25000';$budget=$this->budget($f,$data);$request=$f->source('request',['estimate'=>'150000','description'=>'Synthetic linked budget request','budget_reference'=>'SYNTH-REVIEW','budget_id'=>$budget,'budget_line_code'=>'HALL']);$q=$f->source('quotation',['request_id'=>$request,'party_id'=>$f->supplier,'net'=>'150000']);$order=$f->source('order',['quotation_id'=>$q,'items'=>[['key'=>'HALL','description'=>'Synthetic planned hall service','quantity'=>'3','unit_net'=>'50000','classification'=>'expense','account_id'=>$f->accounts['P5900']]]]);$f->purchaseInvoice($order,'1');$r=app(AccountingBudgets::class)->report($f->entity,$budget,$f->maker);$this->assertSame(5000000,$r['actual_minor']);$this->assertSame(10000000,$r['commitment_minor']);$hall=collect($r['rows'])->firstWhere('code','HALL');$this->assertSame(2500000,$hall['remaining_estimate_minor']);$this->assertSame(17500000,$hall['estimate_at_completion_minor']);$this->assertSame(2500000,$hall['variance_minor']);
        $f->source('order_cancel',['order_id'=>$order,'items'=>[['key'=>'HALL','quantity'=>'1']]]);$this->assertSame(5000000,app(AccountingBudgets::class)->report($f->entity,$budget,$f->maker)['commitment_minor']);
    }
    public function test_revisions_preserve_old_versions_and_show_negative_variance_without_capping_actuals():void
    {
        $f=new PurchasingFixture;$old=$this->budget($f,$this->data());$d=$this->data();$d['supersedes_id']=$old;$d['total']='100000';$d['lines']=[['code'=>'HALL','category'=>'Synthetic revised hall costs','month'=>'2026-12','amount'=>'100000']];$id=$this->budget($f,$d);$this->assertSame(2,json_decode(DB::table('accounting_operations')->find($id)->plan,true)['version']);$this->assertSame(200000000,json_decode(DB::table('accounting_operations')->find($old)->plan,true)['total_minor']);$this->assertSame($id,app(AccountingBudgets::class)->latest($f->entity,$f->expo,'SYNTH_ENVELOPE')->id);
        $request=$f->source('request',['estimate'=>'150000','description'=>'Synthetic explicitly reviewed over-budget request','budget_reference'=>'SYNTH-REVIEW','budget_id'=>$id,'budget_line_code'=>'HALL']);$q=$f->source('quotation',['request_id'=>$request,'party_id'=>$f->supplier,'net'=>'150000']);$f->source('order',['quotation_id'=>$q,'items'=>[['key'=>'HALL','description'=>'Synthetic separately approved overrun','quantity'=>'3','unit_net'=>'50000','classification'=>'expense','account_id'=>$f->accounts['P5900']]]]);$r=app(AccountingBudgets::class)->report($f->entity,$id,$f->maker);$this->assertSame(-5000000,collect($r['rows'])->firstWhere('code','HALL')['variance_minor']);
    }
    public function test_forecast_revisions_retain_estimates_without_posting_and_reject_negative_estimates():void
    {
        $f=new PurchasingFixture;$d=$this->data();$d['lines'][0]['remaining_estimate']='12500';$old=$this->budget($f,$d);$before=DB::table('accounting_journals')->count();$d['supersedes_id']=$old;$d['lines'][0]['remaining_estimate']='25000';$new=$this->budget($f,$d);$service=app(AccountingBudgets::class);
        $this->assertSame(1250000,collect($service->report($f->entity,$old,$f->maker)['rows'])->firstWhere('code','HALL')['remaining_estimate_minor']);$this->assertSame(2500000,collect($service->report($f->entity,$new,$f->maker)['rows'])->firstWhere('code','HALL')['estimate_at_completion_minor']);$this->assertSame($before,DB::table('accounting_journals')->count());$this->assertSame(0,DB::table('accounting_outbox')->count());
        $d['supersedes_id']=$new;$d['lines'][0]['remaining_estimate']='-1';$this->actingAs($f->maker)->postJson('/api/accounting/'.$f->entity.'/operations/budgets/budget',$f->header($d))->assertUnprocessable();
    }
    public function test_invalid_calendar_overallocation_self_approval_and_stale_revision_fail_closed():void
    {
        $f=new PurchasingFixture;config(['accounting.budgets_enabled'=>true]);$d=$this->data();$d['event_month']='2027-02';$url='/api/accounting/'.$f->entity.'/operations/budgets/budget';$this->actingAs($f->maker)->postJson($url,$f->header($d))->assertUnprocessable();$d=$this->data();$d['total']='100';$this->postJson($url,$f->header($d))->assertUnprocessable();$s=app(AccountingOperations::class);$id=$s->prepare($f->entity,'budgets','budget',$f->header($this->data()),$f->maker);$this->postJson('/api/accounting/'.$f->entity.'/operations/'.$id.'/review',['decision'=>'approved','review_note'=>'Synthetic disallowed self approval'])->assertForbidden();$s->review($f->entity,$id,['decision'=>'approved','review_note'=>'Synthetic independent approval of initial budget'],$f->reviewer);$d=$this->data();$d['supersedes_id']=$id;$this->budget($f,$d);$this->actingAs($f->maker)->postJson($url,$f->header($d))->assertConflict();
    }
}
