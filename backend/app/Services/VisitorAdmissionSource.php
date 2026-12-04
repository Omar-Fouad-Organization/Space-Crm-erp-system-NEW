<?php

namespace App\Services;

/** Internal adapter boundary, NOT a claim about any external provider's API. */
interface VisitorAdmissionSource
{
    public function available(): bool;
    public function name(): string;

    /** Authenticate delivery before returning bounded, normalized evidence (no QR secrets). */
    public function authenticate(string $body, array $headers): array;

    /** Recheck authoritative evidence/credential revocation; false is never admission. */
    public function verify(array $evidence): bool;
}
