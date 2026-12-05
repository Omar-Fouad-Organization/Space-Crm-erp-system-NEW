# Phase 14 — visitor admission foundation

## Scope and focused gap review (4 December 2026)

**Verified:** Website source remains `d05dc4b54f2fa3098a7f83f0a86252782c42347d`; ERP starting point is `3be532a427238e2ab1e6e083dbeb0b6da6e8c968`. PRs #4 and #6 are open Drafts. This work does not modify Website source, business records, infrastructure, QR issuance, B2B meeting lifecycle or financial calculations.

| Existing code | Authority / gap |
|---|---|
| Website `backend/app/Http/Controllers/PublicRegistrationController.php`, `backend/app/Services/SubmissionOutbox.php`, `backend/app/Services/IntakeTransport.php` | Original UUID, consent, receipt, withdrawal and durable signed delivery already exist. Accepted registration explicitly promises no email or QR ticket. No replacement required. |
| Website `src/pages/PremiumVisitors.tsx`, both `backend/config/intake-contract.json` files | Existing bilingual public design and approved date controls remain authoritative. Contract remains unchanged. |
| ERP `backend/app/Http/Controllers/IntakeReceiverController.php` | Integer `intake_submissions.id` maps the Website UUID through unique `(site, source_id)` and exhibition. Version-1 visitors become registered; legacy submitted/confirmed rows are not trusted admissions. No entry is implied. |
| ERP `backend/app/Http/Controllers/IntakeController.php`, `backend/app/Services/IntakeAccess.php` | Existing cancellation, duplicate/withdrawal and module/event/record scope are reused. |
| ERP `src/pages/RegistrationWorkspace.tsx`, `src/pages/RegistrationControls.tsx` | Existing visitor workspace and date/timezone controls are reused. Attendance was missing; it is added inside the existing workspace, without a sidebar destination or registration form redesign. |
| ERP `src/b2b/OnsiteOperations.tsx`, `backend/app/Services/B2BOperations.php` | Staff-recorded meeting attendance is a separate fact. Venue evidence never starts/completes meetings, approves hosted buyers or grants benefits. |
| `docs/PHASE-4-REGISTRATIONS-INTEGRATION.md`, `docs/PHASE-7-HOSTED-BUYER-ONSITE-OPERATIONS.md`, `docs/PHASE-8-FUNCTIONAL-GAP-CLOSURE.md` | Existing registration authority and absence of approved QR integration are consistent with the inspected code. Later automatic visitor registration rules supersede earlier manual-confirmation examples. |

## External discovery: blocked provider integration

**Verified public observation:** the supplied `https://2s5qasese8.skywork.website/` redirected in Chrome to `https://skywork.ai/website-not-found` (HTTP 200 on the destination, title Skywork, button “Go to Skywork”). This is not a working registration application or proof of an API. An initial restricted-network DNS failure was followed by this successful network-enabled read-only check. No forms were submitted, identities created, endpoints guessed or credentials attempted.

**User-supplied:** the separately developed Skywork application has no currently supplied repository or documented API. No independent QR repository was found among the four connected organization repositories.

**Requires external verification:** registration, QR generation, scanner authentication, revocation, check-in storage, replay/re-entry/exit semantics and all external API capabilities. None are represented as implemented or integrated.

Required handover before an adapter can be reviewed:

1. Authorized working application/deployment or source access, owner and provider test environment.
2. Documented authenticated registration/event identifiers and an authoritative binding to ERP exhibition + Website site/UUID; no email/phone matching.
3. QR issuance/expiry/revocation ownership, verification endpoint or signed event proof, scanner/device provenance and event audience.
4. Actual supported delivery mechanism (webhook, polling or approved API batch), URLs, TLS requirements, credentials, purpose-separated signature/authentication scheme, signed body/target/timestamp/nonce rules, key rotation and replay window.
5. Source event uniqueness, retries, acknowledgement, outages, rate limits, timestamp precision/timezone, cancellation/late-event rules, legitimate re-entry versus repeated scan, and whether exits exist.
6. Privacy/retention policy, reconciliation authority, authorized synthetic credentials/events and activation approval.

