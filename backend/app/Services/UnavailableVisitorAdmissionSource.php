<?php

namespace App\Services;

class UnavailableVisitorAdmissionSource implements VisitorAdmissionSource
{
    public function available(): bool { return false; }
    public function name(): string { return 'unavailable'; }
    public function authenticate(string $body, array $headers): array { abort(503, 'Verified check-in data unavailable.'); }
    public function verify(array $evidence): bool { return false; }
}
