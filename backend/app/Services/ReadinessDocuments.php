<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Immutable ERP associations; private bytes and scan authority stay on the website. */
class ReadinessDocuments
{
    public function gate(): void
    {
        abort_unless(config('b2b.readiness_documents_enabled'), 503, 'Secure readiness documents are unavailable.');
    }

    public function scope(object $deal, object $requirement, object $member, int $version): array
    {
        $this->gate();
        [$membership, $participant] = app(ParticipantAuthority::class)->binding([
            'identity_id' => $member->identity_id, 'membership_id' => $member->id,
            'exhibition_id' => $deal->exhibition_id,
        ], 'profile.submit', DB::transactionLevel() > 0);
        abort_unless($participant->kind === 'exhibitor' && $participant->deal_id === $deal->id
            && $participant->client_id === $deal->client_id, 403);
        return ['identity_id' => $membership->identity_id, 'membership_id' => $membership->id,
            'participant_id' => $participant->id, 'exhibition_id' => $deal->exhibition_id,
            'deal_id' => $deal->id, 'client_id' => $deal->client_id, 'booth_id' => $deal->booth_id,
            'requirement_id' => $requirement->id, 'requirement_version' => $requirement->version,
            'result_version' => $version];
    }

    public function attest(string $media, array $scope, ?object $submission = null): array
    {
        $this->gate();
        [$raw, $mime] = app(ParticipantMedia::class)->read([
            'purpose' => 'readiness.verify', 'file_id' => $media, ...$scope,
        ]);
        abort_unless($mime === 'application/json' && strlen($raw) <= 4096, 502);
        $proof = json_decode($raw, true);
        abort_unless(is_array($proof) && ($proof['file_id'] ?? null) === $media
            && ($proof['scope'] ?? null) === $scope && ($proof['mime'] ?? null) === 'application/pdf'
            && is_int($proof['bytes'] ?? null) && $proof['bytes'] > 0 && $proof['bytes'] <= 2097152
            && is_string($proof['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $proof['sha256'])
            && is_string($proof['scan_reference'] ?? null) && \Illuminate\Support\Str::isUuid($proof['scan_reference'])
            && is_string($proof['scanned_at'] ?? null) && strtotime($proof['scanned_at']) > 0
            && strtotime($proof['scanned_at']) <= time() + 5, 502, 'Evidence authority returned an invalid verification.');
        if ($submission) {
            abort_unless(hash_equals($submission->sha256, $proof['sha256'])
                && $submission->scan_reference === $proof['scan_reference']
                && $submission->bytes === $proof['bytes'], 409, 'The verified evidence changed.');
        }
        return $proof;
    }

    public function latest(int $result): ?object
    {
        $this->gate();
        return DB::table('readiness_document_submissions')->where('result_id', $result)
            ->orderByDesc('result_version')->first();
    }

    public function verify(object $deal, object $requirement, object $submission): array
    {
        $member = DB::table('portal_memberships')->where('id', $submission->membership_id)->first();
        abort_unless($member && $member->identity_id === $submission->identity_id
            && $member->participant_id === $submission->participant_id
            && $submission->exhibition_id === $deal->exhibition_id
            && $submission->requirement_version > 0 && $submission->requirement_version <= $requirement->version, 409, 'Evidence authority changed.');
        // Used requirement terms are immutable; sorting/archive edits advance only the UI concurrency version.
        $submittedRequirement = clone $requirement;
        $submittedRequirement->version = $submission->requirement_version;
        $scope = $this->scope($deal, $submittedRequirement, $member, $submission->result_version - 1);
        return $this->attest($submission->media_id, $scope, $submission);
    }

    public function projection(object $deal, object $requirement, ?object $result, bool $staff): array
    {
        $view = ['enabled' => (bool) config('b2b.readiness_documents_enabled'), 'verified' => false];
        if (!$view['enabled'] || !$result) {
            return $view;
        }
        $submission = $this->latest($result->id);
        if (!$submission) {
            return $view;
        }
        $view += ['revision' => $submission->id, 'submitted_at' => $submission->created_at,
            'bytes' => $submission->bytes, 'mime' => 'application/pdf'];
        try {
            $this->verify($deal, $requirement, $submission);
            $view['verified'] = true;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException|\Illuminate\Http\Client\ConnectionException) {
            // Persisted organizer history is retained; unavailable evidence never completes readiness.
        }
        if ($staff) {
            $view += ['sha256' => $submission->sha256, 'scan_reference' => $submission->scan_reference,
                'scanned_at' => $submission->scanned_at];
            $view['revisions'] = DB::table('readiness_document_submissions')->where('result_id', $result->id)
                ->orderByDesc('result_version')->limit(50)->get(['id', 'result_version', 'created_at', 'bytes']);
        }
        return $view;
    }
}
