<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** One posting boundary. Existing CRM records are not automatically backfilled. */
class AccountingLedger
{
    public function ready(): bool
    {
        return (bool) config('accounting.enabled') && Schema::hasTable('accounting_journals');
    }

    private function permission(string $action, object $actor): void
    {
        abort_unless($actor->status === 'active' && config('authorization.enabled'), 403, 'Active granular staff authorization is required.');
        if ($action !== 'view') { app(PermissionPolicy::class)->authorize('accounting.view', $actor); }
        app(PermissionPolicy::class)->authorize('accounting.'.$action, $actor);
    }

    public function entity(int $id, object $actor, string $action = 'view'): object
    {
        $this->permission($action, $actor);
        abort_unless($this->ready(), 503, 'Accounting is not activated; existing finance remains available.');
        $entity = DB::table('accounting_entities')->find($id);
        abort_unless($entity, 404);
        $membership = DB::table('accounting_entity_memberships')->where('entity_id', $id)->where('user_id', $actor->id);
        abort_unless($actor->role === 'super_admin' || $membership->first(), 404);
        return $entity;
    }

    private function lockEntity(int $entity, object $actor): object
    {
        $locked = DB::table('accounting_entities')->where('id', $entity)->lockForUpdate()->first();
        // Recheck current membership after acquiring the same mutex used by revocation.
        // A request admitted before revocation must not write using a stale snapshot.
        $this->entity($entity, $actor);
        if ($actor->role !== 'super_admin') {
            abort_unless(DB::table('accounting_entity_memberships')->where('entity_id', $entity)->where('user_id', $actor->id)
                ->lockForUpdate()->first(), 404);
        }
        return $locked;
    }

    public function exhibition(?int $id, object $actor): void
    {
        if ($actor->role === 'super_admin') {
            return;
        }
        if ($id === null) {
            abort_unless($actor->all_exhibitions && app(PermissionPolicy::class)->allows('accounting.organization', $actor), 403, 'Organization-wide journals require separate authority.');
        } else {
            abort_unless($actor->all_exhibitions || DB::table('exhibition_user')->where('user_id', $actor->id)->where('exhibition_id', $id)->exists(), 404);
        }
    }

    public function reportScope(int $entity,object $actor){$this->entity($entity,$actor);return $this->scopedJournals($entity,$actor);}

