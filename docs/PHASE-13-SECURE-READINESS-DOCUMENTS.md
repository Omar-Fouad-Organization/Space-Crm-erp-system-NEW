# Phase 13: private readiness documents

Status: private document acceptance verified locally, 3 December 2026; live activation remains gated by real scanner prerequisites. Draft PR 6 remains unmerged. This document distinguishes application tests from infrastructure approval; no commercial activation is authorized.

## Ownership and workflow

Website `portal_media` owns private bytes, random quarantine paths, scanning and encrypted `readiness_context`. ERP owns requirements, organizer decisions, readiness and immutable `readiness_document_submissions`. ERP local integer foreign keys remain local; external identity/membership/media UUIDs are not integer conversions or cross-database foreign keys. Each submission records the original requirement/result version, SHA-256, byte count, scan claim UUID and time.

The existing portal login and ERP membership authority derive event, participant, confirmed deal, client, booth and requirement ownership. Upload requires current versions and `profile.submit`; existing signed gateways, replay protection, encrypted outbox, command receipts and bounded private media transport are reused. No file path, scan status or ownership supplied by the browser is trusted. Only PDF evidence up to 2 MiB is accepted.

Quarantine is not submission. A current clean scan with matching stored bytes permits submission; only the ERP acknowledgment changes the visible authoritative state. Organizers with `readiness.review` and current exhibition/record access can download and decide. Download checks the exact association and current authority, then independently verifies returned bytes. Responses are private/no-store attachments with nosniff and sandbox headers. Participant projections exclude internal review reasons.

Request changes → replacement → review preserves every prior revision and encrypted audit event. A replacement returns to submitted, even after prior approval. Stale versions, changed command retries, altered hashes, revoked membership and unavailable evidence fail closed. Reordering an already-used immutable requirement does not rewrite its historical evidence context. A required document completes readiness only while its current approved evidence verifies; persisted historical approval is never erased on an outage.

## Schema-first deployment and rollback

1. Keep `READINESS_DOCUMENTS_ENABLED=false` in both applications. Preserve existing private keys, storage, mount patches and staging Basic authentication.
2. After separate approval for staging schema writes, take and verify paired encrypted backups. Rehearse restore on disposable targets; never import into operational or existing recovery databases.
3. Website migration `2026_12_02_000001_add_readiness_media_context.php` adds one nullable encrypted-context column. ERP migration `2026_12_02_000001_add_readiness_document_submissions.php` adds one table with restrictive local foreign keys. Neither seeds or updates business records. Apply only these reviewed pending migrations, with explicit connection/host/database checks and an exclusive migration window.
4. Previous Phase 12 code can run with this additive schema while the new feature remains off. Publish compatible website and ERP releases, retain `/ERP/` and CMS protected-origin patches, shared APP_KEYs and storage, and restart only their own workers.
5. Verify health, source manifests, protection, business-table preservation and rollback candidates before considering separate document activation.

Do not blindly roll back code after document submissions exist: older ERP code does not enforce current evidence when counting approval, and older website code does not recognize readiness-bound media. Freeze readiness writes/disable the entire readiness module and private evidence delivery, or deploy compatible backports first. Prefer a compatible roll-forward. Both new migration `down()` methods refuse removal of populated evidence history; never bypass those guards, delete files or rotate encryption keys as rollback.

## Scanner and operational prerequisites

Live scanning has NOT been verified. Account-level inspection found no approved scanner configuration or clamd executable on the account PATH; this is not a host-wide administrator inventory. The live document flag must remain false.

The existing scanner client requires an administrator-approved private TLS clamd service implementing PING and INSTREAM, certificate hostname/IP verification and a trusted CA file. Supply its approved address/port, CA trust, current engine/signature health and resource/size limits through private backend configuration. Verify clean PDF, safe infected test fixture, malformed PDF, timeout, bad certificate, stale/changed bytes, restart and bounded queue retry behavior before marking `PARTICIPANT_EVIDENCE_SCANNER_VERIFIED=true`. Never expose the daemon publicly or relax TLS. Supervise the existing `participant-evidence` queue and its recovery sweep only after approval; do not activate unrelated mail queues.

Root service installation, firewall changes, scan infrastructure commitments and feature activation require their own authorization. Same-server recovery is not offsite disaster recovery; independently stored encrypted backups and a tested restore remain a release prerequisite. Missing real infrastructure is a blocker to online document activation, not permission to use a protocol double online.

## Verification evidence

