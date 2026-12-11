<?php

namespace Tests\Support;

use App\Services\{B2BProfiles, ExhibitorReadiness, ParticipantAuthority, ReadinessDocuments};
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;

class ReadinessDocumentFixture
{
    private static array $files = [];
    private static int $status = 200;
    public const Pdf = "%PDF-1.4\nSYNTHETIC private readiness evidence\n%%EOF";

    public static function create(): array
    {
        $fixture = B2BFixture::create();
        config(['b2b.readiness_enabled' => true, 'b2b.readiness_documents_enabled' => true,
            'participant_portal.enabled' => true, 'participant_portal.website_url' => 'http://127.0.0.1:19999',
            'participant_portal.media_key' => str_repeat('m', 40), 'participant_portal.media_key_id' => 'primary']);
        $participant = DB::table('b2b_participants')->find($fixture['participants'][0][1]);
        $deal = DB::table('deals')->find($participant->deal_id);
        $identity = (string) Str::uuid();
        $member = (string) Str::uuid();
        DB::table('portal_identity_controls')->insert(['identity_id' => $identity, 'reviewed_by' => $fixture['user']->id]);
        DB::table('portal_memberships')->insert(['id' => $member, 'identity_id' => $identity,
            'participant_id' => $participant->id, 'exhibition_id' => $fixture['event'], 'role' => 'owner', 'status' => 'active',
            'capabilities' => json_encode(ParticipantAuthority::ROLES['owner']),
            'approval_evidence' => B2BProfiles::seal(['reference' => 'SYNTHETIC verified authority']), 'reviewed_by' => $fixture['user']->id]);
        $id = app(ExhibitorReadiness::class)->configure($fixture['event'], ['version' => 0,
            'title_en' => 'SYNTHETIC safety PDF', 'title_ar' => 'مستند سلامة تجريبي', 'type' => 'document',
            'required' => true, 'active' => true, 'display_order' => 1]);
        return $fixture + ['participant' => $participant, 'deal' => $deal, 'requirement' => DB::table('readiness_requirements')->find($id),
            'member' => DB::table('portal_memberships')->find($member),
            'actor' => ['identity_id' => $identity, 'membership_id' => $member, 'exhibition_id' => $fixture['event'],
                'authentication' => ['device_id' => (string) Str::uuid(), 'auth_version' => 1]]];
    }

    public static function evidence(array $fixture, int $version = 0): array
    {
        return ['file_id' => (string) Str::uuid(), 'scope' => app(ReadinessDocuments::class)
            ->scope($fixture['deal'], $fixture['requirement'], $fixture['member'], $version),
            'mime' => 'application/pdf', 'bytes' => strlen(self::Pdf), 'sha256' => hash('sha256', self::Pdf),
            'scan_reference' => (string) Str::uuid(), 'scanned_at' => now()->toIso8601String()];
    }

    public static function command(array $fixture, array $evidence): array
    {
        return $fixture['actor'] + ['operation' => 'readiness.submit', 'command_id' => (string) Str::uuid(),
            'payload' => ['requirement_id' => $fixture['requirement']->id, 'requirement_version' => 1,
                'version' => $evidence['scope']['result_version'], 'media_id' => $evidence['file_id']]];
    }

    public static function transport(array $files, int $status = 200): void
    {
        self::$files = $files;
        self::$status = $status;
        Http::fake(function ($request) {
            $input = json_decode($request->body(), true);
            $proof = self::$files[$input['file_id'] ?? ''] ?? null;
            if (!$proof || self::$status !== 200) {
                return Http::response(['message' => 'SYNTHETIC unavailable or foreign evidence'], self::$status === 200 ? 404 : self::$status);
            }
            $scope = array_intersect_key($input, $proof['scope']);
            if ($scope !== $proof['scope']) {
                return Http::response([], 404);
            }
            return ($input['purpose'] ?? '') === 'readiness.download'
                ? Http::response(self::Pdf, 200, ['Content-Type' => 'application/pdf'])
                : Http::response($proof, 200, ['Content-Type' => 'application/json']);
        });
    }
}
