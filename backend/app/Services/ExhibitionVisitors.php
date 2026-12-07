<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Request-scoped, permission-scoped counts; forecasts remain independent. */
class ExhibitionVisitors
{
    private array $counts = [];

    public function projection(int $event, $user): ?array
    {
        $policy = app(PermissionPolicy::class);
        if (!config('intake.enabled') || !$policy->enabled() || !$policy->allows('visitors.view', $user)) return null;
        $key = (int) $user->id;
        if (!array_key_exists($key, $this->counts)) {
            $q = app(IntakeAccess::class)->query($user, 'visitors')->whereNull('redacted_at');
            $registered = (clone $q)->where('status', 'registered')->where('visitor_registration_version', 1)
                ->where('historical', false)->whereNull('withdrawn_at')
                ->selectRaw('exhibition_id, COUNT(*) AS total')->groupBy('exhibition_id')->pluck('total', 'exhibition_id');
            $entries = [];
            $canAttendance = $policy->allows('visitors.attendance.view', $user);
            if ($canAttendance) {
                $entries = DB::table('visitor_admissions AS a')->joinSub((clone $q)->select('id', 'exhibition_id'), 'v',
                    fn($join) => $join->on('v.id', '=', 'a.submission_id')->on('v.exhibition_id', '=', 'a.exhibition_id'))
                    ->where('a.action', 'entry')->selectRaw('a.exhibition_id, COUNT(DISTINCT a.submission_id) AS visitors, COUNT(*) AS entries')
                    ->groupBy('a.exhibition_id')->get()->keyBy('exhibition_id')->all();
            }
            $this->counts[$key] = [$registered, $entries, $canAttendance];
        }
        [$registered, $entries, $canAttendance] = $this->counts[$key];
        return ['registered' => (int) ($registered[$event] ?? 0),
            'recorded_check_ins' => $canAttendance ? (int) ($entries[$event]->visitors ?? 0) : null,
            'recorded_entry_events' => $canAttendance ? (int) ($entries[$event]->entries ?? 0) : null];
    }
}
