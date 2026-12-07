# Stage 5 — first-party visitor tickets and verified admission

## Release status and verified baseline

Implementation is undergoing final regression/CI/recovery verification; Stage 5 has not yet been published. Keep both existing PRs Draft and unmerged. No public date, live ticket, mail campaign or commercial activation is authorized by technical tests.

Read-only hosted inspection on 7 December 2026 verified ERP source `1e1eb4609e097c6900d7a2ca73c708e33f5ff4f2` and Website source `cf8bb36c058a281f330c1157a2fd687d81f5ce38`. Their independent databases contain the existing Phase 14 registration, mapping, encrypted admission inbox and attendance tables. There are zero deployed admissions/mappings. Both default mailers are **array**, not verified real SMTP. The separate mail server access has not yet been supplied; Stage 2 recipient delivery is a real external prerequisite, not a completed Stage 5 test.

## Ownership and reuse

- Website `public_submissions`: original encrypted visitor payload, UUID/source identity, receipt proof, withdrawal, registration delivery outbox. No duplicate public visitor CRM.
- ERP `intake_submissions`: authoritative accepted visitor registration with integer ID, original Website UUID/site/exhibition, acceptance version, selected visit date and eligibility.
- ERP existing `visitor_identity_mappings`, `visitor_admission_inbox`, `visitor_admissions`, `visitor_admission_reviews`: source evidence, first-party identity mapping, accepted entries and existing reconciliation/history/reporting. No external verification is invented.
- New ERP tables: event `visitor_ticket_policies`, versioned `visitor_qr_tickets`, idempotent `visitor_gate_scans`, `visitor_ticket_audits`. Foreign keys protect registration, exhibition, staff and admission relations; one active credential per registration and one entry sequence per registration/day.
- New Website `visitor_ticket_deliveries`: bounded durable delivery intent and hashed private access-key reference. A nullable indexed `public_submissions.visitor_recovery_hash` is an HMAC of the normalized email for newly accepted registrations. No existing payload or historical row is backfilled or mailed.

## Credential and access contract

An eligible receipt holder calls Website `POST /api/registrations/ticket` with the existing UUID and private receipt key in the request body. The Website verifies that proof and local current eligibility before calling ERP `POST /api/internal/intake/ticket` over the existing target/body/nonce/timestamp-bound authenticated intake transport. The authoritative registration must already have arrived in the ERP outbox receiver.

ERP issues `GLV1.<random UUID>.<256-bit random secret>`, containing no email, phone, name or sequential visitor ID. Store a SHA-256 credential reference; an application-key encrypted copy supports authorized redisplay without rotating on every access/resend. Rotation/revocation discards the old encrypted copy while retaining immutable source/version identity and audit history. Ticket expiry is the end of its approved visit date in the registration control's time zone. Dates must remain approved and within the exhibition range; cancelled, completed or postponed events cannot admit. No registration is marked attended by issuance or delivery.

The Website returns only the generated SVG image and event/date metadata to the proven receipt holder, not a separate reusable raw credential field. QR generation and decoding stay first-party: locked BaconQrCode 3.1.1 / dasprid enum 1.0.7 and jsQR 1.4.0, without a QR SaaS/CDN. No existing framework or locked dependency version is changed.

Email links use a 256-bit key in the URL fragment (`/#/visitor-ticket/<key>`), so it is not an HTTP request/query parameter. The access module captures and removes that fragment before React/CMS effects mount and retains it only in memory. Website `POST /api/registrations/ticket-access` accepts the key in its CSRF-protected body, checks its hash, expiry and delivery state, then rechecks the underlying ticket/registration. Links expire after at most 48 hours; expired/revoked/cancelled/redacted registrations cannot expose a ticket. Receipt and access responses are private/no-store. No secret is put in local/session storage, application audit rows, analytics parameters or external image URLs.

## Online admission contract

The existing employee login and native Visitor Management tab expose **Tickets & gate**. APIs are session/CSRF protected and server permission, exhibition and record scopes apply independently:

| Permission | Capability |
| --- | --- |
| `visitors.view` | Required underlying registration visibility |
| `visitors.gate.scan` | Online first-party credential verification |
| `visitors.gate.manual` | Separate reasoned, audited exact-email lookup and manual exception; also requires scanner permission |
| `visitors.gate.reenter` | Reasoned re-entry, only when event policy permits; also requires scanner permission |
| `visitors.tickets.manage` | Reviewed event policy, credential revocation/replacement |

All new actions default to super-admin only; assign the minimum explicit permissions and exhibition/record scope for real staff. Do not share employee accounts. Manual lookup never creates a visitor or bypasses eligibility, expiry, revocation, dates, duplicates or online source proof.

