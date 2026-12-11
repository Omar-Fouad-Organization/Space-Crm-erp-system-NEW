<?php

namespace App\Http\Controllers;

use App\Services\AccountingLedger;
use Illuminate\Http\Request;

class AccountingController extends Controller
{
    public function setupOverview(Request $r,\App\Services\AccountingSetup $s){return response()->json($s->overview($r->user()))->header('Cache-Control','private, no-store');}
    public function setupSave(Request $r,\App\Services\AccountingSetup $s){return response()->json($s->save($r->all(),$r->user()),201);}
    public function setupSubmit(int $revision,Request $r,\App\Services\AccountingSetup $s){abort_if(count($r->all())>0,422);$s->submit($revision,$r->user());return response()->json(['ok'=>true,'posting_enabled'=>false]);}
    public function setupApprove(int $revision,Request $r,\App\Services\AccountingSetup $s){abort_if(array_diff(array_keys($r->all()),['entity_id']),422);$v=$r->validate(['entity_id'=>'required|integer|min:1']);$s->approve($revision,$v['entity_id'],$r->user());return response()->json(['ok'=>true,'posting_enabled'=>false]);}

    public function evidenceSources(int $entity,Request $r,\App\Services\AccountingEvidence $s){return response()->json($s->choices($entity,$r->user()));}
    public function evidenceOverview(int $entity,int $operation,Request $r,\App\Services\AccountingEvidence $s){return response()->json($s->overview($entity,$operation,$r->user()));}
    public function evidenceUpload(int $entity,int $operation,Request $r,\App\Services\AccountingEvidence $s){return response()->json(['id'=>$s->upload($entity,$operation,$r->all(),$r->user())],201);}
    public function evidenceRetry(int $entity,int $evidence,Request $r,\App\Services\AccountingEvidence $s){$s->retry($entity,$evidence,$r->user());return response()->noContent();}
    public function evidenceReview(int $entity,int $evidence,Request $r,\App\Services\AccountingEvidence $s){$s->review($entity,$evidence,$r->all(),$r->user());return response()->noContent();}
    public function evidenceDownload(int $entity,int $evidence,Request $r,\App\Services\AccountingEvidence $s){$f=$s->download($entity,$evidence,$r->user());return response()->streamDownload(fn()=>print($f['bytes']),$f['filename'],['Content-Type'=>'application/pdf','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);}
    public function financialDocuments(int $entity,Request $r,\App\Services\AccountingDocuments $s){return response()->json($s->archiveOverview($entity,$r->user()));}
    public function issueFinancialDocument(int $entity,Request $r,\App\Services\AccountingDocuments $s){return response()->json(['id'=>$s->issue($entity,$r->all(),$r->user())],201);}
    public function downloadFinancialDocument(int $entity,int $document,Request $r,\App\Services\AccountingDocuments $s){$f=$s->download($entity,$document,$r->user());return response()->streamDownload(fn()=>print($f['bytes']),$f['filename'],['Content-Type'=>'application/pdf','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);}
    public function bankWorkbook(int $entity,Request $r,\App\Services\AccountingBankWorkbook $s){return response()->json(['id'=>$s->prepare($entity,$r->all(),$r->user())],201);}
    public function bankAllocate(int $entity,int $statement,Request $r,\App\Services\AccountingBankAllocations $s){return response()->json(['id'=>$s->allocate($entity,$statement,$r->all(),$r->user())],201);}
    public function bankAllocationRelease(int $entity,int $statement,int $allocation,Request $r,\App\Services\AccountingBankAllocations $s){$s->release($entity,$statement,$allocation,$r->all(),$r->user());return response()->json(['ok'=>true]);}
    public function statementExport(int $entity,string $format,Request $r,\App\Services\AccountingStatementExports $s){$input=$r->query();$language=$input['language']??'en';abort_unless(in_array($language,['en','ar'],true),422);unset($input['language']);$bytes=$s->$format($entity,$input,$r->user(),$language);return response($bytes,200,['Content-Type'=>$format==='pdf'?'application/pdf':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','Content-Disposition'=>'attachment; filename="management-statements-'.$language.'.'.$format.'"','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);}
    public function cashForecastChoices(int $entity,Request $r,\App\Services\AccountingCashForecast $s){return response()->json($s->choices($entity,$r->user()));}
    public function cashForecast(int $entity,Request $r,\App\Services\AccountingCashForecast $s){return response()->json($s->report($entity,$r->query(),$r->user()));}
    public function presentationVersions(int $entity,Request $r,\App\Services\AccountingPresentation $s){return response()->json($s->versions($entity,$r->user()));}
    public function managementReport(int $entity,string $report,Request $r,\App\Services\AccountingManagement $s){return response()->json($s->$report($entity,$r->query(),$r->user()));}
    public function periodReviews(int $entity,Request $r,\App\Services\AccountingPeriodReview $s){return response()->json($s->overview($entity,$r->user()));}
    public function preparePeriodReview(int $entity,Request $r,\App\Services\AccountingPeriodReview $s){return response()->json(['id'=>$s->prepare($entity,$r->all(),$r->user())],201);}
    public function reviewPeriod(int $entity,int $review,Request $r,\App\Services\AccountingPeriodReview $s){$s->review($entity,$review,$r->all(),$r->user());return response()->json(['ok'=>true]);}
    public function expenseOptions(int $entity,Request $r,\App\Services\AccountingEmployeeExpenses $s){return response()->json($s->options($entity,$r->user()));}
    public function acquisitionReturnOptions(int $entity,Request $r,\App\Services\AccountingAcquisitionReturns $s){return response()->json($s->options($entity,$r->user()));}
    public function postAcquisitionReturn(int $entity,int $operation,Request $r,\App\Services\AccountingAcquisitionReturns $s){return response()->json($s->post($entity,$operation,$r->user()));}
    public function lifecycleOptions(int $entity,Request $r,\App\Services\AccountingLifecycle $s){return response()->json($s->options($entity,$r->user()));}
    public function recognitionOptions(int $entity,Request $r,\App\Services\AccountingRecognition $s){return response()->json($s->options($entity,$r->user()));}
    public function bankOverview(int $entity,Request $r,\App\Services\AccountingBankReconciliation $s){return response()->json($s->overview($entity,$r->user()));}
    public function bankDetail(int $entity,int $statement,Request $r,\App\Services\AccountingBankReconciliation $s){return response()->json($s->detail($entity,$statement,$r->user()));}
    public function bankPrepare(int $entity,Request $r,\App\Services\AccountingBankReconciliation $s){return response()->json(['id'=>$s->prepare($entity,$r->all(),$r->user())],201);}
    public function bankMatch(int $entity,int $statement,Request $r,\App\Services\AccountingBankReconciliation $s){return response()->json(['id'=>$s->match($entity,$statement,$r->all(),$r->user())],201);}
    public function bankRelease(int $entity,int $statement,int $match,Request $r,\App\Services\AccountingBankReconciliation $s){$s->release($entity,$statement,$match,$r->all(),$r->user());return response()->noContent();}
    public function bankReview(int $entity,int $statement,Request $r,\App\Services\AccountingBankReconciliation $s){$s->review($entity,$statement,$r->all(),$r->user());return response()->noContent();}
    public function budgetReport(int $entity,int $budget,Request $r,\App\Services\AccountingBudgets $s){return response()->json($s->report($entity,$budget,$r->user()));}
    public function operationSource(int $entity,int $operation,Request $r,\App\Services\AccountingOperations $s){return response()->json($s->sourceView($entity,$operation,$r->user()));}
    public function payrollControls(int $entity,Request $r,\App\Services\AccountingPayrollControls $s){return response()->json($s->report($entity,$r->query(),$r->user()));}
    public function payrollInstructions(int $entity,Request $r,\App\Services\AccountingPayrollControls $s){return response($s->csv($entity,$r->query(),$r->user()),200,['Content-Type'=>'text/csv; charset=UTF-8','Content-Disposition'=>'attachment; filename="payroll-review-instructions.csv"','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);}
    public function payrollSummary(Request $request,int $entity,int $run){return response()->json(app(\App\Services\AccountingPayrollAdjustments::class)->summary($entity,$run,$request->user()));}
    public function payrollOptions(Request $request,int $entity){return response()->json(app(\App\Services\AccountingPayroll::class)->options($entity,$request->user()));}
    public function operations(int $entity,string $domain,Request $r,\App\Services\AccountingOperations $s){return response()->json($s->overview($entity,$domain,$r->user(),$r->query()));}
    public function prepareOperation(int $entity,string $domain,string $kind,Request $r,\App\Services\AccountingOperations $s){return response()->json(['id'=>$s->prepare($entity,$domain,$kind,$r->all(),$r->user())],201);}
    public function reviewOperation(int $entity,int $operation,Request $r,\App\Services\AccountingOperations $s){$s->review($entity,$operation,$r->all(),$r->user());return response()->json(['status'=>'reviewed']);}
    public function index(Request $request, AccountingLedger $ledger)
    {
        $v = $request->validate(['entity_id' => 'nullable|integer|min:1']);
        return response()->json($ledger->overview(isset($v['entity_id']) ? (int) $v['entity_id'] : null, $request->user()));
    }

    public function entity(Request $request, AccountingLedger $ledger)
    {
        return response()->json(['id' => $ledger->createEntity($request->all(), $request->user())], 201);
    }

    public function membership(int $entity, Request $request, AccountingLedger $ledger)
    {
        $ledger->membership($entity, $request->all(), $request->user());
        return response()->json(['status' => 'updated']);
    }

    public function configure(int $entity, string $kind, Request $request, AccountingLedger $ledger)
    {
        if ($kind === 'tax_code_versions') {
            return response()->json(['id' => app(\App\Services\AccountingGovernance::class)->taxDraft($entity, $request->all(), $request->user())], 201);
        }
        if ($kind === 'chart-proposal') {
            abort_if(count($request->all()) > 0, 422);
            $ledger->installChart($entity, $request->user());
            return response()->json(['status' => 'proposal_installed', 'policy_approved' => false]);
        }
        return response()->json(['id' => $ledger->configure($entity, $kind, $request->all(), $request->user())], 201);
    }

    public function policy(int $entity, int $policy, Request $request, AccountingLedger $ledger)
    {
        abort_if(count($request->all()) > 0, 422);
        $ledger->approvePolicy($entity, $policy, $request->user());
        return response()->json(['status' => 'approved']);
    }

    public function tax(int $entity, int $tax, Request $request)
    {
        abort_if(count($request->all()) > 0, 422);
        app(\App\Services\AccountingGovernance::class)->approve($entity, $tax, 'tax', $request->user());
        return response()->json(['status' => 'approved']);
    }

    public function reject(int $entity, int $journal, Request $request, AccountingLedger $ledger)
    {
        $ledger->reject($entity, $journal, $request->all(), $request->user());
        return response()->json($ledger->journal($entity, $journal, $request->user()));
    }

    public function correct(int $entity, int $journal, Request $request, AccountingLedger $ledger)
    {
        return response()->json(['id' => $ledger->correct($entity, $journal, $request->all(), $request->user())], 201);
    }

    public function draft(int $entity, Request $request, AccountingLedger $ledger)
    {
        return response()->json(['id' => $ledger->draft($entity, $request->all(), $request->user())], 201);
    }

    public function sales(int $entity, int $deal, Request $request, \App\Services\AccountingSalesBridge $bridge)
    {
        return response()->json($bridge->preview($entity, $deal, $request->user()));
    }

    public function salesLedger(int $entity, int $deal, Request $request, \App\Services\AccountingSalesPosting $posting)
    {
        return response()->json($posting->overview($entity, $deal, $request->user()));
    }

    public function prepareSales(int $entity, string $kind, Request $request, \App\Services\AccountingSalesPosting $posting)
    {
        return response()->json(['id' => $posting->prepare($entity, $kind, $request->all(), $request->user())], 201);
    }

    public function approveSales(int $entity, string $kind, int $source, Request $request, \App\Services\AccountingSalesPosting $posting)
    {
        abort_if(count($request->all()) > 0, 422);
        return response()->json(['id' => $posting->approve($entity, $kind, $source, $request->user()), 'gl_posted' => false]);
    }

    public function amendSource(int $entity, string $kind, int $source, Request $request, \App\Services\AccountingSourceAmendments $service)
    { return response()->json(['id'=>$service->request($entity,$kind,$source,$request->all(),$request->user())],201); }
    public function approveAmendment(int $entity, int $amendment, Request $request, \App\Services\AccountingSourceAmendments $service)
    { abort_if(count($request->all())>0,422); return response()->json(['replacement_id'=>$service->approveAmendment($entity,$amendment,$request->user()),'gl_posted'=>false]); }
    public function fxOverview(int $entity, Request $r, \App\Services\AccountingFx $s){return response()->json($s->overview($entity,$r->user()));}
    public function fxProfile(int $entity, Request $r, \App\Services\AccountingFx $s){return response()->json(['id'=>$s->prepareProfile($entity,$r->all(),$r->user())],201);}
    public function fxProfileApprove(int $entity,int $profile, Request $r, \App\Services\AccountingFx $s){abort_if(count($r->all())>0,422);$s->approveProfile($entity,$profile,$r->user());return response()->json(['approved'=>true]);}
    public function fxDocument(int $entity, Request $r, \App\Services\AccountingFx $s){return response()->json(['id'=>$s->prepare($entity,$r->all(),$r->user())],201);}
    public function fxApprove(int $entity,int $document, Request $r, \App\Services\AccountingFx $s){abort_if(count($r->all())>0,422);return response()->json(['id'=>$s->approve($entity,$document,$r->user())]);}
    public function fxVoid(int $entity,int $document, Request $r, \App\Services\AccountingFx $s){return response()->json(['id'=>$s->requestVoid($entity,$document,$r->all(),$r->user())],201);}
    public function fxVoidApprove(int $entity,int $void, Request $r, \App\Services\AccountingFx $s){abort_if(count($r->all())>0,422);$s->approveVoid($entity,$void,$r->user());return response()->json(['approved'=>true]);}
    public function historicalCommissions(int $entity,Request $r,\App\Services\AccountingHistoricalCommissions $s){return response()->json($s->overview($entity,$r->user()));}
    public function commissionBooking(int $entity,Request $r,\App\Services\AccountingHistoricalCommissions $s){return response()->json(['id'=>$s->prepare($entity,$r->all(),$r->user())],201);}
    public function cancelCommissionBooking(int $entity,int $booking,Request $r,\App\Services\AccountingHistoricalCommissions $s){$s->cancel($entity,$booking,$r->all(),$r->user());return response()->json(['cancelled'=>true]);}
    public function priceReductions(int $entity,int $deal,Request $r,\App\Services\AccountingPostInvoicePrices $s){return response()->json($s->overview($entity,$deal,$r->user()));}
    public function preparePriceReduction(int $entity,int $deal,Request $r,\App\Services\AccountingPostInvoicePrices $s){return response()->json(['id'=>$s->prepareReduction($entity,$deal,$r->all(),$r->user())],201);}
    public function reviewPriceReduction(int $entity,int $amendment,Request $r,\App\Services\AccountingPostInvoicePrices $s){$s->review($entity,$amendment,$r->all(),$r->user());return response()->json(['reviewed'=>true]);}
    public function futurePolicies(int $entity,int $deal,Request $r,\App\Services\AccountingProspectivePolicies $s){return response()->json($s->overview($entity,$deal,$r->user()));}
    public function prepareFuturePolicy(int $entity,int $deal,Request $r,\App\Services\AccountingProspectivePolicies $s){return response()->json(['id'=>$s->preparePolicy($entity,$deal,$r->all(),$r->user())],201);}
    public function reviewFuturePolicy(int $entity,int $amendment,Request $r,\App\Services\AccountingProspectivePolicies $s){$s->review($entity,$amendment,$r->all(),$r->user());return response()->json(['reviewed'=>true]);}
    public function openingAdjustments(int $entity,int $deal,Request $r,\App\Services\AccountingOpeningAdjustments $s){return response()->json($s->lookup($entity,$deal,$r->user()));}
    public function cutoverOverview(int $entity,Request $r,\App\Services\AccountingCutoverReview $s){return response()->json($s->overview($entity,$r->user()));}
    public function openingPrepare(int $entity,Request $r,\App\Services\AccountingOpeningPosting $s){return response()->json(['id'=>$s->prepare($entity,$r->all(),$r->user())],201);}
    public function openingCancel(int $entity,int $opening,Request $r,\App\Services\AccountingOpeningPosting $s){$s->cancel($entity,$opening,$r->all(),$r->user());return response()->json(['cancelled'=>true]);}
    public function cutoverPrepare(int $entity,Request $r,\App\Services\AccountingCutoverReview $s){return response()->json(['id'=>$s->prepare($entity,$r->all(),$r->user())],201);}
    public function cutoverReview(int $entity,int $review,Request $r,\App\Services\AccountingCutoverReview $s){abort_if(count($r->all())>0,422);$s->review($entity,$review,$r->user());return response()->json(['reviewed'=>true,'activated'=>false]);}
    public function captureSales(int $entity, int $deal, Request $request, \App\Services\AccountingSalesBridge $bridge)
    {
        abort_if(array_diff(array_keys($request->all()), ['source_sha256']), 422);
        $v = $request->validate(['source_sha256' => 'required|string|regex:/^[a-f0-9]{64}$/D']);
        return response()->json(['id' => $bridge->capture($entity, $deal, $v['source_sha256'], $request->user()), 'gl_posted' => false], 201);
    }

    public function transition(int $entity, int $journal, string $action, Request $request, AccountingLedger $ledger)
    {
        abort_if(count($request->all()) > 0, 422);
        $ledger->transition($entity, $journal, $action, $request->user());
        return response()->json($ledger->journal($entity, $journal, $request->user()));
    }

    public function journal(int $entity, int $journal, Request $request, AccountingLedger $ledger)
    {
        return response()->json($ledger->journal($entity, $journal, $request->user()));
    }

    public function closeReadiness(int $entity,int $period,Request $r,\App\Services\AccountingCloseReadiness $s){return response()->json($s->report($entity,$period,$r->user()));}
    public function statementsCsv(int $entity,Request $r,\App\Services\AccountingReports $s){app(\App\Services\PermissionPolicy::class)->authorize('accounting.reports_export',$r->user());$report=$s->statements($entity,$r->all(),$r->user());return response()->streamDownload(function()use($report){$f=fopen('php://output','w');fwrite($f,"\xEF\xBB\xBF");fputcsv($f,['Account','Name','Type','Opening debit minus credit EGP','Movement EGP','Closing debit minus credit EGP'],',','"','');foreach($report['current']['accounts']as$row){$safe=fn($v)=>preg_match('/^[\s\x{FEFF}]*[=+@-]/u',(string)$v)?"'".$v:$v;fputcsv($f,[$safe($row['code']),$safe($row['name']),$row['type'],$row['opening'],$row['movement'],$row['closing']],',','"','');}fclose($f);},'management-ledger-'.$report['from'].'-'.$report['to'].'.csv',['Content-Type'=>'text/csv; charset=UTF-8','Cache-Control'=>'private, no-store']);}
    public function statements(int $entity,Request $r,\App\Services\AccountingReports $s){return response()->json($s->statements($entity,$r->all(),$r->user()));}
    public function generalLedger(int $entity,Request $r,\App\Services\AccountingReports $s){return response()->json($s->ledger($entity,$r->all(),$r->user()));}
    public function trialBalance(int $entity, Request $request, AccountingLedger $ledger)
    {
        return response()->json($ledger->trialBalance($entity, $request->user()));
    }

    public function reverse(int $entity, int $journal, Request $request, AccountingLedger $ledger)
    {
        return response()->json(['id' => $ledger->reverse($entity, $journal, $request->all(), $request->user())], 201);
    }

    public function period(int $entity, int $period, Request $request, AccountingLedger $ledger)
    {
        $ledger->periodLock($entity, $period, $request->all(), $request->user());
        return response()->json(['status' => 'updated', 'certified_close' => false]);
    }
}
