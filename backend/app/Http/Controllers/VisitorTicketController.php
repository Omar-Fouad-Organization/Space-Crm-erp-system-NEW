<?php
namespace App\Http\Controllers;
use App\Services\{IntakeAccess,VisitorTickets,VisitorGate};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VisitorTicketController extends Controller
{
    public function __construct(private IntakeAccess $access,private VisitorTickets $tickets) {}
    public function policy(Request $r): array
    {
        $permission=app(\App\Services\PermissionPolicy::class)->allows('visitors.gate.scan',$r->user())?'visitors.gate.scan':'visitors.tickets.manage';
        $this->access->authorize($permission,$r->user());$v=$r->validate(['exhibition_id'=>'required|integer|min:1']);$this->access->event($v['exhibition_id'],$r->user());
        $p=DB::table('visitor_ticket_policies')->where('exhibition_id',$v['exhibition_id'])->first();
        $scans=DB::table('visitor_gate_scans')->where('exhibition_id',$v['exhibition_id'])->where(function($q)use($r){
            $q->whereIn('submission_id',$this->access->query($r->user(),'visitors')->select('id'));
            if($r->user()->role==='super_admin'||($r->user()->record_scope??'all')==='all')$q->orWhereNull('submission_id');
        })->selectRaw('result, COUNT(*) AS count')->groupBy('result')->get();
        return ['available'=>$this->tickets->enabled()&&config('visitor_tickets.gate_enabled')&&app(\App\Services\VisitorAttendance::class)->available(),'scan_results'=>$scans,
            'policy'=>['enabled'=>(bool)$p?->enabled,'delivery_enabled'=>(bool)$p?->delivery_enabled,'allow_reentry'=>(bool)$p?->allow_reentry],
            'source'=>'greenlife-first-party','offline_admission'=>false];
    }
    public function configure(Request $r): array
    {
        $this->access->authorize('visitors.tickets.manage',$r->user());
        $v=$r->validate(['exhibition_id'=>'required|integer|min:1','enabled'=>'required|boolean','delivery_enabled'=>'required|boolean','allow_reentry'=>'required|boolean','reason'=>'required|string|min:10|max:1000']);
        $this->access->event($v['exhibition_id'],$r->user());
        DB::transaction(function()use($r,$v){DB::table('exhibitions')->where('id',$v['exhibition_id'])->lockForUpdate()->firstOrFail();
            $old=DB::table('visitor_ticket_policies')->where('exhibition_id',$v['exhibition_id'])->lockForUpdate()->first();
            $from=$v['delivery_enabled']?($old?->delivery_enabled?$old->automatic_delivery_from:now()):null;
            DB::table('visitor_ticket_policies')->updateOrInsert(['exhibition_id'=>$v['exhibition_id']],['enabled'=>$v['enabled'],'delivery_enabled'=>$v['delivery_enabled'],'automatic_delivery_from'=>$from,'allow_reentry'=>$v['allow_reentry'],'reason'=>$v['reason'],'approved_by'=>$r->user()->id,'created_at'=>$old?->created_at??now(),'updated_at'=>now()]);
            DB::table('visitor_ticket_audits')->insert(['exhibition_id'=>$v['exhibition_id'],'actor_id'=>$r->user()->id,'action'=>'policy_reviewed','reason'=>json_encode($v,JSON_THROW_ON_ERROR),'created_at'=>now()]);
        },3);return ['saved'=>true,'global_enabled'=>$this->tickets->enabled()];
    }
    public function scan(Request $r): array {return app(VisitorGate::class)->scan($r->all(),$r->user());}
    public function manual(Request $r): array {return app(VisitorGate::class)->scan($r->all(),$r->user(),true);}
    public function lookup(Request $r): array
    {
        $this->access->authorize('visitors.gate.manual',$r->user());$v=$r->validate(['exhibition_id'=>'required|integer|min:1','email'=>'required|email|max:254','reason'=>'required|string|min:10|max:1000']);
        $this->access->event($v['exhibition_id'],$r->user());
        $rows=$this->access->query($r->user(),'visitors')->where('exhibition_id',$v['exhibition_id'])->where('email',mb_strtolower(trim($v['email'])))->whereNull('redacted_at')
            ->select('id','name','visitor_visit_date','status')->limit(10)->get();
        DB::table('visitor_ticket_audits')->insert(['exhibition_id'=>$v['exhibition_id'],'actor_id'=>$r->user()->id,'action'=>'manual_lookup','reason'=>$v['reason'],'created_at'=>now()]);
        return ['data'=>$rows];
    }
    public function change(Request $r,int $id): array
    {
        $this->access->authorize('visitors.tickets.manage',$r->user());$v=$r->validate(['action'=>'required|in:revoke,rotate','reason'=>'required|string|min:10|max:1000']);
        $row=$this->access->record($id,$r->user());abort_unless($row->type==='visitor',404);$this->tickets->change($row,$r->user(),$v['action'],$v['reason']);return ['changed'=>true];
    }
    public function issue(Request $r): array
    {
        $v=$r->validate(['source_id'=>'required|uuid']);
        return $this->tickets->issue(config('intake.site'),(int)config('intake.exhibition_id'),$v['source_id']);
    }
}
