<?php
namespace App\Services;
class VisitorWebsiteProof
{
    public function eligible(object $visitor): bool
    {
        // Withdrawal may still be in the durable Website outbox. Never admit on
        // a stale ERP copy while its authoritative public source is unreachable.
        try {$proof=app(IntakeTransport::class)->send('visitor-proof',['source_id'=>$visitor->source_id]);}
        catch(\Throwable){abort(503,'Online registration-source verification unavailable. Do not admit.');}
        abort_unless(($proof['source_id']??null)===$visitor->source_id&&($proof['site']??null)===$visitor->site
            &&($proof['exhibition_id']??null)===(int)$visitor->exhibition_id&&($proof['source_hash']??null)===$visitor->source_hash,503,'Online registration-source verification unavailable. Do not admit.');
        return ($proof['eligible']??false)===true&&($proof['visit_date']??null)===$visitor->visitor_visit_date;
    }
}