    private function scopedJournals(int $entity, object $actor)
    {
        $q = DB::table('accounting_journals')->where('entity_id', $entity);
        if ($actor->role !== 'super_admin' && !$actor->all_exhibitions) {
            $q->whereIn('exhibition_id', DB::table('exhibition_user')->where('user_id', $actor->id)->select('exhibition_id'));
        } elseif ($actor->role !== 'super_admin' && !app(PermissionPolicy::class)->allows('accounting.organization', $actor)) {
            $q->whereNotNull('exhibition_id');
        }
        if ($actor->role !== 'super_admin' && ($actor->record_scope ?? 'own') !== 'all'
            && !app(PermissionPolicy::class)->allows('accounting.view_all', $actor)) {
            $q->whereIn('created_by', app(PermissionPolicy::class)->owners($actor));
        }
        if (Schema::hasTable('accounting_operations')) {
            $policy=app(PermissionPolicy::class);$private=true;foreach(['accounting.payroll_view','employees.view','employees.salary.view','commissions.view_all']as$permission)if(!$policy->allows($permission,$actor))$private=false;
            $payroll=DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','payroll')->whereNotNull('journal_id');
            if($private)$payroll->whereNotIn('id',app(AccountingOperations::class)->scope(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','payroll'),$actor)->select('id'));
            $q->whereNotIn('id',$payroll->select('journal_id'));$expensePrivate=$policy->allows('employees.view',$actor)&&$policy->allows('accounting.expenses_view',$actor);$expenses=DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','expenses')->whereNotNull('journal_id');if($expensePrivate)$expenses->whereNotIn('id',app(AccountingOperations::class)->scope(DB::table('accounting_operations')->where('entity_id',$entity)->where('domain','expenses'),$actor)->select('id'));$q->whereNotIn('id',$expenses->select('journal_id'));
        }
        return $q;
    }

    private function audit(int $entity, object $actor, string $action, int $record, array $payload = []): void
    {
        DB::table('accounting_audit_events')->insert(['entity_id' => $entity, 'actor_id' => $actor->id,
            'action' => $action, 'record_id' => $record, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    private function validate(array $input, array $rules): array
    {
        $roots = array_unique(array_map(fn (string $key): string => explode('.', $key)[0], array_keys($rules)));
        abort_if(array_diff(array_keys($input), $roots), 422, 'Unsupported accounting fields.');
        return Validator::make($input, $rules)->validate();
    }

    public function createEntity(array $input, object $actor): int
    {
        $this->permission('configure', $actor);
        abort_unless($this->ready() && $actor->role === 'super_admin', 403);
        $v = $this->validate($input, ['code' => 'required|string|regex:/^[A-Z0-9_-]{2,30}$/D|unique:accounting_entities,code',
            'name' => 'required|string|max:255', 'finance_owner_id' => 'required|integer|exists:users,id']);
        $owner = DB::table('users')->find($v['finance_owner_id']);
        abort_unless($owner->status === 'active' && app(PermissionPolicy::class)->allows('accounting.policy_approve', $owner), 422, 'Choose an active authorized finance policy owner.');
        return DB::transaction(function () use ($v, $actor) {
            $id = DB::table('accounting_entities')->insertGetId([...$v, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            foreach (array_unique([(int) $actor->id, (int) $v['finance_owner_id']]) as $user) {
                DB::table('accounting_entity_memberships')->insert(['entity_id' => $id, 'user_id' => $user, 'granted_by' => $actor->id, 'created_at' => now()]);
            }
            $this->audit($id, $actor, 'entity.created', $id);
            return $id;
        });
    }

    public function membership(int $entity, array $input, object $actor): void
    {
        $this->entity($entity, $actor, 'configure');
        $v = $this->validate($input, ['user_id' => 'required|integer|exists:users,id',
            'access' => 'required|boolean', 'reason' => 'required|string|min:8|max:2000']);
        DB::transaction(function () use ($entity, $v, $actor) {
            $e = $this->lockEntity($entity, $actor);
            $user = DB::table('users')->where('id', $v['user_id'])->lockForUpdate()->first();
            $q = DB::table('accounting_entity_memberships')->where('entity_id', $entity)->where('user_id', $user->id);
            $prior = $q->lockForUpdate()->first();
            if ($v['access']) {
                abort_unless($user->status === 'active' && app(PermissionPolicy::class)->allows('accounting.view', $user), 422,
                    'Entity access requires an active staff account with accounting permission.');
                if ($prior) { return; }
                $q->insert(['entity_id' => $entity, 'user_id' => $user->id, 'granted_by' => $actor->id, 'created_at' => now()]);
            } else {
                abort_if((int) $e->finance_owner_id === (int) $user->id, 422, 'The designated finance owner must retain entity access.');
                if (!$prior) { return; }
                $q->delete();
            }
            $this->audit($entity, $actor, $v['access'] ? 'membership.granted' : 'membership.revoked', $user->id,
                ['reason' => $v['reason'], 'previous_access' => (bool) $prior]);
        });
    }

    public function configure(int $entity, string $kind, array $input, object $actor): int
    {
        $this->entity($entity, $actor, 'configure');
        return DB::transaction(function () use ($entity, $kind, $input, $actor) {
            $this->lockEntity($entity, $actor);
            $common = ['code' => 'required|string|regex:/^[A-Za-z0-9_-]{1,30}$/D', 'name' => 'required|string|max:255'];
            if ($kind === 'accounts') {
                $v = $this->validate($input, [...$common, 'name_ar' => 'nullable|string|max:255',
                    'type' => ['required', Rule::in(['asset', 'liability', 'equity', 'income', 'expense'])],
                    'normal_balance' => ['required', Rule::in(['debit', 'credit'])], 'posting' => 'required|boolean',
                    'parent_id' => 'nullable|integer', 'control_ledger' => ['nullable', Rule::in(['customer', 'supplier', 'employee', 'asset'])],
                    'statement_mapping' => 'nullable|string|max:100']);
                if (!empty($v['parent_id'])) {
                    $parent = DB::table('accounting_accounts')->where('entity_id', $entity)->find($v['parent_id']);
                    abort_unless($parent && !$parent->posting && $parent->type === $v['type'], 422, 'Parent must be a grouping account of the same entity and type.');
                }
                $table = 'accounting_accounts';
            } elseif ($kind === 'periods') {
                $v = $this->validate($input, ['name' => 'required|string|max:255', 'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on']);
                abort_if(DB::table('accounting_periods')->where('entity_id', $entity)->where('starts_on', '<=', $v['ends_on'])->where('ends_on', '>=', $v['starts_on'])->exists(), 422, 'Accounting periods cannot overlap.');
                $table = 'accounting_periods';
            } elseif ($kind === 'policies') {
                $v = $this->validate($input, ['framework' => 'required|string|min:3|max:255', 'effective_from' => 'required|date_format:Y-m-d',
                    'effective_to' => 'nullable|date_format:Y-m-d|after_or_equal:effective_from', 'supersedes_id' => 'nullable|integer', 'change_reason' => 'nullable|string|min:8|max:2000', 'rules' => 'required|array:rounding,recognition,commission_cost,fx_treasury',
                    'rules.fx_treasury' => 'sometimes|in:weighted_average_net_pnl', 'rules.rounding' => 'required|in:HALF_UP', 'rules.recognition' => 'required|string|min:8|max:2000', 'rules.commission_cost' => 'required|in:expense,deferred_cost']);
                $v['rules'] = json_encode($v['rules'], JSON_THROW_ON_ERROR);
                if (!empty($v['supersedes_id'])) {
                    abort_unless(DB::table('accounting_policy_versions')->where('entity_id', $entity)->where('id', $v['supersedes_id'])->where('status', 'approved')->exists(),
                        422, 'The predecessor must be an approved policy in this entity.');
                }
                $v['version'] = (int) DB::table('accounting_policy_versions')->where('entity_id', $entity)->max('version') + 1;
                $v['created_by'] = $actor->id; $table = 'accounting_policy_versions';
            } elseif ($kind === 'cost_centers') {
                $v = $this->validate($input, [...$common, 'exhibition_id' => 'nullable|integer|exists:exhibitions,id']);
                $this->exhibition(isset($v['exhibition_id']) ? (int) $v['exhibition_id'] : null, $actor);
                $table = 'accounting_cost_centers';
            } else {
                abort(422, 'Unsupported foundation configuration.');
            }
            if (isset($v['code'])) {
                abort_if(DB::table($table)->where('entity_id', $entity)->where('code', $v['code'])->exists(), 422, 'Code already exists in this entity.');
            }
            $id = DB::table($table)->insertGetId(['entity_id' => $entity, ...$v, 'created_at' => now()]);
            $this->audit($entity, $actor, $kind.'.created', $id);
            return $id;
        });
    }

    public function approvePolicy(int $entity, int $id, object $actor): void
    {
        app(AccountingGovernance::class)->approve($entity, $id, 'policy', $actor);
    }

    public static function minor(mixed $amount): int
    {
        if (!is_string($amount) || !preg_match('/^(0|[1-9][0-9]{0,12})(\.[0-9]{1,2})?$/D', $amount)) {
            throw ValidationException::withMessages(['amount' => 'Money must be an unsigned decimal string with at most two fractional digits.']);
        }
        return CommissionMath::cents($amount);
    }

    private function snapshot(object $journal): string
    {
        $fields = ['entity_id', 'period_id', 'policy_id', 'currency', 'document_date', 'accounting_date', 'exhibition_id', 'source_type', 'source_reference', 'description', 'reverses_id'];
        // Preserve hashes created by the previous foundation version exactly.
        if (($journal->corrects_id ?? null) !== null) { $fields[] = 'corrects_id'; }
        $header = []; foreach ($fields as $field) { $header[$field] = $journal->$field; }
        $lines = DB::table('accounting_journal_lines')->where('journal_id', $journal->id)->orderBy('line_number')
            ->get(['line_number', 'account_id', 'debit_minor', 'credit_minor', 'cost_center_id', 'description'])->all();
        return hash('sha256', json_encode([$header, $lines], JSON_THROW_ON_ERROR));
    }

    public function installChart(int $entity, object $actor): void
    {
        $this->entity($entity, $actor, 'configure');
        DB::transaction(function () use ($entity, $actor) {
            $this->lockEntity($entity, $actor);
            abort_if(DB::table('accounting_accounts')->where('entity_id', $entity)->exists(), 409, 'The proposed chart requires an empty entity chart; existing accounts are never replaced.');
            $proposal = config('accounting_chart');
            $groups = [];
            foreach ($proposal['accounts'] as [$code, $name, $ar, $type, $normal, $posting, $control]) {
                $id = DB::table('accounting_accounts')->insertGetId(['entity_id' => $entity, 'code' => $code, 'name' => $name,
                    'name_ar' => $ar, 'type' => $type, 'normal_balance' => $normal, 'posting' => $posting,
                    'control_ledger' => $control, 'parent_id' => $posting ? ($groups[$type] ?? null) : null, 'created_at' => now()]);
                if (!$posting) { $groups[$type] = $id; }
            }
            $this->audit($entity, $actor, 'chart.proposal_installed', $entity,
                ['version' => $proposal['version'], 'sha256' => hash('sha256', json_encode($proposal, JSON_THROW_ON_ERROR)), 'policy_approval' => false]);
        });
    }

    public function draft(int $entity, array $input, object $actor, ?int $salesEvent = null, ?int $fxDocument = null, ?int $opening = null, ?int $commissionBooking = null, ?int $operation = null): int
    {
        $this->entity($entity, $actor, 'prepare');
        $v = $this->validate($input, ['command_key' => 'required|uuid', 'period_id' => 'required|integer', 'policy_id' => 'required|integer',
            'document_date' => 'required|date_format:Y-m-d', 'accounting_date' => 'required|date_format:Y-m-d',
            'exhibition_id' => 'nullable|integer|exists:exhibitions,id', 'source_reference' => 'required|string|max:191',
            'description' => 'required|string|min:8|max:5000', 'lines' => 'required|array|min:2|max:200',
            'lines.*' => 'array:account_id,debit,credit,cost_center_id,description', 'lines.*.account_id' => 'required|integer',
            'lines.*.debit' => 'required|string', 'lines.*.credit' => 'required|string', 'lines.*.cost_center_id' => 'nullable|integer',
            'lines.*.description' => 'nullable|string|max:500']);
        $this->exhibition(isset($v['exhibition_id']) ? (int) $v['exhibition_id'] : null, $actor);
        $lines = []; $debit = 0; $credit = 0;
        foreach ($v['lines'] as $index => $line) {
            $d = self::minor($line['debit']); $c = self::minor($line['credit']);
            abort_unless(($d > 0 && $c === 0) || ($c > 0 && $d === 0), 422, 'Each line has one positive debit or credit.');
            $debit += $d; $credit += $c;
            $lines[] = ['line_number' => $index + 1, 'account_id' => (int) $line['account_id'], 'debit_minor' => $d, 'credit_minor' => $c,
                'cost_center_id' => isset($line['cost_center_id']) ? (int) $line['cost_center_id'] : null, 'description' => $line['description'] ?? null];
        }
        abort_unless($debit === $credit, 422, 'Journal debits and credits must balance exactly.');
        $hash = hash('sha256', json_encode(['actor' => $actor->id, 'request' => $v], JSON_THROW_ON_ERROR));
        abort_if(count(array_filter([$salesEvent,$fxDocument,$opening,$commissionBooking,$operation],fn($v)=>$v!==null))>1,422);
        if($operation!==null)$hash=hash('sha256',$hash.':operation:'.$operation);
        if($commissionBooking!==null)$hash=hash('sha256',$hash.':commission:'.$commissionBooking);
        if($opening!==null)$hash=hash('sha256',$hash.':opening:'.$opening);
        if ($fxDocument!==null) { $hash=hash('sha256',$hash.':fx:'.$fxDocument); }
        if ($salesEvent !== null) { $hash = hash('sha256', $hash.':sales:'.$salesEvent); }
        return DB::transaction(function () use ($entity, $v, $lines, $hash, $actor, $salesEvent, $fxDocument, $opening, $commissionBooking, $operation) {
            $e = $this->lockEntity($entity, $actor);
            $operationAccounts=$operation===null?[]:app(AccountingOperations::class)->authorizeDraft($entity,$operation,$v,$actor);
            $openingAccounts=$opening===null?[]:app(AccountingOpeningPosting::class)->authorizeDraft($entity,$opening,$v,$actor);
            $commissionAccounts=$commissionBooking===null?[]:app(AccountingHistoricalCommissions::class)->authorizeDraft($entity,$commissionBooking,$v,$actor);
            $fx=null;
            if($fxDocument!==null){abort_unless(app(AccountingFx::class)->enabled(),503);$fx=DB::table('accounting_fx_documents')->where('entity_id',$entity)->where('id',$fxDocument)->lockForUpdate()->first();abort_unless($fx&&$fx->status==='approved'&&$fx->journal_id===null&&(int)$fx->created_by===(int)$actor->id&&hash_equals($fx->payload_sha256,AccountingSalesPosting::fingerprint($v)),422,'FX journal must match an immutable approved valuation.');}
            $event = null;
            if ($salesEvent !== null) {
                abort_unless(app(AccountingSalesPosting::class)->enabled(), 503);
                $event = DB::table('accounting_sales_events')->where('entity_id', $entity)->where('id', $salesEvent)->lockForUpdate()->first();
                abort_unless($event && (int) $event->created_by === (int) $actor->id && in_array($event->kind, ['invoice', 'clearing', 'allocation', ...AccountingSalesAdjustments::EVENTS], true)
                    && hash_equals($event->payload_sha256, AccountingSalesPosting::fingerprint($v)), 422, 'Sales journals must be derived from an immutable authorized source payload.');
            }
            $prior = DB::table('accounting_journals')->where('entity_id', $entity)->where('command_key', $v['command_key'])->lockForUpdate()->first();
            if ($prior) { abort_unless(hash_equals($prior->request_sha256, $hash), 409, 'Command key was already used for a different journal.'); return $prior->id; }
            abort_unless(DB::table('accounting_periods')->where('entity_id', $entity)->where('id', $v['period_id'])->exists()
                && DB::table('accounting_policy_versions')->where('entity_id', $entity)->where('id', $v['policy_id'])->exists(), 422, 'Period and policy must belong to this entity.');
            foreach ($lines as $line) {
                $account = DB::table('accounting_accounts')->where('entity_id', $entity)->where('id', $line['account_id'])->lockForUpdate()->first();
                abort_unless($account && $account->posting && ($account->control_ledger === null || ($operation!==null&&in_array($account->control_ledger,['supplier','employee','customer','asset'],true)&&($account->control_ledger!=='asset'||app(AccountingLifecycle::class)->assetAccount($operation,(int)$account->id))&&($account->control_ledger!=='customer'||app(AccountingRecognition::class)->customerAccount($operation,(int)$account->id))&&in_array((int)$account->id,$operationAccounts,true)) || ($commissionBooking!==null&&$account->control_ledger==='employee'&&in_array((int)$account->id,$commissionAccounts,true)) || ($opening!==null && in_array($account->control_ledger,['fx','customer','employee','supplier','asset'],true) && in_array((int)$account->id,$openingAccounts,true)) || ($fx && $account->control_ledger==='fx' && (int)$account->id===(int)DB::table('accounting_fx_profiles')->where('id',$fx->profile_id)->value('foreign_bank_account_id')) || ($event && (($account->control_ledger === 'customer' && $event->kind !== 'commission_post') || ($account->control_ledger === 'employee' && $event->kind === 'commission_post')))),
                    422, 'Manual journals cannot post to subledger controls.');
                if ($line['cost_center_id']) {
                    $center = DB::table('accounting_cost_centers')->where('entity_id', $entity)->find($line['cost_center_id']);
                    abort_unless($center && ($center->exhibition_id === null || (int) $center->exhibition_id === (int) ($v['exhibition_id'] ?? 0)||($opening!==null&&app(AccountingHistoricalOperating::class)->openingCenter($entity,$opening,(int)$center->id))), 422, 'Cost center must match the entity and journal exhibition.');
                }
            }
            $header = array_diff_key($v, array_flip(['lines']));
            if($operation!==null)$header['source_type']='operating_source';
            if($fx){$header['source_type']='treasury_fx';}
            if($commissionBooking!==null){$header['source_type']='commission_continuity';}
            if($opening!==null){$header['source_type']='historical_opening';}
            if ($event) { $header['source_type'] = 'sales_'.$event->kind; }
            $id = DB::table('accounting_journals')->insertGetId(['entity_id' => $entity, ...$header, 'request_sha256' => $hash,
                'number' => 'DRAFT-'.$v['command_key'], 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('accounting_journals')->where('id', $id)->update(['number' => 'JRN-'.$e->code.'-'.$id]);
            foreach ($lines as $line) { DB::table('accounting_journal_lines')->insert(['entity_id' => $entity, 'journal_id' => $id, ...$line]); }
            if ($event) { DB::table('accounting_sales_events')->where('id', $event->id)->update(['journal_id' => $id]); }
            $this->audit($entity, $actor, 'journal.created', $id);
            return $id;
        });
    }

    public function transition(int $entity, int $id, string $action, object $actor): void
    {
        abort_unless(in_array($action, ['submit', 'approve', 'post'], true), 422);
        $this->entity($entity, $actor, $action === 'submit' ? 'prepare' : $action);
        DB::transaction(function () use ($entity, $id, $action, $actor) {
            $e = $this->lockEntity($entity, $actor);
            $j = $this->scopedJournals($entity, $actor)->where('id', $id)->lockForUpdate()->first();
            abort_unless($j, 404); $this->exhibition($j->exhibition_id, $actor);
            if ($j->status === 'posted' && $action === 'post') { return; }
            if (str_starts_with($j->source_type, 'sales_')) {
                abort_unless(app(AccountingSalesPosting::class)->enabled(), 503, 'The enrolled sales source is read-only while its posting dependency is disabled.');
                $amendmentEvent=DB::table('accounting_sales_events')->where('journal_id',$j->id)->first();
                if($amendmentEvent)abort_unless(app(AccountingProspectivePolicies::class)->enrollmentWritable($amendmentEvent->enrollment_id)&&app(AccountingDebitNotes::class)->writable($amendmentEvent->enrollment_id)&&app(AccountingPostInvoicePrices::class)->writable($amendmentEvent->enrollment_id),503,'Financial amendment continuity is disabled.');
            }
            if (in_array(substr($j->source_type, 6), AccountingSalesAdjustments::EVENTS, true)) { abort_unless(app(AccountingSalesAdjustments::class)->adjustmentsEnabled(), 503); }
            if ($j->source_type==='sales_chargeback') { abort_unless(app(AccountingChargebacks::class)->available(),503); }
            if($j->source_type==='treasury_fx'){abort_unless(app(AccountingFx::class)->enabled(),503);app(PermissionPolicy::class)->authorize('financial.fields.view',$actor);app(PermissionPolicy::class)->authorize('accounting.fx_view',$actor);app(PermissionPolicy::class)->authorize('accounting.fx_'.($action==='submit'?'prepare':$action),$actor);}
            if($j->source_type==='operating_source')app(AccountingOperations::class)->authorizeTransition($j,$actor,$action);
            if($j->source_type==='historical_opening')app(AccountingOpeningPosting::class)->authorizeTransition($j,$actor,$action);
            if($j->source_type==='commission_continuity')app(AccountingHistoricalCommissions::class)->authorizeTransition($j,$actor,$action);
            $expected = ['submit' => 'draft', 'approve' => 'submitted', 'post' => 'approved'][$action];
            abort_unless($j->status === $expected, 409, 'Journal state changed; reload before continuing.');
            DB::table('accounting_journal_lines')->where('journal_id', $id)->orderBy('line_number')->lockForUpdate()->get();
            $hash = $this->snapshot($j);
            if ($action !== 'submit') { abort_unless(hash_equals($j->snapshot_sha256 ?? '', $hash), 409, 'Journal no longer matches the reviewed snapshot.'); }
            $changes = ['updated_at' => now()];
            if ($action === 'submit') {
                $changes += ['status' => 'submitted', 'snapshot_sha256' => $hash, 'submitted_at' => now()];
            } elseif ($action === 'approve') {
                abort_unless((int) $j->created_by !== (int) $actor->id, 422, 'A different authorized employee must approve this journal.');
                $changes += ['status' => 'approved', 'approved_by' => $actor->id, 'approved_at' => now()];
            } else {
                app(AccountingSetup::class)->guardPosting($entity);
                $setupDeal=DB::table('accounting_sales_events as ev')->join('accounting_sales_enrollments as en','en.id','=','ev.enrollment_id')->where('ev.journal_id',$j->id)->value('en.deal_id');if($setupDeal)app(AccountingSetup::class)->guardDemo('deals',(int)$setupDeal);
                if($j->source_type==='historical_opening')$e=app(AccountingOpeningPosting::class)->beforePost($j,$actor);
                abort_unless(config('accounting.posting_enabled') && $e->cutover_date && $e->cutover_approved_at, 503, 'Posting is disabled pending reviewed policy, cutover and opening reconciliation.');
                abort_unless($j->accounting_date >= $e->cutover_date, 422, 'Journal precedes the approved cutover boundary.');
                $period = DB::table('accounting_periods')->where('id', $j->period_id)->lockForUpdate()->first();
                abort_unless($period->status === 'open' && $j->accounting_date >= $period->starts_on && $j->accounting_date <= $period->ends_on, 422, 'Posting requires an open matching accounting period.');
                $policy = DB::table('accounting_policy_versions')->find($j->policy_id);
                abort_unless($policy->status === 'approved' && $j->accounting_date >= $policy->effective_from
                    && (!$policy->effective_to || $j->accounting_date <= $policy->effective_to), 422, 'An approved effective accounting policy is required.');
                abort_unless((int) (app(AccountingGovernance::class)->effective('policy', $entity, $j->accounting_date)?->id ?? 0) === (int) $j->policy_id, 422, 'Choose the currently effective policy version for this accounting date.');
                app(AccountingYearEnd::class)->postingGuard($j);if (str_starts_with($j->source_type, 'sales_')) { app(AccountingSalesPosting::class)->beforePost($j, $actor); }
                if($j->source_type==='operating_source')app(AccountingOperations::class)->beforePost($j,$actor);
                if($j->source_type==='treasury_fx'){app(AccountingFx::class)->beforePost($j,$actor);}
                if($j->source_type==='commission_continuity')app(AccountingHistoricalCommissions::class)->beforePost($j,$actor);
                $changes += ['status' => 'posted', 'posted_by' => $actor->id, 'posted_at' => now()];
                DB::table('accounting_outbox')->insert(['journal_id' => $id, 'event_key' => 'journal.posted:'.$entity.':'.$id,
                    'kind' => 'journal.posted', 'payload' => json_encode(['journal_id' => $id, 'snapshot_sha256' => $hash], JSON_THROW_ON_ERROR), 'created_at' => now()]);
            }
            DB::table('accounting_journals')->where('id', $id)->update($changes);
            if($action==='post'&&$j->source_type==='commission_continuity')app(AccountingHistoricalCommissions::class)->afterPost($j);
            if($action==='post'&&$j->source_type==='historical_opening')app(AccountingOpeningPosting::class)->afterPost($j);
            if ($action === 'post' && str_starts_with($j->source_type, 'sales_')) { app(AccountingSalesAdjustments::class)->afterSourcePost($j, $actor); }
            $this->audit($entity, $actor, 'journal.'.$action, $id, ['snapshot_sha256' => $hash]);
        });
    }

    public function overview(?int $entity, object $actor): array
    {
        $this->permission('view', $actor);
        $result = ['enabled' => $this->ready(), 'posting_enabled' => (bool) config('accounting.posting_enabled'),
            'sales_posting_enabled' => (bool) config('accounting.sales_posting_enabled'),
            'currency' => 'EGP', 'timezone' => 'Africa/Cairo', 'basis' => 'Authorized journals and explicitly enrolled sales sources; statutory statements and historical cutover remain pending.'];
        if (!$this->ready()) { return $result + ['entities' => []]; }
        $q = DB::table('accounting_entities')->select('id', 'code', 'name', 'finance_owner_id', 'cutover_date', 'cutover_approved_at');
        if ($actor->role !== 'super_admin') { $q->whereIn('id', DB::table('accounting_entity_memberships')->where('user_id', $actor->id)->select('entity_id')); }
        $result['entities'] = $q->orderBy('code')->get();
        if (app(PermissionPolicy::class)->allows('accounting.configure', $actor)) {
            $result['chart_proposal'] = config('accounting_chart');
        }
        if ($entity === null) { return $result; }
        $this->entity($entity, $actor);
        if (app(PermissionPolicy::class)->allows('accounting.configure', $actor)) {
            $result['memberships'] = DB::table('accounting_entity_memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.entity_id', $entity)->orderBy('u.name')->get(['m.id', 'm.user_id', 'u.name', 'u.status', 'm.created_at']);
        }
        foreach (['accounts', 'periods', 'policy_versions', 'tax_code_versions'] as $table) {
            $result[$table] = DB::table('accounting_'.$table)->where('entity_id', $entity)->orderBy('id')->limit(1000)->get();
        }
        $result['journals'] = $this->scopedJournals($entity, $actor)->orderByDesc('id')->limit(100)->get();
        return $result;
    }

    public function trialBalance(int $entity, object $actor): array
    {
        $this->entity($entity, $actor);
        $journals = $this->scopedJournals($entity, $actor)->where('status', 'posted')->select('id');
        $rows = DB::table('accounting_journal_lines as l')->join('accounting_accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('l.journal_id', $journals)->groupBy('a.id', 'a.code', 'a.name')->orderBy('a.code')
            ->selectRaw('a.id, a.code, a.name, SUM(l.debit_minor) as debit_minor, SUM(l.credit_minor) as credit_minor')->get();
        $debit = BigDecimal::zero(); $credit = BigDecimal::zero();
        foreach ($rows as $row) {
            $debit = $debit->plus($row->debit_minor); $credit = $credit->plus($row->credit_minor);
            $row->debit = (string) BigDecimal::of($row->debit_minor)->dividedBy(100, 2);
            $row->credit = (string) BigDecimal::of($row->credit_minor)->dividedBy(100, 2);
            $row->balance = (string) BigDecimal::of($row->debit_minor)->minus($row->credit_minor)->dividedBy(100, 2);
        }
        return ['data' => $rows, 'debit' => (string) $debit->dividedBy(100, 2), 'credit' => (string) $credit->dividedBy(100, 2),
            'balanced' => $debit->isEqualTo($credit), 'currency' => 'EGP', 'basis' => 'Posted manual journals within authorized entity/exhibitions; not statutory statements or migrated CRM balances.'];
    }

    public function journal(int $entity, int $id, object $actor): array
    {
        $this->entity($entity, $actor);
        $journal = $this->scopedJournals($entity, $actor)->where('id', $id)->first();
        abort_unless($journal, 404);
        return ['data' => $journal, 'lines' => DB::table('accounting_journal_lines')->where('journal_id', $id)->orderBy('line_number')->get()];
    }

    public function reject(int $entity, int $id, array $input, object $actor): void
    {
        $this->entity($entity, $actor, 'approve');
        $v = $this->validate($input, ['reason' => 'required|string|min:8|max:2000']);
        DB::transaction(function () use ($entity, $id, $v, $actor) {
            $this->lockEntity($entity, $actor);
            $j = $this->scopedJournals($entity, $actor)->where('id', $id)->lockForUpdate()->first();
            abort_unless($j, 404); $this->exhibition($j->exhibition_id, $actor);
            abort_if(in_array($j->source_type,['operating_source','treasury_fx','historical_opening','commission_continuity'],true)||str_starts_with($j->source_type, 'sales_'), 422, 'Issued sales sources require their own amendment/credit workflow, not manual journal rejection.');
            if ($j->status === 'rejected') {
                abort_unless((int) $j->rejected_by === (int) $actor->id && $j->rejection_reason === $v['reason'], 409, 'Rejection history already exists.'); return;
            }
            abort_unless($j->status === 'submitted' && (int) $j->created_by !== (int) $actor->id, 422, 'A different reviewer may reject a submitted journal.');
            abort_unless(hash_equals($j->snapshot_sha256 ?? '', $this->snapshot($j)), 409, 'The submitted snapshot changed.');
            DB::table('accounting_journals')->where('id', $id)->update(['status' => 'rejected', 'rejected_by' => $actor->id,
                'rejected_at' => now(), 'rejection_reason' => $v['reason'], 'updated_at' => now()]);
            $this->audit($entity, $actor, 'journal.rejected', $id, ['reason' => $v['reason'], 'snapshot_sha256' => $j->snapshot_sha256]);
        });
    }

    public function correct(int $entity, int $id, array $input, object $actor): int
    {
        $this->entity($entity, $actor, 'prepare');
        return DB::transaction(function () use ($entity, $id, $input, $actor) {
            $this->lockEntity($entity, $actor);
            $original = $this->scopedJournals($entity, $actor)->where('id', $id)->lockForUpdate()->first();
            abort_unless($original && $original->status === 'rejected', 404);
            $this->exhibition($original->exhibition_id, $actor);
            abort_unless((int) ($input['exhibition_id'] ?? 0) === (int) ($original->exhibition_id ?? 0), 422, 'A correction retains the original exhibition.');
            $prior = DB::table('accounting_journals')->where('corrects_id', $id)->lockForUpdate()->first();
            abort_if($prior && $prior->command_key !== ($input['command_key'] ?? null), 409, 'A linked correction already exists.');
            abort_if(!$prior && DB::table('accounting_journals')->where('entity_id', $entity)->where('command_key', $input['command_key'] ?? '')->exists(),
                409, 'A correction requires a new command key; an existing draft cannot be relinked.');
            $new = $this->draft($entity, $input, $actor);
            if (!$prior) {
                DB::table('accounting_journals')->where('id', $new)->update(['corrects_id' => $id, 'source_type' => 'manual_correction']);
                $this->audit($entity, $actor, 'journal.correction_prepared', $new, ['original_journal_id' => $id, 'rejected_snapshot' => $original->snapshot_sha256]);
            }
            return $new;
        });
    }

    public function reverse(int $entity, int $id, array $input, object $actor): int
    {
        $this->entity($entity, $actor, 'reverse');
        $v = $this->validate($input, ['command_key' => 'required|uuid', 'period_id' => 'required|integer', 'policy_id' => 'required|integer',
            'document_date' => 'required|date_format:Y-m-d', 'accounting_date' => 'required|date_format:Y-m-d', 'reason' => 'required|string|min:8|max:3000']);
        return DB::transaction(function () use ($entity, $id, $v, $actor) {
            $this->lockEntity($entity, $actor);
            $original = $this->scopedJournals($entity, $actor)->where('id', $id)->lockForUpdate()->first();
            abort_unless($original && $original->status === 'posted', 404);
            abort_if(in_array($original->source_type,['operating_source','treasury_fx','historical_opening','commission_continuity'],true)||str_starts_with($original->source_type, 'sales_'), 422, 'A sales source requires a reconciled credit/refund workflow; a manual GL reversal cannot change customer balances.');
            $prior = DB::table('accounting_journals')->where('reverses_id', $id)->lockForUpdate()->first();
            abort_if($prior && $prior->command_key !== $v['command_key'], 409, 'A linked reversal already exists; its history must be retained.');
            $lines = DB::table('accounting_journal_lines')->where('journal_id', $id)->orderBy('line_number')->get()->map(fn ($line) => [
                'account_id' => $line->account_id, 'debit' => CommissionMath::money((int) $line->credit_minor),
                'credit' => CommissionMath::money((int) $line->debit_minor), 'cost_center_id' => $line->cost_center_id,
                'description' => $line->description])->all();
            $new = $this->draft($entity, ['command_key' => $v['command_key'], 'period_id' => $v['period_id'], 'policy_id' => $v['policy_id'],
                'document_date' => $v['document_date'], 'accounting_date' => $v['accounting_date'], 'exhibition_id' => $original->exhibition_id,
                'source_reference' => 'Reversal of '.$original->number, 'description' => $v['reason'], 'lines' => $lines], $actor);
            if (!$prior) {
                DB::table('accounting_journals')->where('id', $new)->update(['reverses_id' => $id, 'source_type' => 'manual_reversal']);
                $this->audit($entity, $actor, 'journal.reversal_prepared', $new, ['original_journal_id' => $id, 'original_snapshot' => $original->snapshot_sha256]);
            }
            return $new;
        });
    }

    public function periodLock(int $entity, int $id, array $input, object $actor): void
    {
        $v = $this->validate($input, ['status' => 'required|in:open,closed', 'reason' => 'required|string|min:8|max:2000']);
        $e = $this->entity($entity, $actor, $v['status'] === 'open' ? 'period_reopen' : 'period_lock');
        $this->exhibition(null, $actor);
        if ($v['status'] === 'open') { abort_unless((int) $e->finance_owner_id === (int) $actor->id, 403, 'Reopening requires the designated finance owner.'); }
        DB::transaction(function () use ($entity, $id, $v, $actor) {
            $this->lockEntity($entity, $actor);
            $p = DB::table('accounting_periods')->where('entity_id', $entity)->where('id', $id)->lockForUpdate()->first();
            abort_unless($p, 404);
            if ($p->status === $v['status']) { return; }if($v['status']==='open')app(AccountingPeriodReview::class)->manualGuard($entity,$id);
            DB::table('accounting_periods')->where('id', $id)->update(['status' => $v['status']]);
            $this->audit($entity, $actor, 'period.'.$v['status'], $id, ['reason' => $v['reason'], 'previous_status' => $p->status,
                'scope' => 'posting_lock_only_not_certified_period_close']);
        });
    }
}