There is no speculative Skywork adapter, public provider ingestion route, QR generator, scanner application or external synchronization job.

## Implemented internal model and boundary

Additive migration: `backend/database/migrations/2026_12_04_000001_create_visitor_attendance_foundation.php`.

- Existing `intake_submissions.visitor_visit_date` is a nullable indexed derivative of accepted Website payload `visit_date`, populated only on a new accept. Existing UUID and integer identities remain unchanged. No legacy backfill or invented dates. A NULL date requires reviewed provenance before admission can be accepted.
- `visitor_admission_inbox`: durable encrypted normalized evidence, event/source/event-ID uniqueness, immutable payload hash, received time, bounded processing attempts/lease/backoff and explicit pending/exception/processed/dismissed classification.
- `visitor_identity_mappings`: existing registration FK + event/site/Website UUID and encrypted external identity; event/source-keyed HMAC lookup prevents plaintext identity indexing. APP_KEY must remain stable; any approved encryption-key rotation must include lookup re-indexing. No cross-database FK or duplicate visitor table.
- `visitor_admissions`: append-only accepted evidence with unique inbox FK, registration/mapping/event relationship, entry/exit action, raw provider timestamp, UTC occurrence, original server receipt, exhibition-local day/timezone, method/proof hash and encrypted optional device reference. Source events with different IDs can be legitimate re-entry only if the future adapter verifies provider semantics.
- `visitor_admission_reviews`: append-only actor/reason/time/from/to decisions. Retry/dismiss never edits source evidence or marks a person present. Unmatched identity correction requires authoritative provider evidence; staff cannot supply a replacement UUID or invent verification.

`VisitorAdmissionSource` is an **internal interface**, not an external wire contract. `UnavailableVisitorAdmissionSource` is the only production binding. The `VisitorAttendance` service authenticates and bounds delivery before durable acceptance; only subsequent authoritative verification can create a business effect. Runtime network verification occurs outside database locks. Per-inbox and per-registration locks, unique constraints and ownership checks serialize collisions without locking every exhibition for each arrival. Retry leases expire after five minutes; transient failure backs off, with at most five attempts before reconciliation. No worker is scheduled or activated in this phase.

`VISITOR_QR_CHECKIN_ENABLED=false` by default. Changing it alone cannot enable admissions: the unavailable production source still rejects ingestion. Ordinary public registration remains independent of this flag. Disabling synchronization preserves accepted evidence.

Admission requires exact event/site/Website UUID, current version-1 registered visitor, nonhistorical/nonredacted state, approved event day/timezone, matching approved registration visit date, occurrence after registration, and independently verified source proof. Cancelled/withdrawn/duplicate/legacy rows cannot acquire a new accepted entry. Earlier accepted evidence remains after cancellation. Ambiguous late evidence, changed dates, unmatched identities, ownership conflict and invalid proof remain exceptions; this conservative policy does not guess historical eligibility. Multi-day credentials and offline scanning require a reviewed real provider policy.

## Reporting, scope and privacy

`VisitorAttendanceController` reuses staff session/CSRF protection and `IntakeAccess` plus `PermissionPolicy`. New explicit permissions are `visitors.attendance.view`, `.reconcile`, `.export`, default Super Admin only; dependent grants require `visitors.view`, and export/reconcile also require attendance view. Exhibition and assigned-record scope apply server-side. Unmatched-event reconciliation additionally requires unrestricted record scope because an unknown visitor cannot be assigned safely. No financial grants are added.

Staff routes are under `/api/intake/attendance`; history, exception reads, audited reviews and export are bounded. Pages have 30 records, page input is bounded, and CSV rejects scopes exceeding 2,000 records. Lists/export omit contact details, original payload, device references, encrypted evidence and QR secrets. History is read-only; redacted visitors are excluded. The frontend export honors `import.meta.env.BASE_URL` for `/ERP/` hosting.

