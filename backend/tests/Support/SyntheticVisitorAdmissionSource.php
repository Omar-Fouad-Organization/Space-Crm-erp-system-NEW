<?php

namespace Tests\Support;

use App\Services\VisitorAdmissionSource;

/** Synthetic test contract only. Not a Skywork protocol or production adapter. */
class SyntheticVisitorAdmissionSource implements VisitorAdmissionSource
{
    public bool $online = true;
    public bool $valid = true;
    public function available(): bool { return true; }
    public function name(): string { return 'synthetic-test-only'; }
    public function authenticate(string $body, array $headers): array
    {
        abort_unless(hash_equals(hash_hmac('sha256',$body,'synthetic-test-key'),$headers['proof']??''),401);
        return json_decode($body,true,flags:JSON_THROW_ON_ERROR);
    }
    public function verify(array $evidence): bool
    {
        if (!$this->online) { throw new \RuntimeException('Synthetic provider offline.'); }
        return $this->valid;
    }
}
