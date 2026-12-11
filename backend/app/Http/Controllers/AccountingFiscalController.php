<?php
namespace App\Http\Controllers;
use App\Services\AccountingFiscalWorkflow;
use Illuminate\Http\Request;
class AccountingFiscalController extends Controller {
 public function overview(int $entity,Request $r,AccountingFiscalWorkflow $s){return response()->json([...$s->overview($entity,$r->user()),'sources'=>$s->choices($entity,$r->user()),'taxes'=>\Illuminate\Support\Facades\DB::table('accounting_tax_code_versions')->where('entity_id',$entity)->where('status','approved')->get(['id','code','version','rate'])]);}
 public function profile(int $entity,Request $r,AccountingFiscalWorkflow $s){return response()->json(['id'=>$s->profile($entity,$r->all(),$r->user())],201);}
 public function reviewProfile(int $entity,int $profile,Request $r,AccountingFiscalWorkflow $s){$s->reviewProfile($entity,$profile,$r->all(),$r->user());return response()->json(['ok'=>true]);}
 public function prepare(int $entity,Request $r,AccountingFiscalWorkflow $s){return response()->json(['id'=>$s->prepare($entity,$r->all(),$r->user())],201);}
 public function review(int $entity,int $intent,Request $r,AccountingFiscalWorkflow $s){$s->review($entity,$intent,$r->all(),$r->user());return response()->json(['ok'=>true]);}
 public function signingRequest(int $entity,int $intent,Request $r,AccountingFiscalWorkflow $s){return response(json_encode($s->signingRequest($entity,$intent,$r->user()),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),200,['Content-Type'=>'application/json','Content-Disposition'=>'attachment; filename="fiscal-signing-request-'.$intent.'.json"','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);}
 public function sign(int $entity,int $intent,Request $r,AccountingFiscalWorkflow $s){$s->sign($entity,$intent,$r->all(),$r->user());return response()->json(['ok'=>true]);}
 public function queue(int $entity,int $intent,Request $r,AccountingFiscalWorkflow $s){abort_if($r->all(),422);$s->queue($entity,$intent,$r->user());return response()->json(['ok'=>true]);}
 public function poll(int $entity,int $intent,Request $r,AccountingFiscalWorkflow $s){return response()->json($s->poll($entity,$intent,$r->all(),$r->user()));}
 public function block(int $entity,int $profile,Request $r,AccountingFiscalWorkflow $s){$s->blockProfile($entity,$profile,$r->all(),$r->user());return response()->json(['ok'=>true]);}
 public function withdraw(int $entity,int $intent,Request $r,AccountingFiscalWorkflow $s){$s->withdraw($entity,$intent,$r->all(),$r->user());return response()->json(['ok'=>true]);}
}
