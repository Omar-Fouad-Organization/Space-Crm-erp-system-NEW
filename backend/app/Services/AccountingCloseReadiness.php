<?php
namespace App\Services;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\{DB,Schema};
/** Observable posting readiness; external reconciliations are never silently certified. */
class AccountingCloseReadiness
{
    public function report(int $entity,int $period,object $actor):array
    {
        return DB::transaction(function()use($entity,$period,$actor){DB::table('accounting_entities')->where('id',$entity)->lockForUpdate()->firstOrFail();app(AccountingReports::class)->access($entity,$actor);abort_unless(DB::table('accounting_journals')->where('entity_id',$entity)->count()===app(AccountingLedger::class)->reportScope($entity,$actor)->count(),403,'Complete closing readiness requires visibility of all pending and posted journals.');$p=DB::table('accounting_periods')->where('entity_id',$entity)->where('id',$period)->first();abort_unless($p,404);$q=DB::table('accounting_journals')->where('entity_id',$entity)->where('accounting_date','<=',$p->ends_on);$checks=[];$add=function(string $key,int $count)use(&$checks){$checks[]=['key'=>$key,'status'=>$count?'blocked':'pass','exceptions'=>$count];};
            if(Schema::hasTable('accounting_operations'))$add('unposted_operating_sources',DB::table('accounting_operations')->where('entity_id',$entity)->where('accounting_date','<=',$p->ends_on)->whereIn('status',['draft','approved'])->whereRaw("JSON_LENGTH(plan,'$.lines') > 0")->where(fn($x)=>$x->whereNull('journal_id')->orWhereNotIn('journal_id',DB::table('accounting_outbox')->select('journal_id')))->count());
            $add('unposted_journals',(clone$q)->whereIn('status',['draft','submitted','approved'])->count());
            $add('posted_missing_outbox',(clone$q)->where('status','posted')->whereNotIn('id',DB::table('accounting_outbox')->select('journal_id'))->count());
            $bad=DB::table('accounting_journal_lines as l')->join('accounting_journals as j','j.id','=','l.journal_id')->where('j.entity_id',$entity)->where('j.status','posted')->where('j.accounting_date','<=',$p->ends_on)->groupBy('j.id')->havingRaw('SUM(l.debit_minor) <> SUM(l.credit_minor)')->select('j.id')->get()->count();$add('unbalanced_journals',$bad);
            $add('posted_without_lines',(clone$q)->where('status','posted')->whereNotIn('id',DB::table('accounting_journal_lines')->select('journal_id'))->count());
            $add('period_boundary_mismatch',(clone$q)->where('period_id',$p->id)->where('accounting_date','<',$p->starts_on)->count()+DB::table('accounting_journals')->where('entity_id',$entity)->where('period_id',$p->id)->where('accounting_date','>',$p->ends_on)->count());
            foreach(['accounting_commission_effects'=>['accounting_commission_posts','approved'],'accounting_historical_commission_effects'=>['accounting_historical_commission_bookings','posted']]as$table=>[$booking,$status])if(Schema::hasTable($table))$add($table.'_unposted',DB::table($table.' as e')->where('e.entity_id',$entity)->where('e.effective_date','<=',$p->ends_on)->whereNotExists(function($b)use($booking,$status){$b->selectRaw('1')->from($booking.' as b')->join('accounting_outbox as o','o.journal_id','=','b.journal_id')->whereColumn('b.effect_id','e.id')->where('b.status',$status);})->count());
            $bank=app(AccountingBankReconciliation::class)->closing($entity,$p->ends_on,$actor);if($bank['stale']!==null){$add('stale_bank_reconciliations',$bank['stale']);$add('pending_bank_reconciliations',$bank['pending']);}
            $recognition=app(AccountingRecognition::class)->closing($entity,$p->ends_on,$actor);if($recognition['overdue_prepayments']!==null)$add('overdue_prepayment_schedules',$recognition['overdue_prepayments']);
            return ['recognition_schedules'=>$recognition,'bank_reconciliation'=>$bank,'period'=>$p,'checks'=>$checks,'posting_exceptions'=>array_sum(array_column($checks,'exceptions')),'certified_close'=>false,'external_checks'=>['bank_statement_reconciliation','customer_supplier_control_reconciliation','payroll_and_tax_reconciliation','event_performance_and_deferred_costs','assets_accruals_and_prepayments','disclosures_and_year_end'],'basis'=>'Internal posting readiness only. Passing these checks is not an independently approved accounting close or external reconciliation. No period status is changed.'];});
    }
}
