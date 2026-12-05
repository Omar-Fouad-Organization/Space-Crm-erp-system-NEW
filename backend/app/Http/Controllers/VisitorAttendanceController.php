<?php

namespace App\Http\Controllers;

use App\Services\{IntakeAccess, PermissionPolicy, VisitorAttendance};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VisitorAttendanceController extends Controller
{
    public function __construct(private IntakeAccess $access, private VisitorAttendance $attendance, private PermissionPolicy $policy) {}

    private function filters(Request $request): array
    {
        $this->access->authorize('visitors.attendance.view',$request->user());
        $v = $request->validate([
            'exhibition_id'=>'required|integer|min:1', 'day'=>'nullable|date_format:Y-m-d',
            'status'=>'nullable|in:registered,cancelled,withdrawn,duplicate,submitted,confirmed',
            'checked'=>'nullable|in:yes,no', 'source'=>['nullable','regex:/^[a-z0-9_-]{1,60}$/D'],
            'page'=>'nullable|integer|min:1|max:10000',
        ]);
        $this->access->event((int)$v['exhibition_id'],$request->user());
        abort_if(!empty($v['checked']) && !$this->attendance->available(),422,'Verified check-in data unavailable.');
        return $v;
    }

    private function query(Request $request, array $v)
    {
        $entries = DB::table('visitor_admissions')->where('exhibition_id',$v['exhibition_id'])->where('action','entry');
        if (!empty($v['day'])) { $entries->where('local_day',$v['day']); }
        if (!empty($v['source'])) { $entries->where('source',$v['source']); }
        $entries->selectRaw('submission_id, COUNT(*) AS entry_count, MIN(occurred_at) AS first_entry_at, MAX(occurred_at) AS last_entry_at')->groupBy('submission_id');
        $q = $this->access->query($request->user(),'visitors')->where('intake_submissions.exhibition_id',$v['exhibition_id'])->whereNull('redacted_at')
            ->leftJoinSub($entries,'attendance',fn($join)=>$join->on('attendance.submission_id','=','intake_submissions.id'));
        if (!empty($v['day'])) { $q->where('visitor_visit_date',$v['day']); }
        if (!empty($v['status'])) { $q->where('status',$v['status']); }
        if (($v['checked']??null)==='yes') { $q->whereNotNull('attendance.submission_id'); }
        if (($v['checked']??null)==='no') { $q->whereNull('attendance.submission_id')->where('status','registered')->where('visitor_registration_version',1)->where('historical',false); }
        return $q;
    }

    public function index(Request $request): array
    {
        $v = $this->filters($request);
        $q = $this->query($request,$v);
        $valid = (clone $q)->where('status','registered')->where('visitor_registration_version',1)->where('historical',false);
        $available = $this->attendance->available();
        $totals = (clone $q)->selectRaw('COUNT(attendance.submission_id) AS visitors, COALESCE(SUM(entry_count),0) AS entries')->first();
        $rows = $q->select('intake_submissions.id','source_id','exhibition_id','name','status','visitor_visit_date','visitor_registration_version','entry_count','first_entry_at','last_entry_at')->orderBy('intake_submissions.id')->paginate(30);
        return [
            'available'=>$available, 'message'=>$available?'Verified source evidence; registration is not attendance.':'Verified check-in data unavailable.',
            'metrics'=>['registered'=>(clone $valid)->count(),'verified_visitors'=>$available?(int)$totals->visitors:null,
                'entry_events'=>$available?(int)$totals->entries:null,'not_yet_checked_in'=>$available?(clone $valid)->whereNull('attendance.submission_id')->count():null],
            'definitions'=>['registered'=>'Current valid non-historical registrations in the selected permitted scope.',
                'verified_visitors'=>'Distinct permitted registrations with accepted entries in the selected period, including preserved historical entries after cancellation.',
                'entry_events'=>'Accepted entry events, excluding exits and replay. Daily unique totals must not be summed as event-wide uniques.',
                'not_yet_checked_in'=>'Current valid registrations without an accepted entry in the selected period; requires available verified source.'],
            'data'=>$rows->items(),'total'=>$rows->total(),'last_page'=>$rows->lastPage(),
        ];
    }

    public function history(Request $request, int $id): array
    {
        $this->access->authorize('visitors.attendance.view',$request->user());
        $row = $this->access->record($id,$request->user());
        abort_unless($row->type==='visitor' && !$row->redacted_at,404);
        $request->validate(['page'=>'nullable|integer|min:1|max:10000']);
        return ['data'=>DB::table('visitor_admissions')->where('submission_id',$id)
            ->select('id','action','source','provider_time','occurred_at','received_at','local_day','timezone','verification_method')
            ->orderBy('occurred_at')->orderBy('id')->paginate(30)];
    }

    private function reviewAccess(Request $request, int $event): void
    {
        $this->access->authorize('visitors.attendance.reconcile',$request->user());
        $this->access->event($event,$request->user());
        // An unmatched event has no assignable registration yet: never bypass restricted record scope.
        abort_unless($request->user()->role==='super_admin' || ($request->user()->record_scope??'all')==='all',403);
    }

    public function exceptions(Request $request): array
    {
        $v = $request->validate(['exhibition_id'=>'required|integer|min:1','page'=>'nullable|integer|min:1|max:10000']);
        $this->reviewAccess($request,(int)$v['exhibition_id']);
        return ['data'=>DB::table('visitor_admission_inbox')->where('exhibition_id',$v['exhibition_id'])->whereIn('state',['exception','pending','processing','dismissed'])
            ->select('id','source','external_event_id','state','reason','attempts','received_at','next_attempt_at')->orderByDesc('id')->paginate(30)];
    }

    public function review(Request $request, int $id): array
    {
        $v = $request->validate(['decision'=>'required|in:retry,dismiss','reason'=>'required|string|min:10|max:2000']);
        return DB::transaction(function () use ($request,$id,$v): array {
            $row = DB::table('visitor_admission_inbox')->where('id',$id)->lockForUpdate()->first();
            abort_unless($row,404);
            $this->reviewAccess($request,(int)$row->exhibition_id);
            abort_unless(in_array($row->state,['exception','dismissed'],true),409,'Only reconciliation exceptions can be reviewed.');
            $next = $v['decision']==='retry'?'pending':'dismissed';
            DB::table('visitor_admission_reviews')->insert(['inbox_id'=>$id,'actor_id'=>$request->user()->id,'from_state'=>$row->state,'to_state'=>$next,'reason'=>$v['reason'],'created_at'=>now()]);
            DB::table('visitor_admission_inbox')->where('id',$id)->update(['state'=>$next,'attempts'=>0,'next_attempt_at'=>null]);
            // Retry never verifies or rewrites evidence. The future approved worker must reverify it.
            return ['state'=>$next];
        },3);
    }

    public function export(Request $request)
    {
        $v = $this->filters($request);
        $this->access->authorize('visitors.attendance.export',$request->user());
        $rows = $this->query($request,$v)->select('intake_submissions.id','source_id','status','visitor_visit_date','entry_count','first_entry_at','last_entry_at')->orderBy('intake_submissions.id')->limit(2001)->get();
        abort_if($rows->count()>2000,422,'Narrow the report to at most 2000 records.');
        $available = $this->attendance->available();
        return response()->streamDownload(function () use ($rows,$available): void {
            $out = fopen('php://output','w');
            fputcsv($out,['ERP registration','Website UUID','Registration status','Visit date','Verified data availability','Historical accepted entries','First entry UTC','Last entry UTC'],escape:'');
            foreach ($rows as $row) { fputcsv($out,[$row->id,$row->source_id,$row->status,$row->visitor_visit_date,$available?'available':'unavailable',$row->entry_count,$row->first_entry_at,$row->last_entry_at],escape:''); }
            fclose($out);
        },'visitor-attendance.csv',['Content-Type'=>'text/csv; charset=UTF-8','Cache-Control'=>'private, no-store']);
    }
}