The paired real HTTP/session/signature/queue/browser test passed **46 assertions** on Laravel 12.74.0 + website 13.43.0. It exercises private upload, quarantined status, a certificate-verified TLS protocol scanner double, real signed outbox delivery/receipt replay, changes requested, replacement, organizer approval/download, portal refresh, Arabic/mobile UI and monitored business-record preservation. It makes no real malware-engine claim.

The encrypted restore drill recreated both synthetic databases on new disposable targets, matched schema/INSERT SQL (normalizing only redundant explicit utf8mb4 column charset representation), verified **186 foreign keys / zero orphans**, and matched **three private PDFs**, decrypted contexts and clean scan claims to restored revision associations. Backup authentication/decryption itself is byte-exact. The populated Phase 12 recovery databases were not used.

Additional focused ERP security/concurrency coverage passed **11 tests / 84 assertions** before the subsequent Laravel-only security lock update. The final full suite and the final archived-requirement review regression are reported separately against their exact code revisions in [Draft PR 6](https://github.com/Omar-Fouad-Organization/Space-Crm-erp-system-NEW/pull/6). Historical document review remains available to currently authorized staff after requirement archival; archival still forbids new submissions/decisions.

Website local full regression and final-commit CI both passed **97 tests / 662 assertions**. Frontend source/design regressions passed **43 ERP + 25 website tests**; both TypeScript checks and builds passed. Fresh full/runtime npm and locked Composer audits return zero advisories. PHP locks change only Laravel framework: **12.71.0 → 12.74.0** and **13.40.0 → 13.43.0**, retaining their majors. These address the newly indexed [empty-array-key validation advisory](https://github.com/advisories/GHSA-cq3g-fj94-c8p3) and, for ERP, [crafted-JSON resource exhaustion](https://github.com/advisories/GHSA-8h64-cpq2-9h2g). No frontend dependencies were changed.

The instrumented local Chrome did not emit native attachment download events (the minimal attachment probe returned 204). The authenticated browser request to the actual scoped link returned 200 with attachment headers and PDF SHA-256 identical to upload. Native download-event behavior remains a stated automation limitation rather than an unsupported pass.

ERP CI pins website **d05dc4b54f2fa3098a7f83f0a86252782c42347d**, installs its locked dependencies and grants the existing disposable job user a second disposable database. Both apps use distinct synthetic encryption keys. One sequential suite runs the actual paired HTTP test; no shared operational credentials, production fixtures, deployment step or parallel destructive database suite is introduced. Final GitHub Actions outcomes belong to the exact commit checks, not the local evidence above. Website final CI: [run 47155947494](https://github.com/Omar-Fouad-Organization/Premium-website/actions/runs/47155947494).

The owner explicitly approved the two additive staging schema changes and protected publication on 3 December, conditional on successful tests/CI; this does not authorize scanner/live-document activation or business-record edits. Protected release identities, paired backups, migration inventory, preservation and HTTPS observations are recorded in the PR handover after publication. No merge or commercial activation is authorized.

## Reviewable implementation and reproduction

- ERP authority/state: `app/Services/ReadinessDocuments.php`, `ExhibitorReadiness.php`, `ParticipantAuthority.php`, `ParticipantMedia.php`; controller/route enforce current action/event/record access before signed delivery.
- Schema: `database/migrations/2026_12_02_000001_add_readiness_document_submissions.php`; no data backfill or operational seed.
- Existing UI: `src/b2b/ExhibitorReadiness.tsx`, mounted inside the exhibition's **Operational readiness** tab. Existing fields/dialogs/design remain intact.
- Tests: `tests/Feature/ReadinessDocumentsTest.php`, `ReadinessDocumentConcurrencyTest.php`, `ReadinessDocumentsHttpTest.php`; companion website `ReadinessEvidenceTest.php` plus existing regressions.

Use only disposable `space_crm_test` and `green_life_expo_test` databases. Run `php artisan test --filter=ReadinessDocuments` with `P13_WEBSITE_BACKEND` pointing to the exact reviewed companion backend, then the complete sequential suite. Optional local browser acceptance reads private test-only `storage/p13-test-tools.json` (Node, Playwright module, Chrome executable and matching ERP/website dist paths). Synthetic credentials travel on stdin. `tests/Support/readiness-restore.cjs` optionally uses a private disposable-lab credentials path and native MySQL tools; it hard-checks loopback port 33198, exact synthetic source names, creates unique new restore databases and never drops/reuses populated targets. Do not place that local test configuration, credentials or backup keys in Git or operational storage.
