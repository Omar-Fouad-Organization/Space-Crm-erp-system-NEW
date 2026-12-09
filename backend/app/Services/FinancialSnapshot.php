<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Request-local batch data for read-only record lists and financial reports. */
class FinancialSnapshot
{
    private static int $readDepth = 0;
    public static function reading(): bool { return self::$readDepth > 0; }
    public static function readProjection(callable $render): mixed
    {
        self::$readDepth++;
        try { return $render(); } finally { self::$readDepth--; }
    }
    public static function prime(array $ids): void
    {
        $crm = app(CrmService::class);
        $deals = DB::table("deals")
            ->whereIn("id", $ids)
            ->get()
            ->keyBy("id")
            ->all();
        $schedules = DB::table("payment_schedules")
            ->whereIn("deal_id", $ids)
            ->get()
            ->keyBy("id")
            ->all();
        $payments = DB::table("payments")
            ->whereIn("payment_schedule_id", array_keys($schedules))
            ->orderByDesc("paid_date")
            ->orderByDesc("id")
            ->get();
        $gross = [];
        $bySchedule = [];
        $latest = [];
        $byPayment = [];
        $approved = [];
        $corrections = [];
        $credits = [];
        foreach ($payments as $p) {
            $deal = $schedules[$p->payment_schedule_id]->deal_id;
            $c = $crm->cents($p->amount);
            $gross[$deal] = ($gross[$deal] ?? 0) + $c;
            $bySchedule[$p->payment_schedule_id] =
                ($bySchedule[$p->payment_schedule_id] ?? 0) + $c;
            $latest[$p->payment_schedule_id] ??= $p;
            $byPayment[$p->id] = $p;
        }
        foreach (
            DB::table("workflow_requests")
                ->whereIn("deal_id", $ids)
                ->where("status", "approved")
                ->get()
            as $w
        ) {
            $amount = $crm->cents($w->amount ?? 0);
            $approved[$w->deal_id][$w->kind] =
                ($approved[$w->deal_id][$w->kind] ?? 0) + $amount;
            if (in_array($w->kind, ["refund", "receipt_reversal"])) {
                $s = $byPayment[$w->payment_id]->payment_schedule_id;
                $corrections[$s] = ($corrections[$s] ?? 0) + $amount;
            }
            if ($w->kind === "credit_note") {
                $credits[$w->payment_schedule_id] =
                    ($credits[$w->payment_schedule_id] ?? 0) + $amount;
            }
        }
        $source_projections = array_fill_keys($ids, null);
        $consideration = array_map(fn($d)=>CommissionMath::cents((string)$d->amount), $deals);
        if (Schema::hasTable('accounting_sales_credit_notes')) {
            $enrollments = DB::table('accounting_sales_enrollments')->whereIn('deal_id', $ids)->where('status', 'approved')->get();
            if ($enrollments->isNotEmpty()) {
                if (Schema::hasTable('accounting_sales_debit_notes')) {
                    $supplements=DB::table('accounting_sales_debit_notes as d')->join('accounting_outbox as o','o.journal_id','=','d.journal_id')
                        ->whereIn('d.enrollment_id',$enrollments->pluck('id'))->where('d.status','issued')
                        ->selectRaw('d.enrollment_id, SUM(d.gross_minor) AS gross_minor')->groupBy('d.enrollment_id')->pluck('gross_minor','enrollment_id');
                    foreach($enrollments as $en)$consideration[$en->deal_id]+=(int)($supplements[$en->id]??0);
                }
                $sourceCredits = DB::table('accounting_sales_credit_notes as c')->join('accounting_outbox as o', 'o.journal_id', '=', 'c.journal_id')
                    ->whereIn('c.enrollment_id', $enrollments->pluck('id'))->where('c.status', 'issued')->get(['c.enrollment_id', 'c.gross_minor'])->groupBy('enrollment_id');
                $sourceRefunds = DB::table('accounting_sales_refunds as r')->join('accounting_outbox as o', 'o.journal_id', '=', 'r.journal_id')
                    ->join('accounting_refund_authorizations as a', 'a.id', '=', 'r.authorization_id')->join('accounting_sales_clearings as c', 'c.id', '=', 'a.clearing_id')
                    ->join('payments as p', 'p.id', '=', 'c.payment_id')->whereIn('r.enrollment_id', $enrollments->pluck('id'))->where('r.status', 'confirmed')
                    ->get(['r.enrollment_id', 'r.gross_minor', 'p.payment_schedule_id'])->groupBy('enrollment_id');
                if (Schema::hasTable('accounting_sales_chargebacks')) {
                    $reversals=DB::table('accounting_sales_chargebacks as r')->join('accounting_outbox as o','o.journal_id','=','r.journal_id')
                        ->join('accounting_sales_clearings as c','c.id','=','r.clearing_id')->join('payments as p','p.id','=','c.payment_id')
                        ->whereIn('r.enrollment_id',$enrollments->pluck('id'))->where('r.status','confirmed')->get(['r.enrollment_id','r.gross_minor','p.payment_schedule_id'])->groupBy('enrollment_id');
                    foreach($reversals as$id=>$rows){$sourceRefunds[$id]=($sourceRefunds[$id]??collect())->concat($rows);}
                }
                $historicalCredits=app(AccountingOpeningAdjustments::class)->scheduleCredits($enrollments->pluck('id')->all());
                foreach ($enrollments as $en) {
                    $credit = (int) ($sourceCredits[$en->id] ?? collect())->sum('gross_minor');
                    $refund = (int) ($sourceRefunds[$en->id] ?? collect())->sum('gross_minor'); $remaining = $credit;
                    $scheduleCredits = []; $scheduleRefunds = [];
                    $ordered = collect($schedules)->where('deal_id', $en->deal_id)->sort(fn ($a, $b) => [$a->due_date, $a->id] <=> [$b->due_date, $b->id]);
                    $scheduleCredits=AccountingOpeningAdjustments::distributeCredits($ordered,$credit,$historicalCredits[$en->id]??[]);
                    foreach ($sourceRefunds[$en->id] ?? [] as $r) { $scheduleRefunds[$r->payment_schedule_id] = ($scheduleRefunds[$r->payment_schedule_id] ?? 0) + $r->gross_minor; }
                    $source_projections[$en->deal_id] = ['credits' => $credit, 'refunds' => $refund, 'gross' => $gross[$en->deal_id] ?? 0, 'scheduleCredits' => $scheduleCredits, 'scheduleRefunds' => $scheduleRefunds];
                }
            }
        }
        request()->attributes->set(
            "crm.financial",
            compact(
                "deals",
                "schedules",
                "gross",
                "bySchedule",
                "latest",
                "approved",
                "corrections",
                "credits",
                "source_projections",
                "consideration",
            ),
        );
    }
    public static function get(): ?array
    {
        return request()->attributes->get("crm.financial");
    }
}
