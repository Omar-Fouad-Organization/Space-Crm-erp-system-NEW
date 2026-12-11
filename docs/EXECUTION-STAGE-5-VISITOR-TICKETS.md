# Stage 5 — first-party visitor tickets and verified admission

## Release status and verified baseline

Protected **disabled** rollout completed on 7 December 2026: ERP code `c432648e809710b5bd992b7d66f1c106700d19b5` / `erp-c432648-stage5`; Website code `ba93f012310c9a01cea3899b72d3b0d1fdb36997` / `website-ba93f01-stage5`. Both PRs remain Draft and unmerged. All ticket, gate and ticket-mail switches remain off; event policy/ticket/scan/delivery tables contain zero operational rows. No public dates were opened, no real attendee message was sent, and no commercial launch occurred. The implementation is ready for review; **the first real event is not activated or fully ready**, pending verified real mail delivery, organizer event approval and a physical gate/device pilot. Later documentation-only commits do not change the tested/deployed code.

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

## Final measured verification

| Check | Actual result |
| --- | --- |
| ERP exact-code Linux CI | [Run 47856343975](https://github.com/Omar-Fouad-Organization/Space-Crm-erp-system-NEW/actions/runs/47856343975): **332 passed / 3,891 assertions**, 418.74 seconds; frontend **50 passed**, navigation/TypeScript/build and all PHP/JS audits passed |
| Website exact-code Linux CI | [Run 47855631761](https://github.com/Omar-Fouad-Organization/Premium-website/actions/runs/47855631761): **119 passed / 756 assertions**, 6.37 seconds; one pre-existing real-scanner restart test skipped because its private runtime was not supplied; frontend **28 passed**, typecheck/build and audits passed |
| ERP focused ticket/foundation/concurrency suite | **27 passed / 181 assertions**, 113.40 seconds; concurrent workers yielded one accepted entry and one already-entered result |
| ERP full local Windows run | **329 passed / 3 failed / 3,887 assertions**, 1,934.36 seconds. The three `ReleaseCompatibilityTest` previous-application subprocess cases exited without parseable expected JSON; the identical cases pass Linux CI. This local full run is not represented as green; no cases were weakened or skipped |
| Website full local locked run | **119 passed / 756 assertions**, one existing private real-scanner restart case skipped, 27.385 seconds |
| Real paired HTTP + Chromium | **1 passed / 46 assertions**; real signed registration/outbox/ticket/proof/admission requests, pending-withdrawal rejection and generated QR camera video; original unavailable-source integration test also retained |
| Native camera/browser | Granted and denied actual Chrome camera permissions with a synthetic Y4M feed, real QR decoding, one verified entry, duplicate/offline refusal, Arabic/English mobile rendering and no page overflow. This is not a physical-device/attendee claim |
| Build/dependencies | Both mounted deployment builds passed; locked BaconQrCode 3.1.1 / enum 1.0.7 / jsQR 1.4.0 only. Zero existing dependency-version upgrades; zero PHP/JS vulnerability advisories. Installed hosted Laravel remains 12.74.0 / 13.44.1, matching the pre-existing locks |

Full browser evidence is retained locally under `outputs/stage5-validation/browser`: `results.json`, `gate-accepted-mobile.png`, `private-ticket-en-mobile.png`, `private-ticket-ar-mobile.png`. The QR video/records are synthetic and belong only to guarded disposable databases; the test teardown removed those fixtures. They are not production attendance.

Initial migration namespace and test-helper/fake-stream defects were corrected before publication. The initial Website lab vendor was Laravel 13.40.0 rather than its already-locked 13.44.1; after installing the existing lock, the full suite passed with the documented existing skip. No repository framework upgrade was made. Windows Blade atomic rename restrictions required precompiling the unchanged template into the isolated cache with Laravel's real compiler; Linux CI rendered it normally. Native deployed login/logout subsequently passed HTTP 200 with the post-logout session unauthenticated. Initial browser automation cleanup encountered CSRF/transport errors and a test-harness Fetch status-access typo; they were not hidden or treated as successful complete runs. The focused native UI authentication check passed without changing authentication/CSRF protections or retrying a wrong password.

## Actual restoration and disabled publication

Fresh paired encrypted backups were authenticated before any hosted Stage 5 schema write. Restoration into **new independent local targets** verified ERP **94 tables / 82 business tables / 210 rows / four private assets**, Website **36 tables / 20 business tables / 222 rows / six assets** and authenticated private configuration. No operational or existing recovery database was restored over, reset or seeded. Audit tables were restored but excluded from comparison to concurrent read audits. This is a measured independent-host recovery exercise, not a newly configured ongoing off-site backup service.

The reviewed migrations were then rehearsed in those new restore targets: ERP **98 tables**, Website **37 tables**, with every original table/column value preserved and all new operational tables empty. Hosted MariaDB applied only the two named migrations (287.26 ms ERP, 80.93 ms Website). Five application workers were paused and both applications briefly held in maintenance. The existing verified publisher, original mount/branding patches, old assets/releases and fallback entries were retained; original keys/configuration were verified unchanged through private configuration hashes.

One necessary deployed integration gap was verified and corrected: the root internal-intake dispatch originally allowed only `accept|controls|status`. It now allows exactly `accept|controls|status|ticket`, routing the new signed Website ticket request to ERP. Every other rewrite/TLS/access byte and the file mode were retained. The private preservation guard normalizes only this exact reviewed addition; the previous root gateway is included in the code fallback. The publisher itself was not changed. Real deployed-origin signed requests reached the intended ticket and visitor-proof controllers and returned **503 because the features are disabled**; unsigned ticket requests returned **401**. No service credential was exposed and only normal replay-nonce state was written.

Post-publication and post-browser preservation checks passed: original business rows/columns, application keys/configuration, private uploaded assets, financial/commission history and access protections unchanged; exactly four new ERP tables and one new Website table/nullable recovery index; zero operational policy/ticket/gate/delivery/admission records or historical recovery-hash backfill. Normal session/remember-token activity is explicitly excluded. Read-only browser checks passed the native disabled gate, Commissions/Finance/mobile and deals/payments/invoices/commissions APIs, and the Website private-ticket page. No deployed business action or mail/recovery form was submitted. The existing owner credentials were checked offline before normal sign-in; native sign-out returned 200 and its session was unauthenticated afterward.

All **nine supervised programs RUNNING**; the existing real scanner feature-readiness check passed without scanner changes. Website, ERP and Horizon each returned verified **HTTPS 200**; anonymous gate access remained **401**. A fresh post-release paired encrypted backup also authenticated. Both PRs remain Draft and unmerged.

## First-real-event readiness / explicit prerequisites

**Do not activate real attendees yet.** No confirmed Stage 5 application-code blocker remains for the disabled rollout, but the following operational prerequisites are still outstanding:

1. Supply authorized access to the separate mail server and an approved owner-controlled test mailbox. Complete Stage 2 real SMTP provisioning, verified TLS/authentication/DNS/sender alignment, recipient inbox/log/header evidence, Arabic/English actual email rendering, reply/bounce/error tests and controlled invitation/recovery tests. Current hosted defaults are array mail; no recipient delivery has been verified or claimed.
2. Organizer approves the specific event, existing public visit dates/privacy policy/time zone, ticket and re-entry rules, template/sender consent and the server-owned future-only automatic-send cutoff. Do not mail historical records or open dates as part of a technical deployment.
3. Assign named staff the minimum scanner/manual/re-entry/manage rights and exhibition/record scope. Pilot the actual mobile devices/cameras, network, gate identity procedure, duplicate/re-entry handling and outage escalation at the venue. Synthetic native-camera tests do not replace this pilot.
4. Confirm fresh recoverable backups/retention, signed source health, supervised scheduling and the approved global/event flags immediately before a separately authorized activation. No paid provider, bulk send, merge or commercial launch is part of this handover.
