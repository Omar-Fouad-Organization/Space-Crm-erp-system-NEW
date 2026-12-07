<?php

namespace App\Http\Controllers;

use App\Services\AccountingLedger;
use Illuminate\Http\Request;

class AccountingController extends Controller
{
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