Staff use `POST /api/intake/gate/scan` with a UUID command, selected exhibition, device reference and scanned credential. Manual exceptions use separate `/lookup` and `/manual` endpoints with an audit reason. The server locks the registration/credential, uses current locking policy reads, verifies dates/revocation, and enforces unique daily entry sequences. A second scan does not create another admission. Reusing a command with different content is rejected; replay of a successful command reports `already_entered`, `replayed=true`, `admitted=false` and the original outcome. Device references are stored as keyed hashes.

The gate also calls the Website's authenticated `POST /api/internal/intake/visitor-proof`. This returns source identity/hash/date/eligibility only, not visitor PII or QR secrets. It closes the withdrawal-outbox delay: a locally withdrawn source cannot enter while its withdrawal delivery is still pending. The transport retains verified TLS, strict origin, no redirects, bounded bodies, signed target/content, expiring nonce and dedicated bounded proof traffic. Network/source failure yields unavailable/503, never offline acceptance.

Accepted staff decisions pass through the documented `greenlife-first-party` adapter into the existing Phase 14 inbox/mapping/admission service in the same database transaction. Its internal proof is domain-separated, and verification checks the authoritative scan/ticket/registration. No public provider-ingestion endpoint or anonymous check-in endpoint is added. Exceptions/retries cannot turn invalid evidence into an admission. A failure to create authoritative evidence rolls back the gate transition.

First-party scanning records **entry** only. Authorized re-entry is another entry, requires event permission, explicit operator reason and at least 60 seconds since the previous accepted entry. This is not an exit tracker or a live occupancy counter. A QR screenshot is a copied bearer credential: online duplicate controls limit replay, but identity checks at the gate remain necessary to mitigate ticket sharing. Do not claim cryptographic prevention of all sharing.

## Delivery and recovery

Reuse the dedicated participant SMTP mailer/from configuration and Laravel Mail; do not use logging/failover as successful delivery. New visitor-specific flags require verified mail and approved bilingual templates. Production requires approved `notifications@greenlife-expo.com` (or reviewed same-domain sender), authenticated verified TLS SMTP, no insecure TLS override, protected configuration and shared cache. The isolated existing onboarding sandbox allows array mail **only** on guarded disposable test databases and labels it `sandbox_accepted`, never real delivery.

Initial mail intent is added only after durable intake acknowledgement. Its failure cannot roll back or replay accepted registration delivery. Event email approval starts an explicit server-owned `automatic_delivery_from` cutoff. Initial mail for older registrations is cancelled even if an old outbox item is replayed after activation; no historical campaign/backfill occurs. Receipt-authorized resend or an explicit recovery request is a separate send action, still subject to current eligibility and event/mail approval.

`POST /api/registrations/ticket-resend` uses receipt proof and an idempotency UUID. It does not rotate the admission credential. `POST /api/registrations/ticket-recovery` returns the same generic response for an eligible or unknown address; it never exposes a ticket to the requester. Both have throttles; delivery intents are serialized per registration, limited to one per 15 minutes and three per day. Email recovery uses the keyed index of new registrations; old registrations without that index retain private-receipt management and organizer assistance rather than a speculative bulk migration.

`php artisan visitors:deliver-tickets --limit=20` and the existing supervised scheduler process bounded pending intents. Preparation failures back off and stop after five attempts. An expired preparation lease can recover. Once SMTP may have been invoked, unknown results or an expired sending lease become `uncertain`; there is **no automatic resend** of an ambiguous transmission. An explicit later send action generates a new private access link. Temporary encrypted link keys are erased after acceptance/cancellation/uncertainty.

States are intentionally distinct: `pending`, `preparing`, `sending`, `smtp_accepted`, `sandbox_accepted`, `uncertain`, `cancelled`. A message ID / SMTP acceptance is **not proof of recipient delivery**. Real owner-controlled inbox receipt, authentication headers, bounce/log evidence, Arabic/English rendering and reply behavior must be verified with Stage 2 infrastructure before mail activation. No real attendee message was sent during this implementation.

## Attendance/reporting definitions

Existing reports retain registered visitors, accepted entry history after cancellation, selected-day uniques, event-scope uniques, entry events, not-yet-checked-in and restricted source exceptions. They count distinct authoritative registration identities, not inferred humans or a sum of daily unique totals. Duplicate registrations must follow the existing review workflow; do not merge different people solely by shared email. Ticket issuance, email acceptance, invalid QR scans, replay and lookup are never attendance. Invalid/duplicate/ineligible gate attempts remain in scoped gate audit rows; unmatched provider records remain in the original reconciliation inbox. The first-party source and verification methods are explicitly labeled separately from future external providers.

