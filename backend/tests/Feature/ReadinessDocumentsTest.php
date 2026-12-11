<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\{ExhibitorReadiness, ParticipantAuthority, ReadinessDocuments};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Crypt, DB, Http};
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ReadinessDocumentFixture as Fixture;
use Tests\TestCase;

class ReadinessDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private function snapshot(): array
    {
        return array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toJson(),
            ['clients', 'deals', 'booths', 'payment_schedules', 'payments', 'invoices', 'commissions',
                'sponsor_deliverables', 'b2b_meetings', 'readiness_handovers']);
    }

    private function rejected(callable $action, int $status): void
    {
        try {
            $action();
            $this->fail('An unauthorized or invalid evidence operation was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    public function test_submission_revision_review_replacement_and_commercial_preservation(): void
    {
        $f = Fixture::create();
        $authority = app(ParticipantAuthority::class);
        $before = $this->snapshot();
        $first = Fixture::evidence($f);
        $files = [$first['file_id'] => $first];
        Fixture::transport($files);
        $command = Fixture::command($f, $first);
        $receipt = $authority->execute($command);
        $this->assertSame('submitted', $receipt['status']);
        $this->assertSame($receipt, $authority->execute($command));
        $this->assertDatabaseCount('readiness_document_submissions', 1);
        $this->assertSame('pending', $authority->execute($f['actor'] + ['operation' => 'readiness', 'payload' => []])['readiness']['status']);
        $url = '/api/b2b/readiness/'.$f['event'].'/'.$f['deal']->id;
        $fields = ['requirement_id' => $f['requirement']->id, 'requirement_version' => 1];
        $this->actingAs($f['user'])->postJson($url.'/review', $fields + ['version' => 1, 'action' => 'request_changes',
            'reason' => 'SYNTHETIC internal reason must not reach the portal', 'feedback' => 'Please revise the PDF'])->assertOk();
        $portal = $authority->execute($f['actor'] + ['operation' => 'readiness', 'payload' => []]);
        $this->assertSame('Please revise the PDF', $portal['readiness']['items'][0]['feedback']);
        $this->assertStringNotContainsString('internal reason', json_encode($portal));
        $second = Fixture::evidence($f, 2);
        $files[$second['file_id']] = $second;
        Fixture::transport($files);
        $authority->execute(Fixture::command($f, $second));
        $this->postJson($url.'/review', $fields + ['version' => 1, 'action' => 'approve', 'reason' => 'Stale'])->assertConflict();
        $this->postJson($url.'/review', $fields + ['version' => 3, 'action' => 'review', 'reason' => 'Inspected revision'])->assertOk();
        $this->postJson($url.'/review', $fields + ['version' => 4, 'action' => 'approve', 'reason' => 'Current evidence verified'])->assertOk();
        $this->assertSame('ready', $authority->execute($f['actor'] + ['operation' => 'readiness', 'payload' => []])['readiness']['status']);
        $third = Fixture::evidence($f, 5);
        $files[$third['file_id']] = $third;
        Fixture::transport($files);
        $authority->execute(Fixture::command($f, $third));
        $this->assertSame('pending', $authority->execute($f['actor'] + ['operation' => 'readiness', 'payload' => []])['readiness']['status']);
        $this->postJson($url.'/review', $fields + ['version' => 5, 'action' => 'approve', 'reason' => 'Old approval'])->assertConflict();
        $this->postJson($url.'/review', $fields + ['version' => 6, 'action' => 'approve', 'reason' => 'Replacement verified'])->assertOk();
        $this->assertDatabaseCount('readiness_document_submissions', 3);
        $this->assertDatabaseCount('readiness_history', 7);
        $oldRevision = DB::table('readiness_document_submissions')->where('media_id', $first['file_id'])->value('id');
        $this->get($url.'/documents/'.$oldRevision)->assertOk()->assertContent(Fixture::Pdf)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($oldRevision, json_decode(Crypt::decryptString(DB::table('readiness_history')->orderBy('id')->value('details')), true)['document_revision']);
        Http::assertSent(function ($request) {
            $encoded = $request->header('X-Space-Portal-Media')[0] ?? '';
            return hash_equals(hash_hmac('sha256', $encoded, str_repeat('m', 40)), $request->header('X-Space-Portal-Media-Signature')[0] ?? '');
        });
    }

    public static function unavailableStates(): array
    {
        return [[423], [404], [409], [503]];
    }

    #[DataProvider('unavailableStates')]
    public function test_quarantine_foreign_infected_stale_or_unavailable_evidence_cannot_create_a_result(int $status): void
    {
        $f = Fixture::create();
        $file = Fixture::evidence($f);
        Fixture::transport([$file['file_id'] => $file], $status);
        $this->rejected(fn () => app(ParticipantAuthority::class)->execute(Fixture::command($f, $file)), 503);
        $this->assertDatabaseCount('readiness_results', 0);
        $this->assertDatabaseCount('readiness_document_submissions', 0);
    }

    public function test_revocation_altered_retry_scope_and_staff_document_permission_are_enforced(): void
    {
        $f = Fixture::create();
        $file = Fixture::evidence($f);
        Fixture::transport([$file['file_id'] => $file]);
        $command = Fixture::command($f, $file);
        app(ParticipantAuthority::class)->execute($command);
        $changed = $command;
        $changed['payload']['media_id'] = (string) Str::uuid();
        $this->rejected(fn () => app(ParticipantAuthority::class)->execute($changed), 409);
        $forged = $command;
        $forged['payload']['scan_status'] = 'clean';
        $this->expectValidationFailure($forged);
        $reader = User::factory()->create(['role' => 'support', 'status' => 'active', 'authorization_scoped' => true]);
        $revision = DB::table('readiness_document_submissions')->value('id');
        $this->actingAs($reader)->getJson('/api/b2b/readiness/'.$f['event'].'/'.$f['deal']->id.'/documents/'.$revision)->assertForbidden();
        DB::table('portal_memberships')->where('id', $f['member']->id)->update(['status' => 'revoked', 'revoked_at' => now()]);
        $this->rejected(fn () => app(ParticipantAuthority::class)->execute($command), 403);
        $this->assertDatabaseCount('readiness_document_submissions', 1);
    }

    private function expectValidationFailure(array $command): void
    {
        $this->rejected(fn () => app(ParticipantAuthority::class)->execute($command), 422);
    }

    public function test_approval_integrity_outage_flag_off_and_non_destructive_migration_guards(): void
    {
        $f = Fixture::create();
        $file = Fixture::evidence($f);
        Fixture::transport([$file['file_id'] => $file]);
        app(ParticipantAuthority::class)->execute(Fixture::command($f, $file));
        $path = '/api/b2b/readiness/'.$f['event'].'/'.$f['deal']->id.'/review';
        $input = ['requirement_id' => $f['requirement']->id, 'requirement_version' => 1,
            'version' => 1, 'action' => 'approve', 'reason' => 'SYNTHETIC checked'];
        Fixture::transport([$file['file_id'] => $file], 503);
        $this->actingAs($f['user'])->postJson($path, $input)->assertServiceUnavailable();
        $this->assertDatabaseHas('readiness_results', ['version' => 1, 'status' => 'submitted']);
        Fixture::transport([$file['file_id'] => $file]);
        $this->postJson($path, $input)->assertOk();
        config(['b2b.readiness_documents_enabled' => false]);
        $view = app(ExhibitorReadiness::class)->projection($f['deal']);
        $this->assertSame('pending', $view['status']);
        $this->assertSame(0, $view['completed']);
        $this->assertDatabaseHas('readiness_results', ['status' => 'approved']);
        $migration = require database_path('migrations/2026_12_02_000001_add_readiness_document_submissions.php');
        try {
            $migration->down();
            $this->fail('Populated evidence must not be dropped.');
        } catch (\RuntimeException) {
            $this->assertDatabaseCount('readiness_document_submissions', 1);
        }
    }

    public function test_invalid_authority_proofs_never_create_evidence_associations(): void
    {
        $fixture = Fixture::create();
        $valid = Fixture::evidence($fixture);
        $proof = $valid;
        Http::fake(function () use (&$proof) {
            return Http::response($proof, 200, ['Content-Type' => 'application/json']);
        });
        foreach ([['sha256' => 'untrusted'], ['scan_reference' => []], ['bytes' => 2097153],
            ['mime' => 'text/html'], ['scanned_at' => now()->addDay()->toIso8601String()], ['scope' => []]] as $invalid) {
            $proof = array_replace($valid, $invalid);
            $this->rejected(fn () => app(ParticipantAuthority::class)->execute(Fixture::command($fixture, $valid)), 502);
        }
        $this->assertDatabaseCount('readiness_results', 0);
        $this->assertDatabaseCount('readiness_document_submissions', 0);
    }

    public function test_reordering_immutable_requirement_terms_does_not_revoke_valid_approved_evidence(): void
    {
        $fixture = Fixture::create();
        $file = Fixture::evidence($fixture);
        Fixture::transport([$file['file_id'] => $file]);
        app(ParticipantAuthority::class)->execute(Fixture::command($fixture, $file));
        $this->actingAs($fixture['user'])->postJson('/api/b2b/readiness/'.$fixture['event'].'/'.$fixture['deal']->id.'/review',
            ['requirement_id' => $fixture['requirement']->id, 'requirement_version' => 1, 'version' => 1,
                'action' => 'approve', 'reason' => 'SYNTHETIC checked'])->assertOk();
        $readiness = app(ExhibitorReadiness::class);
        $definition = (array) $fixture['requirement'];
        $definition['display_order'] = 99;
        $readiness->configure($fixture['event'], $definition);
        $this->assertSame('ready', $readiness->projection($fixture['deal'])['status']);
        $this->assertDatabaseHas('readiness_requirements', ['id' => $fixture['requirement']->id, 'version' => 2]);
        $this->assertDatabaseHas('readiness_document_submissions', ['requirement_version' => 1]);
        $definition['version'] = 2;
        $definition['active'] = false;
        $readiness->configure($fixture['event'], $definition);
        $revision = DB::table('readiness_document_submissions')->value('id');
        $this->get('/api/b2b/readiness/'.$fixture['event'].'/'.$fixture['deal']->id.'/documents/'.$revision)
            ->assertOk()->assertContent(Fixture::Pdf);
    }
}
