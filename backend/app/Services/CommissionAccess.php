<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class CommissionAccess
{
    public function permission(string $action, object $user): void
    {
        app(PermissionPolicy::class)->authorize('commissions.'.$action, $user);
        app(PermissionPolicy::class)->authorize('financial.fields.view', $user);
    }

    public function allEmployees(object $user): bool
    {
        return app(PermissionPolicy::class)->allows('commissions.view_all', $user);
    }

    public function commissions(object $user)
    {
        $query = app(ExhibitionAccess::class)->apply(DB::table('commissions'), 'commissions', $user);
        return $this->allEmployees($user) ? app(RecordAccess::class)->query('commissions', $user)
            : $query->where('commissions.salesperson_id', $user->id);
    }

    public function accounts(object $user)
    {
        $events = app(PermissionPolicy::class)->exhibitionIds($user);
        $query = DB::table('commission_accounts')->whereIn('deal_id', DB::table('deals')
            ->when($events !== null, fn ($q) => $q->whereIn('exhibition_id', $events))->select('id'));
        if ($this->allEmployees($user)) {
            return $query->whereIn('deal_id', app(RecordAccess::class)->query('deals', $user)->select('id'));
        }
        return $query->where(function ($q) use ($user) {
            $q->where('original_salesperson_id', $user->id)->orWhereIn('id', DB::table('commission_policy_versions')
                ->where('salesperson_id', $user->id)->select('account_id'));
        });
    }

    public function account(int $id, object $user): object
    {
        $this->permission('view', $user);
        return $this->accounts($user)->where('commission_accounts.id', $id)->firstOrFail();
    }
}