## Staff operation guide

1. Organizer reviews event identity, time zone, exhibition range and the existing approved visit-date controls. Do not open registration dates as a side effect of ticket configuration.
2. Assign scanner permissions, event membership and appropriate record scope to individual employee accounts. Manual/re-entry/manage rights are separate.
3. After full technical and event approval, enable the intended global switches and save a reasoned event policy. Keep re-entry and mail disabled unless separately approved. Confirm online source proof, API health and the correct selected exhibition.
4. Staff select the event, grant camera permission and scan. The camera stops after a decode and on background/unmount. An approved QR reader can paste the credential into the protected input. Only **ACCEPTED — verified online** is a new admission; already-entered/replayed/rejected/unavailable is not a new green light.
5. If camera access is denied or hardware unavailable, fix the browser permission or use a separately authorized manual lookup with organizer identity checks and a reason. No offline override. If a response is lost, retry the same command; never invent an accepted result.
6. For legitimate re-entry, confirm organizer policy/identity, use the explicit re-entry option and reason, and respect the one-minute duplicate guard. Revoke/replace a compromised ticket through the authorized management action; retain old evidence.
7. Use the existing Attendance tab for permitted totals, source history and reconciliation. Investigate registration/outbox/source failures without editing admission evidence or financial records.

## Deployment and rollback

All switches default false. ERP: `VISITOR_TICKETS_ENABLED`, `VISITOR_FIRST_PARTY_GATE_ENABLED`, and existing `VISITOR_QR_CHECKIN_ENABLED`. Website: `VISITOR_TICKETS_ENABLED`, `VISITOR_TICKET_DELIVERY_ENABLED`, `VISITOR_TICKET_MAIL_VERIFIED`, `VISITOR_TICKET_TEMPLATES_APPROVED`. Event policy defaults off independently. Existing private intake keys, app keys, mail/scanner/portal flags and all financial switches must be preserved.

Before schema writes: confirm current source/database identities and dependency locks, authenticate paired encrypted backups, restore into new isolated database targets, and verify original rows/columns/assets/keys. Rehearse the additive migrations there; never overwrite an operational or existing recovery database.

Use the existing versioned publisher under a brief maintenance/worker freeze, applying only ERP `2026_12_07_000001_create_first_party_visitor_tickets.php` and Website `2026_12_07_000001_create_visitor_ticket_deliveries.php`. Preserve the reviewed `/ERP/` deployment patches and Website CMS branding patch, private shared storage, TLS and old assets/releases. Verify exact-commit CI and locked new QR dependencies; no framework/dependency sweep. Publish both applications with **all Stage 5 functionality disabled**. Check original business data/private assets/configuration, zero operational ticket/admission/delivery rows, HTTPS, anonymous denial, existing workers and real scanner health.

The previous versions ignore the new independent tables and nullable recovery index. Roll back code/flags with writers paused and retain schema/evidence, backups and old assets. Never reset, truncate, seed, erase gate evidence or run `down` on populated Stage 5 tables; the migration refuses it. Once operational ticket use exists, stop admission/delivery and prefer a reviewed roll-forward. Preserve both independent application keys or encrypted ticket/delivery data cannot be read.

## Measured verification and pending checks

- Website focused tests: 21 passed / 154 assertions before the final historical-send cutoff case.
- ERP ticket/Phase 14 subset: 24 passed / 160 assertions before the final scope/cutoff additions. Dedicated permission test: 1 passed / 7 assertions. Independent gate workers: 1 passed / 10 assertions, one first entry and one duplicate.
- Real paired HTTP and Chromium: 1 passed / 46 assertions; receipt-authorized QR decoded, native Chrome camera permission granted/denied tested with a generated synthetic Y4M video (not real hardware/attendees), online entry, duplicate and offline refusal, Arabic/English mobile layouts, and public withdrawal before ERP outbox delivery. Browser screenshots/results are retained under local `outputs/stage5-validation/browser`.
- Both TypeScript/builds and existing design-preservation subsets passed. JavaScript audit: zero vulnerabilities. PHP targeted lock update added two QR packages, zero existing version updates; Composer audit found no advisories. Existing bundle-size/dynamic-import advisories remain outside this feature.
- Initial migration namespace typo and test-helper/fake-stream defects were caught and corrected locally. Windows Blade atomic-rename restrictions required compiling the unchanged template into the isolated cache with Laravel's real compiler; CI must render normally on Linux. No test was weakened/skipped to hide a failure.
- Final regression, exact-commit CI, fresh recovery and disabled deployed-origin smoke results will be appended after they actually finish. Real SMTP/recipient delivery and physical gate-device pilot remain explicit external prerequisites.
