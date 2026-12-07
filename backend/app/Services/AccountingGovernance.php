<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Append-only approved settings. Supersession never rewrites an earlier version. */
class AccountingGovernance
{
    private function lock(int $entity, object $actor, string $action): object
    {
        app(AccountingLedger::class)->entity($entity, $actor, $action);
        $e = DB::table('accounting_entities')->where('id', $entity)->lockForUpdate()->first();
        if ($actor->role !== 'super_admin') {
            abort_unless(DB::table('accounting_entity_memberships')->where('entity_id', $entity)->where('user_id', $actor->id)->lockForUpdate()->first(), 404);
        }
        return $e;
    }

    private function audit(int $entity, object $actor, string $action, int $id, array $payload): void
    {
        DB::table('accounting_audit_events')->insert(['entity_id' => $entity, 'actor_id' => $actor->id,
            'action' => $action, 'record_id' => $id, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    public function taxDraft(int $entity, array $input, object $actor): int
    {
        $rules = ['code' => 'required|string|regex:/^[A-Z0-9_-]{1,30}$/D', 'name' => 'required|string|max:255',
            'treatment' => ['required', Rule::in(['standard', 'zero', 'exempt', 'out_of_scope'])],
            'rate' => ['required', 'string', 'regex:/^(0|[1-9][0-9]{0,2})(\.[0-9]{1,8})?$/D'],
            'input_recoverable' => 'required|boolean', 'effective_from' => 'required|date_format:Y-m-d',
            'effective_to' => 'nullable|date_format:Y-m-d|after_or_equal:effective_from',
            'supersedes_id' => 'nullable|integer', 'change_reason' => 'required|string|min:8|max:2000'];
        abort_if(array_diff(array_keys($input), array_keys($rules)), 422, 'Unsupported tax-version fields.');
        $v = Validator::make($input, $rules)->validate();
        $rate = \Brick\Math\BigDecimal::of($v['rate']);
        abort_unless($rate->isLessThanOrEqualTo(100) && ($v['treatment'] === 'standard' ? $rate->isGreaterThan(0) : $rate->isZero()),
            422, 'Tax treatment and rate must be consistent.');
        // Recoverability is explicit reviewed policy, not inferred from an output rate.
        return DB::transaction(function () use ($entity, $v, $actor) {
            $this->lock($entity, $actor, 'configure');
            if (!empty($v['supersedes_id'])) {
                abort_unless(DB::table('accounting_tax_code_versions')->where('entity_id', $entity)->where('code', $v['code'])
                    ->where('status', 'approved')->where('id', $v['supersedes_id'])->exists(), 422, 'Predecessor must be an approved version of this entity and tax code.');
            }
            $id = DB::table('accounting_tax_code_versions')->insertGetId(['entity_id' => $entity, ...$v,
                'version' => (int) DB::table('accounting_tax_code_versions')->where('entity_id', $entity)->where('code', $v['code'])->max('version') + 1,
                'created_by' => $actor->id, 'created_at' => now()]);
            $this->audit($entity, $actor, 'tax.drafted', $id, ['code' => $v['code']]); return $id;
        });
    }

    public function approve(int $entity, int $id, string $kind, object $actor): void
    {
        abort_unless(in_array($kind, ['policy', 'tax'], true), 422);
        DB::transaction(function () use ($entity, $id, $kind, $actor) {
            $e = $this->lock($entity, $actor, 'policy_approve');
            abort_unless((int) $e->finance_owner_id === (int) $actor->id, 403, 'Only the designated finance owner may approve versions.');
            $table = $kind === 'policy' ? 'accounting_policy_versions' : 'accounting_tax_code_versions';
            $p = DB::table($table)->where('entity_id', $entity)->where('id', $id)->lockForUpdate()->first();
            abort_unless($p, 404);
            abort_unless($p->status === 'draft' && (int) $p->created_by !== (int) $actor->id, 422, 'Independent draft version approval is required.');
            $approved = DB::table($table)->where('entity_id', $entity)->where('status', 'approved')
                ->when($kind === 'tax', fn ($q) => $q->where('code', $p->code))->orderByDesc('effective_from')->lockForUpdate()->get();
            if ($p->supersedes_id) {
                $previous = $approved->first();
                abort_unless($previous && (int) $previous->id === (int) $p->supersedes_id && $p->effective_from > $previous->effective_from
                    && $p->effective_from > now('Africa/Cairo')->toDateString() && mb_strlen($p->change_reason ?? '') >= 8, 422,
                    'Supersede the latest approved version prospectively with an explicit reason.');
                $latestPosting = DB::table('accounting_journals')->where('entity_id', $entity)->where('status', 'posted')->max('accounting_date');
                abort_if($latestPosting && $p->effective_from <= $latestPosting, 422, 'A policy change cannot reinterpret an already posted date.');
            } else {
                foreach ($approved as $old) {
                    abort_if($old->effective_from <= ($p->effective_to ?? '9999-12-31') && ($old->effective_to ?? '9999-12-31') >= $p->effective_from,
                        422, 'Overlapping approved dates require explicit prospective supersession.');
                }
            }
            DB::table($table)->where('id', $id)->update(['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()]);
            $this->audit($entity, $actor, $kind.'.approved', $id, ['supersedes_id' => $p->supersedes_id, 'effective_from' => $p->effective_from]);
        });
    }

    public function effective(string $kind, int $entity, string $date, ?string $code = null): ?object
    {
        $table = $kind === 'policy' ? 'accounting_policy_versions' : 'accounting_tax_code_versions';
        // Read the entire approved chain using current locking reads while posting.
        // A nested consistent-read subquery could retain a pre-wait RR snapshot.
        $versions = DB::table($table)->where('entity_id', $entity)->where('status', 'approved')
            ->when($kind === 'tax', fn ($q) => $q->where('code', $code))
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->orderByDesc('effective_from')->get();
        $superseded = $versions->filter(fn ($v) => $v->effective_from <= $date && $v->supersedes_id !== null)->pluck('supersedes_id')->all();
        return $versions->first(fn ($v) => $v->effective_from <= $date && (!$v->effective_to || $v->effective_to >= $date)
            && !in_array($v->id, $superseded));
    }
}
