<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AccountingLedger;
use Tests\Support\IsolatedAccountingMigrations as DatabaseMigrations;
use Illuminate\Support\Facades\{Artisan, DB};
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class AccountingConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        if (!$this->app?->environment('testing') || config('database.connections.mysql.host') !== '127.0.0.1'
            || DB::selectOne('SELECT DATABASE() AS name')->name !== 'space_crm_test') {
            throw new \RuntimeException('Refusing accounting concurrency cleanup outside the disposable test schema.');
        }
        // Retain live-history rollback refusal; refresh only this explicitly disposable database.
        // Retain synthetic records until the next identity-guarded fresh setup.
        parent::tearDown();

    }

    private function race(array $commands, bool $ordered = false): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0'); $this->assertNotFalse($server);
        $barrier = 'tcp://'.stream_socket_get_name($server, false); $db = config('database.connections.mysql');
        $env = ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_URL' => '', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => 'space_crm_test', 'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => $db['password'], 'CACHE_STORE' => 'array'];
        $workers = []; $connections = []; $results = [];
        try {
            foreach ($commands as $index => $command) {
                $p = new Process([PHP_BINARY, base_path('tests/Support/accounting-worker.php')], base_path(), $env);
                $p->setInput(json_encode(['barrier' => $barrier, 'worker_index' => $index, ...$command], JSON_THROW_ON_ERROR)); $p->setTimeout(45); $p->start(); $workers[] = $p;
            }
            foreach ($workers as $p) {
                $c = stream_socket_accept($server, 20); $this->assertNotFalse($c); stream_set_timeout($c, 10);
                $ready = trim(fgets($c)); $this->assertMatchesRegularExpression('/^ready:[0-9]+$/D', $ready);
                $index = (int) substr($ready, 6);
                $this->assertArrayHasKey($index, $workers); $this->assertArrayNotHasKey($index, $connections);
                $connections[$index] = $c;
            }
            ksort($connections);
            foreach ($connections as $index => $c) {
                fwrite($c, "go\n");
                if ($ordered) { $workers[$index]->wait(); }
            }
            foreach ($workers as $p) {
                $p->wait(); $this->assertSame(0, $p->getExitCode(), $p->getErrorOutput()); $results[] = trim($p->getOutput());
            }
            return $results;
        } finally {
            foreach ($connections as $c) { fclose($c); } fclose($server);
            foreach ($workers as $p) { if ($p->isRunning()) { $p->stop(); } }
        }
    }

    public function test_duplicate_post_and_post_versus_period_lock_use_current_locked_state(): void
    {
        config(['authorization.enabled' => true, 'accounting.enabled' => true, 'accounting.posting_enabled' => true]);
        $maker = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        $reviewer = User::factory()->create(['role' => 'super_admin', 'status' => 'active']); $l = app(AccountingLedger::class);
        $entity = $l->createEntity(['code' => 'RACE', 'name' => 'Synthetic concurrent ledger', 'finance_owner_id' => $reviewer->id], $maker);
        $period = $l->configure($entity, 'periods', ['name' => 'Synthetic period', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'], $maker);
        $policy = $l->configure($entity, 'policies', ['framework' => 'Synthetic concurrency policy', 'effective_from' => '2026-01-01', 'effective_to' => null,
            'rules' => ['rounding' => 'HALF_UP', 'recognition' => 'Synthetic performance evidence', 'commission_cost' => 'expense']], $maker);
        $l->approvePolicy($entity, $policy, $reviewer);
        $accounts = [];
        foreach (['asset', 'equity'] as $type) { $accounts[] = $l->configure($entity, 'accounts', ['code' => $type, 'name' => 'Synthetic '.$type,
            'type' => $type, 'normal_balance' => $type === 'asset' ? 'debit' : 'credit', 'posting' => true], $maker); }
        DB::table('accounting_entities')->where('id', $entity)->update(['cutover_date' => '2026-01-01', 'cutover_approved_at' => now()]);
        $prepare = function () use ($entity, $period, $policy, $accounts, $maker, $reviewer, $l): int {
            $id = $l->draft($entity, ['command_key' => (string) Str::uuid(), 'period_id' => $period, 'policy_id' => $policy,
                'document_date' => '2026-12-07', 'accounting_date' => '2026-12-07', 'source_reference' => 'Synthetic race reference',
                'description' => 'Synthetic concurrent manual contribution', 'lines' => [
                    ['account_id' => $accounts[0], 'debit' => '100.01', 'credit' => '0'], ['account_id' => $accounts[1], 'debit' => '0', 'credit' => '100.01']]], $maker);
            $l->transition($entity, $id, 'submit', $maker); $l->transition($entity, $id, 'approve', $reviewer); return $id;
        };
        $first = $prepare(); $command = ['actor' => $maker->id, 'entity' => $entity, 'period' => $period, 'journal' => $first, 'action' => 'post'];
        $this->assertSame(['posted', 'posted'], $this->race([$command, $command]));
        $this->assertSame(1, DB::table('accounting_outbox')->count());
        $this->assertSame(1, DB::table('accounting_audit_events')->where('action', 'journal.post')->count());
        $this->assertSame('100.01', $l->trialBalance($entity, $maker)['debit']);
        $second = $prepare(); $results = $this->race([[...$command, 'journal' => $second], [...$command, 'journal' => $second, 'action' => 'close']]);
        $this->assertSame('closed', $results[1]); $this->assertContains($results[0], ['posted', 'blocked']);
        $this->assertSame('closed', DB::table('accounting_periods')->find($period)->status);
        $this->assertSame($results[0] === 'posted' ? 'posted' : 'approved', DB::table('accounting_journals')->find($second)->status);
        $this->assertSame($results[0] === 'posted' ? 2 : 1, DB::table('accounting_outbox')->count());
        $this->assertTrue($l->trialBalance($entity, $maker)['balanced']);
        $l->periodLock($entity, $period, ['status' => 'open', 'reason' => 'Synthetic reviewer opens next race'], $reviewer);
        $finance = User::factory()->create(['role' => 'finance', 'status' => 'active', 'record_scope' => 'all', 'all_exhibitions' => true]);
        $l->membership($entity, ['user_id' => $finance->id, 'access' => true, 'reason' => 'Synthetic race access assignment'], $maker);
        $third = $prepare();
        $results = $this->race([[...$command, 'actor' => $finance->id, 'journal' => $third],
            [...$command, 'action' => 'revoke', 'target' => $finance->id]]);
        $this->assertSame('revoked', $results[1]);
        $this->assertContains($results[0], ['posted', 'blocked']);
        $this->assertSame($results[0] === 'posted' ? 'posted' : 'approved', DB::table('accounting_journals')->find($third)->status);
        $this->assertFalse(DB::table('accounting_entity_memberships')->where('entity_id', $entity)->where('user_id', $finance->id)->exists());
        $this->actingAs($finance)->postJson('/api/accounting/'.$entity.'/journals/'.$third.'/post')->assertNotFound();
        $l->membership($entity, ['user_id' => $finance->id, 'access' => true, 'reason' => 'Synthetic deterministic stale snapshot assignment'], $maker);
        $fourth = $prepare();
        // Both transactions have read membership before the revoker commits. Release
        // posting only after revocation to prove a repeatable-read snapshot cannot win.
        $this->assertSame(['revoked', 'blocked'], $this->race([
            [...$command, 'action' => 'revoke', 'target' => $finance->id],
            [...$command, 'actor' => $finance->id, 'journal' => $fourth],
        ], true));
        $this->assertSame('approved', DB::table('accounting_journals')->find($fourth)->status);
        $this->assertFalse(DB::table('accounting_outbox')->where('journal_id', $fourth)->exists());
        $futurePeriod = $l->configure($entity, 'periods', ['name' => 'Synthetic future race period', 'starts_on' => '2090-01-01', 'ends_on' => '2090-12-31'], $maker);
        $stale = $l->draft($entity, ['command_key' => (string) Str::uuid(), 'period_id' => $futurePeriod, 'policy_id' => $policy,
            'document_date' => '2090-01-01', 'accounting_date' => '2090-01-01', 'source_reference' => 'Synthetic old-policy race',
            'description' => 'Synthetic policy selection after approval wait', 'lines' => [
                ['account_id' => $accounts[0], 'debit' => '0.01', 'credit' => '0'], ['account_id' => $accounts[1], 'debit' => '0', 'credit' => '0.01']]], $maker);
        $l->transition($entity, $stale, 'submit', $maker); $l->transition($entity, $stale, 'approve', $reviewer);
        $successor = $l->configure($entity, 'policies', ['framework' => 'Synthetic first future policy', 'effective_from' => '2090-01-01',
            'supersedes_id' => $policy, 'change_reason' => 'Synthetic policy approval precedes waiting post',
            'rules' => ['rounding' => 'HALF_UP', 'recognition' => 'Synthetic future policy evidence', 'commission_cost' => 'expense']], $maker);
        $this->assertSame(['version_approved', 'blocked'], $this->race([
            [...$command, 'action' => 'approve_policy', 'actor' => $reviewer->id, 'version_id' => $successor],
            [...$command, 'journal' => $stale],
        ], true));
        $this->assertSame('approved', DB::table('accounting_journals')->find($stale)->status);
        $this->assertFalse(DB::table('accounting_outbox')->where('journal_id', $stale)->exists());
        $candidates = [];
        foreach (['A', 'B'] as $suffix) {
            $candidates[] = $l->configure($entity, 'policies', ['framework' => 'Synthetic prospective policy '.$suffix,
                'effective_from' => '2091-01-01', 'effective_to' => null, 'supersedes_id' => $successor,
                'change_reason' => 'Synthetic competing independent policy approvals',
                'rules' => ['rounding' => 'HALF_UP', 'recognition' => 'Synthetic prospective evidence', 'commission_cost' => 'expense']], $maker);
        }
        $results = $this->race(array_map(fn ($id) => [...$command, 'action' => 'approve_policy', 'actor' => $reviewer->id, 'version_id' => $id], $candidates));
        sort($results); $this->assertSame(['blocked', 'version_approved'], $results);
        $this->assertSame(1, DB::table('accounting_policy_versions')->whereIn('id', $candidates)->where('status', 'approved')->count());
        $g = app(\App\Services\AccountingGovernance::class);
        $taxInput = ['code' => 'RACE_TAX', 'name' => 'Synthetic tax', 'treatment' => 'zero', 'rate' => '0', 'input_recoverable' => false,
            'effective_from' => '2026-01-01', 'change_reason' => 'Synthetic tax settings for race testing'];
        $tax = $g->taxDraft($entity, $taxInput, $maker); $g->approve($entity, $tax, 'tax', $reviewer);
        $taxes = [];
        foreach (['A', 'B'] as $suffix) { $taxes[] = $g->taxDraft($entity, [...$taxInput, 'name' => 'Synthetic '.$suffix, 'effective_from' => '2090-01-01', 'supersedes_id' => $tax], $maker); }
        $results = $this->race(array_map(fn ($id) => [...$command, 'action' => 'approve_tax', 'actor' => $reviewer->id, 'version_id' => $id], $taxes));
        sort($results); $this->assertSame(['blocked', 'version_approved'], $results);
        $this->assertSame(1, DB::table('accounting_tax_code_versions')->whereIn('id', $taxes)->where('status', 'approved')->count());
    }
 public function test_competing_partial_bank_allocations_cannot_exceed_bank_or_ledger_capacity():void{$f=new \Tests\Support\SalesLedgerFixture;config(['accounting.bank_reconciliation_enabled'=>true]);$j=app(AccountingLedger::class)->draft($f->entity,['command_key'=>(string)Str::uuid(),'period_id'=>$f->period,'policy_id'=>$f->policy,'document_date'=>'2026-12-09','accounting_date'=>'2026-12-09','exhibition_id'=>DB::table('deals')->find($f->deal)->exhibition_id,'source_reference'=>'Synthetic concurrent original bank movement','description'=>'Synthetic real competing bank allocations','lines'=>[['account_id'=>$f->accounts['1010'],'debit'=>'100','credit'=>'0'],['account_id'=>$f->accounts['3100'],'debit'=>'0','credit'=>'100']]],$f->maker);$f->post($j);$s=app(\App\Services\AccountingBankReconciliation::class);$id=$s->prepare($f->entity,['currency'=>'EGP','command_key'=>(string)Str::uuid(),'account_id'=>$f->accounts['1010'],'from'=>'2026-12-09','to'=>'2026-12-09','opening_balance'=>'0','closing_balance'=>'100','reference'=>'SYNTH-CONCURRENT-SPLIT','csv'=>"date,reference,debit,credit\n2026-12-09,SYNTH-CONCURRENT-BANK,100,0\n",'evidence_reference'=>'Synthetic original actual bank statement identity'],$f->maker);$bank=DB::table('accounting_bank_statement_lines')->where('statement_id',$id)->value('id');$line=DB::table('accounting_journal_lines')->where('journal_id',$j)->where('account_id',$f->accounts['1010'])->value('id');$commands=[];foreach([1,2]as$_)$commands[]=['action'=>'bank_allocate','entity'=>$f->entity,'statement'=>$id,'actor'=>$f->maker->id,'payload'=>['command_key'=>(string)Str::uuid(),'statement_line_id'=>$bank,'journal_line_id'=>$line,'amount'=>'60']];$r=$this->race($commands);sort($r);$this->assertSame(['allocated','blocked'],$r);$this->assertSame(6000,(int)DB::table('accounting_bank_allocations')->where('statement_id',$id)->where('status','active')->sum('amount_minor'));$this->assertSame('40.00',$s->detail($f->entity,$id,$f->maker)['state']['statement_lines']->first()->remaining);$this->assertSame(1,DB::table('accounting_outbox')->count());}
}