- **Registered:** current version-1, nonhistorical registered visitors in the selected permitted scope.
- **Verified visitors:** distinct registrations with accepted entry evidence in the selected exhibition/day/source, retaining historical entries after cancellation.
- **Entry events:** accepted entries, including verified distinct re-entries; exits and duplicate deliveries do not increase this count.
- **Not yet checked in:** current eligible registrations without accepted evidence in the selected period, only when a verified source is available. This is not proof of physical absence or completeness during delivery delays.
- **Daily versus event:** daily distinct visitors are never summed and labeled event-wide uniques. Provider occurrence controls local-day assignment; receipt time never substitutes for arrival time.

Without a verified source, verified metrics are **NULL/unavailable**, not fabricated zero; checked/not-checked filtering is rejected. Existing historical evidence may still be inspected with explicit historical labels. Registration remains usable. Exception state and bounded retries are inspectable by authorized organizers; no attendance is publicly exposed.

Private evidence follows the registration operational purpose. No extra demographic analytics or trackers are added. There is deliberately no automatic operational deletion or PII backfill. Approved retention/legal-hold rules must cover encrypted inbox/identity/device evidence, linked registration redaction, audit retention and pseudonymized historical aggregates before activation. Existing retention tooling remains unchanged. No reusable QR credential or provider key belongs in this schema, browser or logs.

## Validation evidence

All new provider identities/evidence are explicitly synthetic test doubles, not Skywork verification or physical attendance. Tests run on guarded loopback `space_crm_test` and `green_life_expo_test` only, with independent application keys and no operational environment files. Suites are sequential within the same disposable database.

Initial focused service tests: **10 passed / 74 assertions**. Existing frontend preservation suite: **43 passed**, navigation **38**, TypeScript and `/ERP/` build passed. Existing large-bundle/dynamic-import build notices remain; dependencies were not changed.

Independent two-worker collision measurement: **20 deliveries → 10 accepted events → 1 unique visitor**, one mapping; workers measured approximately **0.0913 s / 0.0918 s** after their synchronization barrier. This is a small synthetic correctness measurement, not an operational throughput or concurrency capacity claim.

New coverage includes durable registration delivery without attendance, idempotency and altered-message conflict, re-entry/exit counting, wrong event/site/UUID/date/legacy state, cancellation history, outage/backoff, invalid proof, out-of-order Cairo dates, mapping conflicts, scoped reads/export/reconciliation, and unchanged populated commercial/B2B fixtures. Paired HTTP registration tests use real session/CSRF, signed transport, durable outbox, receipt/withdrawal and no QR source. Optional local browser acceptance exercises the built ERP against those actual synthetic HTTP services; CI does not claim an optional browser run.

Final delivered application/test commit: **`7c53fb06554b565306bc96a156274fcee471e323`**. Website companion remains **`d05dc4b54f2fa3098a7f83f0a86252782c42347d`**, with no Website source changes or unnecessary independent full Website rerun.

