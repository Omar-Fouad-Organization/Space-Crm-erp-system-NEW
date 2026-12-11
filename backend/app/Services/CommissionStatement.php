<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Current balances and separately dated immutable movements; never mixes currencies. */
class CommissionStatement
{
    public function __construct(private CommissionLedger $ledger, private CommissionAccess $access) {}

    public function index(array $input, object $user): array
    {
        $this->access->permission('view', $user);
        abort_unless($this->ledger->enabled() && app(PermissionPolicy::class)->enabled(), 503, 'Receipt-linked commissions are inactive.');
        $v = Validator::make($input, ['salesperson_id' => 'nullable|integer|min:1', 'exhibition_id' => 'nullable|integer|min:1',
            'currency' => 'nullable|string|size:3', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:1|max:100'])->validate();
        $employee = $this->access->allEmployees($user) ? (isset($v['salesperson_id']) ? (int) $v['salesperson_id'] : null) : $user->id;
        abort_if(!$this->access->allEmployees($user) && isset($v['salesperson_id']) && (int) $v['salesperson_id'] !== $user->id, 403);
        $q = $this->access->accounts($user);
        if ($employee) $q->whereIn('id', DB::table('commission_policy_versions')->where('salesperson_id', $employee)->select('account_id'));
        if (isset($v['currency'])) $q->where('currency', $v['currency']);
        if (isset($v['exhibition_id'])) $q->whereIn('deal_id', DB::table('deals')->where('exhibition_id', $v['exhibition_id'])->select('id'));
        $filteredIds = (clone $q)->select('commission_accounts.id');
        $fullTotals = $this->totals($filteredIds, $employee);
        $page = $q->orderBy('id')->paginate($v['per_page'] ?? 25, ['*'], 'page', $v['page'] ?? 1);
        $rows = []; $totals = [];
        foreach ($page->items() as $account) {
            $row = $this->summary($account, $employee);
            $rows[] = $row;
            foreach ($row['balances'] as $key => $value) $totals[$account->currency][$key] = ($totals[$account->currency][$key] ?? 0) + CommissionMath::cents($value);
        }
        foreach ($totals as &$currency) foreach ($currency as &$value) $value = CommissionMath::money($value);
        unset($currency, $value);
        return ['data' => $rows, 'totals_by_currency' => $fullTotals, 'page_totals_by_currency' => $totals, 'total' => $page->total(), 'page' => $page->currentPage(),
            'last_page' => $page->lastPage(), 'balance_scope' => 'current balances; page totals only, never mixed across currencies',
            'activation' => ['new_deals' => (bool) config('commission_ledger.new_deals_enabled'), 'payouts' => (bool) config('commission_ledger.payouts_enabled'), 'historical_baselines' => (bool) config('commission_ledger.historical_baselines_enabled')]];
    }

    private function totals($accounts, ?int $employee): array
    {
        $entries = DB::table('commission_ledger_entries')->whereIn('account_id', clone $accounts)
            ->when($employee !== null, fn ($q) => $q->where('salesperson_id', $employee));
        $lots = (clone $entries)->select('currency', 'account_id')->selectRaw('COALESCE(source_entry_id, id) AS lot')
            ->selectRaw('SUM(earned_delta) AS earned, SUM(approved_delta) AS approved, SUM(cash_paid_delta) AS cash_paid, SUM(offset_paid_delta) AS offset_paid, SUM(cash_recovered_delta) AS cash_recovered, SUM(offset_recovered_delta) AS offset_recovered')
            ->groupBy('currency', 'account_id')->groupByRaw('COALESCE(source_entry_id, id)');
        $settled = '(cash_paid + offset_paid - cash_recovered - offset_recovered)';
        $rows = DB::query()->fromSub($lots, 'lots')->select('currency')
            ->selectRaw('SUM(earned) AS earned, SUM(approved) AS approved, SUM(cash_paid) AS cash_paid, SUM(offset_paid) AS offset_paid, SUM(cash_recovered) AS cash_recovered, SUM(offset_recovered) AS offset_recovered')
            ->selectRaw('SUM(GREATEST(0, earned - approved)) AS awaiting, SUM(GREATEST(0, approved - '.$settled.')) AS payable, SUM(GREATEST(0, earned - '.$settled.')) AS outstanding, SUM(GREATEST(0, '.$settled.' - earned)) AS clawback')->groupBy('currency')->get();
        $result = [];
        foreach ($rows as $row) { $values = (array) $row; unset($values['currency']); $result[$row->currency] = array_map(fn ($v) => CommissionMath::money(CommissionMath::cents((string) $v)), $values); }
        $whole = DB::table('commission_ledger_entries')->whereIn('account_id', clone $accounts)->select('account_id')
            ->selectRaw('SUM(potential_delta) AS potential, SUM(earned_delta) AS earned')->groupBy('account_id');
        $potentials = DB::table('commission_accounts AS a')->join('commission_policy_versions AS v', function ($join) { $join->on('v.account_id', '=', 'a.id')->on('v.version', '=', 'a.current_version'); })
            ->joinSub($whole, 'b', fn ($join) => $join->on('b.account_id', '=', 'a.id'))->select('a.currency')
            ->when($employee !== null, fn ($q) => $q->where('v.salesperson_id', $employee))
            ->selectRaw($employee === null ? 'SUM(b.potential) AS amount' : 'SUM(GREATEST(0, b.potential - b.earned)) AS amount')->groupBy('a.currency')->get();
        if ($employee !== null) foreach ($result as &$row) $row['potential'] = $row['earned'];
        unset($row);
        foreach ($potentials as $row) $result[$row->currency]['potential'] = CommissionMath::money(CommissionMath::cents((string) $row->amount) + ($employee === null ? 0 : CommissionMath::cents($result[$row->currency]['earned'] ?? '0')));
        return $result;
    }

    public function summary(object $account, ?int $employee = null): array
    {
        $version = $this->ledger->version($account);
        $all = $this->ledger->balances($account->id);
        $own = $employee ? $this->ledger->balances($account->id, $employee) : $all;
        $potential = $employee ? $own['earned_delta'] + ($version->salesperson_id === $employee ? max(0, $all['potential_delta'] - $all['earned_delta']) : 0) : $all['potential_delta'];
        $lots = $this->ledger->lots($account->id, $employee);
        $balances = ['potential' => $potential, 'earned' => $own['earned_delta'], 'approved' => $own['approved_delta'],
            'cash_paid' => $own['cash_paid_delta'], 'offset_paid' => $own['offset_paid_delta'], 'cash_recovered' => $own['cash_recovered_delta'], 'offset_recovered' => $own['offset_recovered_delta']];
        foreach (['awaiting', 'payable', 'outstanding', 'clawback'] as $key) $balances[$key] = array_sum(array_column($lots, $key));
        $deal = DB::table('deals')->find($account->deal_id);
        $cash = $this->ledger->cash($account->deal_id);
        return ['id' => $account->id, 'commission_id' => $account->commission_id, 'deal_id' => $deal->id, 'deal' => $deal->name,
            'client' => DB::table('clients')->where('id', $deal->client_id)->value('name'), 'exhibition_id' => $deal->exhibition_id,
            'salesperson_id' => $employee ?? $version->salesperson_id, 'salesperson' => DB::table('users')->where('id', $employee ?? $version->salesperson_id)->value('name'),
            'currency' => $account->currency, 'status' => $account->status, 'recognition_mode' => $account->recognition_mode, 'gl_reconciled' => (bool) app(AccountingHistoricalCommissions::class)->profile($account->id), 'gl_write_enabled' => app(AccountingDebitNotes::class)->accountWritable($account->id)&&app(AccountingProspectivePolicies::class)->writable($account->id)&&app(AccountingHistoricalCommissions::class)->enabled()&&app(AccountingJointOpening::class)->writable($account->id),
            // Future compensation terms of another employee are not part of an own-only statement.
            'rate' => !$employee || $version->salesperson_id === $employee ? $version->rate : null,
            'basis_rule' => $version->basis_rule, 'policy_version' => $account->current_version,
            'collected' => CommissionMath::money($cash['gross']), 'net_collected' => CommissionMath::money($cash['net']),
            'balances' => array_map(fn ($v) => CommissionMath::money($v), $balances)];
    }

    public function history(int $id, array $input, object $user): array
    {
        $account = $this->access->account($id, $user);
        $v = Validator::make($input, ['from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d'.(!empty($input['from']) ? '|after_or_equal:from' : ''), 'page' => 'nullable|integer|min:1'])->validate();
        $employee = $this->access->allEmployees($user) ? null : $user->id;
        $entries = DB::table('commission_ledger_entries')->where('account_id', $id)
            ->when($employee !== null, fn ($q) => $q->where('salesperson_id', $employee))
            ->when(isset($v['from']), fn ($q) => $q->where('effective_date', '>=', $v['from']))
            ->when(isset($v['to']), fn ($q) => $q->where('effective_date', '<=', $v['to']))
            ->orderByDesc('id')->paginate(100, ['*'], 'page', $v['page'] ?? 1);
        // Terms deltas are account-wide; own-only history includes financial lots only.
        $pageRows = collect($entries->items());
        $payments = DB::table('payments')->whereIn('id', $pageRows->pluck('payment_id')->filter())->pluck('name', 'id');
        $versions = DB::table('commission_policy_versions')->whereIn('id', $pageRows->pluck('version_id'))->get()->keyBy('id');
        $employees = DB::table('users')->whereIn('id', $pageRows->pluck('salesperson_id'))->pluck('name', 'id');
        $data = $pageRows->map(function ($entry) use ($employee, $payments, $versions, $employees) {
            $row = (array) $entry;
            $row['payment_reference'] = $payments[$entry->payment_id] ?? null;
            $row['employee_name'] = $employees[$entry->salesperson_id] ?? null;
            $row['policy_rate'] = $versions[$entry->version_id]->rate;
            $row['policy_basis_rule'] = $versions[$entry->version_id]->basis_rule;
            if ($employee !== null) {
                unset($row['reason'], $row['action_id']);
                $row['potential_delta'] = null;
            }
            return $row;
        })->all();
        $actions = $employee === null ? DB::table('commission_actions')->where('account_id', $id)->orderByDesc('created_at')->limit(100)->get()
            ->map(fn ($row) => app(CommissionOperations::class)->present($row))->all() : [];
        return ['account' => $this->summary($account, $employee), 'entries' => $data, 'total' => $entries->total(),
            'page' => $entries->currentPage(), 'last_page' => $entries->lastPage(), 'actions' => $actions];
    }
}
