<?php

namespace App\Http\Controllers;

use App\Services\{CommissionLedger, CommissionOperations, CommissionStatement};
use Illuminate\Http\Request;

class CommissionLedgerController extends Controller
{
    private function active(): void
    {
        abort_unless(app(CommissionLedger::class)->enabled() && config('authorization.enabled'), 503, 'Receipt-linked commissions are inactive.');
    }

    public function index(Request $request, CommissionStatement $statement)
    {
        $this->active();
        return response()->json($statement->index($request->query(), $request->user()));
    }

    public function history(int $id, Request $request, CommissionStatement $statement)
    {
        $this->active();
        return response()->json($statement->history($id, $request->query(), $request->user()));
    }

    public function request(Request $request, CommissionOperations $operations)
    {
        $this->active();
        return response()->json(['data' => $operations->request($request->all(), $request->user())], 201);
    }

    public function review(string $id, Request $request, CommissionOperations $operations)
    {
        $this->active();
        return response()->json(['data' => $operations->review($id, $request->all(), $request->user())]);
    }
}