| Final verification | Actual result |
|---|---|
| Local isolated complete Laravel regression | **279 passed / 3,463 assertions**, 956.75 s; delivered application sources, real paired Website HTTP and optional Chrome acceptance |
| GitHub push CI [47255376874](https://github.com/Omar-Fouad-Organization/Space-Crm-erp-system-NEW/actions/runs/47255376874) | **Success**, exact code/test commit above; **279 passed / 3,461 assertions**, 195.97 s |
| GitHub PR CI [47255384851](https://github.com/Omar-Fouad-Organization/Space-Crm-erp-system-NEW/actions/runs/47255384851) | **Success**, same exact code/test commit |
| Final frontend, local and GitHub | **43 passed**, **38** navigation checks, TypeScript and build passed |
| Dependency checks on final GitHub code/test commit | Full/runtime JavaScript audits: **0 vulnerabilities**; locked PHP audit: **no security advisories** |
| Local Chrome using actual synthetic HTTP services | **7 checks passed**: normal staff login/dashboard; original visitor workspace; scoped real report with unavailable verified metrics; evidence dialog; exceptions; CSV response through `/ERP/`; mobile without horizontal document overflow |
| Previous application compatibility | All three compatibility cases passed, including exact pre-Phase-14 **`3be532a427238e2ab1e6e083dbeb0b6da6e8c968`**, against the expanded schema |
| Focused local rerun of corrected concurrency test | **1 passed / 11 assertions**, 24.03 s; no complete local regression repeated for the test-artifact correction |

The local suite's two additional assertions are its optional browser acceptance; GitHub does not claim that browser run. Native Chrome download events are not asserted: the actual authenticated CSV response, attachment filename and unavailable-source marker are checked. Local browser evidence contains synthetic records only.

The first CI attempt at `6f4ecc422ba1d552428db51c4f312f2191c2599b` had 278 passes and one test-artifact error: the optional `storage/logs` directory did not exist when writing concurrency measurements. The final commit adds directory creation in that test only. No application code changed between these two commits. The full local suite used the identical delivered application sources; the artifact-directory correction is independently covered by the final complete GitHub suites and a focused local rerun. This report's subsequent documentation-only commit does not rerun complete CI (`[skip ci]`); the tested code/test identity remains the exact hash above.

## Staging and safe release prerequisites

At the original code-verification freeze, no Phase 14 server write, migration or release switch had been performed. The owner subsequently explicitly authorized the internal deployment and additive migration, with isolated synthetic testing and external QR remaining disabled. The resulting deployment evidence is recorded below. Existing public website/ERP login access is preserved; old Basic-auth templates must not be reinstated. Private internal gateways and application authentication remain required.

After separate schema/deployment approval: verify release and database identities, backup integrity and recovery target, then apply the additive schema **before** releasing application code. Previous application writes omit the nullable date/new tables and remain compatible. Build from the reviewed head, preserve the four existing ERP subpath patches and Website branding patch, keep APP_KEYs/storage/session identities separate and unchanged, switch only versioned application symlinks, and keep QR disabled. Do not run migration resets, seeders or a populated `down()` operation. Code rollback retains the additive schema and all accepted evidence; the migration refuses destructive rollback if attendance evidence exists. Removing an empty schema is an isolated/reviewed maintenance operation only.

Registrations accepted by the previous receiver retain a NULL indexed visit-date derivative. Before any future admission activation, drain the preceding receiver/worker version and separately approve a scoped, audited backfill from the original encrypted payload and source hash, with approved event date/timezone validation and before/after counts. Do not infer missing dates or change registration status, consent or business records. No such backfill is performed by this phase.

Final status gates are separate:

| Gate | Status |
|---|---|
| Application foundation | **Internally deployed:** isolated regression, final code CI, fresh synthetic acceptance and deployed Chrome read-only checks passed |
| Provider integrated | **Blocked:** unavailable Skywork application and no authenticated API/source contract |
| Verified staging check-in | **Not performed:** no real provider evidence or QR activation approval; internal deployment/schema are separately authorized and completed |
| Commercial admission ready | **No:** provider contract, event/privacy policy, activation/security/recovery/monitoring approvals outstanding |

Approved offsite encrypted backup and independent recovery remain outstanding from Phase 12/13. Mail, real private-file scanning and commercial launch approvals are separate; none is activated by this work. Both Draft PRs must remain unmerged.

## Owner-authorized internal deployment — 4 December 2026

**Published:** `https://greenlife-expo.com/ERP/`, versioned release `/home/horizon/greenlife-releases/erp-fd50bcf-phase14`, source **`fd50bcf983534f1e170d636208eff8d07c221403`**. This source contains the tested application/test code at `7c53fb06554b565306bc96a156274fcee471e323` plus the previously verified documentation only. Website remains `/home/horizon/greenlife-releases/website-d05dc4b-phase13`, source `d05dc4b54f2fa3098a7f83f0a86252782c42347d`.

Deployment verification:

- **545** tracked canonical/effective source files verified. Exactly four existing ERP `/ERP/` substitutions retained, including the changed RegistrationWorkspace file without overwriting its new Attendance tab. Dependency lock graphs unchanged; server platform, TypeScript and `/ERP/` build passed. No Website source, build or schema change.
- Fresh paired pre-migration encrypted backups created at `phase14-stage-20261204T032725Z/erp` and `phase14-stage-20261204T032726Z/website` under `/home/horizon/deploy-backups/`. Each contains three authenticated encrypted artifacts: SQL, private assets and private application configuration. Separate keys remain private. Ciphertext digests and authenticated decryption were checked before the migration.
- **Only** `2026_12_04_000001_create_visitor_attendance_foundation` applied to verified `horizon_space12`. Previous migration rows retained; nullable indexed `visitor_visit_date` added with no legacy backfill. All four attendance tables remain **empty**. Website database and populated recovery databases were not migrated, reset, imported or seeded.
- Initial before/after deployment comparison preserved the original columns/rows of **96** business tables exactly. Final post-browser verification preserved all business fields and original audit history. Narrow, verified runtime differences were the owner's `remember_token` rotation on normal logout and append-only successful CMS `overview` read audits (3 ERP and 3 Website at the 03:35 UTC check). Passwords, roles, other user fields and customer/commercial records were unchanged. A blanket table-hash comparison correctly detected those runtime differences; it was replaced for final verification with explicit field/action checks, not by rewriting data or deleting audits.
- Fresh post-migration encrypted paired backups at `phase14-stage-post-20261204T032943Z/{erp,website}` include the new schema. Both authenticated decryption checks passed; final verification covered **100** business tables including four new empty ones. These checks validate backup authenticity/integrity and preservation; a fresh full restoration of these particular snapshots was **not** performed. Existing recovery databases and the earlier recovery evidence remain untouched; offsite/independent recovery remains outstanding.
- Original private configuration, encryption keys, all private asset hashes, Website entry points, access-control files and Horizon access file preserved. Public HTTPS requests to Website, ERP and `horizonooh.com` each returned **200**. Anonymous attendance API returned **401**. Existing internal gateway restrictions and authentication remain in place.
- The three existing `stage12-heartbeat`, `stage12-intake`, `stage12-portal` processes were paused around the snapshot/migration/switch and restarted successfully. No QR sync worker, external notification or new transport was activated.

**Fresh isolated acceptance:** **27 tests / 223 assertions passed** (130.97 s) on disposable loopback MySQL databases using synthetic records and independent test application keys. Includes real Website registration/outbox/signed ERP delivery/replay/withdrawal and the admission foundation/concurrency/permission cases. Downloaded the actual server-built frontend artifact and exercised it against these isolated HTTP services: **7 Chrome checks passed**, including CSV response and mobile layout. No synthetic records were inserted into operational databases.

**Deployed browser acceptance:** **7 checks passed** with TLS validation, one normal staff login after offline password verification, original visitor workspace, new Attendance tab, real `/ERP/` scoped report, NULL/unavailable verified metrics, disabled check-in filter, exception read, mobile layout and normal logout. Browser mutations were limited to login/logout; no failed-login retries or business writes. No operational attendance or QR event was fabricated.

**Rollback:** the complete prior `erp-3be532a-phase13` application, old hashed assets and exact previous ERP entry points are retained. Fallback entry hashes verified; application rollback can restore the prior entry points while retaining the additive schema and all records. No destructive schema rollback or live rollback rehearsal was performed. Pre-cutover guards stopped Windows archive line-ending differences and a backup-manifest naming mismatch; these tooling issues were corrected before the migration/release switch, with the old release and workers retained/restored during those stops.

Private evidence: `p14-stage-schema-result.json`, `p14-stage-backup-preservation-result.json`, `p14-stage-post-browser-preservation.json`, `p14-stage-post-backup-preservation.json`, paired backup manifests, effective source manifest and fallback entries under the existing private release tree. Credentials, backup keys, SQL contents and visitor profiles are not part of this repository/report.

**External QR remains disabled** (`config('visitor_attendance.enabled') === false`; production source unavailable). Internal attendance reporting is deployed; genuine provider verification, synchronization and commercial admission are not. Both PRs remain Draft/unmerged. This documentation-only follow-up does not change the deployed application code or rerun complete CI.
